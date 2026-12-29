<?php
/**
 * Test helper: an order with no refund recorded for any Payment Flow (#89).
 *
 * @package Payjp_For_WooCommerce
 */

/**
 * Let an order mock answer Payjp_Settings::is_flow_fully_refunded() with "no".
 *
 * @param WC_Order&\Mockery\MockInterface $order Order mock.
 */
function payjp_tests_without_refunds( WC_Order $order ): void {
	$order->shouldReceive( 'get_meta' )->with( \Mockery::pattern( '/^_payjp_cancel_refund_processed/' ) )->andReturn( '' );
	$order->shouldReceive( 'get_meta_data' )->andReturn( [] );
}
