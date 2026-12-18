<?php
/**
 * Contracts C1 and C5 on a 256-partition layout with a home database.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;
use HappyPrime\SharDB\Tests\Support\Provision;

/**
 * Boots db-settings.php with hash length 2 and a home database, each test in its own process.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class HashLengthTwoTest extends IntegrationTestCase {

	protected const HASH_LENGTH = 2;

	protected const HOME_DB = true;

	/**
	 * The config file builds 256 partitions, then home, then the VIP databases.
	 */
	public function test_layout_has_256_partitions_then_home_and_vip(): void {
		$partitions = $GLOBALS['db_servers'][ Env::DATASET ];

		$this->assertSame( range( 0, 258 ), array_keys( $partitions ) );
		$this->assertSame( Env::PREFIX . '00', $partitions[0][0]['name'] );
		$this->assertSame( Env::PREFIX . 'ff', $partitions[255][0]['name'] );
		$this->assertSame( Env::PREFIX . 'home', $partitions[256][0]['name'] );
		$this->assertSame( Env::PREFIX . 'vip1', $partitions[257][0]['name'] );
		$this->assertSame( Env::PREFIX . 'vip2', $partitions[258][0]['name'] );
	}

	/**
	 * Blog tables reach the partition named by two hex characters of the hash.
	 */
	public function test_blog_tables_reach_their_partition(): void {
		$this->assertSame( Env::PREFIX . '8f', $this->location( 7 ) );
		$this->assertSame( Env::PREFIX . '8e', $this->location( 25 ) );
		$this->assertSame( Env::PREFIX . 'c8', $this->location( 2 ) );
	}

	/**
	 * Blog 1's tables reach the home database and global tables stay global.
	 */
	public function test_main_site_tables_reach_the_home_database(): void {
		$this->assertSame( Env::PREFIX . 'home', $this->location( 1 ) );
		$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
	}

	/**
	 * A VIP blog's tables reach its VIP database.
	 */
	public function test_vip_blog_reaches_its_database(): void {
		add_vip_blog( (string) Provision::VIP_BLOG, 'vip1' );
		$this->fresh_db();

		$this->assertSame( Env::PREFIX . 'vip1', $this->location( Provision::VIP_BLOG ) );
	}

	/**
	 * Repeated reads on one partition use one connection.
	 */
	public function test_repeated_reads_use_one_connection(): void {
		$before = Monitor::status();

		for ( $i = 0; $i < 50; $i++ ) {
			$this->location( 7 );
		}

		$delta = Monitor::delta( $before );
		$this->assertSame( 1, $delta['Connections'] );
		$this->assertLessThanOrEqual( 55, $delta['Questions'] );
	}
}
