<?php
/**
 * Integration tests: real HTTP requests to a real WordPress running this plugin.
 *
 * The plugin does nothing under the CLI and depends on how WordPress core resolves a request, so
 * stand-ins for WordPress cannot show that a request is really refused. Run setup.sh first, then:
 *
 *   php tests/integration/run.php <site directory> [<site URL>]
 *
 * It serves the site with PHP's built-in web server and needs the curl extension.
 */

if ( 'cli' !== php_sapi_name() ) {
	exit( 1 );
}

const PASSWORD = 'correct horse';

$site_dir = rtrim( $argv[1] ?? '', '/' );
$site_url = rtrim( $argv[2] ?? 'http://127.0.0.1:8898', '/' );
$failures = array();

if ( ! is_file( "$site_dir/wp-load.php" ) ) {
	fwrite( STDERR, "Usage: php tests/integration/run.php <site directory> [<site URL>]\n" );
	exit( 2 );
}

function check( $passed, $description, $response = null ) {
	global $failures;

	echo ( $passed ? '  PASS  ' : '  FAIL  ' ) . $description . ( $passed || ! $response ? '' : " (got $response->status)" ) . "\n";

	if ( ! $passed ) {
		$failures[] = $description;
	}
}

function wp( ...$arguments ) {
	global $site_dir;

	$command = 'wp --path=' . escapeshellarg( $site_dir ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $arguments ) );
	exec( $command, $output, $status );

	if ( 0 !== $status ) {
		throw new RuntimeException( "Failed: $command" );
	}

	return trim( implode( "\n", $output ) );
}

function request( $path, $options = array() ) {
	global $site_url;

	$curl    = curl_init( $site_url . $path );
	$headers = array();

	curl_setopt_array( $curl, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 30,
		CURLOPT_PATH_AS_IS     => true,
		CURLOPT_HTTPHEADER     => $options['headers'] ?? array(),
		CURLOPT_COOKIE         => $options['cookies'] ?? '',
		CURLOPT_HEADERFUNCTION => function ( $curl, $line ) use ( &$headers ) {
			if ( false !== strpos( $line, ':' ) ) {
				list( $name, $value ) = explode( ':', $line, 2 );
				$headers[ strtolower( $name ) ][] = trim( $value );
			}
			return strlen( $line );
		},
	) );

	if ( isset( $options['body'] ) ) {
		curl_setopt( $curl, CURLOPT_POSTFIELDS, $options['body'] );
	}

	$body = curl_exec( $curl );

	if ( false === $body ) {
		throw new RuntimeException( "$path: " . curl_error( $curl ) );
	}

	return (object) array(
		'status'  => curl_getinfo( $curl, CURLINFO_RESPONSE_CODE ),
		'headers' => $headers,
		'body'    => $body,
	);
}

function sign_in( $user ) {
	$login = request( '/wp-login.php', array(
		'body'    => http_build_query( array( 'log' => $user, 'pwd' => PASSWORD, 'testcookie' => 1 ) ),
		'cookies' => 'wordpress_test_cookie=WP%20Cookie%20check',
	) );

	return implode( '; ', array_map( function ( $cookie ) {
		return strtok( $cookie, ';' );
	}, $login->headers['set-cookie'] ?? array() ) );
}

function leaks( $response ) {
	return false !== stripos( $response->body, 'Private headline' ) || false !== stripos( $response->body, 'Private body' );
}

function is_blocked( $response ) {
	return 503 === $response->status && ! leaks( $response );
}

function is_login_form( $response ) {
	return 200 === $response->status && false !== strpos( $response->body, 'id="loginform"' );
}

function check_blocked( $path, $options = array(), $note = '' ) {
	$response = request( $path, $options );
	check( is_blocked( $response ), "$path is blocked$note", $response );
}

function allow_urls( $urls ) {
	wp( 'option', 'update', 'maintenance_mode_options', json_encode( array( 'custom_login_urls' => $urls ) ), '--format=json', '--quiet' );
}

