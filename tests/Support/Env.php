<?php
/**
 * Test environment: constants, WordPress core, the SharDB config, and the drop-in.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Support;

use RuntimeException;
use SharDB;

/**
 * Loads WordPress core and SharDB the way wp-settings.php does, without a full WordPress boot.
 */
final class Env {

	/**
	 * Database name prefix, `$shardb_prefix` in db-settings.php.
	 */
	public const PREFIX = 'shardb_test_';

	/**
	 * Dataset name, `$shardb_dataset` in db-settings.php.
	 */
	public const DATASET = 'shardb';

	/**
	 * Application user. It has every privilege on the test databases and nothing else.
	 */
	public const APP_USER = 'shardb_app';

	/**
	 * Read-only user, used as a replica in read pool tests.
	 */
	public const READ_USER = 'shardb_read';

	/**
	 * Blog whose tables most tests use.
	 */
	public const BLOG = 7;

	/**
	 * Hash length of the layout this process booted, or 0 before boot.
	 *
	 * @var int
	 */
	public static int $hash_length = 0;

	/**
	 * Whether the booted layout has a home database.
	 *
	 * @var bool
	 */
	public static bool $home_db = false;

	/**
	 * PHP errors raised while loading the config and the drop-in.
	 *
	 * @var list<string>
	 */
	public static array $boot_issues = array();

	/**
	 * Output sent while loading the config and the drop-in.
	 *
	 * @var string
	 */
	public static string $boot_output = '';

