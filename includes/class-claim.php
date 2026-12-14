<?php
/**
 * A short-lived claim that only one request can hold.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets exactly one request at a time do something to a post.
 *
 * Two operations in this plugin read a post's state and then act on it:
 * publishing a staged copy, and creating one. Two requests doing either at
 * once both read "nothing in progress" and both go ahead, unless something
 * that cannot be read-then-written stands in between.
 *
 * `wp_cache_add()` is that thing, but only with a persistent object cache.
 * Without one the cache is a PHP array private to the request: every request
 * adds its key to its own empty array and every one of them succeeds. The
 * claim was real on VIP and decorative everywhere else.
 *
 * So there are two mechanisms, chosen by what the site has:
 *
 * - With a persistent object cache, `wp_cache_add()`, which the cache server
 *   makes atomic.
 * - Without one, core's own lock for updates, `WP_Upgrader::create_lock()`: a
 *   row in the options table whose unique key makes the insert atomic in the
 *   database. It is core's code rather than a query of this plugin's own, and
 *   it expires a lock left behind by a request that died holding it.
 *
 * Neither is a guarantee on its own. A cache flush, or a lock outliving its
 * holder until it expires, can let a second request through, which is why the
 * operations behind a claim also check their own state once they hold it.
 */
final class Claim {

	/**
	 * Object cache group.
	 */
	private const GROUP = 'staged_edits';

	/**
	 * Prefix for the lock's option name on a site without an object cache.
	 */
	private const LOCK_PREFIX = 'staged_edits_';

	/**
	 * Claims taken by this request through core's lock, keyed by name.
	 *
	 * Core's lock is released by name alone, so a request that never took one
	 * must not release it: it would be releasing somebody else's.
	 *
	 * @var array<string, true>
	 */
	private static array $held = array();

	/**
	 * Takes a claim, if nobody else holds it.
	 *
	 * @param string $name What is being claimed, unique per post and operation.
	 * @param int    $ttl  Seconds after which a claim left behind is void.
	 * @return bool True when this request now holds the claim.
	 */
	public static function take( string $name, int $ttl ): bool {
		if ( wp_using_ext_object_cache() ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.LowExpiryCacheTime.CacheTimeUndetermined -- Every caller passes 300 seconds or more; the sniff cannot resolve the argument.
			return (bool) wp_cache_add( $name, 1, self::GROUP, $ttl );
		}

		if ( ! self::load_core_lock() ) {
			// No lock is available at all. Proceeding is what this plugin did
			// before it had one, and the operations check their own state.
			return true;
		}

		if ( ! \WP_Upgrader::create_lock( self::LOCK_PREFIX . $name, $ttl ) ) {
			return false;
		}

		self::$held[ $name ] = true;

		return true;
	}

	/**
	 * Gives a claim back.
	 *
	 * @param string $name The claim to release.
	 * @return void
	 */
	public static function release( string $name ): void {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_delete( $name, self::GROUP );

			return;
		}

		if ( ! isset( self::$held[ $name ] ) ) {
			return;
		}

		unset( self::$held[ $name ] );

		if ( self::load_core_lock() ) {
			\WP_Upgrader::release_lock( self::LOCK_PREFIX . $name );
		}
	}

	/**
	 * Makes core's lock available outside the admin.
	 *
	 * @return bool True when `WP_Upgrader` can be used.
	 */
	private static function load_core_lock(): bool {
		if ( class_exists( '\WP_Upgrader', false ) ) {
			return true;
		}

		$file = ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		if ( ! is_readable( $file ) ) {
			return false;
		}

		require_once $file;

		return class_exists( '\WP_Upgrader', false );
	}
}
