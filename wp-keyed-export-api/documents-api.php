<?php
/**
 * Documents Export API
 *
 * Read-only REST API that lets the client's data team list and download the
 * agreement documents partners upload when they report a sale through the
 * portal. Files live in wp-content/uploads/protected/ and are named
 * "{sale_id}-{customer}.{ext}" by the sale form handler.
 *
 * Routes (namespace reports/v1):
 *   GET /documents            JSON list of sales in a date range + their files
 *   GET /documents/download   ZIP of every file in the range + manifest.csv
 *   GET /documents/file       a single file (?name=<filename>)
 *
 * Auth: "Authorization: Bearer <key>". Keys are created/revoked with WP-CLI:
 *   wp reports-api-key create --label="Data team"
 *   wp reports-api-key list
 *   wp reports-api-key revoke <id>
 * Only a SHA-256 hash of each key is stored (option dxa_api_keys).
 *
 * Date filtering is on sales.date_reported (the day the sale was reported).
 *
 * Storage: wp-content/uploads/protected/ by default. The host's Nginx serves
 * static files directly, so .htaccess cannot block that folder; to take the
 * documents out of the web root, define DXA_DOCUMENTS_DIR in wp-config.php
 * (e.g. the app's private_html/) and move the files there. The upload handler
 * honors the same constant.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DXA_NS', 'reports/v1' );
define( 'DXA_KEYS_OPTION', 'dxa_api_keys' );
define( 'DXA_LOG_OPTION', 'dxa_api_log' );
define( 'DXA_LOG_MAX', 500 );
define( 'DXA_ZIP_MAX_FILES', 1500 );
define( 'DXA_ZIP_MAX_BYTES', 2 * 1024 * 1024 * 1024 ); // 2 GB

/* ------------------------------------------------------------------------- *
 * Auth
 * ------------------------------------------------------------------------- */

/** Raw bearer token from the request, or '' if none. */
function dxa_bearer_token() {
	$header = '';
	if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		$header = $_SERVER['HTTP_AUTHORIZATION'];
	} elseif ( ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
		$header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
	} elseif ( function_exists( 'getallheaders' ) ) {
		foreach ( (array) getallheaders() as $k => $v ) {
			if ( strtolower( $k ) === 'authorization' ) {
				$header = $v;
				break;
			}
		}
	}
	if ( preg_match( '/^\s*Bearer\s+(\S+)\s*$/i', (string) $header, $m ) ) {
		return $m[1];
	}
	return '';
}

/** Returns the matching key id for the request's bearer token, or false. Memoized. */
function dxa_authenticated_key_id() {
	static $result = null;
	if ( null !== $result ) {
		return $result;
	}
	$result = false;
	$token  = dxa_bearer_token();
	if ( '' === $token ) {
		return $result;
	}
	$hash = hash( 'sha256', $token );
	$keys = get_option( DXA_KEYS_OPTION, array() );
	foreach ( (array) $keys as $id => $key ) {
		if ( ! empty( $key['hash'] ) && empty( $key['revoked'] ) && hash_equals( $key['hash'], $hash ) ) {
			$result = (string) $id;
			break;
		}
	}
	return $result;
}

/** True if the current request targets one of our routes. */
function dxa_is_our_route() {
	$route = '';
	if ( ! empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
		$route = $GLOBALS['wp']->query_vars['rest_route'];
	} elseif ( isset( $_GET['rest_route'] ) ) {
		$route = (string) $_GET['rest_route'];
	}
	return 0 === strpos( '/' . ltrim( $route, '/' ), '/' . DXA_NS . '/documents' );
}

/**
 * The portal runs a force-login plugin that rejects every unauthenticated REST
 * request (rest_authentication_errors at priority 99). For our routes, answer
 * the auth question first: a valid key marks the request authenticated,
 * anything else gets a clear 401 instead of the plugin's generic error.
 */
add_filter( 'rest_authentication_errors', function ( $result ) {
	if ( ! dxa_is_our_route() ) {
		return $result;
	}
	if ( dxa_authenticated_key_id() ) {
		return true;
	}
	return new WP_Error(
		'dxa_unauthorized',
		'Missing or invalid API key. Send header "Authorization: Bearer <key>".',
		array( 'status' => 401 )
	);
}, 50 );

function dxa_permission() {
	return (bool) dxa_authenticated_key_id();
}

/* ------------------------------------------------------------------------- *
 * Routes
 * ------------------------------------------------------------------------- */

