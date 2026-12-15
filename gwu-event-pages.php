<?php
/**
 * Plugin Name: GWU Event Pages
 * Plugin URI:  https://github.com/spkldbrd/gwu-event-pages
 * Description: Renders the public event list shortcode (fed from Hostlinks via REST) and provides the Event Marketing Page template used by auto-generated event pages.
 * Version:     1.2.31
 * Author:      Digital Solution
 * Author URI:  https://digitalsolution.com
 * License:     GPL2
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'GWU_EP_VERSION',    '1.2.31' );
define( 'GWU_EP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'GWU_EP_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'GWU_EP_PLUGIN_FILE', __FILE__ );

// Allow the subdomain API URL to be overridden in wp-config.php.
if ( ! defined( 'GWU_EP_HMO_API' ) ) {
	define( 'GWU_EP_HMO_API', 'https://hostlinks.grantwritingusa.com/wp-json/hmo/v1' );
}

require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-assets.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-geocode-log.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-geocode.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-map-coords.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-shortcode.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-past-shortcode.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-event-data.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-event-shortcodes.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-admin.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-geocode-cron.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-updater.php';
require_once GWU_EP_PLUGIN_DIR . 'includes/class-gwu-survey-pages.php';

register_activation_hook( GWU_EP_PLUGIN_FILE, array( 'GWU_Geocode_Cron', 'activate' ) );
register_deactivation_hook( GWU_EP_PLUGIN_FILE, array( 'GWU_Geocode_Cron', 'deactivate' ) );

GWU_Updater::init( __FILE__, 'spkldbrd', 'gwu-event-pages' );

add_action( 'plugins_loaded', function() {
	// Register shortcodes.
	$shortcode        = new GWU_Shortcode();
	$past_shortcode   = new GWU_Past_Shortcode();
	$event_shortcodes = new GWU_Event_Shortcodes();
	add_action( 'init', array( $shortcode,        'register' ) );
	add_action( 'init', array( $past_shortcode,   'register' ) );
	add_action( 'init', array( $event_shortcodes, 'register' ) );

	// Enqueue front-end assets.
	$assets = new GWU_Assets();
	add_action( 'wp_enqueue_scripts', array( $assets, 'enqueue' ) );

	// Register the Event Marketing Page template so WordPress knows it exists.
	add_filter( 'theme_page_templates', array( 'GWU_Assets', 'register_page_template' ) );
	add_filter( 'template_include',     array( 'GWU_Assets', 'load_page_template' ) );

	// Post meta set by Hostlinks Page Sync via the REST API.
	register_post_meta( 'page', '_gwu_event_id', array(
		'show_in_rest'      => true,
		'single'            => true,
		'type'              => 'integer',
		'auth_callback'     => function() { return current_user_can( 'edit_posts' ); },
		'sanitize_callback' => 'absint',
	) );

	register_post_meta( 'page', '_gwu_reg_url', array(
		'show_in_rest'      => true,
		'single'            => true,
		'type'              => 'string',
		'auth_callback'     => function() { return current_user_can( 'edit_posts' ); },
		'sanitize_callback' => 'esc_url_raw',
	) );

	register_post_meta( 'page', '_gwu_course_type_html', array(
		'show_in_rest'      => true,
		'single'            => true,
		'type'              => 'string',
		'auth_callback'     => function() { return current_user_can( 'edit_posts' ); },
		'sanitize_callback' => function( $value ) {
			return is_string( $value ) ? wp_kses_post( $value ) : '';
		},
	) );

	register_post_meta( 'page', '_gwu_host_venue_html', array(
		'show_in_rest'      => true,
		'single'            => true,
		'type'              => 'string',
		'auth_callback'     => function() { return current_user_can( 'edit_posts' ); },
		'sanitize_callback' => function( $value ) {
			return is_string( $value ) ? wp_kses_post( $value ) : '';
		},
	) );

	// Admin menu (loaded only in WP admin).
	if ( is_admin() ) {
		$admin = new GWU_Admin();
		$admin->register();
	}

	GWU_Survey_Pages::cleanup_incomplete_meta();

	GWU_Geocode_Cron::init();
	GWU_Geocode_Cron::schedule_if_missing();

	add_action( 'rest_api_init', array( 'GWU_Survey_Pages', 'register_routes' ) );
} );