$port = parse_url( $site_url, PHP_URL_PORT ) ?: 80;

// Another server on the port would answer the tests in place of the one started below.
if ( @fsockopen( '127.0.0.1', $port ) ) {
	fwrite( STDERR, "Port $port is already in use.\n" );
	exit( 2 );
}

$log    = tempnam( sys_get_temp_dir(), 'maintenance-mode-server' );
$server = proc_open(
	array( PHP_BINARY, '-d', 'output_buffering=0', '-d', 'log_errors=1', '-d', "error_log=$log", '-S', "127.0.0.1:$port", '-t', $site_dir, __DIR__ . '/router.php' ),
	array( 1 => array( 'file', $log, 'a' ), 2 => array( 'file', $log, 'a' ) ),
	$pipes
);

register_shutdown_function( function () use ( $server ) {
	proc_terminate( $server );
} );

for ( $attempt = 0; $attempt < 50 && ! @fsockopen( '127.0.0.1', $port ); $attempt++ ) {
	usleep( 100000 );
}

if ( 50 === $attempt || ! proc_get_status( $server )['running'] ) {
	fwrite( STDERR, "The test server did not start:\n" . file_get_contents( $log ) );
	exit( 2 );
}

// First, so that no other request can hold WordPress's cron lock.
echo "\nScheduled tasks\n";

wp( 'option', 'update', 'test_cron_runs', '0', '--quiet' );
wp( 'cron', 'event', 'schedule', 'test_cron', 'now', '--quiet' );
$cron = request( '/wp-cron.php' );
check( '1' === wp( 'option', 'get', 'test_cron_runs' ), 'wp-cron.php runs them', $cron );
check( '' === $cron->body, 'wp-cron.php shows nothing' );

echo "\nVisitors see the maintenance page\n";

$home = request( '/' );
check( is_blocked( $home ), '/ is blocked', $home );
check( false !== strpos( substr( $home->body, 0, 2048 ), '<title>Maintenance Mode</title>' ), 'the title is near the top, where the restores service looks for it' );
check( 'Wed, 11 Jan 1984 05:00:00 GMT' === ( $home->headers['expires'][0] ?? '' ), 'the page is not cached' );

foreach ( array( '/hello-world/', '/feed/', '/?feed=rss2', '/?p=1', '/wp-sitemap.xml', '/wp-links-opml.php', '/index.php' ) as $path ) {
	check_blocked( $path );
}

echo "\nNaming an allowed address elsewhere in the URL does not open the site\n";

foreach ( array( '/?x=wp-login.php', '/?x=wp-admin', '/?x=xmlrpc.php', '/?x=wp-json/jetpack', '/?x=wp-json/wp/v2', '/?x=/wp-json/jetpack/v4/ping' ) as $path ) {
	check_blocked( $path );
	check_blocked( '/hello-world' . $path );
	check_blocked( '/my-account' . $path );
}

foreach ( array(
	'/index.php/wp-login.php',
	'/index.php/xmlrpc.php',
	'/index.php/wp-admin/',
	'/index.php/%0A/wp-login.php?p=1',
	'/hello-world/wp-admin/',
	'/wp-links-opml.php/wp-login.php',
	'/wp-links-opml.php/wp-json/jetpack/v4/ping',
	'//hello-world/?x=wp-login.php',
) as $path ) {
	check_blocked( $path );
}

foreach ( array( '/wp-comments-post.php/wp-json/jetpack/v4/ping', '/wp-comments-post.php?x=wp-login.php' ) as $path ) {
	check_blocked( $path, array( 'body' => 'comment=hi&author=a&email=a%40example.test&comment_post_ID=1' ) );
}
check( '0' === wp( 'comment', 'list', '--author_email=a@example.test', '--format=count' ), 'no comment was posted' );

echo "\nREST API\n";

