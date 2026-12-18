<?php
/**
 * Contract C5: routing, checked on a live server.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;
use HappyPrime\SharDB\Tests\Support\Provision;

/**
 * Runs each query form and checks, from its result, which database answered.
 *
 * Blog tables exist only in their partition, and every options table names its own database
 * in a `shardb_location` row, so a misrouted query fails or returns another name.
 */
final class RoutingTest extends IntegrationTestCase {

	/**
	 * Drops the scratch tables.
	 */
	protected function tear_down(): void {
		Monitor::exec( 'DROP TABLE IF EXISTS `' . Env::database( Env::BLOG ) . '`.`wp_7_scratch`' );
		Monitor::exec( 'DELETE FROM `' . Env::database( Env::BLOG ) . "`.wp_7_options WHERE option_name LIKE 'shardb\\_test\\_%'" );
		parent::tear_down();
	}

	/**
	 * Read queries that return the name of the database they ran in.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_location_queries(): array {
		$where = "WHERE option_name = 'shardb_location'";

		return array(
			'plain'                         => array( "SELECT option_value FROM wp_7_options $where" ),
			'block comment'                 => array( "/* note */ SELECT option_value FROM wp_7_options $where" ),
			'line comment'                  => array( "-- note\nSELECT option_value FROM wp_7_options $where" ),
			'backticks'                     => array( "SELECT `option_value` FROM `wp_7_options` $where" ),
			'derived table'                 => array( "SELECT option_value FROM (SELECT option_name, option_value FROM wp_7_options) t $where" ),
			'union'                         => array( "(SELECT option_value FROM wp_7_options $where) UNION (SELECT option_value FROM wp_7_options $where)" ),
			'common table expression'       => array( "WITH t AS (SELECT option_name, option_value FROM wp_7_options) SELECT option_value FROM t $where" ),
			'information_schema.tables'     => array( "SELECT DATABASE() FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'wp_7_options'" ),
			'INFORMATION_SCHEMA.COLUMNS'    => array( "SELECT DATABASE() FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'wp_7_options' AND TABLE_SCHEMA = DATABASE() LIMIT 1" ),
			'information_schema.statistics' => array( "select database() from information_schema.statistics where table_schema = database() and table_name = 'wp_7_options' limit 1" ),
		);
	}

	/**
	 * Each read form runs in blog 7's partition.
	 *
	 * @dataProvider data_location_queries
	 *
	 * @param string $query Query.
	 */
	public function test_read_runs_in_the_partition( string $query ): void {
		$this->assertSame( Env::database( Env::BLOG ), $this->db->get_var( $query ), $this->db->last_error );
	}

	/**
	 * SHOW and DESCRIBE forms, with the fewest rows each returns in blog 7's partition.
	 * In the global database each returns no rows or fails.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function data_schema_queries(): array {
		return array(
			'show tables like'        => array( "SHOW TABLES LIKE 'wp_7_options'", 1 ),
			'show tables like prefix' => array( "SHOW TABLES LIKE 'wp\\_7\\_%'", 2 ),
			'show table status like'  => array( "SHOW TABLE STATUS LIKE 'wp_7_options'", 1 ),
			'show table status where' => array( "SHOW TABLE STATUS WHERE Name = 'wp_7_options'", 1 ),
			'show full columns'       => array( 'SHOW FULL COLUMNS FROM `wp_7_options`', 4 ),
			'show index'              => array( 'SHOW INDEX FROM wp_7_options', 2 ),
			'show create table'       => array( 'SHOW CREATE TABLE wp_7_options', 1 ),
			'describe'                => array( 'DESCRIBE wp_7_options', 4 ),
			'describe backticks'      => array( 'DESCRIBE `wp_7_options`', 4 ),
		);
	}

	/**
	 * Each schema form runs in blog 7's partition.
	 *
	 * @dataProvider data_schema_queries
	 *
	 * @param string $query    Query.
	 * @param int    $min_rows Fewest rows expected.
	 */
	public function test_schema_query_runs_in_the_partition( string $query, int $min_rows ): void {
		$rows = $this->db->get_results( $query );

		$this->assertSame( '', $this->db->last_error );
		$this->assertGreaterThanOrEqual( $min_rows, count( $rows ) );
	}

	/**
	 * Table changes and every write form run in blog 7's partition.
	 */
	public function test_ddl_and_writes_run_in_the_partition(): void {
		$database = Env::database( Env::BLOG );
		$steps    = array(
			'CREATE TABLE IF NOT EXISTS `wp_7_scratch` (id int NOT NULL AUTO_INCREMENT PRIMARY KEY, k int NOT NULL DEFAULT 0, v varchar(20) NOT NULL DEFAULT \'\')',
			'ALTER TABLE `wp_7_scratch` ADD COLUMN w int NOT NULL DEFAULT 0',
			"INSERT LOW_PRIORITY IGNORE INTO wp_7_scratch (k, v) VALUES (1, 'a'), (1, 'b'), (2, 'c')",
			"INSERT wp_7_scratch (k, v) VALUES (3, 'd')",
			"REPLACE INTO wp_7_scratch (id, k, v) VALUES (1, 1, 'a2')",
			'UPDATE LOW_PRIORITY IGNORE wp_7_scratch SET w = 1 WHERE k = 1',
			'DELETE p1 FROM wp_7_scratch p1 INNER JOIN wp_7_scratch p2 WHERE p1.id > p2.id AND p1.k = p2.k',
			'DELETE a, b FROM wp_7_scratch a, wp_7_scratch b WHERE a.id = b.id AND a.k = 3',
			'DELETE LOW_PRIORITY QUICK IGNORE FROM wp_7_scratch WHERE k = 2',
			'OPTIMIZE TABLE wp_7_scratch',
		);

		foreach ( $steps as $step ) {
			$this->assertNotFalse( $this->db->query( $step ), $step . ': ' . $this->db->last_error );
		}

		$this->assertSame( array( array( 'id' => '1' ) ), Monitor::rows( "SELECT id FROM `$database`.wp_7_scratch" ), 'The rows each write left.' );

		$this->assertNotFalse( $this->db->query( 'LOCK TABLES `wp_7_scratch` WRITE' ), $this->db->last_error );
		mysqli_query( $this->db->dbh, 'UNLOCK TABLES' );

		foreach ( array( 'TRUNCATE TABLE `wp_7_scratch`', 'TRUNCATE wp_7_scratch', 'DROP TABLE IF EXISTS `wp_7_scratch`' ) as $step ) {
			$this->assertNotFalse( $this->db->query( $step ), $step . ': ' . $this->db->last_error );
		}

		$this->assertSame( array(), Monitor::rows( "SHOW TABLES FROM `$database` LIKE 'wp\\_7\\_scratch'" ) );
		$this->assertSame( array(), Monitor::rows( 'SHOW TABLES FROM `' . Env::PREFIX . "global` LIKE 'wp\\_7\\_%'" ) );
	}

	/**
	 * Global tables and queries without a table run in the global database.
	 */
	public function test_global_queries_run_in_the_global_database(): void {
		$global = Env::PREFIX . 'global';

		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
		$this->assertSame( $global, $this->location( 1 ), 'Main site tables stay global without a home database.' );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_blogs' ) );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_bp_activity' ) );
		$this->assertContains( 'wp_users', $this->db->get_col( 'SHOW TABLES' ) );
		$this->assertSame( $global, $this->db->get_var( 'SELECT DATABASE()' ) );
		$this->assertSame( '1', $this->db->get_var( 'SELECT 1' ) );
		$this->assertNotFalse( $this->db->query( 'SET @shardb_test = 1' ) );
		$this->assertSame( '1', $this->db->get_var( "SELECT GET_LOCK('shardb_test', 0)" ) );
		$this->assertSame( '1', $this->db->get_var( "SELECT RELEASE_LOCK('shardb_test')" ) );
	}

	/**
	 * FOUND_ROWS() reads the count of the previous query's connection.
	 */
	public function test_found_rows_uses_the_previous_connection(): void {
		$this->assertCount( 1, $this->db->get_results( "SELECT SQL_CALC_FOUND_ROWS ID FROM wp_7_posts WHERE post_status = 'seed' LIMIT 1" ) );

		$this->assertSame( (string) Provision::SEED_POSTS, $this->db->get_var( 'SELECT FOUND_ROWS()' ) );
	}

	/**
	 * LAST_INSERT_ID() and ROW_COUNT() read the previous query's connection.
	 */
	public function test_last_insert_id_and_row_count_use_the_previous_connection(): void {
		$this->db->query( "INSERT INTO wp_7_options (option_name, option_value) VALUES ('shardb_test_a', 'x')" );
		$id = $this->db->insert_id;

		$this->assertGreaterThan( 0, $id );
		$this->assertSame( (string) $id, $this->db->get_var( 'SELECT LAST_INSERT_ID()' ) );

		$this->db->query( "UPDATE wp_7_options SET option_value = 'y' WHERE option_name = 'shardb_test_a'" );
		$this->assertSame( '1', $this->db->get_var( 'SELECT ROW_COUNT()' ) );
	}

	/**
	 * A VIP blog's tables are read from the VIP database it is assigned to.
	 */
	public function test_vip_blog_reads_its_vip_database(): void {
		add_vip_blog( Provision::VIP_BLOG, 'vip1' );
		$this->fresh_db();

		$this->assertSame( Env::PREFIX . 'vip1', $this->location( Provision::VIP_BLOG ) );
		$this->assertSame( Env::database( Env::BLOG ), $this->location( Env::BLOG ) );
	}

	/**
	 * A table mapped with add_db_table() is read from its database.
	 */
	public function test_mapped_table_reads_its_database(): void {
		add_db_table( Provision::MAPPED_TABLE, 'vip2' );
		$this->fresh_db();

		$this->assertSame( Env::PREFIX . 'vip2', $this->db->get_var( 'SELECT note FROM ' . Provision::MAPPED_TABLE ) );
	}

	/**
	 * A table mapped to a database no server is configured for stays in the global database.
	 */
	public function test_table_mapped_to_an_unknown_database_stays_global(): void {
		add_db_table( 'wp_users', 'nowhere' );
		$this->fresh_db();

		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
		$this->assertSame( array( 'global_r' ), array_keys( $this->db->dbhs ) );
	}
}
