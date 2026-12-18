<?php
/**
 * Exercises core code paths on a SharDB network. Runs under `wp eval-file`.
 *
 * Every check prints a line. The first failure ends the run through WP_CLI::error(), which
 * exits 1. A root connection to the server checks where each table and row landed.
 *
 * @package SharDB
 */

// phpcs:disable WordPress.DB, WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput

/**
 * Prints a passed check or ends the run.
 *
 * @param bool   $ok   Whether the check passed.
 * @param string $what What was checked.
 */
function shardb_smoke_check( bool $ok, string $what ): void {
	if ( ! $ok ) {
		WP_CLI::error( $what );
	}
	WP_CLI::log( "ok - $what" );
}

/**
 * Returns the root connection.
 */
function shardb_smoke_root(): mysqli {
	static $root = null;
	if ( null === $root ) {
		mysqli_report( MYSQLI_REPORT_OFF );
		$root = mysqli_init();
		if ( ! $root || ! mysqli_real_connect( $root, '127.0.0.1', 'root', (string) getenv( 'SMOKE_ROOT_PASSWORD' ), null, (int) getenv( 'SMOKE_PORT' ) ) ) {
			WP_CLI::error( 'Cannot connect as root: ' . mysqli_connect_error() );
		}
		mysqli_set_charset( $root, 'utf8mb4' );
	}

	return $root;
}

/**
 * Returns the database that holds a site's tables.
 *
 * @param int $blog_id Site ID.
 */
function shardb_smoke_database( int $blog_id ): string {
	return getenv( 'SMOKE_PREFIX' ) . substr( md5( (string) $blog_id ), 0, 1 );
}

/**
 * Returns whether a table exists in a database.
 *
 * @param string $database Database.
 * @param string $table    Table.
 */
function shardb_smoke_has_table( string $database, string $table ): bool {
	$result = mysqli_query( shardb_smoke_root(), "SHOW TABLES FROM `$database` LIKE '" . mysqli_real_escape_string( shardb_smoke_root(), $table ) . "'" );

	return $result instanceof mysqli_result && 1 === $result->num_rows;
}

/**
 * Returns one value read as root.
 *
 * @param string $sql Query.
 */
function shardb_smoke_value( string $sql ): ?string {
	$result = mysqli_query( shardb_smoke_root(), $sql );
	$row    = $result instanceof mysqli_result ? $result->fetch_row() : null;

	return $row ? $row[0] : null;
}

global $wpdb;

$global_db = getenv( 'SMOKE_PREFIX' ) . 'global';

shardb_smoke_check( $wpdb instanceof SharDB, 'the drop-in is $wpdb' );

// Sites: their tables are created through the drop-in and must land in their partition.
$sites = array();
for ( $i = 1; $i <= 5; $i++ ) {
	$site_id = wpmu_create_blog( 'example.org', "/smoke$i/", "Smoke $i", 1 );
	shardb_smoke_check( is_int( $site_id ), "create site $i" );
	$sites[] = $site_id;

	$database = shardb_smoke_database( $site_id );
	shardb_smoke_check( shardb_smoke_has_table( $database, "wp_{$site_id}_posts" ), "wp_{$site_id}_posts is in $database" );
	shardb_smoke_check( ! shardb_smoke_has_table( $global_db, "wp_{$site_id}_posts" ), "wp_{$site_id}_posts is not in $global_db" );
}

// Options across sites.
foreach ( $sites as $n => $site_id ) {
	switch_to_blog( $site_id );
	shardb_smoke_check( 'Smoke ' . ( $n + 1 ) === get_option( 'blogname' ), "site $site_id blogname" );
	update_option( 'shardb_smoke', "value-$site_id" );
	restore_current_blog();
}
wp_cache_flush();
foreach ( $sites as $site_id ) {
	switch_to_blog( $site_id );
	shardb_smoke_check( "value-$site_id" === get_option( 'shardb_smoke' ), "site $site_id option reads back" );
	restore_current_blog();

	$database = shardb_smoke_database( $site_id );
	shardb_smoke_check( "value-$site_id" === shardb_smoke_value( "SELECT option_value FROM `$database`.wp_{$site_id}_options WHERE option_name = 'shardb_smoke'" ), "site $site_id option is stored in $database" );
}

$site_id  = $sites[0];
$database = shardb_smoke_database( $site_id );
switch_to_blog( $site_id );

// A 4-byte character survives the round trip.
$emoji_title   = "Smoke \u{1F680} post";
$emoji_post_id = wp_insert_post(
	array(
		'post_title'   => $emoji_title,
		'post_content' => 'Body',
		'post_status'  => 'publish',
	),
	true
);
shardb_smoke_check( is_int( $emoji_post_id ) && $emoji_post_id > 0, 'wp_insert_post() with an emoji title' );
clean_post_cache( $emoji_post_id );
shardb_smoke_check( get_post( $emoji_post_id )->post_title === $emoji_title, 'the emoji title reads back' );
shardb_smoke_check( shardb_smoke_value( "SELECT post_title FROM `$database`.wp_{$site_id}_posts WHERE ID = $emoji_post_id" ) === $emoji_title, 'the emoji title is stored intact' );

