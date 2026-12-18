<?php
/**
 * Field-lock tests, and tests for the taxonomy enumeration and meta
 * handling added to it.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests\Integration;

use StagedEdits\Field_Lock;
use StagedEdits\Staged_Copy_Repository;
use StagedEdits\Status;
use WP_REST_Request;

/**
 * A locked `meta` key is stripped and warned about, not
 * refused wholesale.
 *
 * Before this, any non-empty `meta` array refused the entire REST write to a
 * staged copy -- title, content, and excerpt included -- because the
 * refusal happens in `rest_pre_insert_*`, before `wp_update_post()` runs at
 * all. A footnotes edit, or an unrelated editorial key an SEO plugin's own
 * panel writes, cost a real content edit sent in the same request.
 */
class FieldLockMetaTest extends TestCase {

	/**
	 * A meta key with the shape of an SEO plugin's editorial field: its own
	 * name, registered for REST, no relation to anything this plugin knows.
	 */
	private const SEO_META_KEY = 'staged_edits_test_seo_description';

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
	 * Registers a stand-in editorial meta key and stages a published post.
	 */
	protected function setUp(): void {
		parent::setUp();

		register_post_meta(
			'post',
			self::SEO_META_KEY,
			array(
				'show_in_rest' => true,
				'single'       => true,
				'type'         => 'string',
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
	 * Unregisters the stand-in key, for the same reason
	 * `FieldLockTaxonomyEnumerationTest` unregisters its taxonomy: this
	 * suite does not reset registrations between tests.
	 */
	protected function tearDown(): void {
		unregister_post_meta( 'post', self::SEO_META_KEY );

		parent::tearDown();
	}

	/**
	 * Sends a REST update to the staged copy.
	 *
	 * @param array $body Parameters to send.
	 * @return \WP_REST_Response The response.
	 */
	private function update_staged_copy( array $body ) {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $this->staged_copy_id );
		$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );

		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * A write refused for another locked field is refused whole, meta
	 * included, and announces nothing about its meta.
	 *
	 * The strip runs only once the lock has passed. Otherwise a save carrying
	 * `status: publish` and a meta key would fire `staged_edits_meta_keys_dropped`
	 * and queue the header -- both of which say "the save went through
	 * without this key" -- and then be refused.
	 */
	public function test_a_write_refused_for_another_field_announces_no_dropped_meta(): void {
		$fired = 0;
		add_action(
			'staged_edits_meta_keys_dropped',
			static function () use ( &$fired ) {
				++$fired;
			}
		);

		$response = $this->update_staged_copy(
			array(
				'status'  => 'publish',
				'content' => 'Launches October 3.',
				'meta'    => array( self::SEO_META_KEY => 'A description.' ),
			)
		);

		$this->assertTrue( $response->is_error() );
		$this->assertSame( 'staged_edits_field_locked', $response->as_error()->get_error_code() );
		$this->assertSame( 'status', $response->as_error()->get_error_data()['field'] );

		$this->assertSame( 0, $fired, 'A refused write must not announce dropped meta.' );
		$this->assertArrayNotHasKey( 'X-Staged-Edits-Meta-Dropped', $response->get_headers() );

		$staged_copy = get_post( $this->staged_copy_id );
		$this->assertSame( Status::NAME, $staged_copy->post_status );
		$this->assertStringNotContainsString( 'October 3', $staged_copy->post_content, 'Refused whole: the content edit must not land either.' );
		$this->assertSame( '', get_post_meta( $this->staged_copy_id, self::SEO_META_KEY, true ) );
	}

	/**
	 * A stored array value does not trip the unchanged-value comparison.
	 *
	 * Core stores a serialized array as one meta row; reading it back
	 * through `get_post_meta( ..., true )` gives an array, and casting that
	 * to string is a PHP notice -- which this suite converts to an
	 * exception, and which VIP logs in production.
	 */
	public function test_a_stored_array_value_is_dropped_without_a_notice(): void {
		update_post_meta( $this->staged_copy_id, self::SEO_META_KEY, array( 'a', 'b' ) );

		$response = $this->update_staged_copy(
			array(
				'content' => 'Launches October 3.',
				'meta'    => array( self::SEO_META_KEY => 'A string now.' ),
			)
		);

		$this->assertFalse( $response->is_error() );
		$this->assertSame( self::SEO_META_KEY, $response->get_headers()['X-Staged-Edits-Meta-Dropped'] );
		$this->assertSame( array( 'a', 'b' ), get_post_meta( $this->staged_copy_id, self::SEO_META_KEY, true ), 'The stored value must be untouched.' );
	}

	/**
	 * Core meta (`footnotes`, registered by core itself for any post type
	 * supporting the editor, custom fields, and revisions --
	 * `register_block_core_footnotes_post_meta()`): the content edit
	 * persists; the footnotes key -- outside the (currently empty)
	 * staged-meta set -- is stripped rather than written; a warning names
	 * it, both as the `staged_edits_meta_keys_dropped` action and as a response
	 * header a REST client can read without subscribing to anything.
	 */
	public function test_footnotes_meta_is_dropped_and_content_still_saves(): void {
		$dropped = array();
		add_action(
			'staged_edits_meta_keys_dropped',
			static function ( $staged_copy_id, $keys ) use ( &$dropped ) {
				$dropped[] = array( $staged_copy_id, $keys );
			},
			10,
			2
		);

		$response = $this->update_staged_copy(
			array(
				'content' => 'Launches in June, with a footnote reference.',
				'meta'    => array(
					'footnotes' => wp_json_encode(
						array(
							array(
								'id'      => 'fn1',
								'content' => 'The exact date has not been announced.',
							),
						)
					),
				),
			)
		);

		$this->assertFalse( $response->is_error(), 'A dropped meta key should not cost the rest of the save.' );
		$this->assertStringContainsString(
			'footnote reference',
			get_post( $this->staged_copy_id )->post_content,
			'The content edit sent alongside the dropped meta key must persist.'
		);
		$this->assertSame(
			'',
			get_post_meta( $this->staged_copy_id, 'footnotes', true ),
			'The staged-meta set is empty until meta staging; footnotes must not have been written.'
		);

		$this->assertCount( 1, $dropped, 'The dropped-keys warning did not fire exactly once.' );
		$this->assertSame( $this->staged_copy_id, $dropped[0][0] );
		$this->assertSame( array( 'footnotes' ), $dropped[0][1] );

		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'X-Staged-Edits-Meta-Dropped', $headers, 'No response header named the dropped key.' );
		$this->assertSame( 'footnotes', $headers['X-Staged-Edits-Meta-Dropped'] );
	}

	/**
	 * Editorial plugin meta: the same shape as the footnotes case, for a key
	 * with no relationship to core at all -- the shape an SEO plugin's own
	 * field takes.
	 */
	public function test_an_editorial_meta_key_is_dropped_and_content_still_saves(): void {
		$dropped = array();
		add_action(
			'staged_edits_meta_keys_dropped',
			static function ( $staged_copy_id, $keys ) use ( &$dropped ) {
				$dropped[] = array( $staged_copy_id, $keys );
			},
			10,
			2
		);

		$response = $this->update_staged_copy(
			array(
				'content' => 'Launches October 3, newly written for the rewrite.',
				'meta'    => array(
					self::SEO_META_KEY => 'Meridian Active launches its fall collection October 3.',
				),
			)
		);

		$this->assertFalse( $response->is_error(), 'A dropped meta key should not cost the rest of the save.' );
		$this->assertStringContainsString(
			'newly written for the rewrite',
			get_post( $this->staged_copy_id )->post_content
		);
		$this->assertSame( '', get_post_meta( $this->staged_copy_id, self::SEO_META_KEY, true ) );

		$this->assertCount( 1, $dropped );
		$this->assertSame( array( self::SEO_META_KEY ), $dropped[0][1] );

		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'X-Staged-Edits-Meta-Dropped', $headers );
		$this->assertSame( self::SEO_META_KEY, $headers['X-Staged-Edits-Meta-Dropped'] );
	}

