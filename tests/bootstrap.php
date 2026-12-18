<?php
/**
 * PHPUnit bootstrap file for the Staged Edits tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests;

use Yoast\WPTestUtils\WPIntegration;

require_once dirname( __DIR__ ) . '/vendor/yoast/wp-test-utils/src/WPIntegration/bootstrap-functions.php';

/*
 * WordPress is loaded for everything but the unit suite, which is the only
 * suite that runs without it. A run that names no suite, or filters by test
 * name, is an integration run.
 */
$staged_edits_argv    = $GLOBALS['argv'] ?? array();
$staged_edits_is_unit = false;

foreach ( $staged_edits_argv as $staged_edits_key => $staged_edits_arg ) {
	if ( '--testsuite=unit' === $staged_edits_arg ) {
		$staged_edits_is_unit = true;
	}

	if ( '--testsuite' === $staged_edits_arg && 'unit' === ( $staged_edits_argv[ $staged_edits_key + 1 ] ?? '' ) ) {
		$staged_edits_is_unit = true;
	}
}

if ( $staged_edits_is_unit ) {
	/*
	 * Every plugin file refuses to load outside WordPress. The unit suite is
	 * outside WordPress on purpose, so it says where WordPress would have been.
	 */
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}

	require_once dirname( __DIR__ ) . '/vendor/autoload.php';

	return;
}

$staged_edits_tests_dir = WPIntegration\get_path_to_wp_test_dir();

// Give access to tests_add_filter() function.
require_once $staged_edits_tests_dir . '/includes/functions.php';

// Manually load the plugin being tested.
\tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__ ) . '/staged-edits.php';
	}
);

/*
 * Bootstrap WordPress. This will also load the Composer autoload file, the PHPUnit Polyfills
 * and the custom autoloader for the TestCase and the mock object classes.
 */
WPIntegration\bootstrap_it();