	/**
	 * Returns the repository root.
	 */
	public static function repo_dir(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Returns the WordPress core directory, from WP_CORE_DIR or the Composer package.
	 */
	public static function core_dir(): string {
		$dir = getenv( 'WP_CORE_DIR' );
		if ( ! $dir ) {
			$dir = self::repo_dir() . '/vendor/roots/wordpress-no-content';
		}

		return rtrim( $dir, '/' );
	}

	/**
	 * Returns the DB_HOST value the tests use.
	 */
	public static function db_host(): string {
		$host = getenv( 'SHARDB_TEST_DB_HOST' );

		return $host ? $host : '127.0.0.1:3306';
	}

	/**
	 * Returns the database server's TCP host and port, parsed from the test DB_HOST.
	 *
	 * @return array{0: string, 1: int}
	 */
	public static function tcp_address(): array {
		$parts = explode( ':', self::db_host() );
		$host  = '' === $parts[0] || 'localhost' === $parts[0] ? '127.0.0.1' : $parts[0];
		$port  = isset( $parts[1] ) && ctype_digit( $parts[1] ) ? (int) $parts[1] : 3306;

		return array( $host, $port );
	}

	/**
	 * Returns the server's Unix socket path when the environment provides one.
	 */
	public static function socket(): ?string {
		$socket = getenv( 'SHARDB_TEST_SOCKET' );

		return $socket && file_exists( $socket ) ? $socket : null;
	}

	/**
	 * Returns the root password for the privileged monitor connection.
	 */
	public static function root_password(): string {
		$password = getenv( 'SHARDB_TEST_ROOT_PASSWORD' );

		return false === $password ? 'root' : $password;
	}

	/**
	 * Defines the constants a wp-config.php would.
	 */
	public static function define_constants(): void {
		$content_dir = sys_get_temp_dir() . '/shardb-tests-content';
		if ( ! is_dir( $content_dir ) ) {
			mkdir( $content_dir, 0777, true );
		}

		// require_wp_db() loads WP_CONTENT_DIR/db.php. The stub there loads the drop-in from this
		// repository, or the file SHARDB_TEST_DROPIN names, to run the suite against another copy.
		$dropin = getenv( 'SHARDB_TEST_DROPIN' );
		$dropin = $dropin ? $dropin : self::repo_dir() . '/db.php';
		file_put_contents( $content_dir . '/db.php', "<?php\nrequire " . var_export( $dropin, true ) . ";\n" );

		$constants = array(
			'ABSPATH'        => self::core_dir() . '/',
			'WP_CONTENT_DIR' => $content_dir,
			'WP_DEBUG'       => false,
			'MULTISITE'      => true,
			'DB_NAME'        => self::PREFIX . 'global',
			'DB_USER'        => self::APP_USER,
			'DB_PASSWORD'    => self::APP_USER,
			'DB_HOST'        => self::db_host(),
			// A legacy value on purpose: core turns utf8 into utf8mb4.
			'DB_CHARSET'     => 'utf8',
			'DB_COLLATE'     => '',
		);

		foreach ( $constants as $name => $value ) {
			if ( ! defined( $name ) ) {
				define( $name, $value );
			}
		}
	}

	/**
	 * Loads WordPress core, the SharDB config for one layout, and the drop-in.
	 *
	 * A process boots one layout. A test class that needs another layout runs in separate processes.
	 *
	 * @param int          $hash_length Hex characters of the blog ID hash: 1 gives 16 partitions, 2 gives 256.
	 * @param bool         $home_db     Whether blog 1's tables live in a home database.
	 * @param list<string> $skip        Core files to leave out, such as 'functions.php'.
	 *
	 * @throws RuntimeException When the process already booted another layout.
	 */
	public static function boot( int $hash_length = 1, bool $home_db = false, array $skip = array() ): void {
		if ( self::$hash_length ) {
			if ( self::$hash_length !== $hash_length || self::$home_db !== $home_db ) {
				throw new RuntimeException( 'This process already booted another SharDB layout.' );
			}
			return;
		}

		self::$hash_length = $hash_length;
		self::$home_db     = $home_db;

		self::load_core( $skip );

		set_error_handler( array( self::class, 'record_boot_issue' ) );
		ob_start();
		try {
			self::load_config( $hash_length, $home_db );
			require_wp_db();
		} finally {
			self::$boot_output = (string) ob_get_clean();
			restore_error_handler();
		}

		add_filter( 'wp_die_handler', array( self::class, 'wp_die_handler_name' ) );

		$GLOBALS['shardb_test_config'] = self::snapshot();
	}

	/**
	 * Requires the core files that wp-settings.php requires before require_wp_db().
	 *
	 * The list is read from wp-settings.php, so it follows the installed WordPress version.
	 *
	 * @param list<string> $skip Core files to leave out.
	 *
	 * @throws RuntimeException When wp-settings.php does not have the expected shape.
	 */
	private static function load_core( array $skip ): void {
		// version.php sets these, and core reads them as globals.
		global $wp_version, $wp_db_version, $tinymce_version, $required_php_version, $required_php_extensions, $required_mysql_version, $wp_local_package; // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable

		$settings = (string) file_get_contents( ABSPATH . 'wp-settings.php' );
		$head     = strstr( $settings, 'require_wp_db();', true );
		if ( false === $head || ! preg_match_all( "#^require(?:_once)?\s+ABSPATH\s*\.\s*WPINC\s*\.\s*'(/[\w/.-]+\.php)';#m", $head, $files ) ) {
			throw new RuntimeException( 'Could not read the file list from wp-settings.php.' );
		}

		if ( ! defined( 'WPINC' ) ) {
			define( 'WPINC', 'wp-includes' );
		}

		foreach ( $files[1] as $file ) {
			if ( ! in_array( ltrim( $file, '/' ), $skip, true ) ) {
				require_once ABSPATH . WPINC . $file;
			}
		}

		wp_initial_constants();
		wp_set_lang_dir();
	}

	/**
	 * Loads db-settings.php with the test layout.
	 *
	 * The file runs inside this method, as wp-config.php runs inside WP-CLI's loader, so every
	 * variable it defines is copied to the global scope afterwards, as WP-CLI does.
	 *
	 * @param int  $hash_length Hex characters of the blog ID hash.
	 * @param bool $home_db     Whether blog 1's tables live in a home database.
	 */
	private static function load_config( int $hash_length, bool $home_db ): void {
		global $shardb_hash_length, $shardb_prefix, $shardb_dataset, $enable_home_db, $num_vipdbs, $table_prefix;

		$table_prefix       = 'wp_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$shardb_hash_length = $hash_length;
		$shardb_prefix      = self::PREFIX;
		$shardb_dataset     = self::DATASET;
		$enable_home_db     = $home_db;
		$num_vipdbs         = 2;

		require self::repo_dir() . '/db-settings.php';

		foreach ( get_defined_vars() as $name => $value ) {
			if ( ! in_array( $name, array( 'hash_length', 'home_db' ), true ) ) {
				$GLOBALS[ $name ] = $value;
			}
		}
	}

	/**
	 * Records a PHP error raised while booting.
	 *
	 * @param int    $errno  Error level.
	 * @param string $errstr Message.
	 * @param string $file   File.
	 * @param int    $line   Line.
	 */
	public static function record_boot_issue( int $errno, string $errstr, string $file = '', int $line = 0 ): bool {
		if ( error_reporting() & $errno ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Reads, to honour @.
			self::$boot_issues[] = sprintf( '%d: %s in %s:%d', $errno, $errstr, $file, $line );
		}

		return true;
	}

	/**
	 * Returns the wp_die() handler that throws instead of printing.
	 */
	public static function wp_die_handler_name(): callable {
		return array( self::class, 'wp_die_handler' );
	}

	/**
	 * Throws so a test can see that the request stopped.
	 *
	 * @param mixed $message wp_die() message.
	 *
	 * @throws WpDieException Always.
	 */
	public static function wp_die_handler( $message ): void {
		if ( $message instanceof \WP_Error ) {
			$message = $message->get_error_message();
		}

		throw new WpDieException( is_scalar( $message ) ? (string) $message : '' );
	}

	/**
	 * Returns a copy of the globals that db-settings.php fills.
	 *
	 * @return array<string, mixed>
	 */
	public static function snapshot(): array {
		$copy = array();
		foreach ( array( 'db_servers', 'db_tables', 'db_ds_parts', 'vip_db', 'shardb_hash_length' ) as $name ) {
			$copy[ $name ] = $GLOBALS[ $name ] ?? null;
		}

		return $copy;
	}

	/**
	 * Puts back the globals that db-settings.php fills, as the boot left them.
	 */
	public static function restore(): void {
		foreach ( $GLOBALS['shardb_test_config'] as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
	}

	/**
	 * Returns a new SharDB instance set up as wp-settings.php and ms-settings.php set up $wpdb.
	 *
	 * It becomes the global $wpdb, which core's dead_db() and esc_sql() read.
	 */
	public static function new_db(): SharDB {
		global $wpdb;

		$wpdb = new SharDB( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_set_wpdb_vars();
		$wpdb->set_blog_id( 1, 1 );

		return $wpdb;
	}

	/**
	 * Closes every mysqli handle an instance holds.
	 *
	 * @param SharDB|null $db Instance.
	 */
	public static function close( ?SharDB $db ): void {
		if ( ! $db ) {
			return;
		}

		$handles = is_array( $db->dbhs ) ? $db->dbhs : array();
		foreach ( $handles as $handle ) {
			if ( $handle instanceof \mysqli ) {
				try {
					mysqli_close( $handle );
				} catch ( \Error $e ) {
					// Already closed.
					unset( $e );
				}
			}
		}
	}

	/**
	 * Replaces the servers of one dataset partition in the config.
	 *
	 * Call it before Env::new_db(): an instance may copy the config when it is built.
	 *
	 * @param string                          $dataset   Dataset, such as 'global' or Env::DATASET.
	 * @param int                             $partition Partition number.
	 * @param list<array<string, int|string>> $servers   Server entries. Missing keys take the values of the current first server.
	 */
	public static function set_servers( string $dataset, int $partition, array $servers ): void {
		global $db_servers;

		$base = $db_servers[ $dataset ][ $partition ][0];

		$db_servers[ $dataset ][ $partition ] = array();
		foreach ( $servers as $server ) {
			$db_servers[ $dataset ][ $partition ][] = array_merge( $base, $server );
		}
	}

	/**
	 * Returns the partition a blog's tables hash to.
	 *
	 * @param int      $blog_id     Blog ID.
	 * @param int|null $hash_length Hash length. Defaults to the booted layout's.
	 */
	public static function partition( int $blog_id, ?int $hash_length = null ): int {
		return (int) hexdec( substr( md5( (string) $blog_id ), 0, $hash_length ?? self::$hash_length ) );
	}

	/**
	 * Returns the database that holds a blog's tables in a layout.
	 *
	 * @param int      $blog_id     Blog ID.
	 * @param int|null $hash_length Hash length. Defaults to the booted layout's.
	 */
	public static function database( int $blog_id, ?int $hash_length = null ): string {
		$length = $hash_length ?? self::$hash_length;

		return self::PREFIX . sprintf( "%0{$length}x", self::partition( $blog_id, $length ) );
	}
}
