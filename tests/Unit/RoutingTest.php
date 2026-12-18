<?php
/**
 * Contract C5: routing, without a database.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Unit;

use HappyPrime\SharDB\Tests\Support\Env;
use SharDB;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Checks the table each query names and the dataset partition that table maps to.
 *
 * Routing is resolved the way db_connect() resolves it: get_table_from_query(), then
 * get_ds_part_from_table(), then get_partition_from_table(), else the global dataset.
 */
final class RoutingTest extends TestCase {

	/**
	 * Instance under test. Building one opens no connection.
	 *
	 * @var SharDB
	 */
	private SharDB $db;

	/**
	 * Boots the 16-partition layout.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		Env::boot();
	}

	/**
	 * Builds a fresh instance.
	 */
	protected function set_up(): void {
		parent::set_up();
		$this->db = Env::new_db();
	}

	/**
	 * Puts back the config globals.
	 */
	protected function tear_down(): void {
		Env::restore();
		parent::tear_down();
	}

	/**
	 * Calls a routing method whether it is public or, as in core, protected.
	 *
	 * @param string $method Method name.
	 * @param string $arg    Query or table.
	 * @return mixed
	 */
	private function call( string $method, string $arg ) {
		return ( new \ReflectionMethod( $this->db, $method ) )->invoke( $this->db, $arg );
	}

	/**
	 * Returns the table get_table_from_query() reads from a query.
	 *
	 * @param string $query Query.
	 * @return mixed
	 */
	private function table( string $query ) {
		return $this->call( 'get_table_from_query', $query );
	}

	/**
	 * Returns the dataset partition handle name a query routes to, without the _r or _w suffix.
	 *
	 * @param string $query Query.
	 */
	private function route( string $query ): string {
		$table = (string) $this->table( $query );
		$part  = $this->call( 'get_ds_part_from_table', $table );
		if ( ! $part ) {
			$part = $this->call( 'get_partition_from_table', $table );
		}

		return $part ? $part['dataset'] . '_' . $part['partition'] : 'global';
	}

	/**
	 * Returns the handle name of the partition blog 7 hashes to in the 16-partition layout.
	 */
	private static function p7(): string {
		return Env::DATASET . '_' . Env::partition( Env::BLOG, 1 );
	}

