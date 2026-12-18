<?php
/**
 * Contract C2: a new connection is set up the way core sets one up.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use HappyPrime\SharDB\Tests\Support\Monitor;
use mysqli_driver;

/**
 * Checks charset, SQL mode, error reporting, and host forms on new connections.
 */
final class ConnectionSetupTest extends IntegrationTestCase {

	/**
	 * Modes core's set_sql_mode() removes.
	 */
	private const INCOMPATIBLE_MODES = array( 'NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI' );

	/**
	 * Partition table of the test blog.
	 *
	 * @param string $name Table name without prefix.
	 */
	private function table( string $name ): string {
		return 'wp_' . Env::BLOG . '_' . $name;
	}

	/**
	 * Runs a session variable query on a partition connection by naming a partition table.
	 *
	 * @param string $expression SQL expression.
	 */
	private function on_partition( string $expression ): ?string {
		return $this->db->get_var( "SELECT $expression FROM {$this->table( 'options' )} LIMIT 1" );
	}

	/**
	 * Removes rows a test inserted.
	 */
	protected function tear_down(): void {
		Monitor::exec( 'DELETE FROM `' . Env::database( Env::BLOG ) . '`.`' . $this->table( 'posts' ) . "` WHERE post_status <> 'seed'" );
		Monitor::exec( 'DELETE FROM `' . Env::PREFIX . "global`.wp_users WHERE user_login <> 'admin'" );
		parent::tear_down();
	}

	/**
	 * The instance reports MySQL, as core's does.
	 */
	public function test_is_mysql(): void {
		$this->db->get_var( 'SELECT 1' );

		$this->assertTrue( $this->db->is_mysql );
	}

	/**
	 * DB_CHARSET utf8 becomes utf8mb4 on both global and partition connections.
	 */
	public function test_utf8_becomes_utf8mb4(): void {
		$this->assertSame( 'utf8mb4', $this->db->get_var( 'SELECT @@character_set_connection' ) );
		$this->assertSame( 'utf8mb4', $this->on_partition( '@@character_set_connection' ) );
		$this->assertSame( 'utf8mb4', $this->on_partition( '@@character_set_client' ) );
		$this->assertSame( 'utf8mb4', $this->db->charset );
		$this->assertSame( $this->db->collate, $this->on_partition( '@@collation_connection' ) );
	}

