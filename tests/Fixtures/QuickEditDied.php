<?php
/**
 * The exception a refused Quick Edit becomes in a test.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Fixtures;

use Exception;

/**
 * What a refusal looks like from a test's point of view.
 *
 * `wp_die()` is the mechanism chosen because core's `inline-edit-post.js`
 * renders a non-row response as its own inline error notice. A test cannot let
 * the process die, so it swaps in a handler that throws this instead and reads
 * the message off it.
 */
class QuickEditDied extends Exception {}
