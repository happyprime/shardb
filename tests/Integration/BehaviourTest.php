<?php
/**
 * Contract C7: small behaviours.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;
use HappyPrime\SharDB\Tests\Support\Provision;

/**
 * Checks server info, FOUND_ROWS(), insert IDs, the query filter, the connection limit, and read pools.
 */
final class BehaviourTest extends IntegrationTestCase {

	/**
	 * One blog per partition of the 16-partition layout, in partition order.
	 */
	private const BLOG_PER_PARTITION = array( 27, 6, 51, 21, 9, 91, 11, 17, 7, 15, 4, 22, 2, 10, 3, 44 );

	/**
	 * Removes rows a test added.
	 */
	protected function tear_down(): void {
		$database = Env::database( Env::BLOG );
		Monitor::exec( "DELETE FROM `$database`.wp_7_posts WHERE post_status <> 'seed'" );
		Monitor::exec( "DELETE FROM `$database`.wp_7_options WHERE option_name LIKE 'shardb\\_test\\_%'" );
		parent::tear_down();
	}

	/**
	 * The server info and version are available before any query.
	 */
	public function test_server_info_before_any_query(): void {
		$this->assertSame( Monitor::server_info(), $this->db->db_server_info() );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+(\.\d+)?$/', (string) $this->db->db_version() );
	}

	/**
	 * FOUND_ROWS() gives the SQL_CALC_FOUND_ROWS count, then never a stale one.
	 */
	public function test_found_rows_is_never_stale(): void {
		$this->db->get_results( "SELECT SQL_CALC_FOUND_ROWS ID FROM wp_7_posts WHERE post_status = 'seed' LIMIT 2" );
		$this->assertSame( (string) Provision::SEED_POSTS, $this->db->get_var( 'SELECT FOUND_ROWS()' ) );

		$this->db->get_results( 'SELECT user_login FROM wp_users' );
		$this->assertSame( '1', $this->db->get_var( 'SELECT FOUND_ROWS()' ), 'After a global query.' );

		$this->db->get_results( "SELECT SQL_CALC_FOUND_ROWS ID FROM wp_7_posts WHERE post_status = 'seed' LIMIT 2" );
		$this->db->get_results( "SELECT ID FROM wp_7_posts WHERE post_status = 'seed' LIMIT 3" );
		$this->assertSame( '3', $this->db->get_var( 'SELECT FOUND_ROWS()' ), 'After a query on the same partition.' );
	}

	/**
	 * The insert ID and affected row count describe the last write on a partition table.
	 */
	public function test_insert_id_and_rows_affected(): void {
		$table = 'wp_' . Env::BLOG . '_posts';

		$this->db->insert(
			$table,
			array(
				'post_title'   => 'a',
				'post_content' => '',
				'post_status'  => 'test',
			)
		);
		$id = Monitor::value( 'SELECT MAX(ID) FROM `' . Env::database( Env::BLOG ) . "`.`$table`" );
		$this->assertSame( (int) $id, $this->db->insert_id );
		$this->assertSame( 1, $this->db->rows_affected );

		$this->assertSame( 1, $this->db->update( $table, array( 'post_title' => 'b' ), array( 'ID' => $this->db->insert_id ) ) );
		$this->assertSame( 1, $this->db->rows_affected );

		$this->assertSame( 0, $this->db->update( $table, array( 'post_title' => 'b' ), array( 'ID' => $this->db->insert_id ) ), 'Nothing changed.' );

		$this->assertSame( 1, $this->db->delete( $table, array( 'ID' => (int) $id ) ) );
	}

	/**
	 * The query filter runs once, before the query is routed.
	 */
	public function test_query_filter_runs_once_before_routing(): void {
		$calls = 0;
		add_filter(
			'query',
			static function ( $query ) use ( &$calls ) {
				++$calls;
				return str_replace( 'shardb_placeholder', 'wp_7_options', $query );
			}
		);

		$location = $this->db->get_var( "SELECT option_value FROM shardb_placeholder WHERE option_name = 'shardb_location'" );

		$this->assertSame( Env::database( Env::BLOG ), $location, $this->db->last_error );
		$this->assertSame( 1, $calls );
	}

	/**
	 * Past max_connections the least recently used handle closes, and reopens on its next use.
	 */
	public function test_connection_limit_closes_the_least_recently_used(): void {
		$this->assertSame( 10, $this->db->max_connections );
		$blogs = self::BLOG_PER_PARTITION;

		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( Env::database( $blogs[ $i ] ), $this->location( $blogs[ $i ] ) );
		}
		$this->assertSame( 10, $this->open_handle_count() );

		// Touch the oldest, then open an eleventh: the second-oldest is the one to close.
		$this->location( $blogs[0] );
		$this->assertSame( Env::database( $blogs[10] ), $this->location( $blogs[10] ) );
		$this->assertLessThanOrEqual( 10, $this->open_handle_count() );

