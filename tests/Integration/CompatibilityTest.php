<?php
/**
 * Contract C8: PHP and WordPress compatibility.
 *
 * Every test in the suite also fails on a PHP deprecation, notice, or warning, through
 * phpunit.xml.dist. PHP itself rejects an override whose signature does not fit core's wpdb
 * when it loads the class, so the matrix run against each WordPress version checks signatures.
 *
 * @package SharDB
 */

namespace HappyPrime\SharDB\Tests\Integration;

use HappyPrime\SharDB\Tests\Support\Env;
use HappyPrime\SharDB\Tests\Support\IntegrationTestCase;
use ReflectionClass;
use SharDB;

/**
 * Checks loading and declared properties.
 */
final class CompatibilityTest extends IntegrationTestCase {

	/**
	 * Loading db-settings.php and the drop-in raises no PHP error and prints nothing.
	 */
	public function test_loading_raises_no_php_issues(): void {
		$this->assertSame( array(), Env::$boot_issues );
		$this->assertSame( '', Env::$boot_output );
		$this->assertInstanceOf( SharDB::class, $GLOBALS['wpdb'] );
	}

	/**
	 * After a varied workload the instance holds no property its class does not declare.
	 */
	public function test_every_property_is_declared(): void {
		$this->db->prepare( 'SELECT %s', 'x' );
		$this->db->get_var( 'SELECT COUNT(*) FROM wp_users' );
		$this->db->get_results( 'SELECT SQL_CALC_FOUND_ROWS ID FROM wp_7_posts LIMIT 1' );
		$this->db->get_var( 'SELECT FOUND_ROWS()' );
		$this->db->query( "UPDATE wp_7_options SET option_value = option_value WHERE option_name = 'siteurl'" );
		$this->db->get_var( 'SELECT COUNT(*) FROM wp_7_posts' );
		$this->db->db_version();

		// Core's own set_blog_id() adds the deprecated old_tables names as dynamic properties.
		$core    = $this->db->old_tables;
		$class   = new ReflectionClass( SharDB::class );
		$dynamic = array();
		foreach ( array_keys( get_object_vars( $this->db ) ) as $name ) {
			if ( ! $class->hasProperty( $name ) && ! in_array( $name, $core, true ) ) {
				$dynamic[] = $name;
			}
		}

		$this->assertSame( array(), $dynamic );
	}
}
