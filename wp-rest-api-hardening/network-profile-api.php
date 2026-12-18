<?php
/**
 * Plugin Name: Network Profile API
 * Description: Read-only REST endpoints that publish partner profile and location data to the public marketing site.
 * Version: 2.0
 * License: GPLv2 or later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Guard first: endpoints depend on it.
include_once plugin_dir_path( __FILE__ ) . 'includes/class-api-guard.php';

// Endpoints. Only profile.php is included in this sample; the others
// (locations, all-users, languages) follow the same validate/limit/cache pattern.
include_once plugin_dir_path( __FILE__ ) . 'endpoints/profile.php';