		$before = Monitor::status();
		$this->assertSame( Env::database( $blogs[10] ), $this->location( $blogs[10] ), 'The current handle stays open.' );
		$this->assertSame( Env::database( $blogs[0] ), $this->location( $blogs[0] ), 'The touched handle stays open.' );
		$this->assertSame( 0, Monitor::delta( $before )['Connections'] );

		$this->assertSame( Env::database( $blogs[1] ), $this->location( $blogs[1] ), 'The closed handle reopens.' );
		$this->assertSame( 1, Monitor::delta( $before )['Connections'] );
		$this->assertLessThanOrEqual( 10, $this->open_handle_count() );
	}

	/**
	 * With no handle touched again, the first one opened is the least recently used and closes.
	 *
	 * Its name sits at index 0 of the list of open connections.
	 */
	public function test_connection_limit_closes_the_first_handle(): void {
		$blogs = self::BLOG_PER_PARTITION;
		$first = Env::DATASET . '_' . Env::partition( $blogs[0] ) . '_r';

		for ( $i = 0; $i <= 10; $i++ ) {
			$this->assertSame( Env::database( $blogs[ $i ] ), $this->location( $blogs[ $i ] ) );
		}

		$this->assertSame( 10, $this->open_handle_count() );
		$this->assertArrayNotHasKey( $first, $this->db->dbhs );

		$before = Monitor::status();
		$this->assertSame( Env::database( $blogs[0] ), $this->location( $blogs[0] ), 'The closed handle reopens.' );
		$this->assertSame( 1, Monitor::delta( $before )['Connections'] );
		$this->assertSame( 10, $this->open_handle_count() );
	}

	/**
	 * Returns how many distinct open mysqli handles the instance holds.
	 *
	 * Read and write names of one partition may share a handle. The server's process list is no
	 * help here: it drops a closed connection a moment after the client closes it.
	 */
	private function open_handle_count(): int {
		$open = array();
		foreach ( (array) $this->db->dbhs as $handle ) {
			if ( ! $handle instanceof \mysqli ) {
				continue;
			}
			try {
				// Reading a property of a closed handle throws.
				$open[ spl_object_id( $handle ) ] = $handle->thread_id;
			} catch ( \Error $e ) {
				continue;
			}
		}

		return count( $open );
	}

	/**
	 * Gives blog 7's partition a write-only primary and a read-only replica.
	 */
	private function use_read_pool(): void {
		Env::set_servers(
			Env::DATASET,
			Env::partition( Env::BLOG ),
			array(
				array(
					'read'  => 0,
					'write' => 1,
				),
				array(
					'read'     => 1,
					'write'    => 0,
					'user'     => Env::READ_USER,
					'password' => Env::READ_USER,
				),
			)
		);
		$this->fresh_db();
	}

	/**
	 * Returns the user of the connection that reads blog 7's partition.
	 */
	private function reader(): string {
		return (string) $this->db->get_var( 'SELECT SUBSTRING_INDEX(CURRENT_USER(), \'@\', 1) FROM wp_7_options LIMIT 1' );
	}

	/**
	 * Reads go to the replica until the partition is written, then to the primary.
	 */
	public function test_reads_follow_a_write_to_the_primary(): void {
		$this->use_read_pool();

		$this->assertSame( Env::READ_USER, $this->reader() );

		$this->assertSame( 1, $this->db->query( "INSERT INTO wp_7_options (option_name, option_value) VALUES ('shardb_test_w', 'x')" ), $this->db->last_error );
		$this->assertSame( Env::APP_USER, $this->reader() );
	}

	/**
	 * After send_reads_to_masters(), every read goes to the primary.
	 */
	public function test_send_reads_to_masters(): void {
		$this->use_read_pool();
		$this->db->send_reads_to_masters();

		$this->assertSame( Env::APP_USER, $this->reader() );
	}

	/**
	 * Hosts for the single-server case: no local host, and a local host equal to the host.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public static function data_single_server(): array {
		return array(
			'empty lhost'     => array( false ),
			'lhost from host' => array( true ),
		);
	}

	/**
	 * A single server is tried once, with no TCP probe before the connect.
	 *
	 * The probe would open and close a TCP connection, which the server counts in Connections.
	 *
	 * @dataProvider data_single_server
	 *
	 * @param bool $lhost_is_host Whether lhost repeats host.
	 */
	public function test_single_server_connects_once_without_a_probe( bool $lhost_is_host ): void {
		list( $host, $port ) = Env::tcp_address();
		Env::set_servers(
			'global',
			0,
			array(
				array(
					'host'  => "$host:$port",
					'lhost' => $lhost_is_host ? "$host:$port" : '',
				),
			)
		);
		$this->fresh_db();
		$before = Monitor::status();

		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );

		$delta = Monitor::delta( $before );
		$this->assertSame( 1, $delta['Connections'] );
		$this->assertSame( 0, $delta['Aborted_connects'] );
	}
}
