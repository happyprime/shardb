<?php
/**
 * Base class for tests that talk to a database server.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Support;

use SharDB;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gives each test a fresh SharDB instance, a private error log, and a clean config.
 */
abstract class IntegrationTestCase extends TestCase {

	/**
	 * Hash length of the layout the class boots.
	 */
	protected const HASH_LENGTH = 1;

	/**
	 * Whether the layout has a home database.
	 */
	protected const HOME_DB = false;

	/**
	 * Core files the class leaves out of the boot.
	 */
	protected const SKIP_CORE_FILES = array();

	/**
	 * Instance under test, also the global $wpdb.
	 *
	 * @var SharDB
	 */
	protected SharDB $db;

	/**
	 * Error log file for this test.
	 *
	 * @var string
	 */
	private string $log = '';

	/**
	 * Error log setting before this test.
	 *
	 * @var string|false
	 */
	private $previous_log = false;

	/**
	 * Boots the layout, provisions the server, sends error_log() to a file, and builds a fresh instance.
	 *
	 * Booting here rather than before the class matters: PHPUnit runs a separate-process class's
	 * before-class method in the parent process too.
	 */
	protected function set_up(): void {
		parent::set_up();

		Env::boot( static::HASH_LENGTH, static::HOME_DB, static::SKIP_CORE_FILES );
		Provision::ensure();

		$this->log          = (string) tempnam( sys_get_temp_dir(), 'shardb-log-' );
		$this->previous_log = ini_set( 'error_log', $this->log );

		$this->db = Env::new_db();
	}

	/**
	 * Closes connections and puts back everything a test may change.
	 */
	protected function tear_down(): void {
		Env::close( $this->db );
		// A separate-process test is serialized back to a parent that has no SharDB class.
		unset( $this->db );
		Env::restore();
		Monitor::lock_app_user( false );
		mysqli_report( MYSQLI_REPORT_OFF );
		ini_restore( 'mysqli.default_socket' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_ini_restore
		remove_all_filters( 'query' );

		ini_set( 'error_log', (string) $this->previous_log );
		if ( is_file( $this->log ) ) {
			unlink( $this->log );
		}

		parent::tear_down();
	}

	/**
	 * Replaces the instance under test with a new one, after a config change.
	 */
	protected function fresh_db(): SharDB {
		Env::close( $this->db );
		$this->db = Env::new_db();

		return $this->db;
	}

	/**
	 * Returns what error_log() wrote during this test.
	 */
	protected function error_log_contents(): string {
		return (string) file_get_contents( $this->log );
	}

	/**
	 * Returns the database a query on a blog's options table reached.
	 *
	 * @param int $blog_id Blog ID.
	 */
	protected function location( int $blog_id ): ?string {
		$table = 1 === $blog_id ? 'wp_options' : "wp_{$blog_id}_options";

		return $this->db->get_var( "SELECT option_value FROM $table WHERE option_name = 'shardb_location'" );
	}

	/**
	 * Returns the database that holds a blog's tables in the booted layout.
	 *
	 * @param int $blog_id Blog ID.
	 */
	protected function expected_database( int $blog_id ): string {
		return Env::database( $blog_id );
	}

	/**
	 * Runs a callback and returns the wp_die() exception it raised, or null.
	 *
	 * @param callable $callback Code that may stop the request.
	 */
	protected function catch_wp_die( callable $callback ): ?WpDieException {
		try {
			$callback();
		} catch ( WpDieException $e ) {
			return $e;
		}

		return null;
	}
}
