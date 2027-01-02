<?php
/**
 * Entry point of one process, started by run.sh through `wp eval-file`.
 *
 * FS_TASK=run runs the scenario file FS_SCENARIO. FS_TASK=cleanup deletes what
 * killed runs left, in the storage of FS_STORAGE.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_CLI' ) || exit;

require_once WP_PLUGIN_DIR . '/payjp-for-wc/.claude/skills/flow-scenarios/scripts/class-flow-scenarios.php';

if ( 'cleanup' === getenv( 'FS_TASK' ) ) {
	Flow_Scenarios::cleanup();
	return;
}

$fs = new Flow_Scenarios( (string) getenv( 'FS_RUN' ) );
try {
	require (string) getenv( 'FS_SCENARIO' );
} catch ( Throwable $e ) {
	$fs->fail( 'the scenario file stopped: ' . get_class( $e ) . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ')' );
} finally {
	$fs->finish();
}
