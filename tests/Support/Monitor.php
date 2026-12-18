<?php
/**
 * Privileged connection that watches and controls the database server.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Support;

use mysqli;
use RuntimeException;

/**
 * Reads server counters and kills or locks the application user's connections as root.
 *
 * Counters are server-wide, so a test must not run other database work between two reads.
 */
final class Monitor {

	/**
	 * Counters that tests compare before and after.
	 */
	private const COUNTERS = array( 'Aborted_connects', 'Com_change_db', 'Com_set_option', 'Connections', 'Questions' );

	/**
	 * Root connection.
	 *
	 * @var mysqli|null
	 */
	private static ?mysqli $link = null;

	/**
	 * Returns the root connection, opening it on first use.
	 *
	 * It leaves mysqli_report() as it found it, because tests check SharDB's own setting.
	 *
	 * @throws RuntimeException When the server cannot be reached.
	 */
	public static function link(): mysqli {
		if ( self::$link ) {
			return self::$link;
		}

		$mode = ( new \mysqli_driver() )->report_mode;
		mysqli_report( MYSQLI_REPORT_OFF );

		list( $host, $port ) = Env::tcp_address();

		$link = mysqli_init();
		if ( ! $link || ! @mysqli_real_connect( $link, $host, 'root', Env::root_password(), null, $port ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			mysqli_report( $mode );
			throw new RuntimeException( sprintf( 'Cannot connect to the test database server at %s:%d as root: %s', $host, $port, mysqli_connect_error() ) );
		}

		mysqli_report( $mode );
		self::$link = $link;

		return $link;
	}

	/**
	 * Runs a statement as root and returns its rows.
	 *
	 * @param string $sql Statement.
	 * @return list<array<string, string|null>>
	 *
	 * @throws RuntimeException When the statement fails.
	 */
	public static function rows( string $sql ): array {
		$result = mysqli_query( self::link(), $sql );
		if ( false === $result ) {
			throw new RuntimeException( 'Monitor query failed: ' . mysqli_error( self::link() ) . ' in ' . $sql );
		}

		if ( true === $result ) {
			return array();
		}

		$rows = mysqli_fetch_all( $result, MYSQLI_ASSOC );
		mysqli_free_result( $result );

		return $rows;
	}

	/**
	 * Runs a statement as root.
	 *
	 * @param string $sql Statement.
	 */
	public static function exec( string $sql ): void {
		self::rows( $sql );
	}

	/**
	 * Returns one value as root.
	 *
	 * @param string $sql Statement.
	 */
	public static function value( string $sql ): ?string {
		$rows = self::rows( $sql );

		return $rows ? reset( $rows[0] ) : null;
	}

	/**
	 * Returns the counters tests compare.
	 *
	 * @return array<string, int>
	 */
	public static function status(): array {
		$names  = "'" . implode( "','", self::COUNTERS ) . "'";
		$status = array();
		foreach ( self::rows( "SHOW GLOBAL STATUS WHERE Variable_name IN ($names)" ) as $row ) {
			$status[ (string) $row['Variable_name'] ] = (int) $row['Value'];
		}

		return $status;
	}

	/**
	 * Returns how much each counter grew since an earlier status(), less the monitor's own statement.
	 *
	 * @param array<string, int> $before Earlier status().
	 * @return array<string, int>
	 */
	public static function delta( array $before ): array {
		$after = self::status();
		$delta = array();
		foreach ( $after as $name => $value ) {
			$delta[ $name ] = $value - ( $before[ $name ] ?? 0 );
		}

		// The SHOW GLOBAL STATUS that read $after.
		--$delta['Questions'];

		return $delta;
	}

	/**
	 * Returns the thread IDs of the application user's connections.
	 *
	 * @param string $user Database user.
	 * @return list<int>
	 */
	public static function threads( string $user = Env::APP_USER ): array {
		$ids = array();
		foreach ( self::rows( "SELECT ID FROM information_schema.PROCESSLIST WHERE USER = '$user'" ) as $row ) {
			$ids[] = (int) $row['ID'];
		}

		return $ids;
	}

	/**
	 * Kills every connection the application users hold and returns how many it killed.
	 */
	public static function kill_app_connections(): int {
		$ids = array_merge( self::threads( Env::APP_USER ), self::threads( Env::READ_USER ) );
		foreach ( $ids as $id ) {
			// The thread can end between the read and the KILL.
			mysqli_query( self::link(), "KILL $id" );
		}

		return count( $ids );
	}

	/**
	 * Locks or unlocks the application user, so new connections fail and open ones keep working.
	 *
	 * @param bool $locked Whether to lock.
	 */
	public static function lock_app_user( bool $locked ): void {
		$state = $locked ? 'LOCK' : 'UNLOCK';
		self::exec( sprintf( "ALTER USER '%s'@'%%' ACCOUNT %s", Env::APP_USER, $state ) );
	}

	/**
	 * Lowers max_connections and opens connections until the server refuses one.
	 *
	 * MariaDB will not go below 10, so the slots are filled rather than set to the count in
	 * use. The returned value goes to free_connections().
	 *
	 * @return array{0: int, 1: list<mysqli>} The previous max_connections, and the connections opened.
	 *
	 * @throws RuntimeException When the server never refuses.
	 */
	public static function fill_connections(): array {
		$previous = (int) self::value( 'SELECT @@GLOBAL.max_connections' );
		self::exec( 'SET GLOBAL max_connections = 10' );

		list( $host, $port ) = Env::tcp_address();
		$fillers             = array();
		$error               = 'no refusal after 20 connections';
		$mode                = ( new \mysqli_driver() )->report_mode;
		mysqli_report( MYSQLI_REPORT_OFF );
		for ( $i = 0; $i < 20; $i++ ) {
			$link = mysqli_init();
			if ( ! @mysqli_real_connect( $link, $host, Env::READ_USER, Env::READ_USER, null, $port ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- The refusal is the goal.
				mysqli_report( $mode );
				if ( 1040 === $link->connect_errno ) {
					return array( $previous, $fillers );
				}
				$error = $link->connect_error;
				break;
			}
			$fillers[] = $link;
		}
		mysqli_report( $mode );

		self::free_connections( array( $previous, $fillers ) );
		throw new RuntimeException( 'The server did not refuse a connection: ' . $error );
	}

	/**
	 * Closes the connections fill_connections() opened and puts back max_connections.
	 *
	 * @param array{0: int, 1: list<mysqli>} $filled Value from fill_connections().
	 */
	public static function free_connections( array $filled ): void {
		foreach ( $filled[1] as $link ) {
			mysqli_close( $link );
		}
		self::exec( 'SET GLOBAL max_connections = ' . $filled[0] );
	}

	/**
	 * Returns the server's version string.
	 */
	public static function server_info(): string {
		return mysqli_get_server_info( self::link() );
	}

	/**
	 * Returns whether the server is MariaDB.
	 */
	public static function is_mariadb(): bool {
		return false !== stripos( self::server_info(), 'mariadb' );
	}
}
