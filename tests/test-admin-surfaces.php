<?php
/**
 * Classic editor meta box removal tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests;

use StagedEdits\Staged_Copy_Repository;
use WP_UnitTestCase;

/**
 * Proves the classic editor takes the same controls off a staged copy's
 * screen that `unstageable-fields.js` takes off the block editor's.
 */
class Test_Admin_Surfaces extends WP_UnitTestCase {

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
	 * Stages a published post, and registers the meta boxes core would have
	 * by the time `add_meta_boxes` fires.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->live_id        = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$this->staged_copy_id = Staged_Copy_Repository::create( get_post( $this->live_id ) )->ID;

		$this->register_default_meta_boxes();
	}

	/**
	 * Clears the meta box registry so nothing here leaks into another file's
	 * tests -- unlike post and option data, `$wp_meta_boxes` is a bare PHP
	 * global, not something a database transaction rolls back.
	 */
	public function tear_down(): void {
		global $wp_meta_boxes;

		unset( $wp_meta_boxes['post'] );

		parent::tear_down();
	}

	/**
	 * Registers the same meta boxes, at the same ids and contexts, core
	 * registers for a post before `add_meta_boxes` fires. What this file
	 * proves is that this plugin's own removal runs after them and finds
	 * them -- core registering them by these names is core's own behaviour,
	 * not this plugin's to test.
	 *
	 * @return void
	 */
	private function register_default_meta_boxes(): void {
		foreach ( array( 'slugdiv', 'authordiv', 'commentstatusdiv', 'commentsdiv' ) as $id ) {
			add_meta_box( $id, $id, '__return_null', 'post', 'normal' );
		}

		foreach ( array( 'postimagediv', 'pageparentdiv', 'formatdiv' ) as $id ) {
			add_meta_box( $id, $id, '__return_null', 'post', 'side' );
		}

		// The two taxonomy boxes core itself registers for a post: category
		// hierarchical (`<tax>div`), tags flat (`tagsdiv-<tax>`).
		add_meta_box( 'categorydiv', 'categorydiv', '__return_null', 'post', 'side' );
		add_meta_box( 'tagsdiv-post_tag', 'tagsdiv-post_tag', '__return_null', 'post', 'side' );
	}

	/**
	 * Every box this ticket names, and the context it registers in.
	 *
	 * @return array<string, string> Meta box id to context.
	 */
	private function removable_boxes(): array {
		return array(
			'slugdiv'          => 'normal',
			'authordiv'        => 'normal',
			'commentstatusdiv' => 'normal',
			'commentsdiv'      => 'normal',
			'postimagediv'     => 'side',
			'pageparentdiv'    => 'side',
			'formatdiv'        => 'side',
			'categorydiv'      => 'side',
			'tagsdiv-post_tag' => 'side',
		);
	}

	/**
	 * Whether a meta box is currently registered, at any priority.
	 *
	 * Core's own `remove_meta_box()` does not unset the entry; it writes
	 * `false` over it at every priority, which is what the render loop in
	 * `wp-admin/includes/template.php` checks for. `isset()` is therefore
	 * the wrong test here -- a removed box is still "set", to `false` --
	 * and `!empty()` is what actually answers "would this still render".
	 *
	 * @param string $id      Meta box id.
	 * @param string $context Meta box context.
	 * @return bool True when it is still registered.
	 */
	private function box_exists( string $id, string $context ): bool {
		global $wp_meta_boxes;

		if ( empty( $wp_meta_boxes['post'][ $context ] ) ) {
			return false;
		}

		foreach ( $wp_meta_boxes['post'][ $context ] as $boxes ) {
			if ( ! empty( $boxes[ $id ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Every one of these boxes is gone on a staged copy's own screen.
	 */
	public function test_unstageable_meta_boxes_are_removed_on_a_staged_copy(): void {
		do_action( 'add_meta_boxes', 'post', get_post( $this->staged_copy_id ) );

		foreach ( $this->removable_boxes() as $id => $context ) {
			$this->assertFalse( $this->box_exists( $id, $context ), "$id should have been removed on the staged copy." );
		}
	}

	/**
	 * The published post this copy stages a change to keeps every one of
	 * them: these are exactly the fields that still save straight to it.
	 */
	public function test_unstageable_meta_boxes_stay_on_the_published_post(): void {
		do_action( 'add_meta_boxes', 'post', get_post( $this->live_id ) );

		foreach ( $this->removable_boxes() as $id => $context ) {
			$this->assertTrue( $this->box_exists( $id, $context ), "$id should not have been removed on the published post." );
		}
	}

	/**
	 * An ordinary post with no staged copy at all keeps every one of them
	 * too.
	 */
	public function test_unstageable_meta_boxes_stay_on_an_ordinary_post(): void {
		$ordinary = self::factory()->post->create( array( 'post_status' => 'publish' ) );

		do_action( 'add_meta_boxes', 'post', get_post( $ordinary ) );

		foreach ( $this->removable_boxes() as $id => $context ) {
			$this->assertTrue( $this->box_exists( $id, $context ) );
		}
	}

	/**
	 * The request the classic editor sends when its Publish box saves a staged copy.
	 *
	 * The status menu has no entry for the staged status, so the browser
	 * submits the first one it does have, and each button adds a status of its
	 * own.
	 *
	 * @param array<string, string> $button The button pressed, as the form submits it.
	 * @return void
	 */
	private function seed_classic_save( array $button ): void {
		$_POST = array_merge(
			array(
				'action'      => 'editpost',
				'post_ID'     => (string) $this->staged_copy_id,
				'post_type'   => 'post',
				'post_status' => 'pending',
				'visibility'  => 'public',
				'post_title'  => 'Meridian Active, Fall collection',
				'content'     => 'Typed into the classic editor.',
				'excerpt'     => '',
			),
			$button
		);
	}

	/**
	 * A classic save of a staged copy saves the copy.
	 *
	 * Every one of these requests asked for a status the copy may not have,
	 * so every one was refused: the text was dropped and the screen said "Post
	 * updated."
	 *
	 * @dataProvider data_classic_buttons
	 *
	 * @param array<string, string> $button The button pressed.
	 */
	public function test_a_classic_save_of_a_staged_copy_saves_it( array $button ): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->seed_classic_save( $button );

		\StagedEdits\Admin_Surfaces::keep_classic_save_staged();

		edit_post();

		clean_post_cache( $this->staged_copy_id );

		$this->assertSame( 'Typed into the classic editor.', get_post_field( 'post_content', $this->staged_copy_id ) );
		$this->assertSame( 'Meridian Active, Fall collection', get_post_field( 'post_title', $this->staged_copy_id ) );
		$this->assertSame( \StagedEdits\Status::NAME, get_post_field( 'post_status', $this->staged_copy_id ) );
		$this->assertSame( 0, \StagedEdits\Write_Guard::write_blocked_for( $this->staged_copy_id ) );

		$_POST = array();
	}

	/**
	 * Without that handler, the same request is refused: the fault being fixed.
	 *
	 * Kept as a test so the handler above is known to be what makes the
	 * difference, and the refusal underneath it is known to still hold.
	 */
	public function test_the_same_save_without_the_handler_is_refused(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->seed_classic_save( array( 'save' => 'Save Draft' ) );

		edit_post();

		clean_post_cache( $this->staged_copy_id );

		$this->assertNotSame( 'Typed into the classic editor.', get_post_field( 'post_content', $this->staged_copy_id ) );
		$this->assertSame( \StagedEdits\Status::NAME, get_post_field( 'post_status', $this->staged_copy_id ) );
		$this->assertSame( $this->staged_copy_id, \StagedEdits\Write_Guard::write_blocked_for( $this->staged_copy_id ) );

		$_POST = array();
	}

	/**
	 * The classic editor's submit buttons, as each arrives in the request.
	 *
	 * @return array<string, array{0: array<string, string>}>
	 */
	public function data_classic_buttons(): array {
		return array(
			'Publish'            => array( array( 'publish' => 'Publish' ) ),
			'Save Draft'         => array( array( 'save' => 'Save Draft' ) ),
			'Save as Pending'    => array( array( 'save' => 'Save as Pending' ) ),
			'Private visibility' => array(
				array(
					'save'       => 'Update',
					'visibility' => 'private',
				),
			),
		);
	}

	/**
	 * The published post's own classic save is not touched.
	 */
	public function test_a_classic_save_of_another_post_is_left_alone(): void {
		$_POST = array(
			'action'      => 'editpost',
			'post_ID'     => (string) $this->live_id,
			'post_status' => 'draft',
			'publish'     => 'Publish',
		);

		\StagedEdits\Admin_Surfaces::keep_classic_save_staged();

		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Reading back the request this test seeded two statements above.
		$this->assertSame( 'draft', $_POST['post_status'] );
		$this->assertSame( 'Publish', $_POST['publish'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput

		$_POST = array();
	}

	/**
	 * A status write to a copy that is refused does not report "Post updated."
	 *
	 * The refusal is recorded against the copy, so the redirect drops core's
	 * success message and the screen says what happened.
	 */
	public function test_a_refused_status_write_to_a_copy_is_reported(): void {
		wp_update_post(
			array(
				'ID'           => $this->staged_copy_id,
				'post_status'  => 'draft',
				'post_content' => 'This will be refused.',
			)
		);

		$this->assertSame( $this->staged_copy_id, \StagedEdits\Write_Guard::write_blocked_for( $this->staged_copy_id ) );

		$location = \StagedEdits\Admin_Surfaces::report_refused_save( 'post.php?post=' . $this->staged_copy_id . '&action=edit&message=1', $this->staged_copy_id );

		$this->assertStringNotContainsString( 'message=1', $location );
		$this->assertStringContainsString( 'staged_edits_blocked=1', $location );

		$_GET['staged_edits_blocked'] = '1';
		$GLOBALS['post']              = get_post( $this->staged_copy_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The edit screen's own global, which the notice reads; unset below.

		ob_start();
		\StagedEdits\Admin_Surfaces::refused_save_notice();
		$notice = (string) ob_get_clean();

		unset( $_GET['staged_edits_blocked'], $GLOBALS['post'] );

		$this->assertStringContainsString( 'This change was not saved.', $notice );
		$this->assertStringContainsString( 'stay staged', $notice );
	}
}
