<?php
/**
 * Contract C1: connections are reused.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;

/**
 * Counts connections and statements on the server while SharDB runs queries.
 */
final class ConnectionReuseTest extends IntegrationTestCase {

	/**
	 * Statements a new connection may send before its first query: charset and SQL mode setup.
	 */
	private const SETUP_STATEMENTS = 5;

	/**
	 * 200 reads of one partition table open one connection and send no extra statement per query.
	 */
	public function test_repeated_reads_use_one_connection_and_no_extra_statements(): void {
		$table  = 'wp_' . Env::BLOG . '_options';
		$before = Monitor::status();

		for ( $i = 0; $i < 200; $i++ ) {
			$this->assertSame( 'http://example.org/', $this->db->get_var( "SELECT option_value FROM $table WHERE option_name = 'siteurl'" ) );
		}

		$delta = Monitor::delta( $before );
		$this->assertSame( 1, $delta['Connections'], 'Connections opened' );
		$this->assertLessThanOrEqual( 1, $delta['Com_change_db'], 'USE or select_db sent' );
		$this->assertLessThanOrEqual( 3, $delta['Com_set_option'], 'SET statements sent' );
		$this->assertGreaterThanOrEqual( 200, $delta['Questions'] );
		$this->assertLessThanOrEqual( 200 + self::SETUP_STATEMENTS, $delta['Questions'], 'Statements sent' );
	}

	/**
	 * 200 reads of a global table open one connection and send no extra statement per query.
	 */
	public function test_repeated_global_reads_use_one_connection(): void {
		$before = Monitor::status();

		for ( $i = 0; $i < 200; $i++ ) {
			$this->assertSame( 'admin', $this->db->get_var( 'SELECT user_login FROM wp_users WHERE ID = 1' ) );
		}

		$delta = Monitor::delta( $before );
		$this->assertSame( 1, $delta['Connections'] );
		$this->assertLessThanOrEqual( 200 + self::SETUP_STATEMENTS, $delta['Questions'] );
	}

	/**
	 * Two queries to the same partition and mode share one mysqli handle.
	 */
	public function test_same_partition_reuses_the_handle(): void {
		$this->db->get_var( 'SELECT COUNT(*) FROM wp_' . Env::BLOG . '_posts' );
		$first = $this->db->dbh;

		// Blog 25 hashes to the same 16-way partition as blog 7.
		$this->db->get_var( 'SELECT COUNT(*) FROM wp_25_posts' );

		$this->assertInstanceOf( \mysqli::class, $first );
		$this->assertSame( $first, $this->db->dbh );
	}

	/**
	 * Alternating between global and a partition keeps two connections open, not one per query.
	 */
	public function test_alternating_datasets_keeps_one_connection_each(): void {
		$before = Monitor::status();

		for ( $i = 0; $i < 20; $i++ ) {
			$this->db->get_var( 'SELECT COUNT(*) FROM wp_users' );
			$this->db->get_var( 'SELECT COUNT(*) FROM wp_' . Env::BLOG . '_posts' );
		}

		$delta = Monitor::delta( $before );
		$this->assertSame( 2, $delta['Connections'] );
		$this->assertLessThanOrEqual( 2, $delta['Com_change_db'] );
		$this->assertLessThanOrEqual( 40 + 2 * self::SETUP_STATEMENTS, $delta['Questions'] );
	}
}
