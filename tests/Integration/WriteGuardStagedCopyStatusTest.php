<?php
/**
 * Write guard tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use StagedEdits\Staged_Copy_Repository;
use StagedEdits\Status;
use WP_Error;
use WP_Post;
use WP_REST_Request;

/**
 * A staged copy may not be given any status but staged or trash.
 *
 * Trashing a staged copy and its discard are already covered by
 * `TransitionsTest::test_trashing_a_staged_copy_discards_it()` and are not
 * repeated here; this class covers every other status a write could try to
 * give the copy, plus the two escapes this bug actually used: a bare status
 * write reaching `wp_insert_post()` directly, and `future` arming core's own
 * publish timer.
 */
class WriteGuardStagedCopyStatusTest extends TestCase {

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
	 * Events fired during a test, oldest first.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $captured = array();

	/**
	 * Publishes a post, stages it, and subscribes to `staged_edits_write_blocked`.
	 */
	protected function setUp(): void {
		parent::setUp();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Meridian Active, Summer collection',
				'post_content' => 'Launches in June.',
				'post_excerpt' => 'A short season.',
			)
		);

		$this->staged_copy_id = Staged_Copy_Repository::establish( get_post( $this->live_id ) )->ID;

		$this->captured = array();

		add_action(
			'staged_edits_write_blocked',
			function ( $staged_copy_id, $live_id, $channel, $user_id ): void {
				$this->captured[] = array(
					'staged_copy_id' => (int) $staged_copy_id,
					'live_id'        => (int) $live_id,
					'channel'        => (string) $channel,
					'user_id'        => (int) $user_id,
				);
			},
			10,
			4
		);
	}

	/**
	 * The whole row, as stored, past the cache.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed> The row.
	 */
	private function row( int $post_id ): array {
		clean_post_cache( $post_id );

		return (array) get_post( $post_id, ARRAY_A );
	}

	/**
	 * A stored field, past the cache.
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
	 * A write giving the copy any status but staged or trash is refused, whole.
	 *
	 * @dataProvider other_statuses
	 *
	 * @param string $status The status the write tries to give the copy.
	 */
	public function test_a_status_write_on_the_copy_is_refused( string $status ): void {
		$copy_before = $this->row( $this->staged_copy_id );
		$live_before = $this->row( $this->live_id );

		$result = wp_update_post(
			array(
				'ID'          => $this->staged_copy_id,
				'post_status' => $status,
			),
			true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'empty_content', $result->get_error_code() );

		$this->assertSame( $copy_before, $this->row( $this->staged_copy_id ), 'The staged copy was written to.' );
		$this->assertSame( $live_before, $this->row( $this->live_id ), 'The published post was written to.' );

		$this->assertSame(
			$this->staged_copy_id,
			(int) get_post_meta( $this->live_id, Staged_Copy_Repository::STAGED_COPY_META, true ),
			'The forward pointer moved.'
		);
		$this->assertSame(
			$this->live_id,
			(int) get_post_meta( $this->staged_copy_id, Staged_Copy_Repository::LIVE_META, true ),
			'The reverse pointer moved.'
		);

		$this->assertCount( 1, $this->captured );
		$this->assertSame( $this->staged_copy_id, $this->captured[0]['staged_copy_id'] );
		$this->assertSame( $this->live_id, $this->captured[0]['live_id'] );
	}

	/**
	 * Every status a staged copy may not be given.
	 *
	 * @return array<string, array{string}> Test cases.
	 */
	public function other_statuses(): array {
		return array(
			'publish' => array( 'publish' ),
			'future'  => array( 'future' ),
			'draft'   => array( 'draft' ),
			'pending' => array( 'pending' ),
			'private' => array( 'private' ),
		);
	}

	/**
	 * The bug this covers: `future` used to arm core's own publish timer, which
	 * then made the copy a public post of its own at the next cron tick.
	 */
	public function test_a_future_status_write_arms_no_publish_timer(): void {
		$result = wp_update_post(
			array(
				'ID'          => $this->staged_copy_id,
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			),
			true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertFalse(
			(bool) wp_next_scheduled( 'publish_future_post', array( $this->staged_copy_id ) ),
			'A write core refused still scheduled the copy to publish itself.'
		);
		$this->assertSame( Status::NAME, $this->stored( $this->staged_copy_id, 'post_status' ) );
	}

	/**
	 * `Field_Lock`'s REST refusal still runs first and unchanged: this guard is
	 * the backstop underneath it, not a replacement for it.
	 */
	public function test_a_rest_status_write_still_meets_field_lock_first(): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $this->staged_copy_id );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( 'status', 'publish' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'staged_edits_field_locked', $response->as_error()->get_error_code() );

		// Field_Lock refused before wp_insert_post() was ever reached, so this
		// guard never ran and fired nothing.
		$this->assertCount( 0, $this->captured );
	}

	/**
	 * An ordinary save to the copy -- no `post_status` in the write at all --
	 * still passes, and fires nothing.
	 */
	public function test_an_ordinary_content_save_is_unaffected(): void {
		$result = wp_update_post(
			array(
				'ID'           => $this->staged_copy_id,
				'post_content' => 'Launches on October 3.',
			),
			true
		);

		$this->assertIsInt( $result );
		$this->assertGreaterThan( 0, $result );
		$this->assertSame( 'Launches on October 3.', $this->stored( $this->staged_copy_id, 'post_content' ) );
		$this->assertSame( Status::NAME, $this->stored( $this->staged_copy_id, 'post_status' ) );
		$this->assertCount( 0, $this->captured );
	}

	/**
	 * `wp_publish_post()` writes the row with its own query and never reaches
	 * the hook the refusal lives on, so the copy is put back instead.
	 *
	 * This is the call cron makes for a scheduled post, and the one the
	 * scheduled-publish investigation used to demonstrate the bug.
	 */
	public function test_wp_publish_post_on_the_copy_is_put_back(): void {
		$live_before = $this->row( $this->live_id );

		$reverted = array();

		add_action(
			'staged_edits_staged_status_reverted',
			static function ( $staged_copy_id, $live_id, $attempted, $user_id ) use ( &$reverted ): void {
				$reverted[] = array(
					'staged_copy_id' => (int) $staged_copy_id,
					'live_id'        => (int) $live_id,
					'attempted'      => (string) $attempted,
					'user_id'        => (int) $user_id,
				);
			},
			10,
			4
		);

		wp_publish_post( $this->staged_copy_id );

		$this->assertSame(
			Status::NAME,
			$this->stored( $this->staged_copy_id, 'post_status' ),
			'The staged copy was left published as a post of its own.'
		);
		$this->assertSame( $live_before, $this->row( $this->live_id ), 'The published post was written to.' );

		$this->assertSame(
			$this->staged_copy_id,
			(int) get_post_meta( $this->live_id, Staged_Copy_Repository::STAGED_COPY_META, true ),
			'The forward pointer moved.'
		);

		$this->assertCount( 1, $reverted );
		$this->assertSame( $this->staged_copy_id, $reverted[0]['staged_copy_id'] );
		$this->assertSame( $this->live_id, $reverted[0]['live_id'] );
		$this->assertSame( 'publish', $reverted[0]['attempted'] );
	}

	/**
	 * The correction reaches the rest of the request, not just the row.
	 *
	 * `wp_publish_post()` sets `post_status` on the object it then hands to
	 * `save_post` and friends. A listener reading that object has to be told
	 * the copy is staged, because by then it is.
	 */
	public function test_the_object_handed_to_later_hooks_reads_as_staged(): void {
		$seen = array();

		add_action(
			'save_post',
			static function ( $post_id, $post ) use ( &$seen ): void {
				$seen[] = (string) $post->post_status;
			},
			10,
			2
		);

		wp_publish_post( $this->staged_copy_id );

		$this->assertNotEmpty( $seen, 'save_post never fired, so this proves nothing.' );
		$this->assertSame(
			array( Status::NAME ),
			array_unique( $seen ),
			'A listener was told the staged copy is published after it had been put back.'
		);
	}

	/**
	 * The staged copy stays out of reach, which is what the status is for.
	 */
	public function test_the_copy_is_not_publicly_queryable_afterwards(): void {
		wp_publish_post( $this->staged_copy_id );

		$found = get_posts(
			array(
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'suppress_filters' => false,
				'fields'           => 'ids',
			)
		);

		$this->assertNotContains( $this->staged_copy_id, array_map( 'intval', $found ) );
		$this->assertContains( $this->live_id, array_map( 'intval', $found ) );
	}

	/**
	 * Trashing still reaches the discard, on this path as on the other.
	 */
	public function test_trashing_the_copy_is_still_allowed(): void {
		$reverted = false;

		add_action(
			'staged_edits_staged_status_reverted',
			static function () use ( &$reverted ): void {
				$reverted = true;
			}
		);

		wp_trash_post( $this->staged_copy_id );

		$this->assertFalse( $reverted, 'Trashing was treated as an escape.' );
		$this->assertSame( 'trash', $this->stored( $this->staged_copy_id, 'post_status' ) );
	}

	/**
	 * `wp_delete_post()` never reaches `wp_insert_post()`, so it is unaffected;
	 * asserted directly rather than assumed.
	 */
	public function test_hard_delete_is_unaffected(): void {
		$result = wp_delete_post( $this->staged_copy_id, true );

		$this->assertInstanceOf( WP_Post::class, $result );
		$this->assertNull( get_post( $this->staged_copy_id ) );
		$this->assertCount( 0, $this->captured );
	}
}