	/**
	 * Queries that must reach blog 7's partition, with the clean table name expected, or null
	 * where the contract names only the route.
	 *
	 * @return array<string, array{0: string, 1: string|null}>
	 */
	public static function data_partition_queries(): array {
		return array(
			'select'                     => array( 'SELECT * FROM wp_7_posts WHERE ID = 1', 'wp_7_posts' ),
			'leading block comment'      => array( '/* note */ SELECT * FROM wp_7_posts', 'wp_7_posts' ),
			'leading line comment'       => array( "-- note\nSELECT * FROM wp_7_posts", 'wp_7_posts' ),
			'backticks'                  => array( 'SELECT * FROM `wp_7_posts`', 'wp_7_posts' ),
			'lowercase'                  => array( 'select id from wp_7_posts', 'wp_7_posts' ),
			'multi-line select'          => array( "SELECT ID,\n\tpost_title\nFROM wp_7_posts\nWHERE 1=1", 'wp_7_posts' ),
			'insert'                     => array( "INSERT INTO wp_7_posts (post_title) VALUES ('x')", 'wp_7_posts' ),
			'insert backticks'           => array( "INSERT INTO `wp_7_posts` (`post_title`) VALUES ('x')", 'wp_7_posts' ),
			'insert ignore'              => array( "INSERT IGNORE INTO wp_7_posts (post_title) VALUES ('x')", 'wp_7_posts' ),
			'insert low priority'        => array( "INSERT LOW_PRIORITY IGNORE INTO wp_7_posts (post_title) VALUES ('x')", 'wp_7_posts' ),
			'insert without into'        => array( "INSERT wp_7_posts (post_title) VALUES ('x')", 'wp_7_posts' ),
			'replace'                    => array( "REPLACE INTO wp_7_options (option_name) VALUES ('x')", 'wp_7_options' ),
			'replace low priority'       => array( "REPLACE LOW_PRIORITY INTO wp_7_options (option_name) VALUES ('x')", 'wp_7_options' ),
			'update'                     => array( "UPDATE wp_7_posts SET post_title = 'x'", 'wp_7_posts' ),
			'update backticks'           => array( "UPDATE `wp_7_posts` SET `post_title` = 'x' WHERE `ID` = 1", 'wp_7_posts' ),
			'update low priority'        => array( "UPDATE LOW_PRIORITY IGNORE wp_7_posts SET post_title = 'x'", 'wp_7_posts' ),
			'delete'                     => array( 'DELETE FROM wp_7_posts WHERE ID = 1', 'wp_7_posts' ),
			'delete low priority'        => array( 'DELETE LOW_PRIORITY QUICK IGNORE FROM wp_7_posts WHERE ID = 1', 'wp_7_posts' ),
			'delete aliases'             => array( "DELETE a, b FROM wp_7_options a, wp_7_options b WHERE a.option_name LIKE '\\_transient\\_%' AND b.option_name = CONCAT('_transient_timeout_', SUBSTRING(a.option_name, 12))", 'wp_7_options' ),
			'delete join'                => array( 'DELETE p1 FROM wp_7_t p1 INNER JOIN wp_7_t p2 WHERE p1.id > p2.id AND p1.k = p2.k', 'wp_7_t' ),
			'show tables like'           => array( "SHOW TABLES LIKE 'wp_7_posts'", null ),
			'show tables like escaped'   => array( "SHOW TABLES LIKE 'wp\\_7\\_%'", null ),
			'show table status like'     => array( "SHOW TABLE STATUS LIKE 'wp_7_posts'", null ),
			'show table status where'    => array( "SHOW TABLE STATUS WHERE Name = 'wp_7_posts'", null ),
			'show full columns'          => array( 'SHOW FULL COLUMNS FROM `wp_7_posts`', 'wp_7_posts' ),
			'show index'                 => array( 'SHOW INDEX FROM wp_7_posts', 'wp_7_posts' ),
			'show create table'          => array( 'SHOW CREATE TABLE wp_7_posts', 'wp_7_posts' ),
			'describe'                   => array( 'DESCRIBE wp_7_posts', 'wp_7_posts' ),
			'describe backticks'         => array( 'DESCRIBE `wp_7_posts`', 'wp_7_posts' ),
			'alter table'                => array( 'ALTER TABLE wp_7_posts ADD COLUMN x int', 'wp_7_posts' ),
			'alter table backticks'      => array( 'ALTER TABLE `wp_7_posts` ADD INDEX x (x)', 'wp_7_posts' ),
			'create table'               => array( 'CREATE TABLE wp_7_x (id int)', 'wp_7_x' ),
			'create table if not exists' => array( 'CREATE TABLE IF NOT EXISTS `wp_7_x` (id int)', 'wp_7_x' ),
			'drop table'                 => array( 'DROP TABLE wp_7_x', 'wp_7_x' ),
			'drop table if exists'       => array( 'DROP TABLE IF EXISTS `wp_7_x`', 'wp_7_x' ),
			'truncate'                   => array( 'TRUNCATE wp_7_x', 'wp_7_x' ),
			'truncate table'             => array( 'TRUNCATE TABLE `wp_7_x`', 'wp_7_x' ),
			'optimize table'             => array( 'OPTIMIZE TABLE wp_7_posts', 'wp_7_posts' ),
			'lock tables'                => array( 'LOCK TABLES wp_7_posts WRITE', 'wp_7_posts' ),
			'lock tables backticks'      => array( 'LOCK TABLES `wp_7_posts` READ', 'wp_7_posts' ),
			'information_schema tables'  => array( "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'wp_7_posts'", null ),
			'information_schema upper'   => array( "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'wp_7_posts' AND TABLE_SCHEMA = DATABASE()", null ),
			'information_schema stats'   => array( "select index_name from information_schema.statistics where table_schema = database() and table_name = 'wp_7_posts'", null ),
			'derived table'              => array( 'SELECT * FROM (SELECT ID FROM wp_7_posts) t', 'wp_7_posts' ),
			'union'                      => array( '(SELECT ID FROM wp_7_posts) UNION (SELECT ID FROM wp_7_posts)', 'wp_7_posts' ),
			'common table expression'    => array( 'WITH t AS (SELECT ID FROM wp_7_posts) SELECT * FROM t', 'wp_7_posts' ),
		);
	}

