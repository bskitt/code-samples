<?php
/**
 * Request validation, rate limiting, response caching and logging for the
 * public read-only REST endpoints that feed the marketing site.
 *
 * Everything here uses WordPress transients so it works on a stock host with
 * no Redis/Memcached. See README for the tradeoffs that choice implies.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class NPA_Api_Guard {

	private static $log_file;

	// Requests from the public site itself are never rate limited. The site
	// identifies itself by referer (browser fetches) or a custom UA (server-side fetches).
	private static $whitelist_referers   = array( 'https://www.example.com', 'https://example.com' );
	private static $whitelist_user_agents = array( 'example-site-client' );

	const UA_LIMIT_PER_MIN      = 20; // any one user agent
	const PATTERN_LIMIT_PER_MIN = 5;  // identical endpoint + params
	const ALERT_THRESHOLD       = 100; // blocked requests per hour before emailing

	public static function init() {
		self::$log_file = plugin_dir_path( __FILE__ ) . '../logs/api-requests.log';

		// Profile data is authored in wp-admin as user meta. Any write to a
		// profile field drops the cached API response for that user.
		add_action( 'updated_user_meta', array( __CLASS__, 'invalidate_user_cache' ), 10, 4 );
		add_action( 'added_user_meta',   array( __CLASS__, 'invalidate_user_cache' ), 10, 4 );
		add_action( 'deleted_user_meta', array( __CLASS__, 'invalidate_user_cache' ), 10, 4 );

		if ( ! wp_next_scheduled( 'npa_cleanup_logs' ) ) {
			wp_schedule_event( time(), 'daily', 'npa_cleanup_logs' );
		}
		add_action( 'npa_cleanup_logs', array( __CLASS__, 'cleanup_old_logs' ) );
	}

	/* ------------------------------------------------------------------ *
	 * Validation
	 * ------------------------------------------------------------------ */

	/** Returns an array of error strings; empty array means the request is valid. */
	public static function validate_request( $request, $endpoint_type = 'general' ) {
		$errors = array();

		if ( 'profile' === $endpoint_type ) {
			$slug = isset( $request['slug'] ) ? trim( $request['slug'] ) : '';
			if ( '' === $slug ) {
				$errors[] = 'Slug parameter is required and cannot be empty';
			} elseif ( strlen( $slug ) < 2 ) {
				$errors[] = 'Slug must be at least 2 characters long';
			} elseif ( ! preg_match( '/^[a-zA-Z0-9\-_]+$/', $slug ) ) {
				$errors[] = 'Slug contains invalid characters. Only letters, numbers, hyphens, and underscores are allowed';
			}
		}

		if ( 'location' === $endpoint_type ) {
			$location = isset( $request['location'] ) ? trim( $request['location'] ) : '';
			if ( '' === $location ) {
				$errors[] = 'Location parameter is required and cannot be empty';
			}
		}

		return $errors;
	}

	/* ------------------------------------------------------------------ *
	 * Rate limiting
	 * ------------------------------------------------------------------ */

	/**
	 * Two sliding one-minute windows: per user agent, and per exact request
	 * (endpoint + params). The second one is what actually stopped the scraper
	 * that prompted this: it rotated IPs but kept hammering the same slugs.
	 */
	public static function check_rate_limits( $request, $endpoint ) {
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : 'unknown';
		$referer    = isset( $_SERVER['HTTP_REFERER'] ) ? $_SERVER['HTTP_REFERER'] : '';

		if ( self::is_whitelisted( $referer, $user_agent ) ) {
			return array( 'allowed' => true, 'reason' => 'whitelisted' );
		}

		$now         = time();
		$ua_key      = 'npa_rate_ua_' . md5( $user_agent );
		$pattern_key = 'npa_rate_pattern_' . md5( $endpoint . serialize( $request->get_params() ) );

		$ua_requests = get_transient( $ua_key );
		$ua_requests = is_array( $ua_requests ) ? $ua_requests : array();
		$ua_requests = array_filter( $ua_requests, function ( $ts ) use ( $now ) {
			return ( $now - $ts ) < 60;
		} );
		if ( count( $ua_requests ) >= self::UA_LIMIT_PER_MIN ) {
			self::log_request( $request, $endpoint, 'RATE_LIMITED_UA', $user_agent );
			return array( 'allowed' => false, 'reason' => 'rate_limit_user_agent', 'retry_after' => 60 );
		}

		$pattern_requests = get_transient( $pattern_key );
		$pattern_requests = is_array( $pattern_requests ) ? $pattern_requests : array();
		$pattern_requests = array_filter( $pattern_requests, function ( $ts ) use ( $now ) {
			return ( $now - $ts ) < 60;
		} );
		if ( count( $pattern_requests ) >= self::PATTERN_LIMIT_PER_MIN ) {
			self::log_request( $request, $endpoint, 'RATE_LIMITED_PATTERN', $user_agent );
			return array( 'allowed' => false, 'reason' => 'rate_limit_pattern', 'retry_after' => 60 );
		}

		$ua_requests[]      = $now;
		$pattern_requests[] = $now;
		set_transient( $ua_key, $ua_requests, 60 );
		set_transient( $pattern_key, $pattern_requests, 60 );

		return array( 'allowed' => true, 'reason' => 'within_limits' );
	}

	private static function is_whitelisted( $referer, $user_agent ) {
		$client_ip = self::get_client_ip();

		// The site's own server-side fetches arrive from the server's IP.
		$server_ip = isset( $_SERVER['SERVER_ADDR'] ) ? $_SERVER['SERVER_ADDR'] : '';
		if ( '' !== $server_ip && $client_ip === $server_ip ) {
			return true;
		}
		if ( in_array( $client_ip, array( '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		// Private ranges (10.x, 172.16-31.x, 192.168.x): internal traffic.
		if ( false === filter_var( $client_ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE ) ) {
			return true;
		}
		foreach ( self::$whitelist_referers as $allowed ) {
			if ( 0 === strpos( $referer, $allowed ) ) {
				return true;
			}
		}
		foreach ( self::$whitelist_user_agents as $allowed ) {
			if ( false !== strpos( $user_agent, $allowed ) ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ *
	 * Caching
	 * ------------------------------------------------------------------ */

	public static function get_cached_response( $cache_key ) {
		return get_transient( $cache_key );
	}

	public static function set_cached_response( $cache_key, $data, $expiration = 60 ) {
		set_transient( $cache_key, $data, $expiration );
	}

	/** Deterministic key from endpoint + params; bump 'version' to flush everything. */
	public static function generate_cache_key( $endpoint, $params = array() ) {
		return 'npa_cache_' . md5( serialize( array(
			'endpoint' => $endpoint,
			'params'   => $params,
			'version'  => '1.0',
		) ) );
	}

	/** Fires on every user-meta write; only profile fields trigger invalidation. */
	public static function invalidate_user_cache( $meta_id, $user_id, $meta_key, $meta_value ) {
		$profile_keys = array(
			'first_name', 'last_name', 'description', 'user_avatar', 'phone_number',
			'mobile_phone_number', 'street_address', 'city', 'state', 'zip',
			'default_country', 'linkedin_url', 'facebook_url', 'youtube_url',
			'personal_quote', 'personal_quote_author',
			'quote1', 'name1', 'position1', 'company1',
			'quote2', 'name2', 'position2', 'company2',
			'quote3', 'name3', 'position3', 'company3',
			'image_1', 'image_2', 'image_3', 'image_4', 'image_5', 'image_6',
		);

		if ( ! in_array( $meta_key, $profile_keys, true ) ) {
			return;
		}
		$user = get_user_by( 'ID', $user_id );
		if ( ! $user ) {
			return;
		}
		delete_transient( self::generate_cache_key( 'profile', array( 'slug' => $user->user_nicename ) ) );
		self::clear_bulk_caches();
		self::log_cache_invalidation( $user->user_nicename, $meta_key );
	}

	/** The list endpoints include every user, so any profile change invalidates them too. */
	private static function clear_bulk_caches() {
		delete_transient( self::generate_cache_key( 'all-users', array() ) );
		foreach ( array( 'all', 'united-states', 'europe', 'asia-australia-pacific', 'africa-middle-east' ) as $location ) {
			delete_transient( self::generate_cache_key( 'location', array( 'location' => $location ) ) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Logging and alerting
	 * ------------------------------------------------------------------ */

	public static function log_request( $request, $endpoint, $status = 'SUCCESS', $user_agent = '' ) {
		if ( '' === $user_agent ) {
			$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : 'unknown';
		}
		$entry = array(
			'timestamp'  => date( 'Y-m-d H:i:s' ),
			'endpoint'   => $endpoint,
			'params'     => $request->get_params(),
			'status'     => $status,
			'ip'         => self::get_client_ip(),
			'user_agent' => $user_agent,
			'referer'    => isset( $_SERVER['HTTP_REFERER'] ) ? $_SERVER['HTTP_REFERER'] : '',
		);
		file_put_contents( self::$log_file, json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );

		self::check_abuse_patterns( $status, $user_agent );
	}

	private static function log_cache_invalidation( $user_slug, $meta_key ) {
		$entry = array(
			'timestamp' => date( 'Y-m-d H:i:s' ),
			'event'     => 'CACHE_INVALIDATION',
			'user_slug' => $user_slug,
			'meta_key'  => $meta_key,
		);
		file_put_contents( self::$log_file, json_encode( $entry ) . "\n", FILE_APPEND | LOCK_EX );
	}

	/** Count blocked requests per hour; email once when the threshold is crossed. */
	private static function check_abuse_patterns( $status, $user_agent ) {
		if ( ! in_array( $status, array( 'RATE_LIMITED_UA', 'RATE_LIMITED_PATTERN', 'INVALID_REQUEST' ), true ) ) {
			return;
		}
		$alert_key = 'npa_abuse_alert_' . date( 'Y-m-d-H' );
		$count     = (int) get_transient( $alert_key ) + 1;
		set_transient( $alert_key, $count, HOUR_IN_SECONDS );

		if ( self::ALERT_THRESHOLD === $count ) { // exactly once per hour window
			self::send_abuse_alert( $count, $user_agent );
		}
	}

	private static function send_abuse_alert( $blocked_count, $user_agent ) {
		$settings = get_option( 'npa_settings', array(
			'enable_alerts' => true,
			'alert_emails'  => get_option( 'admin_email' ),
		) );
		if ( empty( $settings['enable_alerts'] ) ) {
			return;
		}

		$subject  = 'API abuse alert: ' . $blocked_count . ' requests blocked';
		$message  = "The profile API has blocked {$blocked_count} suspicious requests in the last hour.\n\n";
		$message .= "Most recent user agent: {$user_agent}\n\n";
		$message .= 'Dashboard: ' . admin_url( 'tools.php?page=npa-monitor' ) . "\n";

		foreach ( preg_split( '/[\r\n,]+/', (string) $settings['alert_emails'] ) as $email ) {
			$email = trim( $email );
			if ( '' !== $email && is_email( $email ) ) {
				wp_mail( $email, $subject, $message );
			}
		}
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	/** First public IP found in the usual proxy headers, falling back to REMOTE_ADDR. */
	private static function get_client_ip() {
		foreach ( array( 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'REMOTE_ADDR' ) as $key ) {
			if ( ! array_key_exists( $key, $_SERVER ) ) {
				continue;
			}
			$ip = $_SERVER[ $key ];
			if ( false !== strpos( $ip, ',' ) ) {
				$ip = explode( ',', $ip )[0];
			}
			$ip = trim( $ip );
			if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return $ip;
			}
		}
		return isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
	}

	/** Daily: rotate the log file once it is 30 days old, gzip the archive. */
	public static function cleanup_old_logs() {
		$log_file = self::$log_file;
		if ( ! file_exists( $log_file ) ) {
			return;
		}
		if ( ( time() - filemtime( $log_file ) ) > 30 * DAY_IN_SECONDS ) {
			$archive = $log_file . '.' . date( 'Y-m-d', filemtime( $log_file ) );
			rename( $log_file, $archive );
			if ( function_exists( 'gzencode' ) ) {
				file_put_contents( $archive . '.gz', gzencode( file_get_contents( $archive ) ) );
				unlink( $archive );
			}
		}
	}

	/** WP_Error, or a WP_REST_Response wrapping it when a Retry-After header is needed. */
	public static function create_error_response( $message, $code = 'invalid_request', $status = 400, $retry_after = null ) {
		$error = new WP_Error( $code, $message, array( 'status' => $status ) );
		if ( $retry_after ) {
			$response = new WP_REST_Response( $error );
			$response->header( 'Retry-After', $retry_after );
			return $response;
		}
		return $error;
	}
}

add_action( 'init', array( 'NPA_Api_Guard', 'init' ) );