add_action( 'rest_api_init', function () {
	$range_args = array(
		'start' => array(
			'type'        => 'string',
			'description' => 'Start date (YYYY-MM-DD), inclusive.',
		),
		'end'   => array(
			'type'        => 'string',
			'description' => 'End date (YYYY-MM-DD), inclusive.',
		),
		'year'  => array(
			'type'        => 'integer',
			'description' => 'Calendar year. Ignored if start or end is given.',
		),
	);

	register_rest_route( DXA_NS, '/documents', array(
		'methods'             => 'GET',
		'callback'            => 'dxa_route_list',
		'permission_callback' => 'dxa_permission',
		'args'                => $range_args + array(
			'only_with_files' => array(
				'type'    => 'boolean',
				'default' => false,
			),
		),
	) );

	register_rest_route( DXA_NS, '/documents/download', array(
		'methods'             => 'GET',
		'callback'            => 'dxa_route_download',
		'permission_callback' => 'dxa_permission',
		'args'                => $range_args,
	) );

	register_rest_route( DXA_NS, '/documents/file', array(
		'methods'             => 'GET',
		'callback'            => 'dxa_route_file',
		'permission_callback' => 'dxa_permission',
		'args'                => array(
			'name' => array(
				'type'     => 'string',
				'required' => true,
			),
		),
	) );
} );

/* ------------------------------------------------------------------------- *
 * Helpers
 * ------------------------------------------------------------------------- */

function dxa_dir() {
	if ( defined( 'DXA_DOCUMENTS_DIR' ) && DXA_DOCUMENTS_DIR ) {
		return trailingslashit( DXA_DOCUMENTS_DIR );
	}
	$uploads = wp_upload_dir( null, false );
	return trailingslashit( $uploads['basedir'] ) . 'protected/';
}

function dxa_valid_date( $s ) {
	if ( ! is_string( $s ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $s ) ) {
		return false;
	}
	list( $y, $m, $d ) = array_map( 'intval', explode( '-', $s ) );
	return checkdate( $m, $d, $y );
}

/**
 * Resolve start/end/year into an inclusive [start, end] pair.
 *   start+end  -> as given
 *   start only -> start..today
 *   end only   -> Jan 1 of end's year..end
 *   year only  -> that calendar year (current year = Jan 1..today)
 *   nothing    -> current year to date
 */
function dxa_resolve_range( WP_REST_Request $req ) {
	$today = current_time( 'Y-m-d' );
	$start = $req->get_param( 'start' );
	$end   = $req->get_param( 'end' );
	$year  = $req->get_param( 'year' );

	foreach ( array( 'start' => $start, 'end' => $end ) as $name => $val ) {
		if ( null !== $val && '' !== $val && ! dxa_valid_date( $val ) ) {
			return new WP_Error( 'dxa_bad_date', "Invalid $name date \"$val\". Use YYYY-MM-DD.", array( 'status' => 400 ) );
		}
	}

	if ( $start || $end ) {
		if ( ! $end ) {
			$end = $today;
		}
		if ( ! $start ) {
			$start = substr( $end, 0, 4 ) . '-01-01';
		}
	} else {
		$cur = (int) current_time( 'Y' );
		$y   = $year ? (int) $year : $cur;
		if ( $y < 2000 || $y > $cur ) {
			return new WP_Error( 'dxa_bad_year', "Invalid year \"$year\".", array( 'status' => 400 ) );
		}
		$start = "$y-01-01";
		$end   = ( $y === $cur ) ? $today : "$y-12-31";
	}

	if ( $start > $end ) {
		return new WP_Error( 'dxa_bad_range', 'start must be on or before end.', array( 'status' => 400 ) );
	}
	return array( $start, $end );
}

/** Index of files in the protected dir keyed by the numeric sale-id prefix. */
function dxa_file_index() {
	$dir   = dxa_dir();
	$index = array();
	$names = is_dir( $dir ) ? scandir( $dir ) : array();
	foreach ( (array) $names as $name ) {
		if ( preg_match( '/^(\d+)-/', $name, $m ) && is_file( $dir . $name ) ) {
			$index[ (int) $m[1] ][] = $name;
		}
	}
	return $index;
}

/**
 * How the agreement was (to be) submitted, normalized from a free-text column
 * that historically held either a filename or a translated button label.
 * The portal is used in English, Spanish and French, hence the keyword checks.
 */