// Pagination: WP_Query counts with SQL_CALC_FOUND_ROWS and FOUND_ROWS().
for ( $i = 1; $i <= 7; $i++ ) {
	wp_insert_post(
		array(
			'post_title'  => "Page post $i",
			'post_status' => 'publish',
		)
	);
}
$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'post' AND post_status = 'publish'" );
$query = new WP_Query(
	array(
		'post_type'      => 'post',
		'posts_per_page' => 2,
		'paged'          => 2,
	)
);
shardb_smoke_check( $total >= 9 && $total === (int) $query->found_posts, "WP_Query found_posts is $query->found_posts of $total" );
shardb_smoke_check( 2 === count( $query->posts ) && (int) ceil( $total / 2 ) === (int) $query->max_num_pages, 'WP_Query returns page 2' );

// Table checks that plugins make.
shardb_smoke_check( $wpdb->posts === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->posts ) ) ), 'SHOW TABLES LIKE finds the site table' );
$check = $wpdb->get_results( "CHECK TABLE $wpdb->posts" );
shardb_smoke_check( $check && 'OK' === end( $check )->Msg_text, 'CHECK TABLE on the site table' );

// dbDelta() creates a custom table on the site, then adds a column to it.
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$items   = $wpdb->prefix . 'smoke_items';
$collate = $wpdb->get_charset_collate();
dbDelta( "CREATE TABLE $items (\n\tid bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n\tname varchar(100) NOT NULL DEFAULT '',\n\tPRIMARY KEY  (id)\n) $collate;" );
shardb_smoke_check( shardb_smoke_has_table( $database, $items ), "dbDelta() created $items in $database" );
dbDelta( "CREATE TABLE $items (\n\tid bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n\tname varchar(100) NOT NULL DEFAULT '',\n\tnote text NULL,\n\tPRIMARY KEY  (id)\n) $collate;" );
shardb_smoke_check( null !== shardb_smoke_value( "SHOW COLUMNS FROM `$database`.`$items` LIKE 'note'" ), 'dbDelta() added a column' );
shardb_smoke_check( array() === dbDelta( "CREATE TABLE $items (\n\tid bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n\tname varchar(100) NOT NULL DEFAULT '',\n\tnote text NULL,\n\tPRIMARY KEY  (id)\n) $collate;" ), 'dbDelta() finds nothing to change' );

restore_current_blog();

// Deleting a site drops its tables from its partition.
require_once ABSPATH . 'wp-admin/includes/ms.php';
$doomed   = end( $sites );
$database = shardb_smoke_database( $doomed );
wpmu_delete_blog( $doomed, true );
shardb_smoke_check( ! shardb_smoke_has_table( $database, "wp_{$doomed}_posts" ), "wpmu_delete_blog() dropped wp_{$doomed}_posts" );
shardb_smoke_check( ! shardb_smoke_has_table( $database, "wp_{$doomed}_options" ), "wpmu_delete_blog() dropped wp_{$doomed}_options" );
shardb_smoke_check( null === get_site( $doomed ), 'the site row is gone' );

// The admin plugin: the Sites column, and the nonce on a migration step.
require_once dirname( __DIR__, 2 ) . '/shardb-admin.php';
$site_id = $sites[0];

wp_set_current_user( 0 );
shardb_smoke_check( ! isset( apply_filters( 'wpmu_blogs_columns', array() )['shardb'] ), 'the Sites column is hidden from a logged-out user' );
wp_set_current_user( 1 );
shardb_smoke_check( isset( apply_filters( 'wpmu_blogs_columns', array() )['shardb'] ), 'the Sites column shows for a super admin' );
ob_start();
do_action( 'manage_sites_custom_column', 'shardb', $site_id );
$cell = ob_get_clean();
shardb_smoke_check( 'smoke / ' . shardb_smoke_database( $site_id ) === $cell, "the Sites column names $cell" );

add_filter(
	'wp_die_handler',
	static function () {
		return static function () {
			throw new RuntimeException( 'shardb-smoke-wp-die' );
		};
	},
	PHP_INT_MAX
);

$_GET['action']     = 'migrate';
$_REQUEST['action'] = 'migrate';
$nonces             = array(
	'no nonce'    => null,
	'a bad nonce' => 'bad',
);
foreach ( $nonces as $label => $nonce ) {
	$_REQUEST['_wpnonce'] = $nonce;
	$refused              = false;
	try {
		shardb_migrate_check_request();
	} catch ( RuntimeException $e ) {
		$refused = 'shardb-smoke-wp-die' === $e->getMessage();
	}
	shardb_smoke_check( $refused, "a migration step with $label is refused" );
}

$_REQUEST['_wpnonce'] = wp_create_nonce( 'shardb_migrate' );
shardb_migrate_check_request();
shardb_smoke_check( true, 'a migration step with a valid nonce is allowed' );

WP_CLI::success( 'SharDB smoke test passed.' );
