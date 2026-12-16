<?php
/**
 * Item 13: tests must refuse to run unless the database name ends in "_tests".
 *
 * @package AlmostOut\Tests
 */

namespace AlmostOut\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Guard tests.
 */
class GuardTest extends TestCase {

	public function test_live_database_names_are_rejected() {
		$this->assertFalse( almostout_tests_db_name_is_safe( 'wordpress' ) );
		$this->assertFalse( almostout_tests_db_name_is_safe( 'wordpress_tests_backup' ) );
		$this->assertFalse( almostout_tests_db_name_is_safe( 'tests' ) );
		$this->assertFalse( almostout_tests_db_name_is_safe( '_tests' ) );
		$this->assertFalse( almostout_tests_db_name_is_safe( 'shop_tests; DROP DATABASE wordpress' ) );
		$this->assertFalse( almostout_tests_db_name_is_safe( '' ) );
		$this->assertFalse( almostout_tests_db_name_is_safe( null ) );
	}

	public function test_test_database_names_are_accepted() {
		$this->assertTrue( almostout_tests_db_name_is_safe( 'wordpress_almostout_tests' ) );
	}

	public function test_current_run_uses_a_tests_database() {
		$this->assertStringEndsWith( '_tests', DB_NAME );
		global $wpdb;
		$this->assertSame( DB_NAME, $wpdb->get_var( 'SELECT DATABASE()' ) );
	}

	public function test_guard_exits_with_error_for_unsafe_name() {
		$cmd = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg(
			'require ' . var_export( dirname( __DIR__ ) . '/guard.php', true ) . '; almostout_tests_assert_safe_db("wordpress"); echo "CONTINUED";'
		) . ' 2>&1';
		exec( $cmd, $output, $code );
		$this->assertSame( 1, $code );
		$this->assertStringNotContainsString( 'CONTINUED', implode( "\n", $output ) );
		$this->assertStringContainsString( 'aborted', implode( "\n", $output ) );
	}
}
