<?php
/**
 * Editor asset tests.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

namespace StagedEdits\Tests;

use StagedEdits\Editor_Assets;
use WP_UnitTestCase;

/**
 * Proves the editor bundle loads on the post editor and nowhere else.
 */
class Test_Editor_Assets extends WP_UnitTestCase {

	/**
	 * The handle both the script and the stylesheet are enqueued under.
	 */
	private const HANDLE = 'staged-edits-editor';

	/**
	 * Starts each test with nothing enqueued.
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! is_readable( dirname( __DIR__ ) . '/build/index.asset.php' ) ) {
			$this->markTestSkipped( 'The editor bundle is not built; run `npm run build`.' );
		}

		wp_dequeue_script( self::HANDLE );
		wp_dequeue_style( self::HANDLE );
	}

	/**
	 * Leaves no screen or enqueued asset behind.
	 */
	public function tear_down(): void {
		wp_dequeue_script( self::HANDLE );
		wp_dequeue_style( self::HANDLE );

		unset( $GLOBALS['current_screen'] );

		parent::tear_down();
	}

	/**
	 * The post editor gets the script and the stylesheet.
	 */
	public function test_the_post_editor_gets_the_bundle(): void {
		set_current_screen( 'post' );

		Editor_Assets::enqueue();

		$this->assertTrue( wp_script_is( self::HANDLE, 'enqueued' ) );
		$this->assertTrue( wp_style_is( self::HANDLE, 'enqueued' ) );
	}

	/**
	 * A custom post type's editor is the same screen, and gets it too.
	 */
	public function test_a_custom_post_types_editor_gets_the_bundle(): void {
		set_current_screen( 'page' );

		Editor_Assets::enqueue();

		$this->assertTrue( wp_script_is( self::HANDLE, 'enqueued' ) );
	}

	/**
	 * The other screens that fire `enqueue_block_editor_assets` get nothing.
	 *
	 * The Site Editor is the one that matters: the stylesheet depends on
	 * `wp-edit-post`, whose rules hide the Site Editor's root element, so
	 * enqueueing it there left Appearance > Editor a blank page.
	 *
	 * @dataProvider data_other_block_editor_screens
	 *
	 * @param string $screen The screen ID.
	 */
	public function test_other_block_editor_screens_get_nothing( string $screen ): void {
		set_current_screen( $screen );

		Editor_Assets::enqueue();

		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ) );
		$this->assertFalse( wp_style_is( self::HANDLE, 'enqueued' ) );
		$this->assertFalse( wp_style_is( 'wp-edit-post', 'enqueued' ), 'The post editor stylesheet was pulled onto another screen.' );
	}

	/**
	 * Screens other than the post editor that load block editor assets.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function data_other_block_editor_screens(): array {
		return array(
			'the Site Editor'    => array( 'site-editor' ),
			'the widgets editor' => array( 'widgets' ),
			'the Customizer'     => array( 'customize' ),
		);
	}

	/**
	 * With no screen at all, nothing is enqueued.
	 */
	public function test_no_screen_gets_nothing(): void {
		unset( $GLOBALS['current_screen'] );

		Editor_Assets::enqueue();

		$this->assertFalse( wp_script_is( self::HANDLE, 'enqueued' ) );
	}
}
