<?php
/**
 * Contract C2: MYSQL_CLIENT_FLAGS reaches new connections.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;

/**
 * Defines MYSQL_CLIENT_FLAGS, which no other test can undo, in its own process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class ClientFlagsTest extends IntegrationTestCase {

	/**
	 * Asks for matched rather than changed rows, which an UPDATE result shows.
	 */
	protected function set_up(): void {
		if ( ! defined( 'MYSQL_CLIENT_FLAGS' ) ) {
			define( 'MYSQL_CLIENT_FLAGS', MYSQLI_CLIENT_FOUND_ROWS );
		}
		parent::set_up();
	}

	/**
	 * Removes the test row.
	 */
	protected function tear_down(): void {
		Monitor::exec( 'DELETE FROM `' . Env::database( Env::BLOG ) . "`.wp_7_options WHERE option_name = 'shardb_flags'" );
		parent::tear_down();
	}

	/**
	 * An UPDATE that changes nothing still counts the matched row.
	 */
	public function test_client_flags_apply_to_partition_connections(): void {
		$this->db->query( "INSERT INTO wp_7_options (option_name, option_value) VALUES ('shardb_flags', 'x')" );

		$this->assertSame( 1, $this->db->query( "UPDATE wp_7_options SET option_value = 'x' WHERE option_name = 'shardb_flags'" ) );
	}
}
