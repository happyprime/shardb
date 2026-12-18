<?php
/**
 * Contract C8: headers and removed WordPress files.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Unit;

use HappyPrime\SharDB\Tests\Support\Env;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Reads the plugin header, the readme, and the drop-in source.
 */
final class MetadataTest extends TestCase {

	/**
	 * Boots so get_file_data() exists.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		Env::boot();
	}

	/**
	 * The plugin header declares the version and the PHP and WordPress floors.
	 */
	public function test_plugin_header(): void {
		$header = get_file_data(
			Env::repo_dir() . '/shardb-admin.php',
			array(
				'version'  => 'Version',
				'requires' => 'Requires at least',
				'php'      => 'Requires PHP',
			)
		);

		$this->assertSame(
			array(
				'version'  => '3.0.0',
				'requires' => '6.9',
				'php'      => '8.2',
			),
			$header
		);
	}

	/**
	 * The readme declares the same version and floors.
	 */
	public function test_readme_header(): void {
		$header = get_file_data(
			Env::repo_dir() . '/readme.txt',
			array(
				'stable'   => 'Stable tag',
				'requires' => 'Requires at least',
				'php'      => 'Requires PHP',
			)
		);

		$this->assertSame(
			array(
				'stable'   => '3.0.0',
				'requires' => '6.9',
				'php'      => '8.2',
			),
			$header
		);
	}

	/**
	 * The drop-in does not load wp-db.php, which core deprecated in 6.1.
	 */
	public function test_drop_in_does_not_load_wp_db_php(): void {
		$this->assertStringNotContainsString( 'wp-db.php', (string) file_get_contents( Env::repo_dir() . '/db.php' ) );
	}
}