foreach ( array( '/wp-json/wp/v2/posts', '/wp-json/wp/v2/posts/1', '/wp-json/wp/v2', '/wp-json/', '/?rest_route=/wp/v2/posts', '/index.php/wp-json/wp/v2/posts' ) as $path ) {
	check_blocked( $path );
}

foreach ( array( '/wp-json/jetpack/v4/ping', '/wp-json/jetpack-boost/v1/ping' ) as $path ) {
	check( false !== strpos( request( $path )->body, 'jetpack answered' ), "$path still answers" );
}

foreach ( array( 'rest_route=/wp/v2/posts', 'rest_route=/', 'rest_route=/jetpack/../wp/v2/posts', 'rest_route[]=/jetpack/v4/ping', 'rest_route=&p=1' ) as $query ) {
	$response = request( "/wp-json/jetpack/v4/ping?$query" );
	check( ! leaks( $response ) && 200 !== $response->status, "/wp-json/jetpack/v4/ping?$query shows no content", $response );
}

check_blocked( '/wp-json/jetpack/v4/ping', array( 'body' => 'rest_route=/wp/v2/posts' ), ' with a route in the body' );
check_blocked( '/wp-json/wp/v2/posts', array( 'headers' => array( 'Authorization: Basic ' . base64_encode( 'reader:wrong' ) ) ), ' with a wrong password' );
check( false !== strpos( implode( ',', request( '/wp-json/wp/v2/posts' )->headers['cache-control'] ?? array() ), 'no-cache' ), 'the REST refusal is not cached' );

$app_password = wp( 'user', 'application-password', 'create', 'reader', 'test', '--porcelain' );
$signed_in    = array( 'headers' => array( 'Authorization: Basic ' . base64_encode( "reader:$app_password" ) ) );
$response     = request( '/wp-json/wp/v2/posts', $signed_in );
check( 200 === $response->status && leaks( $response ), 'wp/v2 answers an application password', $response );
$response = request( '/wp-json/wp/v2/posts', array( 'headers' => array( 'X-Test-Signed: 1' ) ) );
check( 200 === $response->status && leaks( $response ), 'wp/v2 answers a request Jetpack signed', $response );

echo "\nSigning in\n";

$login = request( '/wp-login.php' );
check( is_login_form( $login ), '/wp-login.php shows the login form', $login );
check( is_login_form( request( '/wp-login.php?redirect_to=%2Fwp-admin%2F&reauth=1' ) ), 'the login form works with arguments' );
$admin = request( '/wp-admin/' );
check( 302 === $admin->status && false !== strpos( $admin->headers['location'][0] ?? '', 'wp-login.php' ), '/wp-admin/ sends visitors to the login form', $admin );
check( 400 === request( '/wp-admin/admin-ajax.php' )->status, 'admin-ajax.php is reachable' );
check( 503 !== request( '/xmlrpc.php' )->status, 'xmlrpc.php is reachable' );
$repair = request( '/wp-admin/maint/repair.php' );
check( 200 === $repair->status && false !== strpos( $repair->body, 'WP_ALLOW_REPAIR' ), 'the database repair screen is reachable', $repair );
$xmlrpc = request( '/xmlrpc.php', array( 'body' => '<?xml version="1.0"?><methodCall><methodName>demo.sayHello</methodName></methodCall>' ) );
check( false !== strpos( $xmlrpc->body, 'Hello!' ), 'XML-RPC answers', $xmlrpc );

$admin_cookies = array( 'cookies' => sign_in( 'admin' ) );
$response      = request( '/', $admin_cookies );
check( 200 === $response->status && leaks( $response ), 'an administrator sees the site', $response );
check( 200 === request( '/wp-admin/', $admin_cookies )->status, 'an administrator sees the dashboard' );
check( 200 === request( '/wp-json/wp/v2/posts', $admin_cookies )->status, 'an administrator can use the REST API' );
check( 200 === request( '/wp-json/', $admin_cookies )->status, 'an administrator can use the REST index' );

