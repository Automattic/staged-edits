<?php
/**
 * Multisite tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests;

use StagedEdits\Capabilities;
use StagedEdits\Staged_Copy_Repository;
use WP_Post;
use WP_UnitTestCase;

/**
 * What changes on a network: the super admin.
 *
 * Skipped on a single site, where there is no such thing. Run with
 * `npm run test:php:multisite`.
 *
 * @group ms-required
 */
class Test_Multisite extends WP_UnitTestCase {

	/**
	 * The published post.
	 *
	 * @var int
	 */
	private int $live_id;

	/**
	 * A network super admin, granted nothing by this plugin.
	 *
	 * @var int
	 */
	private int $super_admin_id;

	/**
	 * Publishes a post and makes a super admin.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Super admins exist only on multisite.' );
		}

		$this->super_admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		grant_super_admin( $this->super_admin_id );

		$this->live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Launches in June.',
			)
		);
	}

	/**
	 * Takes the super admin away again, so it does not outlive the test.
	 */
	public function tear_down(): void {
		if ( is_multisite() ) {
			revoke_super_admin( $this->super_admin_id );
		}

		parent::tear_down();
	}

	/**
	 * A super admin does not publish directly just by being one.
	 *
	 * Core answers yes to every primitive capability for a super admin. No
	 * role holds this one, deliberately, so that answer made every super admin
	 * on a network publish straight to readers with no staged copy.
	 */
	public function test_a_super_admin_stages_by_default(): void {
		$this->assertTrue( is_super_admin( $this->super_admin_id ) );
		$this->assertTrue( user_can( $this->super_admin_id, 'edit_post', $this->live_id ), 'The fixture is not an editor of this post.' );
		$this->assertFalse( user_can( $this->super_admin_id, Capabilities::PUBLISH_DIRECTLY, $this->live_id ) );
	}

	/**
	 * Their save to a published post creates a staged copy.
	 */
	public function test_a_super_admins_save_stages(): void {
		wp_set_current_user( $this->super_admin_id );

		wp_update_post( array( 'ID' => $this->live_id, 'post_content' => 'Launches in July.' ) );

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( 'Launches in June.', get_post_field( 'post_content', $this->live_id ) );
		$this->assertSame( 'Launches in July.', get_post_field( 'post_content', $staged_copy->ID ) );
	}

	/**
	 * A super admin granted the capability publishes directly, like anyone granted it.
	 */
	public function test_a_super_admin_granted_the_capability_publishes_directly(): void {
		get_user_by( 'id', $this->super_admin_id )->add_cap( Capabilities::PUBLISH_DIRECTLY_POSTS );

		$this->assertTrue( user_can( $this->super_admin_id, Capabilities::PUBLISH_DIRECTLY, $this->live_id ) );
	}

	/**
	 * A grant on their role counts as well.
	 */
	public function test_a_grant_on_the_role_counts(): void {
		get_role( 'administrator' )->add_cap( Capabilities::PUBLISH_DIRECTLY_POSTS );

		try {
			$this->assertTrue( user_can( $this->super_admin_id, Capabilities::PUBLISH_DIRECTLY, $this->live_id ) );
		} finally {
			get_role( 'administrator' )->remove_cap( Capabilities::PUBLISH_DIRECTLY_POSTS );
		}
	}

	/**
	 * The filter can grant it, the same way it grants anyone.
	 */
	public function test_the_filter_can_grant_a_super_admin_the_bypass(): void {
		add_filter( 'staged_edits_can_publish_directly', '__return_true' );

		$this->assertTrue( user_can( $this->super_admin_id, Capabilities::PUBLISH_DIRECTLY, $this->live_id ) );
	}

	/**
	 * Being a super admin does not make anyone harder to grant to than an editor.
	 *
	 * The control: an ordinary user with the capability, on the same network.
	 */
	public function test_an_ordinary_granted_user_is_unaffected(): void {
		$editor = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( user_can( $editor, Capabilities::PUBLISH_DIRECTLY, $this->live_id ) );

		$editor->add_cap( Capabilities::PUBLISH_DIRECTLY_POSTS );

		$this->assertTrue( user_can( $editor->ID, Capabilities::PUBLISH_DIRECTLY, $this->live_id ) );
	}
}
