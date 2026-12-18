<?php
/**
 * The db-settings.php sample: where its settings end up and what layout they build.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Unit;

use HappyPrime\SharDB\Tests\Support\Env;
use RuntimeException;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Loads db-settings.php in a new PHP process per case, in global or function scope.
 *
 * The file declares functions, so a process can load it once. WP-CLI loads wp-config.php
 * inside a method, which is the function scope case.
 */
final class SettingsTest extends TestCase {

	/**
	 * Separates the loader's output from the JSON result.
	 */
	private const MARKER = '--SHARDB-RESULT--';

	/**
	 * Settings that wp-config.php sets before it loads db-settings.php.
	 */
	private const BEFORE = <<<'PHP'
$shardb_hash_length = 1;
$shardb_prefix      = 'wpmu_';
$shardb_dataset     = 'shard';
$enable_home_db     = true;
$num_vipdbs         = 1;
PHP;

	/**
	 * Loads db-settings.php in a new process and returns the globals it filled.
	 *
	 * @param string      $before Code to run before the require, in the same scope.
	 * @param bool        $in_function Whether to load inside a function, as WP-CLI does.
	 * @param string|null $file   Settings file. Defaults to the sample.
	 * @param string      $prelude Code to run first, in global scope.
	 * @param string      $after  Code to run after the require, in the same scope.
	 * @return array<string, mixed>
	 *
	 * @throws RuntimeException When the process prints anything or exits non-zero.
	 */
	private function load( string $before, bool $in_function = false, ?string $file = null, string $prelude = '', string $after = '' ): array {
		$file   = $file ?? Env::repo_dir() . '/db-settings.php';
		$load   = $before . "\nrequire " . var_export( $file, true ) . ";\n" . $after;
		$load   = $in_function ? "function shardb_test_load() {\n$load\n}\nshardb_test_load();" : $load;
		$script = "<?php\n"
			. "error_reporting( E_ALL );\n"
			. "ini_set( 'display_errors', '1' );\n"
			. "set_error_handler( static function ( \$no, \$str, \$f, \$l ) { echo \"PHP \$no: \$str in \$f:\$l\\n\"; return true; } );\n"
			. "define( 'DB_HOST', 'db.example.org' );\n"
			. "define( 'DB_USER', 'app' );\n"
			. "define( 'DB_PASSWORD', 'secret' );\n"
			. $prelude . "\n"
			. $load . "\n"
			. 'echo ' . var_export( self::MARKER, true ) . ' . json_encode( array( '
			. "'db_servers' => \$GLOBALS['db_servers'] ?? null, "
			. "'db_ds_parts' => \$GLOBALS['db_ds_parts'] ?? null, "
			. "'db_tables' => \$GLOBALS['db_tables'] ?? null, "
			. "'vip_db' => \$GLOBALS['vip_db'] ?? null, "
			. "'shardb_hash_length' => \$GLOBALS['shardb_hash_length'] ?? null, "
			. "'shardb_num_db' => \$GLOBALS['shardb_num_db'] ?? null, "
			. "'datacenter' => DATACENTER, "
			. "'leaked' => (bool) array_intersect( array( 'shardb_settings', 'shardb_name', 'shardb_value', 'shardb_part' ), array_keys( \$GLOBALS ) ), "
			. ") );\n";

		$path = (string) tempnam( sys_get_temp_dir(), 'shardb-settings-' );
		file_put_contents( $path, $script );

		try {
			$output = array();
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Each case needs its own PHP process.
			exec( escapeshellarg( PHP_BINARY ) . ' -n -d error_reporting=-1 ' . escapeshellarg( $path ) . ' 2>&1', $output, $status );
		} finally {
			unlink( $path );
		}

		$output = implode( "\n", $output );
		$at     = strpos( $output, self::MARKER );
		if ( 0 !== $status || 0 !== $at ) {
			throw new RuntimeException( "Loading db-settings.php printed or failed (exit $status):\n$output" );
		}

		return json_decode( substr( $output, strlen( self::MARKER ) ), true );
	}

	/**
	 * Writes a copy of the sample with its settings block uncommented and returns its path.
	 */
	private function sample_with_settings_block(): string {
		$source = (string) file_get_contents( Env::repo_dir() . '/db-settings.php' );
		$open   = "/*\n * Settings. Remove the comment markers around this block and edit it.\n";
		$start  = strpos( $source, $open );
		$end    = false === $start ? false : strpos( $source, "\n */\n", $start );
		$this->assertNotFalse( $end, 'The sample has a commented settings block.' );

		$source = substr( $source, 0, $start ) . substr( $source, $start + strlen( $open ), $end - $start - strlen( $open ) ) . "\n" . substr( $source, $end + 4 );

		$path = sys_get_temp_dir() . '/shardb-settings-sample-' . getmypid() . '.php';
		file_put_contents( $path, $source );

		return $path;
	}

