<?php
/**
 * Contract C3: a connection that cannot be opened stops the request.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;
use WP_Error;

/**
 * Points servers at a closed port or a missing database and checks how the request ends.
 */
final class ConnectFailureTest extends IntegrationTestCase {

	/**
	 * A TCP address that refuses connections at once.
	 */
	private const REFUSING_HOST = '127.0.0.1:1';

	/**
	 * Longest a failed connect may take. Any retry with a sleep exceeds it.
	 */
	private const MAX_SECONDS = 1.0;

	/**
	 * A failed global connect ends the request through dead_db() and prints nothing.
	 */
	public function test_failed_connect_stops_the_request_quietly(): void {
		Env::set_servers(
			'global',
			0,
			array(
				array(
					'host'  => self::REFUSING_HOST,
					'lhost' => self::REFUSING_HOST,
				),
			)
		);
		$this->fresh_db();
		$this->expectOutputString( '' );

		// An earlier result that must not be readable after the failure.
		$this->assertSame( Env::database( Env::BLOG ), $this->location( Env::BLOG ) );
		$this->assertNotEmpty( $this->db->last_result );

		$start   = hrtime( true );
		$died    = $this->catch_wp_die(
			function () {
				$this->db->query( 'SELECT user_login FROM wp_users /* shardb-marker */' );
			}
		);
		$seconds = ( hrtime( true ) - $start ) / 1e9;

		$this->assertNotNull( $died, 'dead_db() ends the request.' );
		$this->assertLessThan( self::MAX_SECONDS, $seconds, 'No sleep or retry loop.' );
		$this->assertEmpty( $this->db->last_result, 'flush() ran.' );

		$this->assertInstanceOf( WP_Error::class, $this->db->error );
		$this->assertSame( 'db_connect_fail', $this->db->error->get_error_code() );
		$message = $this->db->error->get_error_message();
		foreach ( array( '127.0.0.1', 'wp_users', 'shardb-marker', 'user_login' ) as $detail ) {
			$this->assertStringNotContainsString( $detail, $message );
		}

		$log = $this->error_log_contents();
		foreach ( array( '127.0.0.1', '2002', 'global', 'wp_users' ) as $detail ) {
			$this->assertStringContainsString( $detail, $log, 'error_log() holds the details.' );
		}
	}

	/**
	 * A read pool where no server answers is tried once per server, with no waits.
	 */
	public function test_each_server_is_tried_once_without_waiting(): void {
		Env::set_servers(
			Env::DATASET,
			Env::partition( Env::BLOG ),
			array(
				array(
					'host'  => '127.0.0.1:1',
					'lhost' => '127.0.0.1:1',
				),
				array(
					'host'  => '127.0.0.1:2',
					'lhost' => '127.0.0.1:2',
				),
			)
		);
		$this->fresh_db();
		$this->expectOutputString( '' );

		$start = hrtime( true );
		$died  = $this->catch_wp_die(
			function () {
				$this->location( Env::BLOG );
			}
		);

		$this->assertNotNull( $died );
		$this->assertLessThan( self::MAX_SECONDS, ( hrtime( true ) - $start ) / 1e9 );
	}

	/**
	 * A socket path with no server behind it ends the request through dead_db().
	 */
	public function test_wrong_socket_stops_the_request(): void {
		$host = 'localhost:/nonexistent/mysqld.sock';
		Env::set_servers(
			'global',
			0,
			array(
				array(
					'host'  => $host,
					'lhost' => $host,
				),
			)
		);
		$this->fresh_db();
		$this->expectOutputString( '' );

		$died = $this->catch_wp_die(
			function () {
				$this->db->query( 'SELECT user_login FROM wp_users' );
			}
		);

		$this->assertNotNull( $died );
		$this->assertSame( 'db_connect_fail', $this->db->error->get_error_code() );
		$this->assertStringContainsString( '/nonexistent/mysqld.sock', $this->error_log_contents() );
	}

	/**
	 * A server that has no free connection slot ends the request through dead_db().
	 */
	public function test_full_server_stops_the_request(): void {
		$filled = Monitor::fill_connections();
		$this->expectOutputString( '' );

		try {
			$died = $this->catch_wp_die(
				function () {
					$this->location( Env::BLOG );
				}
			);
		} finally {
			Monitor::free_connections( $filled );
		}

		$this->assertNotNull( $died );
		$this->assertSame( 'db_connect_fail', $this->db->error->get_error_code() );
		$this->assertStringContainsString( '1040', $this->error_log_contents() );
	}

	/**
	 * A partition with no server in the config ends the request and says so in the log.
	 */
	public function test_partition_without_a_server_stops_the_request(): void {
		$GLOBALS['db_servers'][ Env::DATASET ][ Env::partition( Env::BLOG ) ] = array();
		$this->fresh_db();
		$this->expectOutputString( '' );

		$died = $this->catch_wp_die(
			function () {
				$this->location( Env::BLOG );
			}
		);

		$this->assertNotNull( $died );
		$this->assertSame( 'db_connect_fail', $this->db->error->get_error_code() );
		$this->assertStringContainsString( 'SharDB has no server for ' . Env::DATASET . '_' . Env::partition( Env::BLOG ) . '_r', $this->error_log_contents() );
		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ), 'Other partitions still work.' );
	}

	/**
	 * A failed database select on a new connection ends the request and leaves other connections usable.
	 */
	public function test_failed_select_db_stops_the_request(): void {
		Env::set_servers( Env::DATASET, Env::partition( Env::BLOG ), array( array( 'name' => Env::PREFIX . 'missing' ) ) );
		$this->fresh_db();
		$this->expectOutputString( '' );

		$died = $this->catch_wp_die(
			function () {
				$this->location( Env::BLOG );
			}
		);

		$this->assertNotNull( $died );
		$this->assertInstanceOf( WP_Error::class, $this->db->error );
		$this->assertSame( 'db_connect_fail', $this->db->error->get_error_code() );
		$this->assertStringContainsString( Env::PREFIX . 'missing', $this->error_log_contents() );

		$this->assertTrue( $this->db->ready );
		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
	}
}
