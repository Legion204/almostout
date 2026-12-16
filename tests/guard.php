<?php
/**
 * Safety guard: the WordPress test suite drops and recreates tables, so refuse to run
 * against any database whose name does not end in "_tests".
 *
 * @package AlmostOut\Tests
 */

/**
 * Whether a database name is safe for the test suite.
 *
 * @param mixed $db_name Database name.
 * @return bool
 */
function almostout_tests_db_name_is_safe( $db_name ) {
	return is_string( $db_name ) && 1 === preg_match( '/^[A-Za-z0-9_]+_tests$/', $db_name );
}

/**
 * Abort the run unless the database name is safe.
 *
 * @param mixed $db_name Database name.
 */
function almostout_tests_assert_safe_db( $db_name ) {
	if ( ! almostout_tests_db_name_is_safe( $db_name ) ) {
		fwrite( STDERR, 'AlmostOut tests aborted: database name "' . ( is_string( $db_name ) ? $db_name : '' ) . '" does not end in "_tests".' . PHP_EOL );
		exit( 1 );
	}
}
