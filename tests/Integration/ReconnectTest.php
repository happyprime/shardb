<?php
/**
 * Contract C4: a dropped connection is replaced.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;

/**
 * Kills or closes SharDB's connections between queries and checks the next query.
 */
final class ReconnectTest extends IntegrationTestCase {

	/**
	 * Longest a reconnect may take. Core's own check_connection() sleeps a second per try.
	 */
	private const MAX_SECONDS = 1.0;

	/**
	 * A query after the server killed the connection runs on a new connection.
	 */
	public function test_killed_partition_connection_is_replaced(): void {
		$this->assertSame( Env::database( Env::BLOG ), $this->location( Env::BLOG ) );
		$this->assertSame( 1, Monitor::kill_app_connections() );

		$before = Monitor::status();
		$start  = hrtime( true );

		$this->assertSame( Env::database( Env::BLOG ), $this->location( Env::BLOG ) );
		$this->assertLessThan( self::MAX_SECONDS, ( hrtime( true ) - $start ) / 1e9 );
		$this->assertSame( 1, Monitor::delta( $before )['Connections'] );
		$this->assertSame( '', $this->db->last_error );
	}

	/**
	 * A killed global connection is replaced too.
	 */
	public function test_killed_global_connection_is_replaced(): void {
		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
		Monitor::kill_app_connections();

		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
	}

	/**
	 * A write after the connection was killed is sent once on a new connection.
	 */
	public function test_killed_connection_before_a_write_is_replaced(): void {
		$table = 'wp_' . Env::BLOG . '_options';
		$this->location( Env::BLOG );
		Monitor::kill_app_connections();

		$this->assertSame( 1, $this->db->query( "INSERT INTO $table (option_name, option_value) VALUES ('shardb_reconnect', 'x')" ) );
		$this->assertSame( '1', $this->db->get_var( "SELECT COUNT(*) FROM $table WHERE option_name = 'shardb_reconnect'" ) );

		$this->db->query( "DELETE FROM $table WHERE option_name = 'shardb_reconnect'" );
	}

	/**
	 * A handle closed on the client side is replaced.
	 */
	public function test_closed_handle_is_replaced(): void {
		$this->location( Env::BLOG );
		mysqli_close( $this->db->dbh );

		$this->assertSame( Env::database( Env::BLOG ), $this->location( Env::BLOG ) );
	}

	/**
	 * The check_connection() that core's query() calls after error 2006 reconnects without sleeping.
	 */
	public function test_check_connection_reconnects_the_current_handle(): void {
		$this->location( Env::BLOG );
		Monitor::kill_app_connections();

		$start = hrtime( true );
		$this->assertTrue( $this->db->check_connection( false ) );
		$this->assertLessThan( self::MAX_SECONDS, ( hrtime( true ) - $start ) / 1e9 );

		$this->assertInstanceOf( \mysqli::class, $this->db->dbh );
		$this->assertSame( Env::database( Env::BLOG ), mysqli_query( $this->db->dbh, 'SELECT DATABASE()' )->fetch_row()[0] );
	}

	/**
	 * Both call shapes of db_connect() are safe on a fresh instance.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function data_db_connect_arguments(): array {
		return array(
			'core: false' => array( false ),
			'core: true'  => array( true ),
			'empty query' => array( '' ),
			'query'       => array( 'SELECT * FROM wp_users' ),
		);
	}

	/**
	 * A db_connect() call takes core's boolean or SharDB's query string without errors or output.
	 *
	 * @dataProvider data_db_connect_arguments
	 *
	 * @param mixed $argument Argument.
	 */
	public function test_db_connect_call_shapes_are_safe( $argument ): void {
		$this->expectOutputString( '' );

		$this->db->db_connect( $argument );

		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
	}

	/**
	 * When the replacement connection cannot be opened, the request stops as in C3.
	 */
	public function test_failed_reconnect_stops_the_request(): void {
		$this->location( Env::BLOG );
		Monitor::lock_app_user( true );
		Monitor::kill_app_connections();
		$this->expectOutputString( '' );

		$start = hrtime( true );
		$died  = $this->catch_wp_die(
			function () {
				$this->location( Env::BLOG );
			}
		);

		$this->assertNotNull( $died );
		$this->assertLessThan( self::MAX_SECONDS, ( hrtime( true ) - $start ) / 1e9 );
		$this->assertInstanceOf( \WP_Error::class, $this->db->error );
		$this->assertSame( 'db_connect_fail', $this->db->error->get_error_code() );
	}
}
