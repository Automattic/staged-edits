<?php
/**
 * Write guard tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use WP_Error;
use WP_REST_Request;

/**
 * Proves the abort mechanism the guard is built on, before anything builds on it.
 *
 * The plan's first assumption is that `wp_insert_post_empty_content` fires early
 * enough on every supported path that the live row is still untouched when it
 * aborts. Everything else in this suite is worthless if that is false, so it is asserted
 * against real WordPress here rather than assumed.
 */
class WriteGuardAssumptionTest extends TestCase {

	/**
	 * The published post.
	 *
	 * @var int
	 */
	private int $live_id;

	/**
	 * Publishes a post as an administrator.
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
	}

	/**
	 * Aborts every write reaching `wp_insert_post`.
	 *
	 * @return void
	 */
	private function abort_every_write(): void {
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
	}

	/**
	 * The whole live row, as stored.
	 *
	 * @param int $post_id Post ID.
	 * @return array<string, mixed> The row.
	 */
	private function row( int $post_id ): array {
		clean_post_cache( $post_id );

		return (array) get_post( $post_id, ARRAY_A );
	}

	/**
	 * A direct `wp_update_post()` aborts with the live row untouched.
	 */
	public function test_direct_update_aborts_before_the_row_is_written(): void {
		$before = $this->row( $this->live_id );

		$this->abort_every_write();

		$result = wp_update_post(
			array(
				'ID'           => $this->live_id,
				'post_content' => 'Launches in July.',
			),
			true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'empty_content', $result->get_error_code() );
		$this->assertSame( $before, $this->row( $this->live_id ) );
	}

	/**
	 * Without `$wp_error` the same abort reports as `0`, still writing nothing.
	 */
	public function test_direct_update_without_wp_error_returns_zero(): void {
		$before = $this->row( $this->live_id );

		$this->abort_every_write();

		$result = wp_update_post(
			array(
				'ID'         => $this->live_id,
				'post_title' => 'Autumn collection',
			)
		);

		$this->assertSame( 0, $result );
		$this->assertSame( $before, $this->row( $this->live_id ) );
	}

	/**
	 * The classic editor's own write path aborts the same way.
	 *
	 * Two things are true here and only one of them is comfortable. The row is
	 * untouched, which is the assumption under test. But `edit_post()` returns
	 * the post ID whatever `wp_update_post()` said -- it keeps the ID it started
	 * with and only reads the return value to decide whether to retry with
	 * invalid text stripped -- so the abort is invisible to post.php. That is why
	 * The plugin refuses on the classic surfaces rather than trusting the guard's abort to
	 * be noticed there.
	 */
	public function test_classic_edit_post_aborts_before_the_row_is_written(): void {
		$before = $this->row( $this->live_id );

		$this->abort_every_write();

		$result = edit_post(
			array(
				'post_ID'     => $this->live_id,
				'post_type'   => 'post',
				'post_title'  => 'Autumn collection',
				'content'     => 'Launches in September.',
				'post_status' => 'publish',
				'excerpt'     => 'A short season.',
				'_wpnonce'    => wp_create_nonce( 'update-post_' . $this->live_id ),
			)
		);

		$this->assertSame( $this->live_id, $result );
		$this->assertSame( $before, $this->row( $this->live_id ) );
	}

	/**
	 * A REST update aborts the same way, and the live row is untouched.
	 */
	public function test_rest_update_aborts_before_the_row_is_written(): void {
		$before = $this->row( $this->live_id );

		$this->abort_every_write();

		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $this->live_id );
		$request->set_param( 'content', 'Launches in July.' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertTrue( $response->is_error() );
		$this->assertSame( $before, $this->row( $this->live_id ) );
	}

	/**
	 * The abort precedes the filter that shapes the row, so nothing downstream runs.
	 */
	public function test_abort_precedes_wp_insert_post_data(): void {
		$reached = false;

		add_filter(
			'wp_insert_post_data',
			static function ( $data ) use ( &$reached ) {
				$reached = true;
				return $data;
			}
		);

		$this->abort_every_write();

		wp_update_post(
			array(
				'ID'           => $this->live_id,
				'post_content' => 'Launches in July.',
			)
		);

		$this->assertFalse( $reached, 'wp_insert_post_data ran after the empty-content abort.' );
	}
}
