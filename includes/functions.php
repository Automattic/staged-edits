<?php
/**
 * Public functions.
 *
 * Plain functions, kept apart from the classes, so an integration can guard a
 * call with `function_exists()` without knowing the class layout.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits;

use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether a post is a staged copy.
 *
 * The documented public predicate, as a plain function so a one-line
 * `function_exists()` guard works without knowing the class layout.
 *
 * @since 0.1.0
 *
 * @param int|WP_Post|null $post Post to test.
 * @return bool True when the post is a staged copy.
 */
function is_staged( $post ): bool {
	return Events::is_staged( $post );
}
