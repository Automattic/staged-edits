<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * @package StagedEdits
 */

declare( strict_types = 1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-uninstall.php';

StagedEdits\Uninstall::run();