function dxa_submission_method( $raw ) {
	$raw = (string) $raw;
	$l   = strtolower( $raw );
	if ( false !== strpos( $raw, '.' ) && preg_match( '/^\d+-/', $raw ) ) {
		return 'upload';
	}
	if ( 'upload now' === $l || ( 0 === strpos( $l, 't' ) && false !== strpos( $l, 'charger' ) ) ) { // "télécharger"
		return 'upload';
	}
	if ( false !== strpos( $l, 'email' ) || false !== strpos( $l, 'correo' ) ) {
		return 'email';
	}
	if ( false !== strpos( $l, 'postal' ) ) {
		return 'postal_mail';
	}
	return 'other';
}

/** Sales in [start, end] by date_reported, each with its agreement files. */
function dxa_collect( $start, $end ) {
	global $wpdb;
	$table = $wpdb->prefix . 'sales';
	$rows  = $wpdb->get_results( $wpdb->prepare(
		"SELECT s.sale_id, s.date_reported, s.agreement_date, s.customer, s.customer_ID,
		        s.contract_number, s.product, s.owner, s.agreement_submitted,
		        u.display_name AS partner_name
		   FROM {$table} s
		   LEFT JOIN {$wpdb->users} u ON u.ID = s.owner
		  WHERE s.date_reported BETWEEN %s AND %s
		  ORDER BY s.date_reported ASC, s.sale_id ASC",
		$start,
		$end
	), ARRAY_A );

	$dir   = dxa_dir();
	$index = dxa_file_index();
	$sales = array();

	foreach ( (array) $rows as $r ) {
		$sid   = (int) $r['sale_id'];
		$names = isset( $index[ $sid ] ) ? $index[ $sid ] : array();

		// Also accept the filename recorded on the sale, in case it was saved under a
		// different numeric prefix (legacy rows).
		$recorded = (string) $r['agreement_submitted'];
		if ( false !== strpos( $recorded, '.' ) ) {
			$clean = sanitize_file_name( $recorded );
			if ( $clean && is_file( $dir . $clean ) && ! in_array( $clean, $names, true ) ) {
				$names[] = $clean;
			}
		}
		sort( $names );

		$files = array();
		foreach ( $names as $name ) {
			$path    = $dir . $name;
			$files[] = array(
				'filename'     => $name,
				'bytes'        => (int) filesize( $path ),
				'modified'     => gmdate( 'c', filemtime( $path ) ),
				'download_url' => add_query_arg( 'name', rawurlencode( $name ), rest_url( DXA_NS . '/documents/file' ) ),
			);
		}

		$sales[] = array(
			'sale_id'             => $sid,
			'date_reported'       => $r['date_reported'],
			'agreement_date'      => $r['agreement_date'],
			'customer'            => $r['customer'],
			'customer_id'         => $r['customer_ID'] !== null ? (int) $r['customer_ID'] : null,
			'contract_number'     => $r['contract_number'],
			'product'             => $r['product'],
			'partner_id'          => (int) $r['owner'],
			'partner_name'        => $r['partner_name'],
			'submission_method'   => dxa_submission_method( $recorded ),
			'agreement_submitted' => $recorded,
			'has_file'            => ! empty( $files ),
			'files'               => $files,
		);
	}
	return $sales;
}

function dxa_summary( array $sales ) {
	$with   = 0;
	$nfiles = 0;
	$bytes  = 0;
	foreach ( $sales as $s ) {
		if ( $s['has_file'] ) {
			$with++;
		}
		foreach ( $s['files'] as $f ) {
			$nfiles++;
			$bytes += $f['bytes'];
		}
	}
	return array(
		'sales'         => count( $sales ),
		'with_files'    => $with,
		'without_files' => count( $sales ) - $with,
		'files'         => $nfiles,
		'total_bytes'   => $bytes,
	);
}

/** Ring-buffer access log in an option (last 500 calls) plus last_used on the key. */
function dxa_log( $endpoint, array $data ) {
	$log   = get_option( DXA_LOG_OPTION, array() );
	$log   = is_array( $log ) ? $log : array();
	$log[] = array(
		'time'     => gmdate( 'c' ),
		'key_id'   => dxa_authenticated_key_id(),
		'ip'       => isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '',
		'endpoint' => $endpoint,
	) + $data;
	if ( count( $log ) > DXA_LOG_MAX ) {
		$log = array_slice( $log, -DXA_LOG_MAX );
	}
	update_option( DXA_LOG_OPTION, $log, false );

	$keys = get_option( DXA_KEYS_OPTION, array() );
	$kid  = dxa_authenticated_key_id();
	if ( $kid && isset( $keys[ $kid ] ) ) {
		$keys[ $kid ]['last_used'] = gmdate( 'c' );
		update_option( DXA_KEYS_OPTION, $keys, false );
	}
}

