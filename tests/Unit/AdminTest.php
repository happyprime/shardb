<?php
/**
 * The admin plugin's site to database lookup.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Unit;

use HappyPrime\SharDB\Tests\Support\Env;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Checks shardb_get_ds_part_from_blog_id() against the 16-partition layout.
 */
final class AdminTest extends TestCase {

	/**
	 * Boots the layout and loads the admin plugin.
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();
		Env::boot();
		require_once Env::repo_dir() . '/shardb-admin.php';
	}

	/**
	 * Puts back the config globals.
	 */
	protected function tear_down(): void {
		Env::restore();
		$GLOBALS['enable_home_db'] = false;
		parent::tear_down();
	}

	/**
	 * A site's tables are in the partition its hash names.
	 */
	public function test_hashed_site(): void {
		$this->assertSame(
			array(
				'dataset'   => Env::DATASET,
				'hash'      => '8',
				'partition' => 8,
			),
			shardb_get_ds_part_from_blog_id( 7 )
		);
	}

	/**
	 * A VIP site's tables are in its VIP database's partition.
	 */
	public function test_vip_site(): void {
		add_vip_blog( 24, 'vip1' );

		$this->assertSame(
			array(
				'dataset'   => Env::DATASET,
				'hash'      => 'vip1',
				'partition' => 17,
			),
			shardb_get_ds_part_from_blog_id( 24 )
		);
	}

	/**
	 * With the home database on, site 1's tables are in it.
	 */
	public function test_main_site_with_home(): void {
		$GLOBALS['enable_home_db']                      = true;
		$GLOBALS['db_ds_parts'][ Env::PREFIX . 'home' ] = Env::DATASET . '_16';
		add_vip_blog( 1, 'home' );

		$this->assertSame(
			array(
				'dataset'   => Env::DATASET,
				'hash'      => 'home',
				'partition' => 16,
			),
			shardb_get_ds_part_from_blog_id( 1 )
		);
	}

	/**
	 * With the home database off, site 1's tables are in the global database.
	 */
	public function test_main_site_without_home(): void {
		$this->assertSame(
			array(
				'dataset'   => 'global',
				'hash'      => 'global',
				'partition' => 0,
			),
			shardb_get_ds_part_from_blog_id( 1 )
		);
	}
}
