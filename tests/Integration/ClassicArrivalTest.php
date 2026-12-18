<?php
/**
 * Quick Edit refusal and Classic Editor arrival tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use StagedEdits\Admin_Surfaces;
use StagedEdits\Capabilities;
use StagedEdits\Post_List;
use StagedEdits\Review_Link;
use StagedEdits\Staged_Copy_Repository;
use WP_Post;

/**
 * Where a classic-editor save lands, and what it says when it gets there.
 *
 * `edit_post()` returns the post ID whatever `wp_update_post()` returned, so the
 * guard's containment is invisible to `post.php`: the row is untouched and the
 * classic editor still reports success. These two surfaces are what say
 * otherwise, and they have to say it themselves.
 */
class ClassicArrivalTest extends TestCase {

	/**
	 * The published post.
	 *
	 * @var int
	 */
	private int $live_id;

	/**
	 * A user whose saves stage.
	 *
	 * @var int
	 */
	private int $editor_id;

	/**
	 * Publishes a post and loads the admin functions these surfaces run beside.
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$editor = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$editor->add_cap( 'publish_posts', false );
		$this->editor_id = $editor->ID;

		// No role holds the direct-publish capability, so the user whose classic
		// save publishes is one a site granted it to.
		$publisher = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$publisher->add_cap( Capabilities::PUBLISH_DIRECTLY_POSTS );

		wp_set_current_user( $publisher->ID );

		$this->live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Meridian Active, Summer collection',
				'post_content' => 'Launches in June.',
			)
		);
	}

	/**
	 * Restores the page the guard reads to name the classic channel.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['pagenow'] );

		parent::tearDown();
	}

	/**
	 * Saves as the classic editor does, returning where post.php would send them.
	 *
	 * @return string The redirect location.
	 */
	private function classic_save(): string {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The admin page name is the only signal core offers for the classic channel, so the test has to stand where that save stands. `tear_down()` puts it back.
		$GLOBALS['pagenow'] = 'post.php';

		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => 'Launches in July.' ) ) );

		return (string) apply_filters(
			'redirect_post_location',
			add_query_arg( 'message', 1, (string) get_edit_post_link( $this->live_id, 'raw' ) ),
			$this->live_id
		);
	}

	/**
	 * Stands the request on an edit screen, in one editor or the other.
	 *
	 * `WP_Screen` reports the post screen as a block editor by default, and each
	 * editor corrects it on the way in: `wp-admin/edit-form-advanced.php` sets it
	 * false and `wp-admin/edit-form-blocks.php` sets it true, both before
	 * `admin-header.php` fires `admin_notices`. This is that, and nothing else.
	 *
	 * @param bool $block_editor Which editor is rendering.
	 * @return void
	 */
	private function on_edit_screen( bool $block_editor ): void {
		set_current_screen( 'post' );
		get_current_screen()->is_block_editor( $block_editor );
	}

	/**
	 * A staged classic save redirects to the staged copy, flagged as an arrival.
	 */
	public function test_a_staged_classic_save_lands_on_the_staged_copy(): void {
		$location = $this->classic_save();

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertStringContainsString( 'post=' . $staged_copy->ID, $location );
		$this->assertStringContainsString( 'staged_edits_forked=1', $location );

		clean_post_cache( $this->live_id );

		$this->assertSame( 'Launches in June.', (string) get_post_field( 'post_content', $this->live_id ) );
	}

	/**
	 * A save that stages nothing keeps core's own redirect.
	 */
	public function test_a_publishing_classic_save_keeps_cores_redirect(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above; `tear_down()` puts it back.
		$GLOBALS['pagenow'] = 'post.php';

		$default = add_query_arg( 'message', 1, (string) get_edit_post_link( $this->live_id, 'raw' ) );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => 'Launches in July.' ) ) );

		$this->assertSame(
			$default,
			(string) apply_filters( 'redirect_post_location', $default, $this->live_id )
		);
	}

	/**
	 * The arrival notice on the classic edit screen carries the routes the drift notice never gives it.
	 */
	public function test_the_arrival_notice_renders_with_its_routes(): void {
		$this->classic_save();

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$_GET['post']         = (string) $staged_copy->ID;
		$_GET['staged_edits_forked'] = '1';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- `post.php` sets this global before `admin_notices` fires, and the notice reads the post being edited from it. Unset again below.
		$GLOBALS['post'] = $staged_copy;

		$this->on_edit_screen( false );

		ob_start();
		Admin_Surfaces::arrival_notice();
		$notice = (string) ob_get_clean();

		unset( $GLOBALS['post'] );

		$this->assertStringContainsString( 'Your edit was staged', $notice );
		/*
		 * Compared with entities decoded on both sides. The separator in these
		 * URLs is written `&`, `&#038;`, or `&amp;` depending on which of
		 * `wp_nonce_url()`, `esc_url()`, and `wp_kses_post()` touched it last,
		 * and none of those differences is what this test is about.
		 */
		$decoded = html_entity_decode( $notice, ENT_QUOTES );

		$this->assertStringContainsString(
			html_entity_decode( Review_Link::for_staged_copy( $staged_copy->ID ), ENT_QUOTES ),
			$decoded
		);
		$this->assertStringContainsString( 'Review staged changes', $notice );
		$this->assertStringContainsString(
			html_entity_decode( Post_List::discard_url( $this->live_id ), ENT_QUOTES ),
			$decoded
		);
		$this->assertStringContainsString( 'Discard staged changes', $notice );
		$this->assertStringContainsString( 'post=' . $this->live_id, $notice );
		$this->assertStringContainsString( 'block editor', $notice );
	}

	/**
	 * The block editor gets no server-rendered notice; it has its own.
	 */
	public function test_the_block_editor_screen_renders_no_notice(): void {
		$this->classic_save();

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$_GET['post']         = (string) $staged_copy->ID;
		$_GET['staged_edits_forked'] = '1';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- `post.php` sets this global before `admin_notices` fires, and the notice reads the post being edited from it. Unset again below.
		$GLOBALS['post'] = $staged_copy;

		$this->on_edit_screen( true );

		ob_start();
		Admin_Surfaces::arrival_notice();
		$notice = (string) ob_get_clean();

		unset( $GLOBALS['post'] );

		$this->assertSame( '', $notice );
	}

	/**
	 * A published post's classic screen gets no staged-copy notice.
	 */
	public function test_the_published_posts_screen_renders_no_notice(): void {
		$_GET['post']    = (string) $this->live_id;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above; unset again below.
		$GLOBALS['post'] = get_post( $this->live_id );

		$this->on_edit_screen( false );

		ob_start();
		Admin_Surfaces::arrival_notice();
		$notice = (string) ob_get_clean();

		unset( $GLOBALS['post'] );

		$this->assertSame( '', $notice );
	}
}
