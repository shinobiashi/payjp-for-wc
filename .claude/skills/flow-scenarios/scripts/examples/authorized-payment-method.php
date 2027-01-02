<?php
/**
 * Example scenarios: an authorization and a changed payment method (#95).
 *
 * Before #95 (f479347) an authorized order kept the other payment method, and completing or
 * cancelling it sent nothing to PAY.JP.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 *
 * @var Flow_Scenarios $fs
 */

defined( 'ABSPATH' ) || exit;

$bank = array(
	'payment_method'       => 'bacs',
	'payment_method_title' => '銀行振込',
);
$auth = 'payment_flow.amount_capturable_updated';

foreach ( array( 'card', 'paypay' ) as $method ) {
	foreach ( array( 'webhook', 'poll', 'return_url' ) as $via ) {
		foreach ( array( true, false ) as $changed ) {
			// The return URL is not handled for an order with another payment method (#95 G1-3).
			if ( $changed && 'return_url' === $via ) {
				continue;
			}
			foreach ( array( 'completed', 'cancelled' ) as $end ) {
				$fs->scenario(
					"$method / authorized through $via / " . ( $changed ? 'changed to bank transfer' : 'not changed' ) . " / $end",
					static function ( Flow_Scenarios $fs ) use ( $method, $via, $changed, $end, $bank, $auth ) {
						$id   = $fs->order( $method, array( 'capture_method' => 'manual' ) );
						$flow = $fs->flow( $id );
						if ( $changed ) {
							$fs->change( $id, $bank + array( 'status' => 'on-hold' ) );
						}
						$fs->set_flow( $flow, array( 'status' => 'requires_capture' ) );
						$fs->step( 'authorized', $id, static fn() => 'webhook' === $via ? $fs->webhook( $auth, $flow ) : $fs->$via( $id ) );
						$fs->step( $end, $id, static fn() => wc_get_order( $id )->update_status( $end ) );
					}
				);
			}
		}
	}

	foreach ( array( 'requires_capture', 'succeeded' ) as $flow_status ) {
		foreach ( array( 'completed', 'cancelled' ) as $end ) {
			$fs->scenario(
				"$method / changed to bank transfer after the authorization / flow $flow_status / $end",
				static function ( Flow_Scenarios $fs ) use ( $method, $flow_status, $end, $bank ) {
					$id   = $fs->order( $method, array( 'capture_method' => 'manual' ) );
					$flow = $fs->flow( $id );
					$fs->set_flow( $flow, array( 'status' => $flow_status ) );
					$fs->change(
						$id,
						$bank + array(
							'transaction_id' => $flow,
							'status'         => 'processing',
						)
					);
					$fs->step( $end, $id, static fn() => wc_get_order( $id )->update_status( $end ) );
				}
			);
		}
	}
}

foreach ( array( 'completed', 'cancelled' ) as $end ) {
	$fs->scenario(
		"edit screen opened before the authorization, saved as $end",
		static function ( Flow_Scenarios $fs ) use ( $end, $bank, $auth ) {
			$id   = $fs->order( 'card', array( 'capture_method' => 'manual' ) );
			$flow = $fs->flow( $id );
			$fs->change( $id, $bank + array( 'status' => 'on-hold' ) );
			$screen = $fs->open_edit_screen( $id );
			$fs->set_flow( $flow, array( 'status' => 'requires_capture' ) );
			$fs->step( 'authorized', $id, static fn() => $fs->webhook( $auth, $flow ) );
			$fs->step( $end, $id, static fn() => $fs->save_edit_screen( $screen, array( 'order_status' => 'wc-' . $end ) ) );
		}
	);
}

$fs->scenario(
	'changed after the authorization, event delivered again',
	static function ( Flow_Scenarios $fs ) use ( $bank, $auth ) {
		$id   = $fs->order( 'card', array( 'capture_method' => 'manual' ) );
		$flow = $fs->flow( $id );
		$fs->set_flow( $flow, array( 'status' => 'requires_capture' ) );
		$fs->step( 'authorized', $id, static fn() => $fs->webhook( $auth, $flow ) );
		$fs->change( $id, $bank + array( 'status' => 'on-hold' ) );
		$fs->step( 'delivered again', $id, static fn() => $fs->webhook( $auth, $flow ) );
	}
);
