<?php
/**
 * Test fixture, installed as a must-use plugin. Stands in for Jetpack's REST routes and its signed
 * requests, and prints output before the page when a test asks for it.
 */

add_action( 'rest_api_init', function () {
	foreach ( array( 'jetpack/v4', 'jetpack-boost/v1' ) as $namespace ) {
		register_rest_route( $namespace, '/ping', array(
			'methods'             => array( 'GET', 'POST' ),
			'callback'            => function () {
				return 'jetpack answered';
			},
			'permission_callback' => '__return_true',
		) );
	}
} );

// Jetpack answers true at the default priority for a request WordPress.com signed for the site.
add_filter( 'rest_authentication_errors', function ( $result ) {
	return isset( $_SERVER['HTTP_X_TEST_SIGNED'] ) ? true : $result;
} );

if ( get_option( 'test_early_output' ) && 'cli' !== php_sapi_name() ) {
	echo 'stray output';
	flush();
}