	/**
	 * Settings scopes: where the values are set, and the scope the file loads in.
	 *
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public static function data_scopes(): array {
		return array(
			'set before the require, global scope'   => array( false, false ),
			'set before the require, function scope' => array( false, true ),
			'set in the file, global scope'          => array( true, false ),
			'set in the file, function scope'        => array( true, true ),
		);
	}

	/**
	 * Settings reach the global scope however and wherever the file loads.
	 *
	 * @dataProvider data_scopes
	 *
	 * @param bool $in_file     Whether the settings are in the file's settings block.
	 * @param bool $in_function Whether the file loads inside a function.
	 */
	public function test_settings_reach_the_global_scope( bool $in_file, bool $in_function ): void {
		if ( $in_file ) {
			$path = $this->sample_with_settings_block();
			try {
				$result = $this->load( '', $in_function, $path );
			} finally {
				unlink( $path );
			}
			$partitions = 16 * 16 + 1 + 2;
		} else {
			$result     = $this->load( self::BEFORE, $in_function );
			$partitions = 16 + 1 + 1;
		}

		$this->assertNotNull( $result['shardb_hash_length'], 'db.php reads $shardb_hash_length as a global.' );
		$this->assertCount( $partitions, $result['db_servers']['shard'] );
		$this->assertSame( 'wpmu_global', $result['db_servers']['global'][0][0]['name'] );
		$this->assertSame( 'wpmu_home', $result['vip_db'][1] );
		$this->assertFalse( $result['leaked'], 'The loop variables are unset.' );
	}

	/**
	 * A value set before the require wins over an older global of the same name.
	 */
	public function test_local_setting_wins_over_an_older_global(): void {
		$result = $this->load( self::BEFORE, true, null, '$GLOBALS["shardb_prefix"] = "old_";' );

		$this->assertSame( 'wpmu_global', $result['db_servers']['global'][0][0]['name'] );
	}

	/**
	 * Hash lengths, the partitions each builds, and the name of the last one.
	 *
	 * @return array<string, array{0: int, 1: int, 2: string}>
	 */
	public static function data_hash_lengths(): array {
		return array(
			'one character'    => array( 1, 16, 'wpmu_f' ),
			'two characters'   => array( 2, 256, 'wpmu_ff' ),
			'three characters' => array( 3, 4096, 'wpmu_fff' ),
		);
	}

	/**
	 * Each hash length builds its partitions with zero-padded hex names, one primary each.
	 *
	 * @dataProvider data_hash_lengths
	 *
	 * @param int    $length Hash length.
	 * @param int    $count  Partitions.
	 * @param string $last   Name of the last partition's database.
	 */
	public function test_hash_length_builds_the_partitions( int $length, int $count, string $last ): void {
		$result = $this->load( "\$shardb_hash_length = $length; \$shardb_prefix = 'wpmu_'; \$shardb_dataset = 'shard';" );

		$this->assertSame( $count, $result['shardb_num_db'] );
		$this->assertSame( range( 0, $count - 1 ), array_keys( $result['db_servers']['shard'] ) );
		$this->assertSame( 'wpmu_' . str_repeat( '0', $length ), $result['db_servers']['shard'][0][0]['name'] );
		$this->assertSame( $last, $result['db_servers']['shard'][ $count - 1 ][0]['name'] );
		$this->assertSame( 'shard_' . ( $count - 1 ), $result['db_ds_parts'][ $last ] );
		$this->assertSame( 'global_0', $result['db_ds_parts']['wpmu_global'] );

		$primary = $result['db_servers']['shard'][0];
		$this->assertCount( 1, $primary );
		$this->assertSame( 1, $primary[0]['read'] );
		$this->assertSame( 1, $primary[0]['write'] );
		$this->assertSame( 'db.example.org', $primary[0]['host'] );
		$this->assertSame( 'db.example.org', $primary[0]['lhost'] );
		$this->assertNull( $result['vip_db'] );
		$this->assertNull( $result['db_tables'] );
	}

	/**
	 * Home and VIP combinations, with the partition and database each extra one gets.
	 *
	 * @return array<string, array{0: bool, 1: int, 2: array<int, string>}>
	 */
	public static function data_home_and_vip(): array {
		return array(
			'no home, no vip'   => array( false, 0, array() ),
			'home, no vip'      => array( true, 0, array( 16 => 'wpmu_home' ) ),
			'no home, one vip'  => array( false, 1, array( 17 => 'wpmu_vip1' ) ),
			'home, one vip'     => array(
				true,
				1,
				array(
					16 => 'wpmu_home',
					17 => 'wpmu_vip1',
				),
			),
			'no home, two vips' => array(
				false,
				2,
				array(
					17 => 'wpmu_vip1',
					18 => 'wpmu_vip2',
				),
			),
			'home, two vips'    => array(
				true,
				2,
				array(
					16 => 'wpmu_home',
					17 => 'wpmu_vip1',
					18 => 'wpmu_vip2',
				),
			),
		);
	}

