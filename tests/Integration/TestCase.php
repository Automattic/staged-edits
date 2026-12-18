<?php
/**
 * Base class for the integration tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * A test that runs inside a loaded WordPress.
 *
 * Containment and fail-safe behavior are properties of WordPress core, not
 * of this plugin's code, so these tests run against a real WordPress rather
 * than mocks.
 */
abstract class TestCase extends WPIntegrationTestCase {
}
