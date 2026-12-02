<?php
/**
 * PHPUnit bootstrap file
 *
 * @package Wp_Listings_Pro
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir ) {
	$_tests_dir = '/tmp/wordpress-tests-lib';
}

if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	$polyfill_candidates = array(
		dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills',
		'/tmp/wp-test-tools/vendor/yoast/phpunit-polyfills',
	);
	foreach ( $polyfill_candidates as $polyfill_path ) {
		if ( is_readable( $polyfill_path . '/phpunitpolyfills-autoload.php' ) ) {
			define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $polyfill_path );
			break;
		}
	}
}

// Give access to tests_add_filter() function.
require_once $_tests_dir . '/includes/functions.php';

/**
 * Prime the employee rewrite slug before the plugin registers the post type.
 *
 * create_post_type() reads WPLPROAgents_settings['wplpro_slug'] while the
 * plugin is initializing. The option is not written anywhere in this tree, so
 * tests supply the slug the registration code expects.
 */
function _wplpro_tests_prime_agent_settings() {
	update_option(
		'WPLPROAgents_settings',
		array(
			'wplpro_slug'             => 'employees',
			'wplpro_custom_wrapper'   => '',
			'wplpro_start_wrapper'    => '',
			'wplpro_end_wrapper'      => '',
		)
	);
}
tests_add_filter( 'after_setup_theme', '_wplpro_tests_prime_agent_settings', 0 );

/**
 * Manually load the plugin being tested.
 */
function _manually_load_plugin() {
	require dirname( dirname( __FILE__ ) ) . '/wp-listings-pro.php';
}
tests_add_filter( 'muplugins_loaded', '_manually_load_plugin' );

// Start up the WP testing environment.
require $_tests_dir . '/includes/bootstrap.php';
