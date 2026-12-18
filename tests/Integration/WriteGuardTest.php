<?php
/**
 * Write guard tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use StagedEdits\Capabilities;
use StagedEdits\Drift;
use StagedEdits\Merge;
use StagedEdits\Merge_Marker;
use StagedEdits\Staged_Copy_Repository;
use StagedEdits\Status;
use StagedEdits\Tests\Fixtures\OtherRequest;
use StagedEdits\Write_Guard;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * Proves Tier 1: once a staged copy exists, no write on any transport touches the
 * live post's staged fields, and none touches the copy's either.
 *
 * The refusal replaced a divert, and these tests are where the difference is
 * pinned. The divert also kept the live post intact, so a suite that only checked
 * the live row would have passed on both behaviors. What it did not keep intact
 * was the staged copy: the diverted value was composed against the published row,
 * so it reverted staged work it never carried. Every test below therefore asserts
 * *both* rows, and the staged-copy assertion is the load-bearing one.
 */
class WriteGuardTest extends TestCase {

	/**
	 * The live post's stored content.
	 *
	 * Carries a quote and a backslash on purpose. The guard sits on both sides of
	 * core's unslash, so every value it moves has to be slashed or unslashed
	 * deliberately, and plain text would prove nothing about that.
	 */
	private const LIVE_CONTENT = 'Launches in June. Nadia said "hold" \\ until then.';

	/**
	 * The content an incoming write carries, with the same hazards.
	 */
	private const INCOMING_CONTENT = 'Launches in July. Nadia said "ship it" \\ now.';

	/**
	 * The published post.
	 *
	 * @var int
	 */
	private int $live_id;

	/**
	 * A user who can publish, so nothing here depends on the entry rule.
	 *
	 * @var int
	 */
	private int $publisher_id;

	/**
	 * An editor whose saves would stage, for the capability-blind assertions.
	 *
	 * @var int
	 */
	private int $editor_id;

	/**
	 * Events fired during a test, oldest first.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $captured = array();

	/**
	 * Publishes a post and subscribes to every event this unit can fire.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->publisher_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// No role holds the direct-publish capability, so a user who publishes
		// rather than stages is one a site granted it to.
		get_user_by( 'id', $this->publisher_id )->add_cap( Capabilities::PUBLISH_DIRECTLY_POSTS );

		$editor = get_user_by( 'id', self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$editor->add_cap( 'publish_posts', false );
		$this->editor_id = $editor->ID;

		wp_set_current_user( $this->publisher_id );

		$this->live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Meridian Active, Summer collection',
				'post_content' => wp_slash( self::LIVE_CONTENT ),
				'post_excerpt' => 'A short season.',
			)
		);

		$this->captured = array();

		add_action(
			'staged_edits_write_staged',
			function ( $staged_copy_id, $live_id, $channel, $user_id ): void {
				$this->captured[] = array(
					'event'          => 'staged_edits_write_staged',
					'staged_copy_id' => (int) $staged_copy_id,
					'live_id'        => (int) $live_id,
					'channel'        => (string) $channel,
					'user_id'        => (int) $user_id,
				);
			},
			10,
			4
		);

		add_action(
			'staged_edits_write_blocked',
			function ( $staged_copy_id, $live_id, $channel, $user_id ): void {
				$this->captured[] = array(
					'event'          => 'staged_edits_write_blocked',
					'staged_copy_id' => (int) $staged_copy_id,
					'live_id'        => (int) $live_id,
					'channel'        => (string) $channel,
					'user_id'        => (int) $user_id,
				);
			},
			10,
			4
		);

		add_action(
			'staged_edits_staging_write_failed',
			function ( $live_id, $reason, $user_id ): void {
				$this->captured[] = array(
					'event'   => 'staged_edits_staging_write_failed',
					'live_id' => (int) $live_id,
					'reason'  => (string) $reason,
					'user_id' => (int) $user_id,
				);
			},
			10,
			3
		);

		add_action(
			'staged_edits_published_via_carveout',
			function ( $live_id, $channel, $user_id ): void {
				$this->captured[] = array(
					'event'   => 'staged_edits_published_via_carveout',
					'live_id' => (int) $live_id,
					'channel' => (string) $channel,
					'user_id' => (int) $user_id,
				);
			},
			10,
			3
		);

		foreach ( array( 'staged_edits_staged_created', 'staged_edits_staged_edited' ) as $event ) {
			add_action(
				$event,
				function () use ( $event ): void {
					$this->captured[] = array( 'event' => $event );
				}
			);
		}
	}

	/**
	 * Establishes a staged copy for the live post.
	 *
	 * @param int|null $live_id Post to stage, defaulting to the fixture.
	 * @return WP_Post The staged copy.
	 */
	private function stage( ?int $live_id = null ): WP_Post {
		$staged_copy = Staged_Copy_Repository::establish( get_post( $live_id ?? $this->live_id ) );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );

		$this->captured = array();

