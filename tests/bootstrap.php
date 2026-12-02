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

// Give access to tests_add_filter() function.
require_once $_tests_dir . '/includes/functions.php';

/**
 * Manually load the plugin being tested.
 */
function _manually_load_plugin() {
	require dirname( dirname( __FILE__ ) ) . '/wp-listings-pro.php';
}
tests_add_filter( 'muplugins_loaded', '_manually_load_plugin' );

if ( getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) && ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) );
}

/**
 * Employee registration reads WPLPROAgents_settings during init.
 * Prime a slug so bootstrapping does not warn before the tests run.
 */
function _wplpro_tests_default_options() {
	if ( ! is_array( get_option( 'WPLPROAgents_settings' ) ) ) {
		update_option(
			'WPLPROAgents_settings',
			array(
				'wplpro_slug' => 'employees',
			)
		);
	}
}
tests_add_filter( 'after_setup_theme', '_wplpro_tests_default_options', 0 );

// Start up the WP testing environment.
require $_tests_dir . '/includes/bootstrap.php';
