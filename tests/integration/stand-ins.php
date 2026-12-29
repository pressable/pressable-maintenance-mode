<?php
/**
 * Test fixture, installed as a must-use plugin. Stands in for Jetpack's REST routes and its signed
 * requests, counts runs of a scheduled task, shows a login page that is not a stored post, raises a warning, and prints output before the page when a test asks for it.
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

// A login plugin that shows its form on a page that is not stored in the database.
add_filter( 'the_posts', function ( $posts, $query ) {
	if ( ! $query->is_main_query() || 'virtual-login' !== $query->get( 'pagename' ) && 'virtual-login' !== $query->get( 'name' ) ) {
		return $posts;
	}

	$query->is_page     = true;
	$query->is_singular = true;
	$query->is_404      = false;

	return array( new WP_Post( (object) array( 'ID' => 0, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Virtual sign in', 'post_name' => 'virtual-login', 'filter' => 'raw' ) ) );
}, 10, 2 );

add_action( 'test_cron', function () {
	update_option( 'test_cron_runs', 1 + (int) get_option( 'test_cron_runs' ) );
} );

if ( isset( $_SERVER['HTTP_X_TEST_WARNING'] ) ) {
	trigger_error( 'test warning', E_USER_WARNING );
}

if ( get_option( 'test_early_output' ) && 'cli' !== php_sapi_name() ) {
	echo 'stray output';
	flush();
}
