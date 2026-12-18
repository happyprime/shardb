<?php
/**
 * Contract C3 when the drop-in runs without WordPress's functions.php.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;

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
}