$reader_cookies = array( 'cookies' => sign_in( 'reader' ) );
check_blocked( '/', $reader_cookies, ' for a subscriber' );
check_blocked( '/wp-json/wp/v2/posts', $reader_cookies, ' for a subscriber without a nonce' );
$profile = request( '/wp-admin/profile.php', $reader_cookies );
check( 200 === $profile->status, 'a subscriber can open their profile', $profile );
preg_match( '/createNonceMiddleware\(\s*"([^"]+)"/', $profile->body, $nonce );
$nonce    = $nonce[1] ?? request( '/wp-admin/admin-ajax.php?action=rest-nonce', $reader_cookies )->body;
$response = request( '/wp-json/wp/v2/users/me', $reader_cookies + array( 'headers' => array( "X-WP-Nonce: $nonce" ) ) );
check( 200 === $response->status, 'a subscriber can use wp/v2 with a nonce', $response );

echo "\nCustom login URLs\n";

check_blocked( '/my-account/' );

foreach ( array( 'my-account', '/my-account/', "/other\n$site_url/my-account" ) as $setting ) {
	allow_urls( $setting );
	$response = request( '/my-account/' );
	check( 200 === $response->status && false !== strpos( $response->body, 'Sign in here' ), '/my-account/ opens when the setting is ' . json_encode( $setting ), $response );
}

check( 200 === request( '/my-account/?redirect_to=%2F&action=login' )->status, 'its login arguments work' );

foreach ( array( '/', '/?x=/my-account', '/hello-world/?x=my-account', '/my-account-2/', '/my-account/?p=1', '/my-account/?feed=rss2', '/my-account/?s=private', '/my-account/?rest_route=/wp/v2/posts', '/my-account/../hello-world/', '/hello-world/my-account' ) as $path ) {
	check_blocked( $path );
}
check_blocked( '/my-account/', array( 'body' => 'p=1' ), ' with content chosen in the body' );

$page  = wp( 'post', 'list', '--post_type=page', '--name=my-account', '--field=ID' );
$below = wp( 'post', 'create', '--post_type=page', '--post_status=publish', '--post_name=lost-password', "--post_parent=$page", '--post_title=Reset', '--post_content=Reset here', '--porcelain' );
allow_urls( '/my-account' );
wp( 'post', 'meta', 'add', '1', '_wp_old_slug', 'old-headline', '--quiet' );

foreach ( array( '/%postname%/', '/%category%/%postname%/' ) as $structure ) {
	wp( 'rewrite', 'structure', $structure, '--quiet' );
	check( 200 === request( '/my-account/' )->status, "/my-account/ opens with $structure permalinks" );
	$response = request( '/my-account/lost-password/' );
	check( 200 === $response->status && false !== strpos( $response->body, 'Reset here' ), "a page below it opens with $structure permalinks", $response );

	foreach ( array( '/my-account/hello-world/', '/my-account/hello-world/feed/', '/my-account/hello-world/embed/' ) as $path ) {
		check( ! leaks( request( $path ) ) && ! leaks( request( $path, array( 'body' => 'x=1' ) ) ), "$path does not show the post with $structure permalinks" );
	}

	foreach ( array( '/my-account/hello-world/', '/my-account/hello-wor', '/my-account/old-headline/' ) as $path ) {
		$response = request( $path );
		check( empty( $response->headers['location'] ), "$path does not redirect to the post with $structure permalinks", $response );
	}
}
wp( 'post', 'meta', 'delete', '1', '_wp_old_slug', '--quiet' );

