<?php
/**
 * Entity field tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests;

use StagedEdits\Entity_Fields;
use WP_UnitTestCase;

/**
 * Proves the plugin's field module is attached to the fields a copy cannot change.
 *
 * What the module then does with them is JavaScript, and is proved in a
 * browser by `tests/e2e/unstageable-fields.spec.js`. This is the half PHP owns:
 * which fields of which post types the editor is told to ask the module about.
 */
class Test_Entity_Fields extends WP_UnitTestCase {

	/**
	 * Skips where the registry does not exist.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! Entity_Fields::supported() ) {
			$this->markTestSkipped( 'The entity fields registry arrived in WordPress 7.2.' );
		}
	}

	/**
	 * The field IDs the plugin's module is registered for, on one post type.
	 *
	 * @param string $post_type Post type name.
	 * @return string[]|null Field IDs, or null when the module is not attached.
	 */
	private function module_fields( string $post_type ): ?array {
		foreach ( wp_get_registered_entity_field_modules( 'postType', $post_type ) as $module ) {
			if ( Entity_Fields::MODULE === $module['id'] ) {
				return $module['fields'];
			}
		}

		return null;
	}

	/**
	 * The script module is registered, so the editor's import map can carry it.
	 */
	public function test_the_script_module_is_registered(): void {
		$registered = wp_script_modules()->get_registered( Entity_Fields::MODULE );

		$this->assertIsArray( $registered );
		$this->assertStringEndsWith( 'modules/entity-fields.js', $registered['src'] );
	}

	/**
	 * The file the module is registered at exists.
	 *
	 * It is hand-written and has no build step, so nothing else would notice
	 * it being moved or left out.
	 */
	public function test_the_script_module_file_ships(): void {
		$this->assertFileIsReadable( dirname( __DIR__ ) . '/modules/entity-fields.js' );
	}

	/**
	 * Posts get every locked field core registers for them.
	 */
	public function test_posts_lock_the_summary_fields(): void {
		$fields = $this->module_fields( 'post' );

		$this->assertIsArray( $fields, 'The module is not attached to posts.' );

		foreach ( array( 'status', 'date', 'slug', 'author', 'template' ) as $id ) {
			$this->assertContains( $id, $fields );
		}
	}

	/**
	 * The module follows core's own module, so its parts are applied on top.
	 */
	public function test_the_module_is_applied_after_cores(): void {
		$ids = array_column( wp_get_registered_entity_field_modules( 'postType', 'post' ), 'id' );

		$core = array_search( '@wordpress/core-fields/post_type_supports', $ids, true );
		$ours = array_search( Entity_Fields::MODULE, $ids, true );

		$this->assertNotFalse( $core );
		$this->assertNotFalse( $ours );
		$this->assertGreaterThan( $core, $ours );
	}

	/**
	 * Nothing outside the locked set is touched.
	 *
	 * Excerpt above all: it is one of the three fields a copy exists to stage.
	 */
	public function test_only_locked_fields_are_touched(): void {
		$fields = (array) $this->module_fields( 'post' );

		$this->assertSame( array(), array_diff( $fields, Entity_Fields::LOCKED ) );
		$this->assertNotContains( 'excerpt', $fields );
		$this->assertNotContains( 'title', $fields );
	}

	/**
	 * A field the type does not have is not updated.
	 *
	 * The registry reports an update to an unregistered field as a mistake,
	 * which the test suite turns into a failure -- so reaching the assertion at
	 * all is half of this. Pages have no Format.
	 */
	public function test_a_field_the_type_lacks_is_skipped(): void {
		$fields = (array) $this->module_fields( 'page' );

		$this->assertContains( 'slug', $fields );
		$this->assertNotContains( 'format', $fields );
	}

	/**
	 * A post type with no fields in the registry gets no module.
	 */
	public function test_a_type_with_no_fields_gets_no_module(): void {
		$this->assertNull( $this->module_fields( 'staged_edits_no_such_type' ) );
	}

	/**
	 * The canary is handed core's own labels for the locked fields.
	 */
	public function test_locked_labels_come_from_the_registry(): void {
		$labels = Entity_Fields::locked_labels( 'post' );

		foreach ( array( 'Status', 'Date', 'Slug', 'Author', 'Template' ) as $label ) {
			$this->assertContains( $label, $labels );
		}

		$this->assertNotContains( 'Excerpt', $labels );
	}

	/**
	 * An unknown post type has no labels and raises nothing.
	 */
	public function test_an_unknown_type_has_no_labels(): void {
		$this->assertSame( array(), Entity_Fields::locked_labels( 'staged_edits_no_such_type' ) );
	}
}