/** Stream a file to the client and stop. Never cached. */
function dxa_send_file( $path, $download_name, $mime ) {
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	nocache_headers();
	header( 'Cache-Control: no-store, no-cache, must-revalidate, private, max-age=0' );
	header( 'Content-Type: ' . $mime );
	header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $download_name ) . '"' );
	header( 'Content-Length: ' . filesize( $path ) );
	header( 'X-Content-Type-Options: nosniff' );
	readfile( $path );
	exit;
}

/* ------------------------------------------------------------------------- *
 * Route callbacks
 * ------------------------------------------------------------------------- */

function dxa_route_list( WP_REST_Request $req ) {
	$range = dxa_resolve_range( $req );
	if ( is_wp_error( $range ) ) {
		return $range;
	}
	list( $start, $end ) = $range;

	$sales   = dxa_collect( $start, $end );
	$summary = dxa_summary( $sales );
	if ( $req->get_param( 'only_with_files' ) ) {
		$sales = array_values( array_filter( $sales, function ( $s ) {
			return $s['has_file'];
		} ) );
	}

	dxa_log( 'list', array( 'start' => $start, 'end' => $end ) + $summary );

	$res = new WP_REST_Response( array(
		'range'   => array( 'start' => $start, 'end' => $end, 'date_field' => 'date_reported' ),
		'summary' => $summary,
		'sales'   => $sales,
	) );
	$res->header( 'Cache-Control', 'no-store, private' );
	return $res;
}