	/**
	 * Home is partition $shardb_num_db and VIP database N is $shardb_num_db + N, whether or not home is on.
	 *
	 * @dataProvider data_home_and_vip
	 *
	 * @param bool               $home   Whether $enable_home_db is on.
	 * @param int                $vips   $num_vipdbs.
	 * @param array<int, string> $extras Partition => database for home and VIP.
	 */
	public function test_home_and_vip_partitions( bool $home, int $vips, array $extras ): void {
		$result = $this->load( "\$shardb_hash_length = 1; \$shardb_prefix = 'wpmu_'; \$shardb_dataset = 'shard'; \$enable_home_db = " . var_export( $home, true ) . "; \$num_vipdbs = $vips;" );

		$partitions = $result['db_servers']['shard'];
		$this->assertSame( array_merge( range( 0, 15 ), array_keys( $extras ) ), array_keys( $partitions ) );
		foreach ( $extras as $partition => $name ) {
			$this->assertSame( $name, $partitions[ $partition ][0]['name'] );
			$this->assertSame( "shard_$partition", $result['db_ds_parts'][ $name ] );
		}

		if ( $home ) {
			$this->assertSame( array( 1 => 'wpmu_home' ), $result['vip_db'] );
		} else {
			$this->assertNull( $result['vip_db'] );
		}
	}

	/**
	 * Replica counts and settings.
	 *
	 * @return array<string, array{0: string, 1: int, 2: int}>
	 */
	public static function data_replicas(): array {
		$replica = "add_slave( 5, 'replica.example.org', 'replica.example.lan', 'reader', 'pw' );";

		return array(
			'no replica, master_read ignored' => array( '$shardb_master_read = 99;', 1, 1 ),
			'one replica, default'            => array( $replica, 2, 1 ),
			'one replica, master_read 99'     => array( "\$shardb_master_read = 99; $replica", 2, 99 ),
		);
	}

	/**
	 * Every site database, VIP ones included, gets each replica, and $shardb_master_read sets the primary's read priority.
	 *
	 * @dataProvider data_replicas
	 *
	 * @param string $settings    Replica settings, run after the sample loads.
	 * @param int    $servers     Servers each partition has.
	 * @param int    $master_read Read priority of the primary.
	 */
	public function test_replicas( string $settings, int $servers, int $master_read ): void {
		// add_slave() exists only once the sample loads, so the replica comes from a settings block.
		$path   = $this->sample_with_settings_block();
		$source = (string) file_get_contents( $path );
		$source = (string) preg_replace( '/^\$shardb_master_read = 99;$/m', '', $source );
		$source = (string) preg_replace( '/^add_slave\(.*$/m', $settings, $source );
		$source = str_replace( '$shardb_hash_length = 2;', '$shardb_hash_length = 1;', $source );
		file_put_contents( $path, $source );

		try {
			$result = $this->load( '', false, $path );
		} finally {
			unlink( $path );
		}

		foreach ( array( 0, 15, 17, 18 ) as $partition ) {
			$pool = $result['db_servers']['shard'][ $partition ];
			$this->assertCount( $servers, $pool, "Partition $partition" );
			$this->assertSame( $master_read, $pool[0]['read'], "Primary read priority, partition $partition" );
			$this->assertSame( 1, $pool[0]['write'] );
			if ( $servers > 1 ) {
				$this->assertSame( $pool[0]['name'], $pool[1]['name'], 'The replica names the same database.' );
				$this->assertSame( 0, $pool[1]['write'] );
				$this->assertSame( 5, $pool[1]['read'] );
				$this->assertSame( 'replica.example.org', $pool[1]['host'] );
				$this->assertSame( 'replica.example.lan', $pool[1]['lhost'] );
				$this->assertSame( 'reader', $pool[1]['user'] );
			}
		}

		$this->assertSame( array( 'wpmu_vip1' ), array_unique( array_column( $result['db_servers']['shard'][17], 'name' ) ), 'VIP replicas name the VIP database.' );
		$this->assertCount( 1, $result['db_servers']['global'][0], 'Replicas are for site databases only.' );
	}

	/**
	 * The sample as shipped loads without notices and leaves SharDB off.
	 */
	public function test_unconfigured_sample(): void {
		$result = $this->load( '' );

		$this->assertNull( $result['shardb_hash_length'] );
		$this->assertNull( $result['shardb_num_db'] );
		$this->assertSame( array( 'global' ), array_keys( $result['db_servers'] ) );
		$this->assertSame( 'global', $result['db_servers']['global'][0][0]['name'] );
		$this->assertSame( '', $result['datacenter'] );
	}

	/**
	 * A DATACENTER that wp-config.php defines first is kept, without a warning.
	 */
	public function test_datacenter_defined_first_is_kept(): void {
		$result = $this->load( self::BEFORE, false, null, "define( 'DATACENTER', 'east' );" );

		$this->assertSame( 'east', $result['datacenter'] );
	}

	/**
	 * The sample leaves SAVEQUERIES to wp-config.php, so a later define() does not warn.
	 */
	public function test_savequeries_is_left_undefined(): void {
		$result = $this->load( self::BEFORE, false, null, '', "define( 'SAVEQUERIES', true );" );

		$this->assertSame( 'wpmu_global', $result['db_servers']['global'][0][0]['name'] );
	}
}
