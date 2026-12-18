<?php
/**
 * Queries core runs inside wpdb::query(), and the query filter around them.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;
use HappyPrime\SharDB\Tests\Support\WpDieException;

/**
 * Sends non-ASCII text, which makes core check the table's charset with queries of its own.
 *
 * Each test starts on a fresh instance, so core has no cached table charset and the check
 * queries the server.
 */
final class NestedQueryTest extends IntegrationTestCase {

	/**
	 * A partition table with a utf8mb3 column.
	 */
	private const MB3_TABLE = 'wp_7_mb3';

	/**
	 * A partition table with a latin2 column. Core checks text for it with SELECT CONVERT(),
	 * which names no table and so runs on the global connection.
	 */
	private const LATIN2_TABLE = 'wp_7_latin2';

	/**
	 * Creates the utf8mb3 table.
	 */
	protected function set_up(): void {
		parent::set_up();
		Monitor::exec( 'CREATE TABLE IF NOT EXISTS `' . Env::database( Env::BLOG ) . '`.`' . self::MB3_TABLE . '` (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, v varchar(50) NOT NULL DEFAULT \'\') DEFAULT CHARSET=utf8mb3' );
		Monitor::exec( 'CREATE TABLE IF NOT EXISTS `' . Env::database( Env::BLOG ) . '`.`' . self::LATIN2_TABLE . '` (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, v varchar(50) NOT NULL DEFAULT \'\') DEFAULT CHARSET=latin2' );
	}

	/**
	 * Drops the utf8mb3 table and removes rows a test added.
	 */
	protected function tear_down(): void {
		$database = Env::database( Env::BLOG );
		Monitor::exec( "DROP TABLE IF EXISTS `$database`.`" . self::MB3_TABLE . '`' );
		Monitor::exec( "DROP TABLE IF EXISTS `$database`.`" . self::LATIN2_TABLE . '`' );
		Monitor::exec( "DELETE FROM `$database`.wp_7_options WHERE option_name LIKE 'shardb\\_test\\_%'" );
		parent::tear_down();
	}

	/**
	 * Returns the partition handle name of blog 7, without the mode.
	 */
	private function part(): string {
		return Env::DATASET . '_' . Env::partition( Env::BLOG );
	}

	/**
	 * Text that fits utf8mb3 goes into a utf8mb3 column; an emoji is refused as core refuses it.
	 */
	public function test_insert_into_a_utf8mb3_column(): void {
		$this->assertSame( 1, $this->db->insert( self::MB3_TABLE, array( 'v' => "caf\u{e9}" ) ), $this->db->last_error );

		$this->db->suppress_errors( true );
		$this->assertFalse( $this->db->insert( self::MB3_TABLE, array( 'v' => "rocket \u{1F680}" ) ) );
		$this->assertStringContainsString( 'Processing the value for the following field failed: v', $this->db->last_error );

		$this->assertSame( array( array( 'v' => "caf\u{e9}" ) ), $this->root_rows( 'SELECT v FROM `%s`.`' . self::MB3_TABLE . '`' ) );
		$this->assertSame( Env::database( Env::BLOG ), $this->location( Env::BLOG ), 'Later queries still work.' );
	}

	/**
	 * A raw read with non-ASCII text, as the first query on a partition, runs on the read handle and opens nothing else.
	 */
	public function test_raw_read_with_non_ascii_text_on_a_fresh_partition(): void {
		$before = Monitor::status();

		$this->assertSame( 1, $this->db->query( "SELECT option_value FROM wp_7_options WHERE option_name = 'shardb_location' AND option_value <> 'caf\u{e9}'" ), $this->db->last_error );

		$this->assertSame( Env::database( Env::BLOG ), $this->db->last_result[0]->option_value );
		$this->assertSame( 1, Monitor::delta( $before )['Connections'] );
		$this->assertSame( array( $this->part() . '_r' ), array_keys( $this->db->dbhs ), 'The charset check opens no write handle.' );
		$this->assertSame( $this->db->dbhs[ $this->part() . '_r' ], $this->db->dbh );
		$this->assertTrue( $this->db->is_resource( $this->db->dbh ), 'No handle is closed under the query.' );
	}

	/**
	 * A read through get_var() with non-ASCII text checks the column charset without marking the partition written.
	 */
	public function test_non_ascii_read_keeps_reads_off_the_primary(): void {
		$location = $this->db->get_var( "SELECT option_value FROM wp_7_options WHERE option_name = 'shardb_location' AND option_value <> 'caf\u{e9}'" );

		$this->assertSame( Env::database( Env::BLOG ), $location, $this->db->last_error );
		$this->assertSame( array( $this->part() . '_r' ), array_keys( $this->db->dbhs ) );
		$this->assertSame( array(), $this->db->written_servers );
	}

