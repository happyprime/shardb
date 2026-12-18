<?php
/**
 * Contract C6: escaping needs no query.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;

/**
 * Escapes strings on fresh and used instances and checks which connections exist afterwards.
 */
final class EscapingTest extends IntegrationTestCase {

	/**
	 * Returns the names of the handles the instance holds open.
	 *
	 * @return list<string>
	 */
	private function open_handles(): array {
		$names = array();
		foreach ( (array) $this->db->dbhs as $name => $handle ) {
			if ( $handle instanceof \mysqli ) {
				$names[] = (string) $name;
			}
		}
		sort( $names );

		return $names;
	}

	/**
	 * A prepare() before any query opens only the global read connection.
	 */
	public function test_prepare_before_any_query_uses_the_global_read_connection(): void {
		$before = Monitor::status();

		$this->assertSame( "SELECT 'it\\'s'", $this->db->prepare( 'SELECT %s', "it's" ) );

		$this->assertLessThanOrEqual( 1, Monitor::delta( $before )['Connections'] );
		$this->assertSame( array( 'global_r' ), $this->open_handles() );
		$this->assertEmpty( $this->db->written_servers );
	}

	/**
	 * The escaped string is never routed, even when it reads like a write to a partition table.
	 */
	public function test_escaped_text_is_not_routed(): void {
		$escaped = $this->db->_real_escape( "DELETE FROM wp_7_posts WHERE post_title = 'x'" );

		$this->assertSame( "DELETE FROM wp_7_posts WHERE post_title = \\'x\\'", $escaped );
		$this->assertSame( array( 'global_r' ), $this->open_handles() );
		$this->assertEmpty( $this->db->written_servers );
	}

	/**
	 * The esc_sql() function escapes through the global $wpdb before any query.
	 */
	public function test_esc_sql_works_before_any_query(): void {
		$this->assertSame( 'a\\"b', esc_sql( 'a"b' ) );
	}

	/**
	 * After a query, escaping uses the current handle and opens nothing new.
	 */
	public function test_escaping_reuses_the_current_handle(): void {
		$this->location( Env::BLOG );
		$handles = $this->open_handles();
		$before  = Monitor::status();

		$this->db->_real_escape( "x'y" );

		$this->assertSame( 0, Monitor::delta( $before )['Connections'] );
		$this->assertSame( $handles, $this->open_handles() );
	}
}