	/**
	 * A query on blog 7's tables routes to blog 7's partition.
	 *
	 * @dataProvider data_partition_queries
	 *
	 * @param string      $query Query.
	 * @param string|null $table Clean table name, or null when only the route is specified.
	 */
	public function test_partition_query_routes_to_the_blog_partition( string $query, ?string $table ): void {
		if ( null !== $table ) {
			$this->assertSame( $table, $this->table( $query ) );
		}

		$this->assertSame( self::p7(), $this->route( $query ) );
	}

	/**
	 * Queries that must reach the global dataset, with the clean table name expected.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function data_global_queries(): array {
		return array(
			'users'             => array( 'SELECT * FROM wp_users', 'wp_users' ),
			'main site posts'   => array( 'SELECT * FROM wp_posts', 'wp_posts' ),
			'blogs'             => array( 'SELECT * FROM wp_blogs', 'wp_blogs' ),
			'plugin table'      => array( 'SELECT * FROM wp_bp_activity', 'wp_bp_activity' ),
			'backticks'         => array( 'SELECT * FROM `wp_users`', 'wp_users' ),
			'show tables'       => array( 'SHOW TABLES', '' ),
			'select 1'          => array( 'SELECT 1', '' ),
			'set names'         => array( 'SET NAMES utf8mb4', '' ),
			'set sql_mode'      => array( "SET SESSION sql_mode = ''", '' ),
			'select database()' => array( 'SELECT DATABASE()', '' ),
			'get_lock'          => array( "SELECT GET_LOCK('shardb', 0)", '' ),
			'start transaction' => array( 'START TRANSACTION', '' ),
			'commit'            => array( 'COMMIT', '' ),
		);
	}

	/**
	 * A query on a global table, or with no table, routes to the global dataset.
	 *
	 * @dataProvider data_global_queries
	 *
	 * @param string $query Query.
	 * @param string $table Clean table name, or '' for none.
	 */
	public function test_global_query_routes_to_global( string $query, string $table ): void {
		$this->assertSame( $table, $this->table( $query ) );
		$this->assertSame( 'global', $this->route( $query ) );
	}

	/**
	 * Hash lengths and the partition each gives for blog 7: md5('7') starts with 8f1.
	 *
	 * @return array<string, array{0: int, 1: string, 2: int}>
	 */
	public static function data_hash_lengths(): array {
		return array(
			'16 partitions'   => array( 1, '8', 8 ),
			'256 partitions'  => array( 2, '8f', 143 ),
			'4096 partitions' => array( 3, '8f1', 2289 ),
		);
	}

	/**
	 * The partition is the first hash-length hex characters of md5( blog ID ).
	 *
	 * @dataProvider data_hash_lengths
	 *
	 * @param int    $length    Hash length.
	 * @param string $hash      Expected hash.
	 * @param int    $partition Expected partition.
	 */
	public function test_hash_length_sets_the_partition( int $length, string $hash, int $partition ): void {
		$GLOBALS['shardb_hash_length'] = $length;

		$this->assertSame(
			array(
				'dataset'   => Env::DATASET,
				'hash'      => $hash,
				'partition' => $partition,
			),
			$this->call( 'get_ds_part_from_table', 'wp_7_posts' )
		);
	}