	/**
	 * The CREATE TABLE clause is the final utf8mb4 one even before the first query.
	 */
	public function test_charset_collate_is_final_before_any_query(): void {
		$before = $this->db->get_charset_collate();

		$this->assertStringStartsWith( 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_', $before );
		$this->assertSame( array( 'global_r' ), array_keys( $this->db->dbhs ), 'Only the global read connection opens.' );

		$this->db->get_var( 'SELECT 1' );
		$this->assertSame( $before, $this->db->get_charset_collate() );
	}

	/**
	 * An emoji round-trips through insert() into a utf8mb4 partition table.
	 */
	public function test_emoji_round_trips_on_a_partition(): void {
		$title = "Emoji \u{1F600} test";

		$this->assertSame(
			1,
			$this->db->insert(
				$this->table( 'posts' ),
				array(
					'post_title'   => $title,
					'post_content' => '',
					'post_status'  => 'test',
				)
			)
		);

		$this->assertSame( $title, $this->db->get_var( $this->db->prepare( "SELECT post_title FROM {$this->table( 'posts' )} WHERE ID = %d", $this->db->insert_id ) ) );
	}

	/**
	 * An emoji round-trips through insert() into a utf8mb4 global table.
	 */
	public function test_emoji_round_trips_on_global(): void {
		$name = "Name \u{1F680}";

		$this->assertSame(
			1,
			$this->db->insert(
				'wp_users',
				array(
					'user_login'   => 'emoji',
					'display_name' => $name,
				)
			)
		);

		$this->assertSame( $name, $this->db->get_var( "SELECT display_name FROM wp_users WHERE user_login = 'emoji'" ) );
	}

	/**
	 * The session SQL mode drops the modes core removes, on both connection kinds.
	 */
	public function test_sql_mode_is_normalized(): void {
		$modes = array(
			'global'    => (string) $this->db->get_var( 'SELECT @@SESSION.sql_mode' ),
			'partition' => (string) $this->on_partition( '@@SESSION.sql_mode' ),
		);

		foreach ( $modes as $kind => $mode ) {
			foreach ( self::INCOMPATIBLE_MODES as $incompatible ) {
				$this->assertNotContains( $incompatible, explode( ',', $mode ), "$kind connection mode: $mode" );
			}
		}
	}

	/**
	 * A zero date inserts under the server's default strict mode.
	 */
	public function test_zero_date_inserts(): void {
		$result = $this->db->query( "INSERT INTO {$this->table( 'posts' )} (post_date_gmt, post_title, post_content, post_status) VALUES ('0000-00-00 00:00:00', 'zero', '', 'test')" );

		$this->assertSame( 1, $result, $this->db->last_error );
	}

	/**
	 * Error reporting by mysqli is off after connecting, even when it was on, so a failed query returns false.
	 */
	public function test_mysqli_report_is_off_after_connect(): void {
		mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
		$this->fresh_db();

		$this->assertSame( '1', $this->db->get_var( 'SELECT 1' ) );
		$this->assertSame( MYSQLI_REPORT_OFF, ( new mysqli_driver() )->report_mode );

		$this->db->suppress_errors( true );
		$this->assertFalse( $this->db->query( "SELECT * FROM {$this->table( 'missing' )}" ) );
		$this->assertNotSame( '', $this->db->last_error );
	}

	/**
	 * A per-server charset and collation in the config win for that server.
	 */
	public function test_server_charset_and_collation_win(): void {
		Env::set_servers(
			'global',
			0,
			array(
				array(
					'charset' => 'utf8mb4',
					'collate' => 'utf8mb4_bin',
				),
			)
		);
		$this->fresh_db();

		$this->assertSame( 'utf8mb4_bin', $this->db->get_var( 'SELECT @@collation_connection' ) );
		$this->assertSame( $this->db->collate, $this->on_partition( '@@collation_connection' ), 'Other servers keep the default.' );
	}

	/**
	 * Routes global queries to one server at a host and returns the database the query reached.
	 *
	 * @param string $host Host value as DB_HOST would hold it.
	 */
	private function global_via( string $host ): ?string {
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

		return $this->db->get_var( 'SELECT DATABASE()' );
	}

	/**
	 * An IPv4 host with a port other than 3306 connects.
	 */
	public function test_host_with_port_connects(): void {
		list( $host, $port ) = Env::tcp_address();

		$this->assertSame( Env::PREFIX . 'global', $this->global_via( "$host:$port" ) );
	}

	/**
	 * Plain localhost connects through the default socket.
	 */
	public function test_localhost_connects_through_the_default_socket(): void {
		$socket = $this->require_socket();
		ini_set( 'mysqli.default_socket', $socket );

		$this->assertSame( Env::PREFIX . 'global', $this->global_via( 'localhost' ) );
	}

	/**
	 * A host of localhost:/path/to/socket connects through that socket.
	 */
	public function test_localhost_with_socket_path_connects(): void {
		$socket = $this->require_socket();
		ini_set( 'mysqli.default_socket', '/nonexistent/mysqld.sock' );

		$this->assertSame( Env::PREFIX . 'global', $this->global_via( "localhost:$socket" ) );
	}

	/**
	 * A bracketed IPv6 address with a port connects.
	 */
	public function test_ipv6_host_connects(): void {
		list( , $port ) = Env::tcp_address();

		$probe = mysqli_init();
		if ( ! @mysqli_real_connect( $probe, '[::1]', Env::APP_USER, Env::APP_USER, null, $port ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->markTestSkipped( 'The server does not answer on [::1] here.' );
		}
		mysqli_close( $probe );

		$this->assertSame( Env::PREFIX . 'global', $this->global_via( "[::1]:$port" ) );
	}

	/**
	 * With $persistent set, a second instance gets the first one's pooled connection.
	 */
	public function test_persistent_connections_are_reused(): void {
		$this->db->persistent = true;
		$first                = $this->db->get_var( 'SELECT CONNECTION_ID()' );
		Env::close( $this->db );

		$before = Monitor::status();
		$second = $this->fresh_db();

		$second->persistent = true;
		try {
			$this->assertSame( $first, $second->get_var( 'SELECT CONNECTION_ID()' ) );
			$this->assertSame( 0, Monitor::delta( $before )['Connections'] );
		} finally {
			// A pooled connection outlives the instance. Later tests count connections.
			Env::close( $second );
			Monitor::kill_app_connections();
		}
	}

	/**
	 * Returns the server socket path or skips the test.
	 */
	private function require_socket(): string {
		$socket = Env::socket();
		if ( null === $socket ) {
			$this->markTestSkipped( 'Set SHARDB_TEST_SOCKET to a reachable server socket.' );
		}

		return $socket;
	}
}
