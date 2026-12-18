<?php
/**
 * GET /wp-json/network/v1/profile/{slug}
 *
 * Returns one partner's public profile as JSON. The public marketing site
 * (a separate WordPress install) calls this when it renders a partner page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function npa_profile_by_slug( $request ) {

	$errors = NPA_Api_Guard::validate_request( $request, 'profile' );
	if ( ! empty( $errors ) ) {
		NPA_Api_Guard::log_request( $request, 'profile', 'INVALID_REQUEST' );
		return NPA_Api_Guard::create_error_response( implode( ', ', $errors ), 'invalid_request', 400 );
	}

	$limit = NPA_Api_Guard::check_rate_limits( $request, 'profile' );
	if ( ! $limit['allowed'] ) {
		return NPA_Api_Guard::create_error_response(
			'Too many requests. Please try again later.',
			'rate_limit_exceeded',
			429,
			$limit['retry_after']
		);
	}

	$slug      = urldecode( $request['slug'] );
	$cache_key = NPA_Api_Guard::generate_cache_key( 'profile', array( 'slug' => $slug ) );
	$cached    = NPA_Api_Guard::get_cached_response( $cache_key );

	if ( false !== $cached ) {
		NPA_Api_Guard::log_request( $request, 'profile', 'CACHE_HIT' );
		$response = new WP_REST_Response( $cached );
		$response->header( 'X-Cache', 'HIT' );
		$response->set_status( 200 );
		return $response;
	}

	$user = get_user_by( 'slug', $slug );
	if ( ! $user ) {
		NPA_Api_Guard::log_request( $request, 'profile', 'USER_NOT_FOUND' );
		return new WP_Error( 'empty_user', 'No profile matches this url', array( 'status' => 404 ) );
	}

	// Profiles are stored as user meta. Start from everything, then remove
	// WordPress internals and plugin bookkeeping that must never leave the server.
	$exclude_from_meta = array(
		'nickname', 'rich_editing', 'syntax_highlighting', 'comment_shortcuts',
		'admin_color', 'use_ssl', 'show_admin_bar_front', 'wp_capabilities',
		'wp_user_level', 'dismissed_wp_pointers', 'session_tokens',
		'default_password_nag', 'last_login', 'password_reset_token',
	);

	$meta = array_map( function ( $a ) { return $a[0]; }, get_user_meta( $user->ID ) );
	$meta = array_diff_key( $meta, array_flip( $exclude_from_meta ) );
	$meta['email'] = $user->user_email;

	// Light normalization so the public site can render fields as-is. Partners
	// type these in by hand in ALL CAPS more often than you would think.
	foreach ( array( 'default_country', 'phone_number', 'mobile_phone_number', 'zip' ) as $field ) {
		if ( isset( $meta[ $field ] ) ) {
			$meta[ $field ] = ucwords( strtolower( $meta[ $field ] ) );
		}
	}
	if ( isset( $meta['street_address'] ) ) {
		$meta['street_address'] = ucwords( strtolower( $meta['street_address'] ) );
		$meta['street_address'] = str_replace(
			array( ' n ', ' Ne ', ' e ', ' Se ', ' s ', ' Sw ', ' w ', ' Nw ' ),
			array( ' N ', ' NE ', ' E ', ' SE ', ' S ', ' SW ', ' W ', ' NW ' ),
			$meta['street_address']
		);
	}
	// Always present, even if empty, so the consumer never hits an undefined key.
	foreach ( array( 'city', 'state' ) as $field ) {
		if ( ! isset( $meta[ $field ] ) ) {
			$meta[ $field ] = '';
		}
	}
	if ( isset( $meta['description'] ) ) {
		$meta['description'] = wpautop( $meta['description'] );
	}

	// 60s is short on purpose: partners expect to see their edit on the public
	// site "right away", and invalidation on save covers the common case anyway.
	NPA_Api_Guard::set_cached_response( $cache_key, $meta, 60 );
	NPA_Api_Guard::log_request( $request, 'profile', 'SUCCESS' );

	$response = new WP_REST_Response( $meta );
	$response->header( 'X-Cache', 'MISS' );
	$response->set_status( 200 );
	return $response;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'network/v1', '/profile/(?P<slug>[a-zA-Z0-9\-_]+)', array(
		'methods'             => 'GET',
		'callback'            => 'npa_profile_by_slug',
		// Public by design: this is the data the marketing site shows to everyone.
		// Abuse control lives in NPA_Api_Guard, not in auth.
		'permission_callback' => '__return_true',
	) );
} );
