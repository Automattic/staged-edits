<?php
/**
 * Write guard tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use StagedEdits\Staged_Copy_Repository;

/**
 * The autosave bail, on its own because it needs a constant it cannot take back.
 *
 * `DOING_AUTOSAVE` is a define, so it lasts the rest of the process. Each test
 * here runs in a process of its own, so the constant ends with the test and
 * the rest of the suite can run in any order.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class WriteGuardAutosaveTest extends TestCase {

	/**
	 * A write to the published row is refused even from inside an autosave request.
	 *
	 * `DOING_AUTOSAVE` describes the request, not the write. Core's own autosave
	 * of a published post writes a revision row and never reaches the published
	 * one, so anything that does is somebody else's write -- an integration
	 * hooked into the autosave -- and the copy holds the lock against it.
	 */
	public function test_a_write_to_the_published_post_during_an_autosave_is_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Launches in June.',
			)
		);

		$staged_copy = Staged_Copy_Repository::establish( get_post( $live_id ) );

		$blocked = 0;

		add_action(
			'staged_edits_write_blocked',
			static function () use ( &$blocked ): void {
				++$blocked;
			}
		);

		$this->doing_autosave();

		$result = wp_update_post( wp_slash( array( 'ID' => $live_id, 'post_content' => 'Launches in July.' ) ) );

		clean_post_cache( $live_id );
		clean_post_cache( $staged_copy->ID );

		$this->assertSame( 0, $result );
		$this->assertSame( 'Launches in June.', (string) get_post_field( 'post_content', $live_id ) );
		$this->assertSame( 'Launches in June.', (string) get_post_field( 'post_content', $staged_copy->ID ) );
		$this->assertSame( 1, $blocked );
	}

	/**
	 * Core's own autosave of a published post with a copy still works.
	 *
	 * It writes a revision row, which the guard has no reason to match. This is
	 * the editor's crash recovery, and refusing it would be the lock reaching
	 * past the three fields it is scoped to.
	 */
	public function test_an_ordinary_autosave_still_writes_its_revision(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( $user_id );

		$live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => $user_id,
				'post_content' => 'Launches in June.',
			)
		);

		Staged_Copy_Repository::establish( get_post( $live_id ) );

		$this->doing_autosave();

		require_once ABSPATH . 'wp-admin/includes/post.php';

		$autosave_id = wp_create_post_autosave(
			wp_slash(
				array(
					'post_ID'      => $live_id,
					'post_type'    => 'post',
					'post_title'   => get_post_field( 'post_title', $live_id ),
					'post_content' => 'Typed but not saved.',
					'post_excerpt' => '',
				)
			)
		);

		$this->assertIsInt( $autosave_id );
		$this->assertGreaterThan( 0, $autosave_id );
		$this->assertSame( 'Typed but not saved.', (string) get_post_field( 'post_content', $autosave_id ) );

		clean_post_cache( $live_id );

		$this->assertSame( 'Launches in June.', (string) get_post_field( 'post_content', $live_id ) );
	}

	/**
	 * A first save during an autosave request stages nothing and publishes as core.
	 *
	 * With no copy there is nothing to protect, and staging text out of an
	 * autosave request would stage words the author has not decided to keep.
	 */
	public function test_a_first_write_during_an_autosave_stages_nothing(): void {
		$editor = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'editor' ) ) );

		wp_set_current_user( $editor->ID );

		$live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Launches in June.',
			)
		);

		$this->doing_autosave();

		wp_update_post( wp_slash( array( 'ID' => $live_id, 'post_content' => 'Launches in July.' ) ) );

		$this->assertNull( Staged_Copy_Repository::find_for_live( $live_id ) );
	}

	/**
	 * Marks the rest of this process as an autosave request.
	 *
	 * @return void
	 */
	private function doing_autosave(): void {
		if ( ! defined( 'DOING_AUTOSAVE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's own constant, which core offers no other way to simulate: there is no wp_doing_autosave().
			define( 'DOING_AUTOSAVE', true );
		}
	}
}
