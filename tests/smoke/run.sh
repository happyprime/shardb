#!/bin/sh
# Installs a WordPress multisite on SharDB and runs smoke.php. Runs inside a WP-CLI container
# started by bin/smoke.sh, with WordPress in /var/www/html and this repository in /repo.
set -eu

cd /var/www/html
log=/tmp/shardb-smoke-debug.log
wp() { command wp --allow-root "$@"; }

write_config() {
	cat >wp-config.php <<EOF
<?php
define( 'DB_NAME', '${SMOKE_PREFIX}global' );
define( 'DB_USER', 'shardb_app' );
define( 'DB_PASSWORD', 'shardb_app' );
define( 'DB_HOST', '127.0.0.1:${SMOKE_PORT}' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', '$log' );
define( 'WP_DEBUG_DISPLAY', false );
\$table_prefix = 'wp_';
$1
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
EOF
}

# Install a single site on core's wpdb: the drop-in serves multisite only.
write_config ''
wp core install --url=example.org --title=SharDB --admin_user=admin --admin_password=admin \
	--admin_email=admin@example.org --skip-email
wp core multisite-convert --skip-config

write_config "define( 'MULTISITE', true );
define( 'SUBDOMAIN_INSTALL', false );
define( 'DOMAIN_CURRENT_SITE', 'example.org' );
define( 'PATH_CURRENT_SITE', '/' );
define( 'SITE_ID_CURRENT_SITE', 1 );
define( 'BLOG_ID_CURRENT_SITE', 1 );
\$shardb_hash_length = 1;
\$shardb_prefix = '${SMOKE_PREFIX}';
\$shardb_dataset = 'smoke';
\$enable_home_db = false;
\$num_vipdbs = 0;
require '/repo/db-settings.php';"

echo "<?php require '${SMOKE_DROPIN:-/repo/db.php}';" >wp-content/db.php
rm -f "$log"

status=0
wp --url=example.org eval-file /repo/tests/smoke/smoke.php 2>&1 | tee /tmp/shardb-smoke-out.log || status=$?
# tee hides wp's exit code from `set -e`; the success line is the reliable signal.
grep -q 'Success: SharDB smoke test passed.' /tmp/shardb-smoke-out.log || status=1

# PHP issues raised by SharDB's own files fail the run even when every check passed.
if cat "$log" /tmp/shardb-smoke-out.log 2>/dev/null | grep -E '(Fatal error|Warning|Notice|Deprecated).*(/db\.php|/db-settings\.php)'; then
	echo 'SharDB raised PHP errors (above).' >&2
	status=1
fi

exit "$status"
