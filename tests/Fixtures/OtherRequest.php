<?php
/**
 * Stands in for a second request, for tests about two requests colliding.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Fixtures;

use StagedEdits\Staged_Copy_Repository;
use StagedEdits\Status;

/**
 * Does what another PHP process would have done, where this one cannot see it.
 *
 * A test has one process, and the races in this plugin are between two. What
 * makes them races is that each process answers "is there a staged copy?" from
 * its own object cache, which on a site with no persistent cache is private to
 * the request. So the other request is simulated by its effect: its rows are
 * written straight to the database, past the cache, leaving this process
 * holding the stale "no copy" answer it would really be holding.
 */
final class OtherRequest {

	/**
	 * Creates and links a staged copy as another request would have.
	 *
	 * The caller's cached answer for the published post is primed first, so it
	 * is the stale one.
	 *
	 * @param int    $live_id Published post ID.
	 * @param string $content The other editor's staged content.
	 * @return int The other request's staged copy ID.
	 */
	public static function stages( int $live_id, string $content = 'Staged by somebody else.' ): int {
		global $wpdb;

		// What this request believes: no copy.
		get_post_meta( $live_id, Staged_Copy_Repository::STAGED_COPY_META, true );

		$live = get_post( $live_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Deliberately past the cache: that is the other request.
		$wpdb->insert(
			$wpdb->posts,
			array(
				'post_type'         => $live->post_type,
				'post_status'       => Status::NAME,
				'post_title'        => $live->post_title,
				'post_content'      => $content,
				'post_excerpt'      => $live->post_excerpt,
				'post_author'       => $live->post_author,
				'post_name'         => Staged_Copy_Repository::staged_copy_slug( $live_id ),
				'post_date'         => $live->post_date,
				'post_date_gmt'     => $live->post_date_gmt,
				'post_modified'     => $live->post_modified,
				'post_modified_gmt' => $live->post_modified_gmt,
				'to_ping'           => '',
				'pinged'            => '',
				'post_content_filtered' => '',
			)
		);

		$copy_id = (int) $wpdb->insert_id;

		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $copy_id,
				'meta_key'   => Staged_Copy_Repository::LIVE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- An insert, not a query.
				'meta_value' => (string) $live_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- An insert, not a query.
			)
		);

		$wpdb->insert(
			$wpdb->postmeta,
			array(
				'post_id'    => $live_id,
				'meta_key'   => Staged_Copy_Repository::STAGED_COPY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- An insert, not a query.
				'meta_value' => (string) $copy_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- An insert, not a query.
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return $copy_id;
	}

	/**
	 * How many staged copies of a post exist in the database.
	 *
	 * @param int $live_id Published post ID.
	 * @return int The count.
	 */
	public static function copies_of( int $live_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Counting rows past the cache is the point.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = %s AND post_name = %s",
				Status::NAME,
				Staged_Copy_Repository::staged_copy_slug( $live_id )
			)
		);
	}
}
