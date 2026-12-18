<?php
/**
 * Removes the plugin's bookkeeping when the plugin is deleted.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What deleting the plugin takes with it, and what it leaves.
 *
 * It removes what only means something while the plugin runs: the stored-state
 * version, the pending scheduled publishes, and any lock a request left behind.
 *
 * It leaves every staged copy, and the post meta that ties each to its
 * published post. A staged copy is somebody's unpublished work, and deleting a
 * plugin is not a decision to throw that work away. Installing the plugin again
 * finds every copy as it was left. To remove the copies too, discard them
 * first: `wp staged-edits list` names them.
 *
 * Loaded by `uninstall.php`, which WordPress runs with the plugin inactive, so
 * this file may not rely on anything else in the plugin having been loaded.
 *
 * @since 0.3.0
 */
final class Uninstall {

	/**
	 * Option holding the stored-state version.
	 */
	private const SCHEMA_OPTION = 'staged_edits_schema';

	/**
	 * The scheduled publish's cron hook.
	 */
	private const CRON_HOOK = 'staged_edits_publish_scheduled';

	/**
	 * How many sites of a network are cleaned in one query.
	 */
	private const SITES_PER_PAGE = 100;

	/**
	 * Cleans up the site, or every site of a network.
	 *
	 * @since 0.3.0
	 *
	 * @return void
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			self::clean_site();

			return;
		}

		$offset = 0;

		do {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => self::SITES_PER_PAGE,
					'offset' => $offset,
				)
			);

			foreach ( $site_ids as $site_id ) {
				// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Only options and cron are touched, and each is read through the switched site's own tables.
				switch_to_blog( (int) $site_id );
				self::clean_site();
				restore_current_blog();
			}

			$offset += self::SITES_PER_PAGE;
			$found   = count( $site_ids );
		} while ( self::SITES_PER_PAGE === $found );
	}

	/**
	 * Removes the current site's bookkeeping.
	 *
	 * @since 0.3.0
	 *
	 * @return void
	 */
	public static function clean_site(): void {
		global $wpdb;

		delete_option( self::SCHEMA_OPTION );

		wp_unschedule_hook( self::CRON_HOOK );

		/*
		 * Locks are only stored as options on a site with no persistent object
		 * cache, and each is released when its request ends, so anything found
		 * here was left by a request that died. Their names end in the ID of
		 * the post they were taken for, so they are found by pattern.
		 */
		$locks = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Core has no way to list options by prefix, and this runs once, on uninstall.
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1000",
				$wpdb->esc_like( 'staged_edits_' ) . '%' . $wpdb->esc_like( '.lock' )
			)
		);

		foreach ( $locks as $lock ) {
			delete_option( $lock );
		}
	}
}