		return $staged_copy;
	}

	/**
	 * Back-dates the live post's modified columns.
	 *
	 * Without this the fixture and the write land in the same second, the two
	 * timestamps match by accident, and a test about whether the guard froze
	 * `post_modified` passes whatever the guard did. Core overwrites these columns
	 * on every update and exposes no API for setting them, so it is a direct write.
	 *
	 * @param string $when GMT timestamp to stamp the post with.
	 * @return string The value written.
	 */
	private function age_live( string $when = '2026-08-13 09:00:00' ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- No core API can set this field; core overwrites it on every update.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => $when,
				'post_modified_gmt' => $when,
			),
			array( 'ID' => $this->live_id )
		);

		clean_post_cache( $this->live_id );

		return $when;
	}

	/**
	 * A stored field, read past the cache.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $field   Field name.
	 * @return string The stored value.
	 */
	private function stored( int $post_id, string $field ): string {
		clean_post_cache( $post_id );

		return (string) get_post_field( $field, $post_id );
	}

	/**
	 * Every captured event of one name.
	 *
	 * @param string $event Event name.
	 * @return array<int, array<string, mixed>> Matching records.
	 */
	private function captured( string $event ): array {
		return array_values(
			array_filter(
				$this->captured,
				static function ( array $record ) use ( $event ): bool {
					return $event === $record['event'];
				}
			)
		);
	}

	/**
	 * Dispatches a REST update, optionally cookie-authenticated.
	 *
	 * Without the nonce this is what an application password or OAuth client
	 * looks like at the guard: a REST write with no editor behind it.
	 *
	 * @param array $body       Fields to send.
	 * @param bool  $with_nonce Whether to send a valid `wp_rest` nonce.
	 * @return \WP_REST_Response The response.
	 */
	private function rest_update( array $body, bool $with_nonce = false ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $this->live_id );

		if ( $with_nonce ) {
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		}

		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A token REST write is refused, and told why.
	 *
	 * The transport an integration actually uses is the one that gets the good
	 * error, because `Fork::refuse_locked_live_post()` sits outside the cookie
	 * gate. Underneath it the guard would abort too, but only with core's
	 * `empty_content` identity, which names the wrong problem.
	 */
	public function test_token_rest_write_is_refused_with_both_rows_intact(): void {
		$staged_copy = $this->stage();

		$response = $this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'staged_edits_live_locked', $response->as_error()->get_error_code() );
		$this->assertSame( 409, $response->get_status() );

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );

		$blocked = $this->captured( 'staged_edits_write_blocked' );

		$this->assertCount( 1, $blocked );
		$this->assertSame( $staged_copy->ID, $blocked[0]['staged_copy_id'] );
		$this->assertSame( $this->live_id, $blocked[0]['live_id'] );
		$this->assertSame( 'rest-token', $blocked[0]['channel'] );
		$this->assertSame( $this->publisher_id, $blocked[0]['user_id'] );
	}

	/**
	 * The refusal carries the way out, for a person and for a machine.
	 *
	 * `staged_edits_live_locked` is documented as public contract in
	 * `Staged_Copy_Repository::live_locked_error()`, and a client that renders the
	 * refusal needs somewhere to send its reader without knowing this plugin's
	 * routes.
	 */
	public function test_the_refusal_names_the_staged_copy_and_where_to_edit_it(): void {
		$staged_copy = $this->stage();

		$data = $this->rest_update( array( 'content' => self::INCOMING_CONTENT ) )->as_error()->get_error_data();

		$this->assertSame( $this->live_id, $data['live_id'] );
		$this->assertSame( $staged_copy->ID, $data['staged_copy_id'] );
		$this->assertStringContainsString( (string) $staged_copy->ID, $data['edit_url'] );
	}

	/**
	 * The editor's cookie save meets the same refusal, not the fork.
	 *
	 * It used to meet `Fork::maybe_fork()`, which answered by writing the request
	 * into the existing copy and reporting 409 `staged_edits_staged` -- the destructive
	 * path, wearing a success-shaped error. `refuse_locked_live_post()` runs one
	 * priority earlier and refuses before anything is written, so both transports
	 * now get the same code for the same situation.
	 */
	public function test_a_cookie_rest_save_meets_the_same_refusal(): void {
		$staged_copy = $this->stage();

		$response = $this->rest_update( array( 'content' => self::INCOMING_CONTENT ), true );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'staged_edits_live_locked', $response->as_error()->get_error_code() );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * The regression this plan exists for: a contained write must not read as drift.
	 *
	 * Core recomputes both modified columns on every update, and drift is a
	 * byte-for-byte comparison against a baseline frozen at fork. Left alone, the
	 * first contained write would make every later merge ask the author to confirm
	 * past a change that never happened.
	 */
	public function test_a_refused_write_does_not_register_as_drift(): void {
		$before = $this->age_live();

		$staged_copy = $this->stage();

		$this->assertSame( $before, Drift::baseline( $staged_copy->ID ) );
		$this->assertFalse( Drift::has_drifted( $staged_copy->ID ) );

		$this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$this->assertSame( $before, $this->stored( $this->live_id, 'post_modified_gmt' ) );
		$this->assertSame( $before, $this->stored( $this->live_id, 'post_modified' ) );
		$this->assertFalse( Drift::has_drifted( $staged_copy->ID ), 'A contained write registered as drift.' );
	}

	/**
	 * A write carrying both kinds of field is refused whole, not split.
	 *
	 * The slug would have been allowed on its own. Applying that half while
	 * refusing the other would be a partial write nobody asked for, and the
	 * editor would have to infer which half survived from the row rather than
	 * from what they were told. `Field_Lock` settled this question the other way
	 * round for the staged copy (refuse, never silently strip), and the
	 * answer is the same here for the same reason.
	 */
	public function test_a_split_write_is_refused_whole(): void {
		$before = $this->age_live();

		$staged_copy = $this->stage();

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_content' => self::INCOMING_CONTENT,
					'post_name'    => 'summer-collection',
				)
			),
			true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertNotSame( 'summer-collection', $this->stored( $this->live_id, 'post_name' ) );
		$this->assertSame( $before, $this->stored( $this->live_id, 'post_modified_gmt' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * The bug this rule exists for: a live write leaves staged work alone.
	 *
	 * The staged copy here holds edits to two fields. Under the divert, a save
	 * from the published post replaced the staged body with the published one --
	 * because the request was composed against the published row and had never
	 * seen the staged words -- and per-field diffing did not help, since `content`
	 * is one field. Both staged fields have to come through untouched.
	 */
	public function test_a_live_write_leaves_the_staged_copy_untouched(): void {
		$staged_copy = $this->stage();

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $staged_copy->ID,
					'post_title'   => 'Meridian Active, Autumn collection',
					'post_content' => 'Staged body, rewritten in full.',
				)
			)
		);

		$this->captured = array();

		$this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$this->assertSame( 'Meridian Active, Autumn collection', $this->stored( $staged_copy->ID, 'post_title' ) );
		$this->assertSame( 'Staged body, rewritten in full.', $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertSame( 'Meridian Active, Summer collection', $this->stored( $this->live_id, 'post_title' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
	}

	/**
	 * Quotes and backslashes survive the establishing divert byte-identically.
	 *
	 * On the first write, which is the one divert this guard still performs. The
	 * guard sits on both sides of core's unslash, so this is where that is proved;
	 * a later write has nothing to slash because it is refused before it moves.
	 */
	public function test_slashed_content_survives_the_first_divert_byte_identically(): void {
		wp_set_current_user( $this->editor_id );

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_content' => self::INCOMING_CONTENT,
					'post_excerpt' => 'A "short" season \\ still.',
				)
			),
			true
		);

		$this->assertNotWPError( $result );

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertSame( 'A "short" season \\ still.', $this->stored( $staged_copy->ID, 'post_excerpt' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( 'A short season.', $this->stored( $this->live_id, 'post_excerpt' ) );
	}

	/**
	 * A direct `wp_update_post()` by a user who cannot publish is refused.
	 */
	public function test_direct_update_by_a_non_capability_user_is_refused(): void {
		$staged_copy = $this->stage();

		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * The same call by someone who may publish is refused too.
	 *
	 * The rule does not read the capability. Publishing over a staged copy would
	 * leave one post with two pending versions moving apart, and would do it
	 * against a drift baseline the same writer had just overwritten.
	 */
	public function test_direct_update_by_a_capability_holder_is_also_refused(): void {
		$staged_copy = $this->stage();

		wp_set_current_user( $this->publisher_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );

		$blocked = $this->captured( 'staged_edits_write_blocked' );

		$this->assertCount( 1, $blocked );
		$this->assertSame( 'internal', $blocked[0]['channel'] );
	}

	/**
	 * A write touching no staged field behaves exactly as core.
	 */
	public function test_a_write_changing_only_other_fields_passes_through(): void {
		$staged_copy = $this->stage();

		$term_id = self::factory()->category->create( array( 'name' => 'Launches' ) );

		$result = wp_update_post(
			array(
				'ID'            => $this->live_id,
				'post_name'     => 'summer-collection',
				'post_category' => array( $term_id ),
				'meta_input'    => array( 'staged_edits_test_marker' => 'set' ),
			),
			true
		);

		$this->assertNotWPError( $result );
		$this->assertSame( 'summer-collection', $this->stored( $this->live_id, 'post_name' ) );
		$this->assertSame( 'set', get_post_meta( $this->live_id, 'staged_edits_test_marker', true ) );
		$this->assertTrue( has_category( $term_id, $this->live_id ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertSame( array(), $this->captured );
	}

	/**
	 * A revision restore on the live post is blocked the same as any other
	 * write to it, once a copy exists.
	 *
	 * `wp_restore_post_revision()` is `wp_update_post()` underneath, so it
	 * meets Tier 1 exactly like a direct call would: the filter returns the
	 * live row's own current data unchanged, and nothing on the row -- not
	 * the content, not the modified time -- moves.
	 */
	public function test_a_revision_restore_on_the_live_post_is_blocked_while_a_copy_exists(): void {
		// Two edits, not one: a revision is a checkpoint of the state a save
		// just left, not the state before it, so restoring "the version
		// before this one" needs an older checkpoint and a current state
		// both distinct from it.
		wp_update_post( array( 'ID' => $this->live_id, 'post_content' => 'Version A.' ) );
		wp_update_post( array( 'ID' => $this->live_id, 'post_content' => 'Version B.' ) );

		$revisions = wp_get_post_revisions( $this->live_id, array( 'order' => 'ASC' ) );
		$revision  = reset( $revisions );

		$this->assertNotFalse( $revision, 'Precondition: the edits above have to have left revisions.' );
		$this->assertSame(
			'Version A.',
			$this->stored( $revision->ID, 'post_content' ),
			'Precondition: the oldest revision holds the earlier version.'
		);

		$this->stage();

		$before_modified = $this->stored( $this->live_id, 'post_modified_gmt' );

		wp_restore_post_revision( $revision->ID );

		$this->assertSame( 'Version B.', $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( $before_modified, $this->stored( $this->live_id, 'post_modified_gmt' ) );
	}

	/**
	 * The rule holds with no authenticated user at all.
	 */
	public function test_a_user_less_write_to_a_post_with_a_copy_is_refused(): void {
		$staged_copy = $this->stage();

		wp_set_current_user( 0 );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );

		$blocked = $this->captured( 'staged_edits_write_blocked' );

		$this->assertCount( 1, $blocked );
		$this->assertSame( 0, $blocked[0]['user_id'] );
	}

	/**
	 * The same write with no copy publishes as core.
	 *
	 * The plugin will not establish a staged copy that no human is waiting on, and
	 * there is no user here whose capability it could read. Containment owns this branch;
	 * this asserts what it must not break.
	 */
	public function test_a_user_less_write_to_a_post_with_no_copy_publishes(): void {
		wp_set_current_user( 0 );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
		$this->assertSame( array(), $this->captured );
	}

	/**
	 * The merge's own write reaches the live post, and only because it is sanctioned.
	 */
	public function test_a_merge_writes_the_live_post_under_sanction(): void {
		$staged_copy = $this->stage();

		wp_update_post( wp_slash( array( 'ID' => $staged_copy->ID, 'post_content' => self::INCOMING_CONTENT ) ) );

		$merged = Merge::apply( $staged_copy->ID );

		$this->assertNotWPError( $merged );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
	}

	/**
	 * The same write without the sanction is refused, which is what proves it load-bearing.
	 */
	public function test_the_same_live_write_without_the_sanction_is_refused(): void {
		$staged_copy = $this->stage();

		wp_update_post( wp_slash( array( 'ID' => $staged_copy->ID, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->captured = array();

		// Exactly what Merge::write() does, minus the sanction.
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_content' => self::INCOMING_CONTENT,
				)
			),
			true
		);

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * The sanction is scoped to one post, so a nested write elsewhere is still refused.
	 *
	 * A merge fires core's whole `save_post` chain. A boolean sanction would let a
	 * listener writing to some other post ride past that post's containment.
	 */
	public function test_the_sanction_does_not_cover_a_second_post(): void {
		$other_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => wp_slash( self::LIVE_CONTENT ),
			)
		);

		$this->stage();
		$other_copy = $this->stage( $other_id );

		Write_Guard::sanction(
			$this->live_id,
			function () use ( $other_id ): void {
				wp_update_post( wp_slash( array( 'ID' => $other_id, 'post_content' => self::INCOMING_CONTENT ) ) );
			}
		);

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $other_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $other_copy->ID, 'post_content' ) );
	}

	/**
	 * A sanction cannot outlive the call that took it, even when that call throws.
	 *
	 * Left armed, it would stand as an open bypass across the iterations of
	 * `wp staged-edits repair --all` or a cron-driven resume.
	 */
	public function test_the_sanction_is_cleared_even_when_the_callback_throws(): void {
		$staged_copy = $this->stage();

		try {
			Write_Guard::sanction(
				$this->live_id,
				static function (): void {
					throw new \RuntimeException( 'merge exploded' );
				}
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
	}

	/**
	 * The classic editor is not told a refused save succeeded.
	 *
	 * `edit_post()` ignores what `wp_update_post()` returned, so core redirects
	 * with `message=1` -- "Post updated." -- over a save that wrote nothing.
	 * `Admin_Surfaces` strips that and flags the redirect instead, and this is
	 * where the record it reads from is pinned.
	 */
	public function test_a_refused_write_is_recorded_for_the_redirect(): void {
		$staged_copy = $this->stage();

		$this->assertSame( 0, Write_Guard::write_blocked_for( $this->live_id ) );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( $staged_copy->ID, Write_Guard::write_blocked_for( $this->live_id ) );

		$location = \StagedEdits\Admin_Surfaces::report_refused_save(
			'post.php?post=' . $this->live_id . '&action=edit&message=1',
			$this->live_id
		);

		$this->assertStringNotContainsString( 'message=1', $location );
		$this->assertStringContainsString( 'staged_edits_blocked=1', $location );
	}

	/**
	 * A save that touched no staged field keeps core's own redirect.
	 *
	 * The published post is the only place terms, meta, and the slug can be
	 * changed while a copy exists, so those saves have to stay ordinary all the
	 * way through -- including the message the editor is sent back with.
	 */
	public function test_a_passthrough_save_is_not_recorded_as_refused(): void {
		$this->stage();

		wp_update_post( array( 'ID' => $this->live_id, 'post_name' => 'summer-collection' ), true );

		$this->assertSame( 0, Write_Guard::write_blocked_for( $this->live_id ) );
		$this->assertSame( 'summer-collection', $this->stored( $this->live_id, 'post_name' ) );

		$location = \StagedEdits\Admin_Surfaces::report_refused_save( 'post.php?message=1', $this->live_id );

		$this->assertSame( 'post.php?message=1', $location );
	}

	/**
	 * Status transitions are exempt by construction, so trash and untrash still work.
	 */
	public function test_trash_and_untrash_are_unaffected(): void {
		$this->stage();

		wp_trash_post( $this->live_id );

		$this->assertSame( 'trash', $this->stored( $this->live_id, 'post_status' ) );

		wp_untrash_post( $this->live_id );
		wp_publish_post( $this->live_id );

		$this->assertSame( 'publish', $this->stored( $this->live_id, 'post_status' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );
	}

	/**
	 * Saving a revision never matches the guard.
	 */
	public function test_saving_a_revision_never_matches(): void {
		$staged_copy = $this->stage();

		wp_update_post( wp_slash( array( 'ID' => $staged_copy->ID, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->captured = array();

		$revision_id = wp_save_post_revision( $this->live_id );

		$this->assertNotWPError( $revision_id );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );
	}

	/**
	 * Reparenting an attachment never matches either.
	 */
	public function test_reparenting_an_attachment_never_matches(): void {
		$this->stage();

		$attachment_id = self::factory()->attachment->create_object(
			array(
				'file'           => 'meridian.jpg',
				'post_parent'    => 0,
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Meridian',
			)
		);

		$this->captured = array();

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'          => $attachment_id,
					'post_parent' => $this->live_id,
				)
			),
			true
		);

		$this->assertNotWPError( $result );
		$this->assertSame( $this->live_id, (int) get_post_field( 'post_parent', $attachment_id ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );
	}

	/**
	 * A failed staged-copy write aborts the whole update rather than publishing.
	 *
	 * On the first write, which is the only path that still writes to a copy. A
	 * later write never gets that far, so there is no failure of this shape left
	 * to have.
	 */
	public function test_a_failed_staged_copy_write_aborts_the_update(): void {
		wp_set_current_user( $this->editor_id );

		// Fails the write to whatever staged copy the guard establishes, at the
		// same seam core would. Named by status rather than by ID, because the
		// copy does not exist yet when the filter is attached.
		add_filter(
			'wp_insert_post_empty_content',
			static function ( $empty, $postarr ) {
				if ( isset( $postarr['post_status'] ) && Status::NAME === $postarr['post_status'] ) {
					return true;
				}

				return $empty;
			},
			20,
			2
		);

		$result = wp_update_post(
			wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ),
			true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );

		$failures = $this->captured( 'staged_edits_staging_write_failed' );

		$this->assertNotEmpty( $failures );
		$this->assertSame( $this->live_id, $failures[0]['live_id'] );
		$this->assertSame( $this->editor_id, $failures[0]['user_id'] );
	}

	/**
	 * The same failure without `$wp_error` reports as `0`, and still writes nothing.
	 */
	public function test_a_failed_staged_copy_write_reports_zero_without_wp_error(): void {
		wp_set_current_user( $this->editor_id );

		// Fails the write to whatever staged copy the guard establishes, at the
		// same seam core would. Named by status rather than by ID, because the
		// copy does not exist yet when the filter is attached.
		add_filter(
			'wp_insert_post_empty_content',
			static function ( $empty, $postarr ) {
				if ( isset( $postarr['post_status'] ) && Status::NAME === $postarr['post_status'] ) {
					return true;
				}

				return $empty;
			},
			20,
			2
		);

		$result = wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( 0, $result );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
	}

	/**
	 * An arming dropped by somebody else's abort does not leak onto the next write.
	 *
	 * The divert stands -- the copy holds the change -- but the restore it armed
	 * belongs to a write that never happened, and applying it to a later write in
	 * the same request would put stale text back.
	 *
	 * Runs on the first write, since that is the only divert that still arms a
	 * restore.
	 */
	public function test_an_arming_abandoned_by_another_abort_does_not_leak(): void {
		wp_set_current_user( $this->editor_id );

		$live_id = $this->live_id;

		// Aborts the live write only, after the divert at priority 10 has run.
		$abort = static function ( $empty, $postarr ) use ( $live_id ) {
			if ( isset( $postarr['ID'] ) && (int) $postarr['ID'] === $live_id ) {
				return true;
			}

			return $empty;
		};

		add_filter( 'wp_insert_post_empty_content', $abort, 20, 2 );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		remove_filter( 'wp_insert_post_empty_content', $abort, 20 );

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );

		// A sanctioned live write now, the way a merge writes. A stale arming
		// would put the pre-abort snapshot back over it.
		Write_Guard::sanction(
			$this->live_id,
			function (): void {
				wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => 'Published straight through.' ) ) );
			}
		);

		$this->assertSame( 'Published straight through.', $this->stored( $this->live_id, 'post_content' ) );
	}

	/**
	 * The kill switch stops new staging and leaves an existing copy's lock standing.
	 *
	 * A switch thrown during an incident must not also put the published post
	 * back within one save of whatever anybody types, while a copy of it is
	 * waiting. The lock is released by clearing the copy, not by the switch.
	 */
	public function test_the_kill_switch_does_not_release_an_existing_copy(): void {
		$staged_copy = $this->stage();

		add_filter( 'staged_edits_is_enabled', '__return_false' );

		$result = wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( 0, $result );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * With the kill switch thrown, a post with no copy saves exactly as core.
	 *
	 * The other half of the switch, and the half it is for: nothing new is
	 * staged, whoever saves and however.
	 */
	public function test_the_kill_switch_stops_new_staging(): void {
		wp_set_current_user( $this->editor_id );

		add_filter( 'staged_edits_is_enabled', '__return_false' );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
		$this->assertSame( array(), $this->captured );
	}

	/**
	 * The kill switch does not let a copy be published by a status write, either.
	 */
	public function test_the_kill_switch_does_not_release_the_copys_status(): void {
		$staged_copy = $this->stage();

		add_filter( 'staged_edits_is_enabled', '__return_false' );

		wp_update_post( array( 'ID' => $staged_copy->ID, 'post_status' => 'publish' ) );

		$this->assertSame( \StagedEdits\Status::NAME, $this->stored( $staged_copy->ID, 'post_status' ) );
	}

	/**
	 * A write that also asks for another status is refused like any other.
	 *
	 * The requested status used to be read as "this is a transition, not an
	 * edit", which let the edit through with it: `private` plus new content
	 * wrote the content, and a second write of `publish` put it live.
	 *
	 * @dataProvider data_statuses_that_ride_along
	 *
	 * @param string $status The status the write asks for.
	 */
	public function test_a_write_that_also_changes_status_is_refused( string $status ): void {
		$staged_copy = $this->stage();

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_status'  => $status,
					'post_content' => self::INCOMING_CONTENT,
				)
			)
		);

		$this->assertSame( 0, $result );
		$this->assertSame( 'publish', $this->stored( $this->live_id, 'post_status' ), 'A refused write is refused whole, status included.' );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * Statuses a write might carry alongside a staged field.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_statuses_that_ride_along(): array {
		return array(
			'private' => array( 'private' ),
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'future'  => array( 'future' ),
		);
	}

	/**
	 * `future` with a date already past is an ordinary update, and is refused as one.
	 *
	 * Core turns that request back into `publish` after the guard's hook has
	 * run, so the title landed on a post that never stopped being published.
	 * `wp post update <id> --post_title=... --post_status=future` is the whole
	 * reproduction, and Quick Edit sends the same thing when the browser's clock
	 * is ahead of the site's.
	 */
	public function test_a_future_status_with_a_past_date_is_refused(): void {
		$staged_copy = $this->stage();

		$result = wp_update_post(
			array(
				'ID'          => $this->live_id,
				'post_status' => 'future',
				'post_title'  => 'Slipped past as a schedule',
			)
		);

		$this->assertSame( 0, $result );
		$this->assertSame( 'Meridian Active, Summer collection', $this->stored( $this->live_id, 'post_title' ) );
		$this->assertSame( 'Meridian Active, Summer collection', $this->stored( $staged_copy->ID, 'post_title' ) );
		$this->assertSame( 'publish', $this->stored( $this->live_id, 'post_status' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * A status change that carries no staged field still passes.
	 *
	 * What keeps unpublishing, scheduling, and trash working on a post with a
	 * copy: the lock is on three fields, not on the post.
	 */
	public function test_a_status_change_alone_still_passes(): void {
		$this->stage();

		wp_update_post( array( 'ID' => $this->live_id, 'post_status' => 'private' ) );

		$this->assertSame( 'private', $this->stored( $this->live_id, 'post_status' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * A first save asking for `future` with a past date stages, as the update it is.
	 *
	 * The same misreading on the other side of the rule: with no copy yet, it
	 * let someone who cannot publish directly publish directly.
	 */
	public function test_a_first_save_with_a_past_future_date_stages(): void {
		wp_set_current_user( $this->editor_id );

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_status'  => 'future',
					'post_content' => self::INCOMING_CONTENT,
				)
			)
		);

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
	}

	/**
	 * Really scheduling a published post is still core's to do.
	 *
	 * A date in the future makes `future` a true status transition, which is
	 * not a first save and stages nothing.
	 */
	public function test_a_first_save_that_really_schedules_is_not_staged(): void {
		wp_set_current_user( $this->editor_id );

		$when = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );

		wp_update_post(
			wp_slash(
				array(
					'ID'            => $this->live_id,
					'post_status'   => 'future',
					'post_date'     => get_date_from_gmt( $when ),
					'post_date_gmt' => $when,
					'post_content'  => self::INCOMING_CONTENT,
				)
			)
		);

		$this->assertSame( 'future', $this->stored( $this->live_id, 'post_status' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
	}

	/**
	 * Turning revisions off does not release a copy that already exists.
	 *
	 * Revisions decide whether a copy may be created. Once one exists, a site
	 * that later caps revisions at zero -- globally, per type, or per post --
	 * has not made it stop existing.
	 */
	public function test_turning_revisions_off_does_not_release_an_existing_copy(): void {
		$staged_copy = $this->stage();

		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		$result = wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_title' => 'Revisions are off' ) ) );

		$this->assertSame( 0, $result );
		$this->assertSame( 'Meridian Active, Summer collection', $this->stored( $this->live_id, 'post_title' ) );
		$this->assertSame( 'Meridian Active, Summer collection', $this->stored( $staged_copy->ID, 'post_title' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
	}

	/**
	 * A copy on a type without revisions is still a copy, and still holds the lock.
	 *
	 * Staging would never create one here. One that exists anyway -- the type
	 * dropped revision support after it was made -- is contained like any other.
	 */
	public function test_a_copy_on_a_type_without_revisions_is_still_contained(): void {
		register_post_type(
			'staged_edits_norev',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'supports'     => array( 'title', 'editor', 'excerpt' ),
			)
		);

		$live_id = self::factory()->post->create(
			array(
				'post_type'    => 'staged_edits_norev',
				'post_status'  => 'publish',
				'post_content' => wp_slash( self::LIVE_CONTENT ),
			)
		);

		// Linked by hand: `can_establish()` would refuse this type, which is the
		// point -- containment must not depend on whether a copy could be created.
		$copy_id = self::factory()->post->create(
			array(
				'post_type'   => 'staged_edits_norev',
				'post_status' => \StagedEdits\Status::NAME,
			)
		);

		update_post_meta( $live_id, Staged_Copy_Repository::STAGED_COPY_META, $copy_id );
		update_post_meta( $copy_id, Staged_Copy_Repository::LIVE_META, $live_id );

		wp_update_post( wp_slash( array( 'ID' => $live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $live_id, 'post_content' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );

		unregister_post_type( 'staged_edits_norev' );
	}

	/**
	 * A browser session's save is staged however it proves it is one.
	 *
	 * Core accepts the `wp_rest` nonce as a `_wpnonce` parameter as well as in
	 * the `X-WP-Nonce` header, and records for itself that the request came in
	 * on a cookie. Either one makes this a person's save and not a token
	 * client's, so it is staged and the published post is unchanged.
	 *
	 * @dataProvider provide_session_proofs
	 *
	 * @param string $proof How the request shows it is a browser session.
	 */
	public function test_a_browser_session_save_is_staged_however_it_is_proven( string $proof ): void {
		global $wp_rest_auth_cookie;

		wp_set_current_user( $this->editor_id );

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $this->live_id );
		$request->set_param( 'content', self::INCOMING_CONTENT );

		$before = $wp_rest_auth_cookie;

		if ( 'parameter' === $proof ) {
			$request->set_query_params( array( '_wpnonce' => wp_create_nonce( 'wp_rest' ) ) );
		} else {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core sets this when it authenticates a REST request by cookie, and there is no other way to say so here.
			$wp_rest_auth_cookie = true;
		}

		try {
			rest_get_server()->dispatch( $request );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring it.
			$wp_rest_auth_cookie = $before;
		}

		$this->assertNotSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ), 'The save reached the published post.' );
		$this->assertSame( array(), $this->captured( 'staged_edits_published_via_carveout' ) );

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::INCOMING_CONTENT, $staged_copy->post_content );
	}

	/**
	 * The ways a request shows it is a browser session.
	 *
	 * @return array<string, array<int, string>>
	 */
	public function provide_session_proofs(): array {
		return array(
			'a _wpnonce parameter'    => array( 'parameter' ),
			'core says it was cookie' => array( 'core' ),
		);
	}

	/**
	 * A programmatic first write publishes, and says so.
	 *
	 * The seam left open on purpose: a token client running as a user who
	 * cannot publish writes to a post nobody has staged, and the write lands live
	 * exactly as core would. The event is the whole price of that -- a bypass with
	 * no record is a hole, not a seam.
	 */
	public function test_a_programmatic_first_write_publishes_and_is_audited(): void {
		wp_set_current_user( $this->editor_id );

		$this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );

		$carveouts = $this->captured( 'staged_edits_published_via_carveout' );

		$this->assertCount( 1, $carveouts );
		$this->assertSame( $this->live_id, $carveouts[0]['live_id'] );
		$this->assertSame( 'rest-token', $carveouts[0]['channel'] );
		$this->assertSame( $this->editor_id, $carveouts[0]['user_id'] );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );
	}

	/**
	 * One filter closes the seam for the whole site.
	 */
	public function test_the_closure_filter_makes_a_programmatic_first_write_stage(): void {
		wp_set_current_user( $this->editor_id );

		add_filter( 'staged_edits_enforce_programmatic_first_save', '__return_true' );

		$this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );

		$engagements = $this->captured( 'staged_edits_write_staged' );

		$this->assertCount( 1, $engagements );
		$this->assertSame( 'rest-token', $engagements[0]['channel'] );
		$this->assertSame( array(), $this->captured( 'staged_edits_published_via_carveout' ) );
	}

	/**
	 * A capability-holder's first save is an ordinary save, and stays silent.
	 *
	 * It has never fired an event and must not start: the carve-out event means
	 * "somebody published who could not have", and this user could.
	 */
	public function test_a_capability_holder_first_write_is_not_a_carve_out(): void {
		wp_set_current_user( $this->publisher_id );

		$this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
		$this->assertSame( array(), $this->captured );
	}

	/**
	 * The same save through a plain `wp_update_post()` publishes too.
	 *
	 * The transport decides nothing for someone who may publish. This is the
	 * behavior that was already true and must stay true.
	 */
	public function test_a_capability_holder_first_write_publishes_on_any_transport(): void {
		wp_set_current_user( $this->publisher_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
		$this->assertSame( array(), $this->captured );
	}

	/**
	 * An unrecognized transport stages rather than publishes.
	 *
	 * A plain `wp_update_post()` by someone who cannot publish is the shape a
	 * front-end editor or a custom admin screen has at this seam. The carve-out
	 * names the transports it covers, and this is not one of them.
	 */
	public function test_an_internal_first_write_stages(): void {
		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );

		$engagements = $this->captured( 'staged_edits_write_staged' );

		$this->assertCount( 1, $engagements );
		$this->assertSame( 'internal', $engagements[0]['channel'] );
		$this->assertSame( array(), $this->captured( 'staged_edits_published_via_carveout' ) );
	}

	/**
	 * A first write that loses the race to another request's copy is refused.
	 *
	 * The guard saw no copy when it classified the write. One exists by the
	 * time it goes to create its own, and that copy is somebody else's work.
	 */
	public function test_a_first_write_that_loses_the_race_is_refused(): void {
		wp_set_current_user( $this->editor_id );

		$theirs = OtherRequest::stages( $this->live_id, 'The first editor staged this.' );

		$result = wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( 0, $result );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( 'The first editor staged this.', $this->stored( $theirs, 'post_content' ) );
		$this->assertSame( 1, OtherRequest::copies_of( $this->live_id ) );
		$this->assertSame( $theirs, Write_Guard::write_blocked_for( $this->live_id ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_write_blocked' ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_write_staged' ) );
	}

	/**
	 * A first write whose content cannot be written leaves no copy behind.
	 */
	public function test_a_failed_first_content_write_leaves_no_copy(): void {
		wp_set_current_user( $this->editor_id );

		add_filter(
			'wp_insert_post_empty_content',
			static function ( $empty, $postarr ) {
				if ( ! empty( $postarr['ID'] ) && isset( $postarr['post_status'] ) && Status::NAME === $postarr['post_status'] ) {
					return true;
				}

				return $empty;
			},
			20,
			2
		);

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
		$this->assertSame( 0, OtherRequest::copies_of( $this->live_id ) );
		$this->assertNotEmpty( $this->captured( 'staged_edits_staging_write_failed' ) );
	}

	/**
	 * A save that stages text and also changes the slug creates a copy with no drift.
	 *
	 * One classic-editor save can carry both. The text goes to the new copy and
	 * the slug really does change on the published post, moving its modified
	 * time past the baseline the copy had just recorded. The copy then
	 * reported the save that created it as somebody else's change: publishing
	 * it asked about drift, and a scheduled publish of it was refused.
	 */
	public function test_a_first_write_that_also_changes_another_field_does_not_drift(): void {
		$this->age_live();

		wp_set_current_user( $this->editor_id );

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_content' => self::INCOMING_CONTENT,
					'post_name'    => 'a-new-slug',
				)
			)
		);

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( 'a-new-slug', $this->stored( $this->live_id, 'post_name' ), 'The other field did not apply to the published post.' );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNotSame( '2026-08-13 09:00:00', $this->stored( $this->live_id, 'post_modified_gmt' ), 'The published post was really modified, and should say so.' );

		$this->assertFalse( Drift::has_drifted( $staged_copy->ID ) );
		$this->assertSame( '', Drift::kind( $staged_copy->ID ) );
	}

	/**
	 * A change to the published post after that save is still drift.
	 *
	 * The baseline follows the write that created the copy, once. It does not
	 * follow anything after it.
	 */
	public function test_a_later_change_still_registers_as_drift(): void {
		wp_set_current_user( $this->editor_id );

		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_content' => self::INCOMING_CONTENT,
					'post_name'    => 'a-new-slug',
				)
			)
		);

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->age_live( '2026-09-01 10:00:00' );

		$this->assertTrue( Drift::has_drifted( $staged_copy->ID ) );
	}

	/**
	 * A refused write to a locked post is explained in terms of what happened.
	 *
	 * On the command line the refusal arrives as core's "Content, title, and
	 * excerpt are empty." This is the sentence printed ahead of it.
	 */
	public function test_a_refused_write_is_explained_for_the_command_line(): void {
		$staged_copy = $this->stage();

		$message = Write_Guard::explain_refusal(
			wp_slash(
				array(
					'ID'           => $this->live_id,
					'post_status'  => 'publish',
					'post_title'   => 'SneakyTitle',
					'post_content' => self::LIVE_CONTENT,
					'post_excerpt' => 'A short season.',
				)
			)
		);

		$this->assertStringContainsString( 'Post ' . $this->live_id . ' has staged changes', $message );
		$this->assertStringContainsString( 'staged copy ' . $staged_copy->ID, $message );
		$this->assertStringContainsString( 'wp staged-edits publish ' . $staged_copy->ID, $message );
		$this->assertStringContainsString( 'discarded', $message );
	}

	/**
	 * A status write to the copy, and a write mid-publish, each get their own sentence.
	 */
	public function test_each_kind_of_refusal_has_its_own_explanation(): void {
		$staged_copy = $this->stage();

		$status = Write_Guard::explain_refusal( array( 'ID' => $staged_copy->ID, 'post_status' => 'publish' ) );

		$this->assertStringContainsString( 'is a staged copy and cannot be given another status', $status );

		Merge_Marker::start( $this->live_id, $staged_copy->ID );

		$merging = Write_Guard::explain_refusal( array( 'ID' => $staged_copy->ID, 'post_content' => 'Too late.' ) );

		$this->assertStringContainsString( 'are being published', $merging );
		$this->assertStringContainsString( 'wp staged-edits repair ' . $this->live_id, $merging );
	}

	/**
	 * A write that is not refused has nothing to explain.
	 */
	public function test_a_write_that_passes_has_no_explanation(): void {
		$this->stage();

		$this->assertSame( '', Write_Guard::explain_refusal( array( 'ID' => $this->live_id, 'post_status' => 'publish', 'post_title' => 'Meridian Active, Summer collection', 'post_content' => wp_slash( self::LIVE_CONTENT ), 'post_excerpt' => 'A short season.' ) ) );
	}

	/**
	 * Explaining is only asking: nothing is written and no event fires.
	 */
	public function test_explaining_a_refusal_does_nothing_else(): void {
		$staged_copy = $this->stage();

		Write_Guard::explain_refusal( array( 'ID' => $this->live_id, 'post_status' => 'publish', 'post_title' => 'SneakyTitle' ) );

		$this->assertSame( array(), $this->captured );
		$this->assertSame( 0, Write_Guard::write_blocked_for( $this->live_id ) );
		$this->assertSame( 'Meridian Active, Summer collection', $this->stored( $this->live_id, 'post_title' ) );
		$this->assertSame( 'Meridian Active, Summer collection', $this->stored( $staged_copy->ID, 'post_title' ) );
	}

	/**
	 * Runs a callback once, from inside the guard's own write to a staged copy.
	 *
	 * A `save_post` listener for the copy, which is where another plugin's code
	 * would be standing: the guard's `wp_update_post()` on the copy fires core's
	 * whole save chain, and anything hooked to it runs while that write is
	 * still in progress.
	 *
	 * Keyed on the copy holding the incoming text, because the copy is saved
	 * more than once on the way: creating it fires `save_post` too, before the
	 * guard's write and outside its exemption. Only the save that carries the
	 * editor's words is the one under test.
	 *
	 * @param callable $during Called with the staged copy's ID.
	 * @return void
	 */
	private function during_the_staged_copy_write( callable $during ): void {
		$ran = false;

		add_action(
			'save_post',
			static function ( $post_id, $post ) use ( $during, &$ran ): void {
				if ( $ran || ! $post instanceof WP_Post || Status::NAME !== $post->post_status ) {
					return;
				}

				if ( self::INCOMING_CONTENT !== $post->post_content ) {
					return;
				}

				$ran = true;

				$during( (int) $post_id );
			},
			10,
			2
		);
	}

	/**
	 * A write to another locked post, made during the guard's own write, is refused.
	 *
	 * The guard exempted its write to a staged copy with a flag, and while the
	 * flag was set it passed every write. A listener on the copy's save could
	 * update a different published post that had a staged copy of its own, and
	 * that post's lock did not apply.
	 */
	public function test_a_nested_write_to_another_locked_post_is_refused(): void {
		$other_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_content' => 'Another published post.',
			)
		);

		$other_copy = $this->stage( $other_id );

		$nested = null;

		$this->during_the_staged_copy_write(
			static function () use ( $other_id, &$nested ): void {
				$nested = wp_update_post(
					array(
						'ID'           => $other_id,
						'post_content' => 'Written past the lock.',
					)
				);
			}
		);

		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( 0, $nested, 'The nested write never ran, or was let through.' );
		$this->assertSame( 'Another published post.', $this->stored( $other_id, 'post_content' ) );
		$this->assertSame( 'Another published post.', $this->stored( $other_copy->ID, 'post_content' ) );

		// The write it was nested in is untouched: it still staged.
		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
	}

	/**
	 * The same post ID on another site is a different post, and is not exempt.
	 *
	 * A listener that switches site during the copy's save and writes to the
	 * post with the copy's ID there is writing to something else entirely.
	 * Simulated by changing the current site ID, which is all the exemption
	 * reads: with one database the row is the copy itself, so the write tried
	 * is the one a copy must always refuse -- a change of status -- and it
	 * must be refused here too.
	 */
	public function test_a_nested_write_on_another_site_is_not_exempt(): void {
		$nested  = null;
		$copy_id = 0;

		$this->during_the_staged_copy_write(
			static function ( int $id ) use ( &$nested, &$copy_id ): void {
				$copy_id = $id;
				$site    = $GLOBALS['blog_id'];

				$GLOBALS['blog_id'] = 2; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standing in for switch_to_blog(), on a suite with one site.

				try {
					$nested = wp_update_post(
						array(
							'ID'          => $id,
							'post_status' => 'publish',
						)
					);
				} finally {
					$GLOBALS['blog_id'] = $site; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the value changed above.
				}
			}
		);

		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertGreaterThan( 0, $copy_id, 'The listener never ran.' );
		$this->assertSame( 0, $nested );
		$this->assertSame( Status::NAME, $this->stored( $copy_id, 'post_status' ) );
	}

	/**
	 * The exemption ends with the write it was for.
	 */
	public function test_the_exemption_does_not_outlive_the_staged_copy_write(): void {
		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		// The same copy the guard has just written to, now outside that write.
		$result = wp_update_post(
			array(
				'ID'          => $staged_copy->ID,
				'post_status' => 'publish',
			)
		);

		$this->assertSame( 0, $result );
		$this->assertSame( Status::NAME, $this->stored( $staged_copy->ID, 'post_status' ) );
	}

	/**
	 * A Classic Editor first save stages, and the event names that transport.
	 *
	 * The surfaces own where the user lands afterward; the data layer's answer is here.
	 */
	public function test_a_classic_editor_first_write_stages(): void {
		wp_set_current_user( $this->editor_id );

		$pagenow = $GLOBALS['pagenow'] ?? null;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The admin screen a classic save arrives on is the only signal core offers, so the test has to stand where that save stands. Restored in the `finally` below.
		$GLOBALS['pagenow'] = 'post.php';

		try {
			wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );
		} finally {
			if ( null === $pagenow ) {
				unset( $GLOBALS['pagenow'] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back what the line above borrowed.
				$GLOBALS['pagenow'] = $pagenow;
			}
		}

		$staged_copy = Staged_Copy_Repository::find_for_live( $this->live_id );

		$this->assertInstanceOf( WP_Post::class, $staged_copy );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );

		$engagements = $this->captured( 'staged_edits_write_staged' );

		$this->assertCount( 1, $engagements );
		$this->assertSame( $staged_copy->ID, $engagements[0]['staged_copy_id'] );
		$this->assertSame( 'classic', $engagements[0]['channel'] );
	}

	/**
	 * A type staging would refuse to cover publishes instead of getting a copy.
	 *
	 * `establish()` enforces no preconditions of its own, so the guard asks the
	 * same question the deliberate entry points ask. This type supports revisions,
	 * so containment would hold for a copy it had -- but it is outside
	 * `staged_post_types()`, so `Field_Lock` never attaches, and a copy nobody
	 * locks can be flipped to publish as a second public post.
	 */
	public function test_a_type_staging_cannot_cover_publishes_instead_of_staging(): void {
		register_post_type(
			'staged_edits_norest',
			array(
				'public'       => true,
				'show_in_rest' => false,
				'supports'     => array( 'title', 'editor', 'excerpt', 'revisions' ),
			)
		);

		$live_id = self::factory()->post->create(
			array(
				'post_type'    => 'staged_edits_norest',
				'post_status'  => 'publish',
				'post_content' => wp_slash( self::LIVE_CONTENT ),
			)
		);

		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $live_id ) );
		$this->assertSame( array(), $this->captured );

		unregister_post_type( 'staged_edits_norest' );
	}

	/**
	 * A publish staging could never have caught is not announced as a carve-out.
	 *
	 * The preconditions are asked before the seam, and that order is what the
	 * event means. This write publishes because staging was unavailable for the
	 * post, not because the seam is open -- so a site that saw it announced as a
	 * carve-out would close the seam expecting it to stop, and it would not.
	 */
	public function test_a_publish_staging_could_not_cover_is_not_a_carve_out(): void {
		add_filter( 'wp_revisions_to_keep', '__return_zero' );

		wp_set_current_user( $this->editor_id );

		$this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
		$this->assertSame( array(), $this->captured( 'staged_edits_published_via_carveout' ) );
	}

	/**
	 * A first save arriving while a publish owns the post is refused, not published.
	 *
	 * A publish deletes its copy and then closes its marker. In between -- for
	 * a moment normally, and for good if the request died there -- the post has
	 * no copy to refuse the write and staging cannot start one. This used to
	 * fall through to core, which published the text of somebody whose saves
	 * are supposed to stage.
	 */
	public function test_a_first_write_during_a_merge_is_refused(): void {
		Merge_Marker::start( $this->live_id, 0 );

		wp_set_current_user( $this->editor_id );

		$result = wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( 0, $result );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertNull( Staged_Copy_Repository::find_for_live( $this->live_id ) );
		$this->assertTrue( Write_Guard::write_refused_mid_publish( $this->live_id ) );

		$failed = $this->captured( 'staged_edits_staging_write_failed' );

		$this->assertCount( 1, $failed );
		$this->assertSame( 'staged_edits_merge_in_progress', $failed[0]['reason'] );
	}

	/**
	 * The classic editor is told the save was refused, and why.
	 *
	 * `edit_post()` ignores a failed update, so without this the redirect says
	 * "Post updated." over a save that wrote nothing.
	 */
	public function test_a_classic_save_refused_mid_publish_does_not_report_success(): void {
		Merge_Marker::start( $this->live_id, 0 );

		wp_set_current_user( $this->editor_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$location = \StagedEdits\Admin_Surfaces::report_refused_save( 'post.php?post=1&action=edit&message=1', $this->live_id );

		$this->assertStringContainsString( 'staged_edits_merging=1', $location );
		$this->assertStringNotContainsString( 'message=1', $location );
	}

	/**
	 * Someone who may publish directly still does, mid-merge.
	 *
	 * The refusal is for the save that would have staged. Their save never
	 * would have.
	 */
	public function test_a_capability_holders_write_during_a_merge_publishes(): void {
		Merge_Marker::start( $this->live_id, 0 );

		wp_set_current_user( $this->publisher_id );

		wp_update_post( wp_slash( array( 'ID' => $this->live_id, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertFalse( Write_Guard::write_refused_mid_publish( $this->live_id ) );
	}

	/**
	 * The programmatic seam is judged the same way mid-merge as at any other time.
	 *
	 * Open, the write publishes and is announced. Closed, it would have staged,
	 * so it is refused.
	 */
	public function test_the_programmatic_seam_is_unchanged_during_a_merge(): void {
		Merge_Marker::start( $this->live_id, 0 );

		wp_set_current_user( $this->editor_id );

		$this->rest_update( array( 'content' => self::INCOMING_CONTENT ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_published_via_carveout' ) );

		add_filter( 'staged_edits_enforce_programmatic_first_save', '__return_true' );

		$this->rest_update( array( 'content' => 'A second write, with the seam closed.' ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $this->live_id, 'post_content' ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_staging_write_failed' ) );
	}

	/**
	 * A save to the copy while it is being published is refused.
	 *
	 * The publish reads the copy once and deletes it at the end. A save landing
	 * in between was accepted and then deleted, revision and all.
	 */
	public function test_a_save_to_the_copy_during_its_publish_is_refused(): void {
		$staged_copy = $this->stage();

		Merge_Marker::start( $this->live_id, $staged_copy->ID );

		$result = wp_update_post( wp_slash( array( 'ID' => $staged_copy->ID, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( 0, $result );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertTrue( Write_Guard::write_refused_mid_publish( $staged_copy->ID ) );
		$this->assertCount( 1, $this->captured( 'staged_edits_staging_write_failed' ) );
	}

	/**
	 * The same save over REST is told why, with a code a client can match.
	 */
	public function test_a_rest_save_to_the_copy_during_its_publish_says_why(): void {
		$staged_copy = $this->stage();

		Merge_Marker::start( $this->live_id, $staged_copy->ID );

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $staged_copy->ID );
		$request->set_param( 'content', self::INCOMING_CONTENT );

		$response = rest_get_server()->dispatch( $request );

		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( 'staged_edits_merge_in_progress', $response->as_error()->get_error_code() );
		$this->assertSame( self::LIVE_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
	}

	/**
	 * With no publish in progress, a save to the copy is as ordinary as ever.
	 */
	public function test_a_save_to_the_copy_outside_a_publish_is_untouched(): void {
		$staged_copy = $this->stage();

		wp_update_post( wp_slash( array( 'ID' => $staged_copy->ID, 'post_content' => self::INCOMING_CONTENT ) ) );

		$this->assertSame( self::INCOMING_CONTENT, $this->stored( $staged_copy->ID, 'post_content' ) );
		$this->assertFalse( Write_Guard::write_refused_mid_publish( $staged_copy->ID ) );
	}

	/**
	 * A copy cannot be trashed -- which is a discard -- while it is being published.
	 */
	public function test_the_copy_cannot_be_trashed_during_its_publish(): void {
		$staged_copy = $this->stage();

		Merge_Marker::start( $this->live_id, $staged_copy->ID );

		$this->assertFalse( wp_trash_post( $staged_copy->ID ) );
		$this->assertSame( \StagedEdits\Status::NAME, $this->stored( $staged_copy->ID, 'post_status' ) );
		$this->assertInstanceOf( WP_Post::class, Staged_Copy_Repository::find_for_live( $this->live_id ) );
	}
}
