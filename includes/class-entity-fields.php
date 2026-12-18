<?php
/**
 * The Summary panel's fields, on WordPress 7.2 and later.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Takes the fields a staged copy cannot change off its Summary panel.
 *
 * WordPress 7.2 rebuilt the editor's Summary panel on DataForm. Its rows are
 * no longer components with class names of their own; each is a field in a
 * server-side registry, drawn by one generic row that carries nothing to tell
 * a stylesheet which field it is. The rules in `panel-rows.scss` that hid
 * Status, Date, Slug, Author, Template, and Format on a staged copy match
 * nothing there, so all six came back -- Status showing the raw status name.
 *
 * The registry is the supported way in. A field's JavaScript parts come from
 * script modules registered alongside it, and `isVisible( item )` is one of
 * those parts: asked per record, before the row is drawn. So this registers a
 * module for those fields whose `isVisible` says no when the record is a
 * staged copy, and otherwise defers to core's own answer. No selectors, no
 * translated labels, and nothing to hide on the published post, whose record
 * is not staged.
 *
 * Status is the exception. Its row is a group of fields, and DataForm asks
 * `isVisible` only of rows that are not groups. The module gives it a render
 * that says "Staged" with a class on it, and disables its edit control; the
 * stylesheet hides that row once this plugin's own Status row is on screen,
 * and it reads correctly if that row never arrives.
 *
 * Not gated on the kill switch. A staged copy is no more editable in those
 * fields with staging off, and `Field_Lock` refuses them either way.
 *
 * Before 7.2 none of this exists, the functions are absent, and the older
 * stylesheet rules still match the older markup.
 */
final class Entity_Fields {

	/**
	 * The script module carrying the JavaScript parts.
	 */
	public const MODULE = 'staged-edits/entity-fields';

	/**
	 * Core's module for the same fields, whose answers ours wraps.
	 */
	private const CORE_MODULE = '@wordpress/core-fields/post_type_supports';

	/**
	 * Who the registry records as having changed the fields.
	 */
	private const ORIGIN = 'staged-edits';

	/**
	 * The Summary fields a staged copy cannot change.
	 *
	 * Featured image, Discussion, and Parent are missing on purpose: core
	 * still gates those by panel name, and `unstageable-fields.js` removes
	 * them with `removeEditorPanel()`. Excerpt is missing because it is one of
	 * the three fields a copy exists to stage.
	 */
	public const LOCKED = array( 'status', 'date', 'slug', 'author', 'template', 'format' );

	/**
	 * Registers hooks.
	 *
	 * Called from the plugin's own `init` callback, which is where a script
	 * module belongs: the registry's action is for fields and nothing else.
	 *
	 * @return void
	 */
	public static function init(): void {
		if ( ! self::supported() ) {
			return;
		}

		wp_register_script_module(
			self::MODULE,
			plugins_url( 'modules/entity-fields.js', PLUGIN_FILE ),
			array(
				array(
					'id'     => self::CORE_MODULE,
					'import' => 'dynamic',
				),
			),
			VERSION
		);

		// After core's own registration at priority 0, so the fields exist to
		// be updated and this module is applied on top of core's.
		add_action( 'wp_entity_fields_api_init', array( __CLASS__, 'lock_fields' ), 20 );
	}

	/**
	 * Whether this WordPress has the fields registry.
	 *
	 * @return bool True on WordPress 7.2 and later.
	 */
	public static function supported(): bool {
		return function_exists( 'wp_update_entity_fields' )
			&& function_exists( 'wp_get_registered_entity_fields' )
			&& function_exists( 'wp_register_script_module' );
	}

	/**
	 * Attaches the module to the locked fields of every post type that stages.
	 *
	 * Only the fields a type actually has: the registry reports an update to
	 * an unregistered field as a mistake, and Format, Author, and Slug each
	 * depend on what the type and the theme support.
	 *
	 * @return void
	 */
	public static function lock_fields(): void {
		foreach ( staged_post_types() as $post_type ) {
			$ids = self::locked_ids( $post_type );

			if ( empty( $ids ) ) {
				continue;
			}

			wp_update_entity_fields(
				self::ORIGIN,
				'postType',
				$post_type,
				array_map(
					static function ( string $id ): array {
						return array( 'id' => $id );
					},
					$ids
				),
				self::MODULE
			);
		}
	}

	/**
	 * The labels core gives the locked fields of a post type.
	 *
	 * For the editor's canary, which has nothing else to recognize a row by:
	 * the generic row carries the field's label and no identifier. Read from
	 * the registry so they are in the site's language.
	 *
	 * @param string $post_type Post type name.
	 * @return string[] Labels, empty before WordPress 7.2.
	 */
	public static function locked_labels( string $post_type ): array {
		$labels = array();

		foreach ( self::locked_fields( $post_type ) as $field ) {
			if ( isset( $field['label'] ) && is_string( $field['label'] ) && '' !== $field['label'] ) {
				$labels[] = $field['label'];
			}
		}

		return $labels;
	}

	/**
	 * The locked field IDs registered for a post type.
	 *
	 * @param string $post_type Post type name.
	 * @return string[] Field IDs.
	 */
	private static function locked_ids( string $post_type ): array {
		return array_values( array_column( self::locked_fields( $post_type ), 'id' ) );
	}

	/**
	 * The registered definitions of a post type's locked fields.
	 *
	 * @param string $post_type Post type name.
	 * @return array<int, array<string, mixed>> Field definitions.
	 */
	private static function locked_fields( string $post_type ): array {
		if ( ! self::supported() ) {
			return array();
		}

		return array_values(
			array_filter(
				(array) wp_get_registered_entity_fields( 'postType', $post_type ),
				static function ( $field ): bool {
					return is_array( $field ) && isset( $field['id'] ) && in_array( $field['id'], self::LOCKED, true );
				}
			)
		);
	}
}