wp( 'rewrite', 'structure', '/%category%/%post_id%/', '--quiet' );
$other = wp( 'post', 'list', '--post_type=page', '--name=sample-page', '--field=ID' );
check( is_numeric( $other ), 'there is a page outside the allowed URL' );
foreach ( array( "/my-account/x/$other/", '/my-account/x/1/', '/my-account/uncategorized/', '/my-account/uncategorized/feed/', '/my-account/nothing,uncategorized/' ) as $path ) {
	$response = request( $path );
	check( ! leaks( $response ) && empty( $response->headers['location'] ), "$path does not lead to other content", $response );
}
check( 200 === request( '/my-account/' )->status, '/my-account/ opens with /%category%/%post_id%/ permalinks' );
allow_urls( '/virtual-login' );
check( false !== strpos( request( '/virtual-login/' )->body, 'Virtual sign in' ), 'a login page that is not a stored post opens with /%category%/%post_id%/ permalinks' );
allow_urls( '/category/uncategorized' );
foreach ( array( '/category/uncategorized/', '/category/uncategorized/feed/' ) as $path ) {
	$response = request( $path );
	check( 200 === $response->status && leaks( $response ), "$path opens when the category is listed", $response );
}
check_blocked( '/category/uncategorized,uncategorized/' );

$parent = wp( 'term', 'list', 'category', '--slug=uncategorized', '--field=term_id' );
$child  = wp( 'term', 'create', 'category', 'members', "--parent=$parent", '--porcelain' );
$member = wp( 'post', 'create', '--post_status=publish', '--post_title=For members', "--post_category=$child", '--porcelain' );
allow_urls( '/category/uncategorized/members' );
foreach ( array( '/category/uncategorized/members/', '/category/uncategorized/members/feed/', '/category/uncategorized/members/page/1/' ) as $path ) {
	$response = request( $path );
	check( ! leaks( $response ) && in_array( $response->status, array( 200, 301 ), true ), "$path opens when the child category is listed", $response );
}
foreach ( array( 'uncategorized/', 'uncategorized/feed/', 'members,uncategorized/', 'members,uncategorized/feed/', 'members%2Cuncategorized/', 'members+uncategorized/' ) as $path ) {
	$response = request( "/category/uncategorized/members/$path" );
	check( ! leaks( $response ) && 200 !== $response->status, "/category/uncategorized/members/$path shows no other category", $response );
}
wp( 'post', 'delete', $member, '--force', '--quiet' );
wp( 'term', 'delete', 'category', $child, '--quiet' );
allow_urls( '/my-account' );

wp( 'rewrite', 'structure', '/%postname%/', '--quiet' );
wp( 'post', 'delete', $below, '--force', '--quiet' );

wp( 'rewrite', 'structure', '/%category%/%postname%/', '--quiet' );
check_blocked( '/my-account/hello-world/feed/', array( 'headers' => array( 'If-Modified-Since: Fri, 01 Jan 2100 00:00:00 GMT' ) ), ' when the visitor has a cached copy' );
wp( 'rewrite', 'structure', '/%postname%/', '--quiet' );

wp( 'rewrite', 'structure', '/index.php/%postname%/', '--quiet' );
$response = request( '/index.php/my-account/' );
check( 200 === $response->status && false !== strpos( $response->body, 'Sign in here' ), '/my-account opens at its address with index.php permalinks', $response );
check_blocked( '/index.php/hello-world/', array(), ' with index.php permalinks' );
$response = request( '/index.php/my-account/hello-world/' );
check( ! leaks( $response ) && empty( $response->headers['location'] ), '/index.php/my-account/hello-world/ does not lead to the post', $response );
wp( 'rewrite', 'structure', '/%postname%/', '--quiet' );

$other_port = preg_replace( '/:\d+$/', ':1', $site_url );
foreach ( array( 'https://auth.example.com', 'https://auth.example.com/', 'https://auth.example.com/my-account', "$other_port/my-account" ) as $setting ) {
	allow_urls( $setting );
	check_blocked( '/', array(), " when the setting is $setting" );
	check_blocked( '/my-account/', array(), " when the setting is $setting" );
}

foreach ( array( '#/my-account', '# Staff login' ) as $setting ) {
	allow_urls( $setting );
	check_blocked( '/', array(), " when the setting is $setting" );
	check_blocked( '/my-account/', array(), " when the setting is $setting" );
}

