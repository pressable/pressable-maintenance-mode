#!/usr/bin/env bash
#
# Installs a real WordPress with this plugin active, for tests/integration/run.php.
#
# Needs PHP, WP-CLI and a MySQL/MariaDB server. It DROPS the database it is given, so it only accepts a name that
# starts with maintenance_mode_test, and only a site directory that is empty or that it set up before.
#
#   SITE_DIR     where to install WordPress (default: a new temporary directory)
#   SITE_URL     address it will be served on (default: http://127.0.0.1:8898)
#   WP_VERSION   WordPress version (default: latest)
#   TEST_DB_HOST, TEST_DB_NAME, TEST_DB_USER, TEST_DB_PASSWORD
#   PLUGIN_FILE  plugin file to test (default: the one in this checkout)

set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
site_dir="${SITE_DIR:-$(mktemp -d)}"
db_name="${TEST_DB_NAME:-maintenance_mode_test}"

if [[ ! "$db_name" =~ ^maintenance_mode_test[a-z0-9_]*$ ]]; then
	echo "TEST_DB_NAME has to start with maintenance_mode_test: $db_name" >&2
	exit 1
fi

if [ -n "$(ls -A "$site_dir" 2>/dev/null)" ] && ! grep -qs "'maintenance_mode_test" "$site_dir/wp-config.php"; then
	echo "$site_dir is not empty and was not set up by this script." >&2
	exit 1
fi

mkdir -p "$site_dir"
cd "$site_dir"

if [ ! -f wp-load.php ]; then
	wp core download --version="${WP_VERSION:-latest}" --quiet
fi

# WP_ENVIRONMENT_TYPE is `local` because WordPress only offers application passwords
# over HTTPS or in a local environment, and this site is served over plain HTTP.
wp config create --force --skip-check --quiet \
	--dbhost="${TEST_DB_HOST:-127.0.0.1}" --dbname="$db_name" \
	--dbuser="${TEST_DB_USER:-root}" --dbpass="${TEST_DB_PASSWORD:-root}" --extra-php <<'PHP'
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'AUTOMATIC_UPDATER_DISABLED', true );
PHP

php -r '
	mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
	$db = mysqli_init();
	list( $host, $port ) = array_pad( explode( ":", $argv[1], 2 ), 2, 3306 );
	$db->real_connect( $host, $argv[2], $argv[3], null, (int) $port );
	$db->query( "DROP DATABASE IF EXISTS `$argv[4]`" );
	$db->query( "CREATE DATABASE `$argv[4]`" );
' "${TEST_DB_HOST:-127.0.0.1}" "${TEST_DB_USER:-root}" "${TEST_DB_PASSWORD:-root}" "$db_name"

wp core install --url="${SITE_URL:-http://127.0.0.1:8898}" --title='Maintenance test' --admin_user=admin \
	--admin_password='correct horse' --admin_email=admin@example.test --skip-email --quiet
wp rewrite structure '/%postname%/' --quiet
wp post update 1 --post_title='Private headline' --post_content='Private body text' --quiet
wp post create --post_type=page --post_status=publish --post_name=my-account \
	--post_title='Member sign in' --post_content='Sign in here' --quiet
wp user create reader reader@example.test --role=subscriber --user_pass='correct horse' --quiet

# WP_HTTP_BLOCK_EXTERNAL would stop the download, so fetch it outside WordPress.
if [ ! -d wp-content/plugins/wps-hide-login ]; then
	curl -fsSL --retry 3 -o wps-hide-login.zip https://downloads.wordpress.org/plugin/wps-hide-login.latest-stable.zip
	php -r '$z = new ZipArchive(); $z->open( "wps-hide-login.zip" ); $z->extractTo( "wp-content/plugins" );'
fi

mkdir -p wp-content/plugins/pressable-maintenance-mode wp-content/mu-plugins
cp "${PLUGIN_FILE:-$root/pressable-maintenance-mode.php}" wp-content/plugins/pressable-maintenance-mode/pressable-maintenance-mode.php
cp "$root/tests/integration/stand-ins.php" wp-content/mu-plugins/stand-ins.php
wp plugin activate pressable-maintenance-mode --quiet

echo "$site_dir"
