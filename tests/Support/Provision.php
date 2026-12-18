<?php
/**
 * Test databases, users, and tables.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Support;

/**
 * Creates the databases of both test layouts, the application users, and seeded tables.
 *
 * Every options table holds a `shardb_location` row naming its database, so a test can see
 * where a query ran.
 */
final class Provision {

	/**
	 * Blogs with tables. At least one per partition of the 16-partition layout.
	 */
	public const BLOGS = array( 2, 3, 4, 6, 7, 9, 10, 11, 15, 17, 21, 22, 24, 25, 27, 44, 51, 91 );

	/**
	 * Rows with post_status 'seed' in every posts table.
	 */
	public const SEED_POSTS = 5;

	/**
	 * Blog that the VIP tests move to the vip1 database.
	 */
	public const VIP_BLOG = 24;

	/**
	 * Table that the add_db_table() tests map to the vip2 database.
	 */
	public const MAPPED_TABLE = 'wp_shardb_extra';

	/**
	 * Provisions once per test run. Separate-process tests inherit the flag through the environment.
	 */
	public static function ensure(): void {
		if ( getenv( 'SHARDB_TEST_PROVISIONED' ) ) {
			return;
		}

		self::run();
		putenv( 'SHARDB_TEST_PROVISIONED=1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
	}

	/**
	 * Drops and recreates the test tables and makes sure databases and users exist.
	 */
	public static function run(): void {
		Monitor::exec( "SET SESSION sql_mode = ''" );

		$global = Env::PREFIX . 'global';
		$home   = Env::PREFIX . 'home';
		$vip1   = Env::PREFIX . 'vip1';
		$vip2   = Env::PREFIX . 'vip2';

		$databases = array( $global, $home, $vip1, $vip2 );
		for ( $i = 0; $i < 16; $i++ ) {
			$databases[] = Env::PREFIX . sprintf( '%01x', $i );
		}
		for ( $i = 0; $i < 256; $i++ ) {
			$databases[] = Env::PREFIX . sprintf( '%02x', $i );
		}
		foreach ( $databases as $database ) {
			Monitor::exec( "CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4" );
		}

		self::users();

		foreach ( array( 'wp_users', 'wp_usermeta', 'wp_blogs', 'wp_bp_activity' ) as $table ) {
			self::create( $global, $table, 'CREATE TABLE `%s` (ID bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, user_login varchar(60) NOT NULL DEFAULT \'\', display_name varchar(250) NOT NULL DEFAULT \'\')' );
		}
		Monitor::exec( "INSERT INTO `$global`.wp_users (user_login, display_name) VALUES ('admin', 'Admin')" );

		self::blog_tables( $global, 'wp_' );
		self::blog_tables( $home, 'wp_' );

		foreach ( self::BLOGS as $blog_id ) {
			self::blog_tables( Env::database( $blog_id, 1 ), "wp_{$blog_id}_" );
			self::blog_tables( Env::database( $blog_id, 2 ), "wp_{$blog_id}_" );
		}

		self::blog_tables( $vip1, 'wp_' . self::VIP_BLOG . '_' );

		self::create( $vip2, self::MAPPED_TABLE, 'CREATE TABLE `%s` (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, note varchar(60) NOT NULL DEFAULT \'\')' );
		Monitor::exec( "INSERT INTO `$vip2`." . self::MAPPED_TABLE . " (note) VALUES ('$vip2')" );
	}

	/**
	 * Creates the application users and grants them the test databases only.
	 */
	private static function users(): void {
		$pattern = str_replace( '_', '\\_', Env::PREFIX ) . '%';

		foreach ( array(
			Env::APP_USER  => 'ALL',
			Env::READ_USER => 'SELECT',
		) as $user => $grant ) {
			Monitor::exec( "CREATE USER IF NOT EXISTS '$user'@'%' IDENTIFIED BY '$user'" );
			Monitor::exec( "ALTER USER '$user'@'%' ACCOUNT UNLOCK" );
			Monitor::exec( "GRANT $grant ON `$pattern`.* TO '$user'@'%'" );
		}
	}

	/**
	 * Creates the posts and options tables of one blog in one database and seeds them.
	 *
	 * @param string $database Database.
	 * @param string $prefix   Blog table prefix, such as 'wp_7_'.
	 */
	private static function blog_tables( string $database, string $prefix ): void {
		self::create( $database, "{$prefix}posts", "CREATE TABLE `%s` (ID bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, post_author bigint unsigned NOT NULL DEFAULT 0, post_date_gmt datetime NOT NULL DEFAULT '0000-00-00 00:00:00', post_title text NOT NULL, post_content longtext NOT NULL, post_status varchar(20) NOT NULL DEFAULT 'publish', KEY post_status (post_status))" );
		self::create( $database, "{$prefix}options", "CREATE TABLE `%s` (option_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, option_name varchar(191) NOT NULL DEFAULT '', option_value longtext NOT NULL, autoload varchar(20) NOT NULL DEFAULT 'yes', UNIQUE KEY option_name (option_name))" );

		$values = array();
		for ( $i = 1; $i <= self::SEED_POSTS; $i++ ) {
			$values[] = "(0, 'Seed $i', '', 'seed')";
		}
		Monitor::exec( "INSERT INTO `$database`.`{$prefix}posts` (post_author, post_title, post_content, post_status) VALUES " . implode( ', ', $values ) );
		Monitor::exec( "INSERT INTO `$database`.`{$prefix}options` (option_name, option_value) VALUES ('shardb_location', '$database'), ('siteurl', 'http://example.org/')" );

		// Scratch tables that tests create and drop.
		foreach ( array( 'scratch', 'dupes' ) as $suffix ) {
			Monitor::exec( "DROP TABLE IF EXISTS `$database`.`{$prefix}{$suffix}`" );
		}
	}

	/**
	 * Drops and creates one table.
	 *
	 * @param string $database Database.
	 * @param string $table    Table.
	 * @param string $ddl      CREATE TABLE statement with %s for the table name.
	 */
	private static function create( string $database, string $table, string $ddl ): void {
		Monitor::exec( "DROP TABLE IF EXISTS `$database`.`$table`" );
		Monitor::exec( sprintf( $ddl, "$database`.`$table" ) . ' DEFAULT CHARSET=utf8mb4' );
	}
}
