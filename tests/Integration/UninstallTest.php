<?php
/**
 * Uninstall tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use StagedEdits\Scheduled_Publish;
use StagedEdits\Staged_Copy_Repository;
use StagedEdits\Status;
use StagedEdits\Uninstall;
use WP_Post;

/**
 * Proves deleting the plugin removes its bookkeeping and nobody's work.
 */
class UninstallTest extends TestCase {

	/**
	 * The published post.
	 *
	 * @var int
	 */
	private int $live_id;

	/**
	 * Its staged copy.
	 *
	 * @var int
	 */
	private int $staged_copy_id;

	/**
	 * Stages a change and leaves the bookkeeping a running site would have.
	 */
	protected function setUp(): void {
		parent::setUp();

		// Uninstall runs with the plugin inactive, so nothing has loaded this.
		require_once dirname( __DIR__, 2 ) . '/includes/class-uninstall.php';

		$this->live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Meridian Active, Summer collection',
				'post_content' => 'Launches in June.',
			)
		);

		$staged_copy = Staged_Copy_Repository::create( get_post( $this->live_id ) );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );

		$this->staged_copy_id = $staged_copy->ID;

		update_option( 'staged_edits_schema', 4 );
		update_option( 'staged_edits_merge_' . $this->live_id . '.lock', time(), false );
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, Scheduled_Publish::HOOK, array( $this->staged_copy_id ) );
	}

	/**
	 * The stored-state version goes.
	 */
	public function test_the_schema_option_is_removed(): void {
		Uninstall::clean_site();

		$this->assertFalse( get_option( 'staged_edits_schema' ) );
	}

	/**
	 * A scheduled publish cannot fire into a site with no plugin to run it.
	 */
	public function test_pending_scheduled_publishes_are_removed(): void {
		$this->assertNotFalse( wp_next_scheduled( Scheduled_Publish::HOOK, array( $this->staged_copy_id ) ) );

		Uninstall::clean_site();

		$this->assertFalse( wp_next_scheduled( Scheduled_Publish::HOOK, array( $this->staged_copy_id ) ) );
	}

	/**
	 * A lock a dead request left behind goes, and nothing else named like it.
	 */
	public function test_leftover_locks_are_removed_and_other_options_are_not(): void {
		update_option( 'staged_edits_looks_similar', 'kept', false );
		update_option( 'another_plugin.lock', 'kept', false );

		Uninstall::clean_site();

		$this->assertFalse( get_option( 'staged_edits_merge_' . $this->live_id . '.lock' ) );
		$this->assertSame( 'kept', get_option( 'staged_edits_looks_similar' ) );
		$this->assertSame( 'kept', get_option( 'another_plugin.lock' ) );
	}

	/**
	 * The staged copy is somebody's unpublished work, and it stays.
	 */
	public function test_staged_copies_and_their_links_are_kept(): void {
		Uninstall::clean_site();

		$staged_copy = get_post( $this->staged_copy_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( Status::NAME, $staged_copy->post_status );
		$this->assertSame( 'Launches in June.', $staged_copy->post_content );
		$this->assertSame( $this->staged_copy_id, (int) get_post_meta( $this->live_id, Staged_Copy_Repository::STAGED_COPY_META, true ) );
		$this->assertSame( $this->live_id, (int) get_post_meta( $this->staged_copy_id, Staged_Copy_Repository::LIVE_META, true ) );
	}

	/**
	 * The published post is untouched.
	 */
	public function test_the_published_post_is_untouched(): void {
		Uninstall::clean_site();

		$live = get_post( $this->live_id );

		$this->assertSame( 'publish', $live->post_status );
		$this->assertSame( 'Launches in June.', $live->post_content );
	}

	/**
	 * On a network, every site is cleaned, not only the one being viewed.
	 */
	public function test_every_site_of_a_network_is_cleaned(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'There is only one site to clean without a network.' );
		}

		$other = self::factory()->blog->create();

		switch_to_blog( $other );
		update_option( 'staged_edits_schema', 4 );
		restore_current_blog();

		Uninstall::run();

		$this->assertFalse( get_option( 'staged_edits_schema' ) );
		$this->assertFalse( get_blog_option( $other, 'staged_edits_schema' ) );
	}
}
