<?php
/**
 * Serves the test site from PHP's built-in web server the way nginx does: existing files directly,
 * text after a script's name as PATH_INFO, and everything else through index.php.
 */

if ( 'cli-server' !== php_sapi_name() ) {
	exit( 1 );
}

$root      = $_SERVER['DOCUMENT_ROOT'];
$path      = rawurldecode( explode( '?', $_SERVER['REQUEST_URI'], 2 )[0] );
$path      = preg_replace( '#/+#', '/', $path );
$path_info = '';

// Never look for a file outside the site.
if ( false !== strpos( $path, '..' ) ) {
	$path = '/index.php';
}

if ( preg_match( '#^(/.*?\.php)(/.*)$#s', $path, $parts ) && is_file( $root . $parts[1] ) ) {
	list( , $path, $path_info ) = $parts;
}

if ( is_dir( $root . $path ) && is_file( rtrim( $root . $path, '/' ) . '/index.php' ) ) {
	$path = rtrim( $path, '/' ) . '/index.php';
}

if ( is_file( $root . $path ) && '.php' !== substr( $path, -4 ) ) {
	return false;
}

if ( ! is_file( $root . $path ) ) {
	$path = '/index.php';
}

$_SERVER['SCRIPT_NAME']     = $path;
$_SERVER['PHP_SELF']        = $path . $path_info;
$_SERVER['SCRIPT_FILENAME'] = $root . $path;
unset( $_SERVER['PATH_INFO'] );

if ( '' !== $path_info ) {
	$_SERVER['PATH_INFO'] = $path_info;
}

chdir( dirname( $root . $path ) );
require $root . $path;