allow_urls( '/my-account?p=' );
check_blocked( '/my-account/?p=1', array(), ' when the setting is /my-account?p=' );

foreach ( array( "/my-account\n/my-account?year=2020", "/my-account?year=2020\n/my-account" ) as $setting ) {
	allow_urls( $setting );
	check( 503 !== request( '/my-account/?year=2020' )->status, '/my-account/?year=2020 opens when the setting is ' . json_encode( $setting ) );
	check( 200 === request( '/my-account/' )->status, '/my-account/ opens when the setting is ' . json_encode( $setting ) );
	check_blocked( '/my-account/?year=2021', array(), ' when the setting is ' . json_encode( $setting ) );
}

allow_urls( '/virtual-login' );
$response = request( '/virtual-login/' );
check( 200 === $response->status && false !== strpos( $response->body, 'Virtual sign in' ), 'a login page that is not a stored post opens', $response );

allow_urls( '/?door=secret' );
check( 200 === request( '/?door=secret' )->status, '/?door=secret opens when it is listed' );
check_blocked( '/?door=wrong' );
check_blocked( '/?door[]=secret' );
check_blocked( '/' );
check_blocked( '/hello-world/?door=secret' );
wp( 'option', 'delete', 'maintenance_mode_options', '--quiet' );

echo "\nWPS Hide Login\n";

wp( 'plugin', 'activate', 'wps-hide-login', '--quiet' );
check( is_login_form( request( '/login/' ) ), 'its default login page opens before its settings are saved' );
wp( 'option', 'update', 'whl_page', 'side-door', '--quiet' );
check( is_login_form( request( '/side-door/' ) ), 'its login page opens' );
check( is_login_form( request( '/side-door/?redirect_to=%2Fwp-admin%2F' ) ), 'its login page opens with arguments' );
check_blocked( '/wp-login.php', array(), ' while hidden' );
check_blocked( '/?x=side-door' );
check_blocked( '/hello-world/?side-door' );
check_blocked( '/side-door/?action=postpass&name=hello-world', array( 'body' => 'post_password=x' ), ' when that plugin does not answer' );
$repair = request( '/wp-admin/maint/repair.php' );
check( 200 === $repair->status && false !== strpos( $repair->body, 'WP_ALLOW_REPAIR' ), 'the database repair screen is reachable', $repair );
foreach ( array( 'x=wp-login.php', 'x=wp-login.php&s=private', 'x=wp-register.php&s=private', 'wp-login.php&feed=rss2' ) as $query ) {
	check_blocked( "/wp-admin/maint/repair.php?$query", array(), ' when that plugin looks up a page' );
}
wp( 'rewrite', 'structure', '', '--quiet' );
check( is_login_form( request( '/?side-door' ) ), 'its login page opens without pretty permalinks' );
check_blocked( '/?side-door=1', array(), ' without pretty permalinks' );
check_blocked( '/?side-door&action=postpass&p=1', array( 'body' => 'post_password=x' ), ' when that plugin does not answer' );
check_blocked( '/wp-comments-post.php?side-door&action=postpass', array( 'body' => 'post_password=x&comment=hi&author=a&email=a%40example.test&comment_post_ID=1' ), ' when that plugin does not answer' );
check( '0' === wp( 'comment', 'list', '--author_email=a@example.test', '--format=count' ), 'no comment was posted through the login address' );
foreach ( array( '/wp-cron.php', '/xmlrpc.php', '/wp-login.php', '/wp-admin/admin-ajax.php', '/wp-json/jetpack/v4/ping' ) as $path ) {
	$response = request( "$path?x=wp-login.php&p=1" );
	check( ! leaks( $response ), "$path?x=wp-login.php&p=1 does not show the post that plugin looks up", $response );
}
check_blocked( '/index.php/wp-login.php?side-door=1', array(), ' without pretty permalinks' );
wp( 'plugin', 'deactivate', 'wps-hide-login', '--quiet' );
check_blocked( '/?side-door', array(), ' without pretty permalinks once that plugin is off' );
wp( 'plugin', 'activate', 'wps-hide-login', '--quiet' );
wp( 'rewrite', 'structure', '/%postname%/', '--quiet' );
wp( 'plugin', 'deactivate', 'wps-hide-login', '--quiet' );
check_blocked( '/side-door/', array(), ' once that plugin is off' );
check_blocked( '/side-door/?p=1', array(), ' once that plugin is off' );
wp( 'option', 'delete', 'whl_page', '--quiet' );

