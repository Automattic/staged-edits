<?php
/**
 * Field-lock tests, and tests for the taxonomy enumeration and meta
 * handling added to it.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use StagedEdits\Merge;
use StagedEdits\Staged_Copy_Repository;
use WP_REST_Request;

/**
 * A taxonomy the fork copies for fidelity is locked on the copy
 * exactly like `categories` and `tags`, whatever its own REST param is.
 *
 * Before this, `LOCKED_PARAMS` hardcoded `categories` and `tags` and nothing
 * else. A taxonomy registered under its own REST param name -- a site's own
 * classification taxonomy, or a plugin's -- was invisible to it: a staged
 * copy accepted a term change for it, and the merge then discarded it
 * silently, since the merge never writes terms at all. A separate class
 * rather than more methods on `FieldLockTest`, because registering and
 * unregistering a taxonomy around every one of that class's tests would cost
 * more than it proves.
 */
class FieldLockTaxonomyEnumerationTest extends TestCase {

	/**
	 * A taxonomy not named `category` or `post_tag`, registered for REST
	 * under its own name -- the shape of a site's own classification
	 * taxonomy, or a plugin's.
	 */
	private const TAXONOMY = 'staged_edits_collection';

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
	 * Registers the taxonomy and stages a published post.
	 */
	protected function setUp(): void {
		parent::setUp();

		register_taxonomy(
			self::TAXONOMY,
			'post',
			array(
				'public'       => true,
				'show_in_rest' => true,
				'hierarchical' => false,
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->live_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_title'   => 'Meridian Active, Summer collection',
				'post_content' => 'Launches in June.',
			)
		);

		$this->staged_copy_id = Staged_Copy_Repository::create( get_post( $this->live_id ) )->ID;
	}

	/**
	 * Unregisters the taxonomy so it does not leak into later tests.
	 *
	 * This suite is not run with `WP_RUN_CORE_TESTS`, so core's own
	 * per-test taxonomy reset does not run between methods (see
	 * `WP_UnitTestCase_Base::set_up()`), and a taxonomy registered here
	 * would otherwise persist for the rest of the process.
	 */
	protected function tearDown(): void {
		unregister_taxonomy( self::TAXONOMY );

		parent::tearDown();
	}

	/**
	 * Sends a REST update carrying a term for the custom taxonomy.
	 *
	 * @param int $term_id Term to set.
	 * @return \WP_REST_Response The response.
	 */
	private function set_collection_term( int $term_id ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $this->staged_copy_id );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$request->set_param( self::TAXONOMY, array( $term_id ) );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * The invariant: a custom taxonomy is locked on a staged copy exactly
	 * like `categories` and `tags` are.
	 */
	public function test_a_custom_taxonomy_is_refused_on_a_staged_copy(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => self::TAXONOMY,
				'name'     => 'Autumn drop',
			)
		);

		$response = $this->set_collection_term( $term_id );

		$this->assertTrue(
			$response->is_error(),
			'A term change on an unlisted taxonomy was accepted by a staged copy; it should be refused like categories and tags.'
		);
		$this->assertSame( 'staged_edits_field_locked', $response->as_error()->get_error_code() );
		$this->assertNotContains(
			$term_id,
			wp_get_object_terms( $this->staged_copy_id, self::TAXONOMY, array( 'fields' => 'ids' ) )
		);
	}

	/**
	 * The consequence the invariant above prevents: before the fix, a term
	 * change the write guard let through onto the copy was then silently
	 * discarded at merge, because the merge never writes terms. With the
	 * write refused up front, there is no longer anything for a merge to
	 * lose -- the live post's own custom-taxonomy terms, copied at fork,
	 * pass through a merge untouched, exactly as `categories` already does
	 * (`test_a_merge_changes_nothing_but_the_staged_fields` in `test-merge.php`).
	 */
	public function test_a_refused_custom_taxonomy_write_leaves_nothing_for_a_merge_to_lose(): void {
		$term_id = self::factory()->term->create(
			array(
				'taxonomy' => self::TAXONOMY,
				'name'     => 'Winter drop',
			)
		);

		$response = $this->set_collection_term( $term_id );

		$this->assertTrue( $response->is_error(), 'The write should be refused; see test_a_custom_taxonomy_is_refused_on_a_staged_copy.' );
		$this->assertNotContains(
			$term_id,
			wp_get_object_terms( $this->staged_copy_id, self::TAXONOMY, array( 'fields' => 'ids' ) ),
			'The refused term must not be on the copy.'
		);

		$result = Merge::apply( $this->staged_copy_id );

		$this->assertIsArray( $result, 'The merge itself should succeed.' );
		$this->assertNotContains(
			$term_id,
			wp_get_object_terms( $this->live_id, self::TAXONOMY, array( 'fields' => 'ids' ) ),
			'A term the write guard refused must not appear on the live post after merge either.'
		);
	}
}