	/**
	 * A raw write with non-ASCII text, as the first query on a partition, writes once on the write handle.
	 */
	public function test_raw_write_with_non_ascii_text_on_a_fresh_partition(): void {
		$value = "\u{1F600} na\u{ef}ve";

		$this->assertSame( 1, $this->db->query( "INSERT INTO wp_7_options (option_name, option_value) VALUES ('shardb_test_raw', '$value')" ), $this->db->last_error );

		$this->assertGreaterThan( 0, $this->db->insert_id );
		$this->assertSame( array( array( 'option_value' => $value ) ), $this->root_rows( "SELECT option_value FROM `%s`.wp_7_options WHERE option_name = 'shardb_test_raw'" ) );
		$this->assertSame( $this->db->dbhs[ $this->part() . '_w' ], $this->db->dbh );
		$this->assertTrue( $this->db->is_resource( $this->db->dbh ) );
	}

	/**
	 * A query callback runs once for a query whose charset check sends queries of its own.
	 */
	public function test_query_callback_runs_once_per_query(): void {
		$seen = array();
		add_filter(
			'query',
			static function ( $query ) use ( &$seen ) {
				$seen[] = $query;
				return $query;
			}
		);

		// Through query(), core's charset check runs inside wpdb::query().
		$query = "SELECT option_value FROM wp_7_options WHERE option_name = 'shardb_location' AND option_value <> 'caf\u{e9}'";
		$this->assertSame( 1, $this->db->query( $query ) );
		$this->db->query( 'SELECT 1' );

		$this->assertSame( array( $query, 'SELECT 1' ), $seen );
		$this->assertTrue( has_filter( 'query' ), 'The callback is still attached.' );
	}

	/**
	 * A query filter that returns an empty string makes query() return false.
	 */
	public function test_empty_filtered_query_returns_false(): void {
		add_filter( 'query', '__return_empty_string' );

		$this->assertFalse( $this->db->query( 'SELECT 1' ) );
		$this->assertSame( array(), $this->db->dbhs, 'Nothing is routed or opened.' );
	}

	/**
	 * A literal % from prepare() survives in a query that core's charset check inspects.
	 */
	public function test_prepared_percent_survives_the_charset_check(): void {
		$value = "50% off caf\u{e9} \u{1F600}";

		$this->assertSame(
			1,
			$this->db->query( $this->db->prepare( "INSERT INTO wp_7_options (option_name, option_value) VALUES ('shardb_test_pct', %s)", $value ) ),
			$this->db->last_error
		);
		$this->assertSame( array( array( 'option_value' => $value ) ), $this->root_rows( "SELECT option_value FROM `%s`.wp_7_options WHERE option_name = 'shardb_test_pct'" ) );

		$read = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM wp_7_options WHERE option_name LIKE 'shardb\\_test\\_pc%%' AND option_value <> %s", "caf\u{e9}" ) );
		$this->assertSame( $value, $read, $this->db->last_error );
	}

	/**
	 * A prepared write to a latin2 table runs on the partition after core's check runs on the global connection.
	 *
	 * The check's own query holds the escaped % from prepare(), which only the query filter turns back.
	 */
	public function test_latin2_write_after_a_check_on_another_connection(): void {
		$value = "50% caf\u{e9}";

		$this->assertSame(
			1,
			$this->db->query( $this->db->prepare( 'INSERT INTO ' . self::LATIN2_TABLE . ' (v) VALUES (%s)', $value ) ),
			$this->db->last_error
		);

		$this->assertArrayHasKey( 'global_r', $this->db->dbhs, 'The check ran on the global connection.' );
		$this->assertSame( $this->db->dbhs[ $this->part() . '_w' ], $this->db->dbh, 'The write ran on the partition.' );
		$this->assertSame( array( array( 'v' => $value ) ), $this->root_rows( 'SELECT v FROM `%s`.`' . self::LATIN2_TABLE . '`' ) );
	}

	/**
	 * The filter list is whole after a query that fails and after one that stops the request.
	 */
	public function test_filter_list_survives_a_failed_and_a_stopped_query(): void {
		$callback = static function ( $query ) {
			return $query;
		};
		add_filter( 'query', $callback );

		$this->db->suppress_errors( true );
		$this->assertFalse( $this->db->query( 'SELECT * FROM wp_7_missing' ) );
		$this->assertSame( 10, has_filter( 'query', $callback ), 'After a failed query.' );

		// The connection drops and cannot be replaced: core's retry inside wpdb::query() stops the request.
		Monitor::lock_app_user( true );
		Monitor::kill_app_connections();
		$died = $this->catch_wp_die(
			function () {
				$this->location( Env::BLOG );
			}
		);

		$this->assertInstanceOf( WpDieException::class, $died );
		$this->assertSame( 10, has_filter( 'query', $callback ), 'After a stopped request.' );
	}

	/**
	 * Runs a query as root with %s replaced by blog 7's database and returns its rows.
	 *
	 * @param string $sql Query.
	 * @return list<array<string, string|null>>
	 */
	private function root_rows( string $sql ): array {
		Monitor::exec( 'SET NAMES utf8mb4' );

		return Monitor::rows( sprintf( $sql, Env::database( Env::BLOG ) ) );
	}
}