echo "\nOther setups\n";

wp( 'rewrite', 'structure', '', '--quiet' );
foreach ( array( '/?p=1', '/wp-json/jetpack/v4/ping?p=1', '/wp-json/wp/v2/posts', '/?rest_route=/wp/v2/posts', '/?x=wp-login.php' ) as $path ) {
	check_blocked( $path, array(), ' without pretty permalinks' );
}

$response = request( '/index.php?rest_route=/wp/v2/users/me', $reader_cookies + array( 'headers' => array( "X-WP-Nonce: $nonce" ) ) );
check( 200 === $response->status, 'a subscriber can use wp/v2 with a nonce without pretty permalinks', $response );
check( false !== strpos( request( '/?rest_route=/jetpack/v4/ping' )->body, 'jetpack answered' ), 'Jetpack still answers without pretty permalinks' );
check_blocked( '/?rest_route=/wp/v2/posts', $reader_cookies, ' for a subscriber without a nonce' );
foreach ( array( '/?rest_route=/jetpack/v4/ping' => array( 'body' => 'rest_route=/wp/v2/posts' ), '/?rest_route=/jetpack/../wp/v2/posts' => array() ) as $path => $options ) {
	$response = request( $path, $options );
	check( ! leaks( $response ) && 200 !== $response->status, "$path shows no content without pretty permalinks" . ( $options ? ' with a route in the body' : '' ), $response );
}
check_blocked( '/?rest_route[]=/jetpack/v4/ping&p=1' );

$page = wp( 'post', 'list', '--post_type=page', '--name=my-account', '--field=ID' );
allow_urls( "/my-login\n/?page_id=$page" );
foreach ( array( '/my-login', '/my-login/x', '/index.php/my-login', '/?p=1' ) as $path ) {
	check_blocked( $path, array(), ' without pretty permalinks, which ignore the path' );
	check_blocked( $path, array( 'body' => 'x=1' ), ' without pretty permalinks when posted to' );
}
$response = request( "/?page_id=$page" );
check( 200 === $response->status && false !== strpos( $response->body, 'Sign in here' ), 'a listed page opens without pretty permalinks', $response );
$response = request( "/index.php?page_id=$page" );
check( 301 === $response->status && "$site_url/?page_id=$page" === $response->headers['location'][0], 'WordPress can redirect to it', $response );
wp( 'option', 'delete', 'maintenance_mode_options', '--quiet' );
wp( 'rewrite', 'structure', '/%postname%/', '--quiet' );

wp( 'option', 'update', 'test_early_output', '1', '--quiet' );
$response = request( '/hello-world/' );
check( ! leaks( $response ) && false !== strpos( $response->body, 'We will be right back' ), 'output from another plugin does not open the site' );
wp( 'option', 'delete', 'test_early_output', '--quiet' );

request( '/', array( 'headers' => array( 'X-Test-Warning: 1' ) ) );
check( false !== strpos( file_get_contents( $log ), 'PHP Warning:  test warning' ), 'PHP errors reach the log' );
$errors = preg_grep( '/PHP (Fatal error|Warning|Notice|Deprecated):.*pressable-maintenance-mode/', file( $log ) );
check( ! $errors, 'the plugin raises no PHP errors' . ( $errors ? ":\n" . implode( '', $errors ) : '' ) );

echo $failures ? "\n" . count( $failures ) . " failed\n" : "\nAll passed\n";
exit( $failures ? 1 : 0 );
