<?php
/**
 * Contract C3 when the drop-in runs without WordPress's functions.php.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;

/**
 * Boots without functions.php, so dead_db() does not exist.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class OutsideWordPressTest extends IntegrationTestCase {

	protected const SKIP_CORE_FILES = array( 'functions.php' );

	/**
	 * A failed connect makes query() return false with an error and no result.
	 *
	 * The host is a socket path because core's parse_db_host() needs functions.php to read a port.
	 */
	public function test_failed_connect_returns_false(): void {
		$this->assertFalse( function_exists( 'dead_db' ) );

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

		$this->assertFalse( $this->db->query( 'SELECT user_login FROM wp_users' ) );
		$this->assertNotSame( '', (string) $this->db->last_error );
		$this->assertEmpty( $this->db->last_result );
	}

	/**
	 * Points the global dataset at the server's socket, with a database name.
	 *
	 * @param string $name Database name.
	 */
	private function use_socket( string $name ): void {
		$socket = Env::socket();
		if ( null === $socket ) {
			$this->markTestSkipped( 'Set SHARDB_TEST_SOCKET to a reachable server socket.' );
		}

		Env::set_servers(
			'global',
			0,
			array(
				array(
					'host'  => "localhost:$socket",
					'lhost' => "localhost:$socket",
					'name'  => $name,
				),
			)
		);
		$this->fresh_db();
	}

	/**
	 * A missing database makes query() return false, and the instance stays ready.
	 */
	public function test_missing_database_returns_false(): void {
		$this->use_socket( Env::PREFIX . 'missing' );
		$this->expectOutputString( '' );

		$this->assertFalse( $this->db->query( 'SELECT user_login FROM wp_users' ) );
		$this->assertNotSame( '', (string) $this->db->last_error );
		$this->assertEmpty( $this->db->last_result );
		$this->assertTrue( $this->db->ready );
		$this->assertStringContainsString( Env::PREFIX . 'missing', $this->error_log_contents() );
	}

	/**
	 * A server with no free connection slot makes query() return false.
	 */
	public function test_full_server_returns_false(): void {
		$this->use_socket( Env::PREFIX . 'global' );
		$this->expectOutputString( '' );

		$filled = Monitor::fill_connections();
		try {
			$result = $this->db->query( 'SELECT user_login FROM wp_users' );
		} finally {
			Monitor::free_connections( $filled );
		}

		$this->assertFalse( $result );
		$this->assertNotSame( '', (string) $this->db->last_error );
		$this->assertStringContainsString( '1040', $this->error_log_contents() );
	}
}
