<?php
/**
 * Loaded by run.sh through `wp --require=<this file>`, before WordPress starts.
 *
 * Everything here holds for this process only. Nothing is stored on the site.
 *
 * - FS_STORAGE=hpos|posts chooses how orders are stored, whatever the site uses.
 * - FS_PLUGIN_DIR, when set, is a copy of another version of the plugin: its classes
 *   and translations are used. The main file is always the one of the work tree.
 * - The settings are fixed values, so the keys of the site are never read.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'WP_CLI' ) || exit;

if ( '' !== (string) getenv( 'FS_PLUGIN_DIR' ) ) {
	define( 'PAYJP_FOR_WC_DIR', rtrim( (string) getenv( 'FS_PLUGIN_DIR' ), '/' ) . '/' );
}

// Always the translations of the version that runs. WordPress prefers a language pack in wp-content/languages/.
$flow_scenarios_language_file = static function ( $file, $domain ) {
	return 'payjp-for-wc' === $domain && is_string( $file ) ? PAYJP_FOR_WC_DIR . 'languages/' . basename( $file ) : $file;
};
WP_CLI::add_wp_hook( 'load_textdomain_mofile', $flow_scenarios_language_file, PHP_INT_MAX, 2 );
WP_CLI::add_wp_hook( 'load_translation_file', $flow_scenarios_language_file, PHP_INT_MAX, 2 );

$flow_scenarios_options = array(
	'woocommerce_custom_orders_table_enabled'           => 'posts' === getenv( 'FS_STORAGE' ) ? 'no' : 'yes',
	'woocommerce_custom_orders_table_data_sync_enabled' => 'no',
	'woocommerce_payjp_card_settings'                   => array( 'enabled' => 'yes' ),
	'woocommerce_payjp_paypay_settings'                 => array( 'enabled' => 'yes' ),
	'payjp_settings'                                    => array(
		'test_mode'       => true,
		'test_public_key' => 'pk_test_flow_scenarios',
		'test_secret_key' => 'sk_test_flow_scenarios',
		'webhook_secret'  => 'flow_scenarios',
		'alert_email'     => 'flow-scenarios-alert@example.com',
		'enabled_methods' => array( 'card', 'paypay' ),
	),
);
foreach ( $flow_scenarios_options as $flow_scenarios_name => $flow_scenarios_value ) {
	WP_CLI::add_wp_hook( 'pre_option_' . $flow_scenarios_name, static fn() => $flow_scenarios_value );
	// The plugin saves its settings by merging into what it reads: these values would replace the real ones.
	// The old value is what get_option() returned, also when a scenario filters it: the same value is never written.
	WP_CLI::add_wp_hook( 'pre_update_option_' . $flow_scenarios_name, static fn( $value, $old_value ) => $old_value, PHP_INT_MAX, 2 );
}