	/**
	 * `locked_taxonomies()` is the editor bundle's own
	 * source for which taxonomy panels to take off a staged copy's screen, so
	 * it has to agree with what the write guard actually locks -- both core's
	 * two and a plugin's own -- or the editor would leave a control on
	 * screen for a taxonomy the server refuses to save.
	 */
	public function test_locked_taxonomies_lists_every_rest_taxonomy_of_the_post_type(): void {
		register_taxonomy(
			'staged_edits_test_tax',
			'post',
			array(
				'show_in_rest' => true,
				'hierarchical' => false,
			)
		);

		$taxonomies = Field_Lock::locked_taxonomies( 'post' );

		$this->assertContains( 'category', $taxonomies );
		$this->assertContains( 'post_tag', $taxonomies );
		$this->assertContains( 'staged_edits_test_tax', $taxonomies );

		unregister_taxonomy( 'staged_edits_test_tax' );
	}

	/**
	 * A taxonomy that never reached REST was never something a client could
	 * submit against a staged copy either, so it is not one this locks or
	 * hides -- there is nothing here for either side to disagree about.
	 */
	public function test_locked_taxonomies_excludes_a_taxonomy_not_exposed_to_rest(): void {
		register_taxonomy(
			'staged_edits_test_hidden_tax',
			'post',
			array( 'show_in_rest' => false )
		);

		$taxonomies = Field_Lock::locked_taxonomies( 'post' );

		$this->assertNotContains( 'staged_edits_test_hidden_tax', $taxonomies );

		unregister_taxonomy( 'staged_edits_test_hidden_tax' );
	}
}