function dxa_route_download( WP_REST_Request $req ) {
	$range = dxa_resolve_range( $req );
	if ( is_wp_error( $range ) ) {
		return $range;
	}
	list( $start, $end ) = $range;

	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'dxa_no_zip', 'ZIP support is not available on this server.', array( 'status' => 500 ) );
	}

	$sales   = dxa_collect( $start, $end );
	$summary = dxa_summary( $sales );

	if ( 0 === $summary['files'] ) {
		return new WP_Error( 'dxa_no_files', "No documents for sales reported $start to $end.", array( 'status' => 404, 'summary' => $summary ) );
	}
	if ( $summary['files'] > DXA_ZIP_MAX_FILES || $summary['total_bytes'] > DXA_ZIP_MAX_BYTES ) {
		return new WP_Error(
			'dxa_too_large',
			sprintf( 'Range has %d files (%.1f MB), over the ZIP limit of %d files / %d MB. Use a narrower date range, or list with /documents and fetch files individually.',
				$summary['files'], $summary['total_bytes'] / 1048576, DXA_ZIP_MAX_FILES, DXA_ZIP_MAX_BYTES / 1048576 ),
			array( 'status' => 413, 'summary' => $summary )
		);
	}

	@set_time_limit( 0 );
	if ( ! function_exists( 'wp_tempnam' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$dir = dxa_dir();
	$tmp = wp_tempnam( 'dxa-documents.zip' );
	register_shutdown_function( function () use ( $tmp ) {
		if ( file_exists( $tmp ) ) {
			@unlink( $tmp );
		}
	} );

	$zip = new ZipArchive();
	if ( true !== $zip->open( $tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		return new WP_Error( 'dxa_zip_failed', 'Could not create ZIP file.', array( 'status' => 500 ) );
	}

	$csv = fopen( 'php://temp', 'w+' );
	fputcsv( $csv, array( 'sale_id', 'date_reported', 'agreement_date', 'customer', 'customer_id', 'contract_number', 'product', 'partner_id', 'partner_name', 'submission_method', 'has_file', 'files' ) );
	foreach ( $sales as $s ) {
		$names = wp_list_pluck( $s['files'], 'filename' );
		foreach ( $names as $name ) {
			$zip->addFile( $dir . $name, $name );
			// PDFs/images are already compressed; storing is much faster.
			if ( method_exists( $zip, 'setCompressionName' ) ) {
				$zip->setCompressionName( $name, ZipArchive::CM_STORE );
			}
		}
		fputcsv( $csv, array(
			$s['sale_id'], $s['date_reported'], $s['agreement_date'], $s['customer'], $s['customer_id'],
			$s['contract_number'], $s['product'], $s['partner_id'], $s['partner_name'],
			$s['submission_method'], $s['has_file'] ? 'yes' : 'no', implode( ';', $names ),
		) );
	}
	rewind( $csv );
	$zip->addFromString( 'manifest.csv', "\xEF\xBB\xBF" . stream_get_contents( $csv ) ); // BOM so Excel reads UTF-8
	fclose( $csv );

	if ( true !== $zip->close() ) {
		return new WP_Error( 'dxa_zip_failed', 'Could not finalize ZIP file.', array( 'status' => 500 ) );
	}

	dxa_log( 'download', array( 'start' => $start, 'end' => $end ) + $summary );
	dxa_send_file( $tmp, "documents_{$start}_to_{$end}.zip", 'application/zip' );
}

function dxa_route_file( WP_REST_Request $req ) {
	$name = (string) $req->get_param( 'name' );
	// Bare filename only: no paths, must look like "{sale_id}-...".
	if ( $name !== basename( $name ) || ! preg_match( '/^\d+-[^\/\\\\]+$/', $name ) ) {
		return new WP_Error( 'dxa_bad_name', 'Invalid file name.', array( 'status' => 400 ) );
	}
	$dir  = dxa_dir();
	$path = $dir . $name;
	$real = realpath( $path );
	// realpath + prefix check closes the traversal door even if the regex ever loosens.
	if ( ! $real || 0 !== strpos( $real, realpath( $dir ) . DIRECTORY_SEPARATOR ) || ! is_file( $real ) ) {
		return new WP_Error( 'dxa_not_found', 'File not found.', array( 'status' => 404 ) );
	}
	$type = wp_check_filetype( $name );
	dxa_log( 'file', array( 'name' => $name ) );
	dxa_send_file( $real, $name, $type['type'] ? $type['type'] : 'application/octet-stream' );
}

/* ------------------------------------------------------------------------- *
 * WP-CLI key management
 * ------------------------------------------------------------------------- */

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	/**
	 * Manage API keys for the Documents Export API.
	 */
	class DXA_Key_Command {

		/**
		 * Create a key. The key is shown once; only its hash is stored.
		 *
		 * ## OPTIONS
		 *
		 * --label=<label>
		 * : Who/what the key is for, e.g. "Data team".
		 */
		public function create( $args, $assoc ) {
			$keys  = get_option( DXA_KEYS_OPTION, array() );
			$keys  = is_array( $keys ) ? $keys : array();
			$id    = substr( bin2hex( random_bytes( 4 ) ), 0, 8 );
			$token = 'dxa_' . bin2hex( random_bytes( 24 ) );
			$keys[ $id ] = array(
				'label'     => (string) $assoc['label'],
				'hash'      => hash( 'sha256', $token ),
				'created'   => gmdate( 'c' ),
				'last_used' => null,
				'revoked'   => null,
			);
			update_option( DXA_KEYS_OPTION, $keys, false );
			WP_CLI::success( "Created key $id for \"{$assoc['label']}\". Copy it now, it will not be shown again:" );
			WP_CLI::line( $token );
		}

		/**
		 * List keys (never shows the key itself).
		 *
		 * @subcommand list
		 */
		public function list_( $args, $assoc ) {
			$rows = array();
			foreach ( (array) get_option( DXA_KEYS_OPTION, array() ) as $id => $k ) {
				$rows[] = array(
					'id'        => $id,
					'label'     => $k['label'],
					'created'   => $k['created'],
					'last_used' => $k['last_used'] ?: '-',
					'status'    => $k['revoked'] ? 'revoked ' . $k['revoked'] : 'active',
				);
			}
			WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'label', 'created', 'last_used', 'status' ) );
		}

		/**
		 * Revoke a key.
		 *
		 * <id>
		 * : Key id from `list`.
		 */
		public function revoke( $args ) {
			$keys = get_option( DXA_KEYS_OPTION, array() );
			if ( ! isset( $keys[ $args[0] ] ) ) {
				WP_CLI::error( "No key {$args[0]}." );
			}
			$keys[ $args[0] ]['revoked'] = gmdate( 'c' );
			update_option( DXA_KEYS_OPTION, $keys, false );
			WP_CLI::success( "Revoked key {$args[0]}." );
		}

		/**
		 * Show recent API access log entries.
		 *
		 * [--count=<n>]
		 * : Number of entries. Default 20.
		 */
		public function log( $args, $assoc ) {
			$n   = isset( $assoc['count'] ) ? (int) $assoc['count'] : 20;
			$log = array_slice( (array) get_option( DXA_LOG_OPTION, array() ), -$n );
			foreach ( $log as $e ) {
				WP_CLI::line( wp_json_encode( $e ) );
			}
		}
	}
	WP_CLI::add_command( 'reports-api-key', 'DXA_Key_Command', array() );
}