	/**
	 * Tables that are not blog tables have no hash partition.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_non_blog_tables(): array {
		return array(
			'global table'   => array( 'wp_users' ),
			'main site'      => array( 'wp_options' ),
			'other prefix'   => array( 'other_7_posts' ),
			'no table'       => array( '' ),
			'prefix only'    => array( 'wp_' ),
			'digits no tail' => array( 'wp_7' ),
		);
	}

	/**
	 * Only wp_<digits>_ tables hash to a partition.
	 *
	 * @dataProvider data_non_blog_tables
	 *
	 * @param string $table Table.
	 */
	public function test_non_blog_table_has_no_hash_partition( string $table ): void {
		$this->assertFalse( $this->call( 'get_ds_part_from_table', $table ) );
	}

	/**
	 * A VIP blog's tables route to the VIP database's partition, as db-settings.php numbers it.
	 */
	public function test_vip_blog_routes_to_its_vip_database(): void {
		add_vip_blog( 24, 'vip1' );

		$expected = $GLOBALS['db_ds_parts'][ Env::PREFIX . 'vip1' ];

		$this->assertSame( $expected, $this->route( 'SELECT * FROM wp_24_posts' ) );
		$this->assertSame( Env::DATASET . '_' . Env::partition( 7, 1 ), $this->route( 'SELECT * FROM wp_7_posts' ) );
	}

	/**
	 * A table mapped with add_db_table() routes to that database's partition.
	 */
	public function test_mapped_table_routes_to_its_database(): void {
		add_db_table( 'wp_shardb_extra', 'vip2' );
		$this->db = Env::new_db();

		$this->assertSame( $GLOBALS['db_ds_parts'][ Env::PREFIX . 'vip2' ], $this->route( 'SELECT * FROM wp_shardb_extra' ) );
		$this->assertSame( 'global', $this->route( 'SELECT * FROM wp_shardb_other' ) );
	}

	/**
	 * The home database takes blog 1's tables once they are mapped to it, and global tables stay.
	 */
	public function test_home_mapping_routes_main_site_tables(): void {
		foreach ( array( 'wp_posts', 'wp_options' ) as $table ) {
			add_db_table( $table, 'home' );
		}
		$GLOBALS['db_ds_parts'][ Env::PREFIX . 'home' ] = Env::DATASET . '_16';

		$this->db = Env::new_db();

		$this->assertSame( Env::DATASET . '_16', $this->route( 'SELECT * FROM wp_posts' ) );
		$this->assertSame( 'global', $this->route( 'SELECT * FROM wp_users' ) );
	}

	/**
	 * Queries and whether is_write_query() counts them as writes.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function data_write_queries(): array {
		return array(
			'select'          => array( 'SELECT 1', false ),
			'select in paren' => array( '(SELECT 1) UNION (SELECT 2)', false ),
			'lowercase'       => array( 'select 1', false ),
			'insert'          => array( "INSERT INTO wp_7_posts (post_title) VALUES ('x')", true ),
			'update'          => array( "UPDATE wp_7_posts SET post_title = 'x'", true ),
			'delete'          => array( 'DELETE FROM wp_7_posts', true ),
			'create'          => array( 'CREATE TABLE wp_7_x (id int)', true ),
			'show columns'    => array( 'SHOW FULL COLUMNS FROM `wp_7_posts`', false ),
			'show tables'     => array( "SHOW TABLES LIKE 'wp_7_posts'", false ),
			'describe'        => array( 'DESCRIBE wp_7_posts', false ),
			'desc'            => array( 'desc wp_7_posts', false ),
			'explain'         => array( 'EXPLAIN SELECT 1', true ),
			'set'             => array( 'SET NAMES utf8mb4', true ),
		);
	}

	/**
	 * SELECT, SHOW, and DESCRIBE read; everything else counts as a write.
	 *
	 * @dataProvider data_write_queries
	 *
	 * @param string $query Query.
	 * @param bool   $write Whether it writes.
	 */
	public function test_is_write_query( string $query, bool $write ): void {
		$this->assertSame( $write, $this->call( 'is_write_query', $query ) );
	}
}
