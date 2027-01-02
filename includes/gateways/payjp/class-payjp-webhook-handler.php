<?php
/**
 * PAY.JP Webhook handler.
 *
 * Registers a REST API endpoint and routes PAY.JP events to order status handlers.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;

if ( class_exists( 'Payjp_Webhook_Handler' ) ) {
	return;
}

/**
 * Registers the REST API endpoint for PAY.JP webhooks and routes events
 * to the appropriate order status handlers.
 *
 * Endpoint: POST /wp-json/payjp/v2/webhook
 *
 * Supported events:
 *   - payment_flow.succeeded                → payment_complete()
 *   - payment_flow.amount_capturable_updated → update_status('processing') while the flow is requires_capture (manual capture)
 *   - payment_flow.payment_failed           → update_status('failed')
 *   - payment_refund.created / .completed   → record the refund and add order note
 */
class Payjp_Webhook_Handler {

	/**
	 * REST API namespace for the webhook endpoint.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = 'payjp/v2';

	/**
	 * REST API route for the webhook endpoint.
	 *
	 * @var string
	 */
	const REST_ROUTE = '/webhook';

	/**
	 * Test seam: when set, used instead of constructing Payjp_API directly.
	 *
	 * @var callable(string):Payjp_API|null
	 */
	private static $api_factory = null;

	/**
	 * Register webhook-related hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_endpoint' ) );
	}

	/**
	 * Register the /wp-json/payjp/v2/webhook REST endpoint.
	 */
	public static function register_endpoint(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_request' ),
				// PAY.JP servers have no WP session; token auth is done inside handle_request() via hash_equals().
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Handle an incoming webhook request from PAY.JP.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return WP_REST_Response
	 */
	public static function handle_request( WP_REST_Request $request ): WP_REST_Response {
		if ( ! self::verify_token( $request ) ) {
			// Use log_event (debug-gated) to avoid disk-filling noise from public endpoint probing.
			self::logger()->log_event( 'webhook_auth_failed' );
			return new WP_REST_Response( array( 'error' => 'Unauthorized' ), 401 );
		}

		// Defense-in-depth: reject requests that are not JSON.
		$content_type = $request->get_header( 'Content-Type' );
		if ( ! is_string( $content_type ) || false === strpos( $content_type, 'application/json' ) ) {
			return new WP_REST_Response( array( 'error' => 'Unsupported Media Type' ), 415 );
		}

		$event = json_decode( $request->get_body(), true );

		if ( ! is_array( $event ) ) {
			return new WP_REST_Response( array( 'error' => 'Invalid JSON payload' ), 400 );
		}

		$type   = isset( $event['type'] ) && is_string( $event['type'] ) ? $event['type'] : '';
		$object = isset( $event['data'] ) && is_array( $event['data'] )
			? $event['data']
			: array();

		self::logger()->log_webhook( $type, $event );

		switch ( $type ) {
			case 'payment_flow.succeeded':
				if ( ! self::handle_payment_succeeded( $object ) ) {
					return new WP_REST_Response( array( 'error' => 'The payment could not be processed' ), 503 );
				}
				break;

			case 'payment_flow.amount_capturable_updated':
				if ( ! self::handle_payment_capturable_updated( $object ) ) {
					// PAY.JP delivers an event again after any answer but 2xx: up to
					// three times, three minutes apart.
					return new WP_REST_Response( array( 'error' => 'The payment could not be checked' ), 503 );
				}
				break;

			case 'payment_flow.payment_failed':
				self::handle_payment_failed( $object );
				break;

			// PAY.JP sends payment_refund.*; its guide names the events refund.* (#89).
			case 'payment_refund.created':
			case 'payment_refund.completed':
			case 'refund.created':
			case 'refund.updated':
				self::handle_refund( $object );
				break;
		}

		return new WP_REST_Response( array( 'received' => true ) );
	}

	/**
	 * Get the shared JP4WC_Logger instance.
	 *
	 * @return JP4WC_Logger
	 */
	private static function logger(): JP4WC_Logger {
		return JP4WC_Logger::get_instance(
			'payjp-for-wc',
			static fn() => (bool) Payjp_Settings::get( 'debug_log' )
		);
	}

	/**
	 * Verify the X-Payjp-Webhook-Token header using a timing-safe comparison.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 * @return bool
	 */
	private static function verify_token( WP_REST_Request $request ): bool {
		$secret = Payjp_Settings::get_webhook_secret();
		if ( ! $secret ) {
			return false;
		}

		$token = $request->get_header( 'X-Payjp-Webhook-Token' );
		if ( ! is_string( $token ) || '' === $token ) {
			return false;
		}

		return hash_equals( $secret, $token );
	}

	/**
	 * Handle payment_flow.succeeded: mark the WooCommerce order as complete, or refund
	 * the payment when the order no longer uses the flow (#78).
	 *
	 * @param array<string, mixed> $flow Payment Flow object from the webhook payload.
	 * @return bool False when PAY.JP should deliver the event again, because the order
	 *              could not be read, or changed while it was looked at.
	 */
	private static function handle_payment_succeeded( array $flow ): bool {
		$flow_id = isset( $flow['id'] ) && is_string( $flow['id'] ) ? $flow['id'] : '';
		if ( ! $flow_id ) {
			return true;
		}

		$order = self::find_order_by_flow_id( $flow_id );
		if ( ! $order ) {
			return self::settle_replaced_flow( $flow_id, 'succeeded', $flow );
		}

		// Found by a transaction ID that an earlier authorization left, while the order
		// has moved on to another flow or payment method (#78).
		if ( Payjp_Replaced_Flow::has_moved_on( $order, $flow_id ) ) {
			return self::settle_replaced_flow( $flow_id, 'succeeded', $flow );
		}

		if ( Payjp_Settings::is_past_payment( $order ) ) {
			return self::check_payment_of_order_past_payment( $order, $flow_id, $flow );
		}

		// Only orders still awaiting payment may be advanced by this webhook.
		// A delayed/retried 'succeeded' event for an order that was since cancelled
		// (and possibly refunded — the PAY.JP Payment Flow itself stays 'succeeded'
		// after a refund) must not revive it, since WooCommerce's default
		// payment-complete status list includes 'cancelled'. A status the store
		// adds to both WooCommerce payment status filters is accepted too (#58).
		if ( ! Payjp_Settings::is_payable_status( $order ) ) {
			self::alert_succeeded_after_final( $order, $flow_id, $flow );
			return true;
		}

		// The return URL may already have completed the order with this flow
		// while leaving it in a status is_paid() does not count (#58).
		if ( Payjp_Settings::is_completed_by_flow( $order, $flow_id ) ) {
			return true;
		}

		// A refunded flow stays 'succeeded', and an order set back to awaiting payment
		// after the refund is payable again. An event delivered again must not
		// complete it with the refunded payment (#89).
		if ( Payjp_Settings::is_flow_fully_refunded( $order, $flow_id, $flow ) ) {
			WC_Gateway_Payjp::note_refunded_flow( $order, $flow_id );
			return true;
		}

		// Paid with another amount than the order total: on hold, and the store decides (#74).
		if ( Payjp_Flow_Amount::hold_if_different( $order, $flow_id, $flow, static fn() => self::after_card_payment( $order, $flow ) ) ) {
			return true;
		}

		$order->payment_complete( $flow_id );
		$order->add_order_note( __( 'PAY.JP: Payment confirmed via webhook.', 'payjp-for-wc' ) );
		if ( class_exists( 'Payjp_Pending_Payment_Monitor' ) ) {
			Payjp_Pending_Payment_Monitor::clear( $order );
		}
		self::after_card_payment( $order, $flow );
		self::logger()->log_event(
			'succeeded',
			$order->get_id(),
			array(
				'flow_id' => $flow_id,
				'source'  => 'webhook',
			)
		);
		return true;
	}

	/**
	 * Alert the store administrator when a payment succeeded for an order that was
	 * paid without it (#94), or that the store moved on without it (#110).
	 *
	 * The store or an integration can change the payment method of an order and mark
	 * it as paid while the customer still finishes the PAY.JP payment. The payment is
	 * not refunded: which of the two to keep is for the store to decide.
	 *
	 * The transaction ID tells whether the flow paid the order. A paid date is not
	 * asked for, as is_completed_by_flow() does: an authorized order for downloads
	 * only has none.
	 *
	 * @param WC_Order             $order   Order the webhook targets (see Payjp_Settings::is_past_payment()).
	 * @param string               $flow_id Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object from the webhook payload.
	 * @return bool False when PAY.JP should deliver the event again, because the order
	 *              could not be read or is no longer past payment.
	 */
	private static function check_payment_of_order_past_payment( WC_Order $order, string $flow_id, array $flow ): bool {
		if ( $flow_id === (string) $order->get_transaction_id() ) {
			return true;
		}

		// The return URL often completes the order at the same moment.
		$stored = Payjp_Settings::reload_order( $order );
		if ( null !== $stored ) {
			$stored = Payjp_Settings::wait_for_transaction( $stored, $flow_id );
		}

		if ( null === $stored || ! Payjp_Settings::is_past_payment( $stored ) ) {
			self::logger()->log_error( 'succeeded webhook: the order could not be read again, or was closed or reopened meanwhile (flow_id=' . $flow_id . ')', $order->get_id(), null );
			return false;
		}

		if ( $flow_id !== (string) $stored->get_transaction_id() ) {
			self::alert_succeeded_after_final( $stored, $flow_id, $flow );
		}

		return true;
	}

	/**
	 * Deal with an event for a flow that no order uses now: when an order was started
	 * with it earlier, refund the payment or cancel the authorization (#78).
	 *
	 * @param string               $flow_id Payment Flow ID.
	 * @param string               $status  Flow status that the event reports.
	 * @param array<string, mixed> $flow    Payment Flow object from the webhook payload.
	 * @return bool False when PAY.JP should deliver the event again.
	 */
	private static function settle_replaced_flow( string $flow_id, string $status, array $flow ): bool {
		$order = Payjp_Replaced_Flow::find_order( $flow_id );
		if ( null === $order ) {
			self::report_payment_of_copied_flow( $flow_id, $status, $flow );
			return true;
		}

		return Payjp_Replaced_Flow::settle( $order, $flow_id, array( 'status' => $status ) + $flow, self::get_api_for_flow( $flow ) );
	}

	/**
	 * Report a payment for a flow that only renewal orders with a copied ID have (#104).
	 *
	 * The parent order moved on to another flow, before 1.0.6 recorded that. The
	 * payment is not refunded, as one of a replaced flow is: the order may have been
	 * paid with it earlier, and nothing on it tells.
	 *
	 * @param string               $flow_id Payment Flow ID.
	 * @param string               $status  Flow status that the event reports.
	 * @param array<string, mixed> $flow    Payment Flow object from the webhook payload.
	 */
	private static function report_payment_of_copied_flow( string $flow_id, string $status, array $flow ): void {
		$copies = self::find_orders_by_flow_meta( $flow_id );
		if ( empty( $copies ) ) {
			return;
		}

		$source = Payjp_Replaced_Flow::get_source_order( $copies[0], $flow_id );
		if ( 'succeeded' !== $status || null === $source ) {
			self::logger()->log_error( 'Event for a flow copied from another order, status "' . $status . '" (flow_id=' . $flow_id . ')', $copies[0]->get_id(), null );
			return;
		}

		// Applied to the parent order, which the lookup does not find in the trash.
		if ( $flow_id === (string) $source->get_transaction_id() ) {
			return;
		}

		self::alert_succeeded_after_final( $source, $flow_id, $flow );
	}

	/**
	 * Alert the store administrator about a payment that the return URL or the poller
	 * found for an order the store moved to a status of its own (#112), or about one of
	 * a replaced flow that may have paid the order (#114).
	 *
	 * The webhook reports the same payment the same way, and each flow is reported once,
	 * whichever of them comes first. Nothing is refunded or voided: the status does not
	 * tell whether the order was paid, and the order may still be being completed with
	 * this flow (see Payjp_Settings::wait_for_transaction()).
	 *
	 * @param WC_Order             $order   Order past payment (see Payjp_Settings::is_past_payment()).
	 * @param string               $flow_id Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object from the API, 'succeeded' or 'requires_capture'.
	 */
	public static function alert_payment_not_applied( WC_Order $order, string $flow_id, array $flow ): void {
		if ( isset( $flow['status'] ) && 'requires_capture' === $flow['status'] ) {
			self::alert_capturable_after_final( $order, $flow_id, $flow );
			return;
		}

		self::alert_succeeded_after_final( $order, $flow_id, $flow );
	}

	/**
	 * Whether the store was already told that the flow's payment is not on the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id Payment Flow ID.
	 */
	public static function is_payment_alerted( WC_Order $order, string $flow_id ): bool {
		return (bool) $order->get_meta( '_payjp_alerted_late_succeeded_' . $flow_id );
	}

	/**
	 * Alert the store administrator that a 'succeeded' webhook arrived for an
	 * order that is no longer payable (e.g. cancelled), or that was paid or moved
	 * on without this flow (#94, #110). The Payment Flow is captured on PAY.JP but
	 * not applied to the order, so the two systems disagree and a human must
	 * reconcile them (see Issue #23).
	 *
	 * @param WC_Order             $order   Order the webhook targets.
	 * @param string               $flow_id Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object from the webhook payload.
	 */
	private static function alert_succeeded_after_final( WC_Order $order, string $flow_id, array $flow ): void {
		// Not an anomaly: this flow was refunded in full, by cancel_payment_flow() when
		// the order was cancelled, from the order screen, or in a refund that a webhook
		// reported (#89), so a delayed/retried webhook is expected. A refund recorded up to
		// 1.0.3 does not say which flow it was for, so that order is reported: this
		// may be a later payment nobody refunded (#77).
		if ( Payjp_Settings::is_flow_fully_refunded( $order, $flow_id, $flow ) ) {
			return;
		}

		// Idempotency: PAY.JP retries non-2xx responses up to 3 times and allows
		// manual redelivery from the dashboard; only alert once per flow. The flag
		// kept for the whole order up to 1.0.3 is not read, so such an order is
		// reported again (#77).
		if ( self::is_payment_alerted( $order, $flow_id ) ) {
			return;
		}

		$order->update_meta_data( '_payjp_alerted_late_succeeded_' . $flow_id, '1' );
		$order->save();

		if ( $order->is_paid() ) {
			/* translators: 1: WooCommerce order status the order already had (e.g. "processing"), 2: PAY.JP Payment Flow ID. */
			$note    = __( 'PAY.JP: A PAY.JP payment for this order succeeded, but the order was already marked as paid without it (%1$s). The payment is NOT reflected on this order and was not refunded automatically. Check how this order was paid. If the customer paid twice, refund one of the payments. This payment can be refunded on the PAY.JP dashboard. (Payment Flow ID: %2$s)', 'payjp-for-wc' );
			$subject = __( 'PAY.JP payment succeeded for an order already marked as paid — action required', 'payjp-for-wc' );
			$message = __( 'The order was already marked as paid without this payment. The payment is not reflected on the order and was not refunded automatically. Check how the order was paid. If the customer paid twice, refund one of the payments. This payment can be refunded on the PAY.JP dashboard.', 'payjp-for-wc' );
		} else {
			/* translators: 1: WooCommerce order status the order already had (e.g. "cancelled"), 2: PAY.JP Payment Flow ID. */
			$note    = __( 'PAY.JP: Payment was confirmed for this order after it was already %1$s. The payment is captured on PAY.JP but is NOT reflected on this order. Review the PAY.JP dashboard and either refund the payment or handle the order manually. (Payment Flow ID: %2$s)', 'payjp-for-wc' );
			$subject = __( 'PAY.JP payment confirmed for a closed order — action required', 'payjp-for-wc' );
			$message = __( 'Review the payment on the PAY.JP dashboard and either refund it or handle the order manually.', 'payjp-for-wc' );
		}

		$order->add_order_note( sprintf( $note, esc_html( $order->get_status() ), esc_html( $flow_id ) ) );

		$lines = array(
			sprintf(
				/* translators: %s: WooCommerce order number. */
				__( 'Order: #%s', 'payjp-for-wc' ),
				$order->get_order_number()
			),
			sprintf(
				/* translators: %s: WooCommerce order status (e.g. "cancelled"). */
				__( 'Current order status: %s', 'payjp-for-wc' ),
				$order->get_status()
			),
			sprintf(
				/* translators: %s: PAY.JP Payment Flow ID. */
				__( 'Payment Flow ID: %s', 'payjp-for-wc' ),
				$flow_id
			),
		);
		if ( isset( $flow['amount'] ) && is_numeric( $flow['amount'] ) ) {
			$lines[] = sprintf(
				/* translators: %s: Payment amount in JPY, formatted with thousands separators. */
				__( 'Amount: ¥%s', 'payjp-for-wc' ),
				number_format( (int) $flow['amount'] )
			);
		}
		$lines[] = $message;

		Payjp_Admin_Notifier::send_alert( $order, $subject, $lines );

		self::logger()->log_error( 'late succeeded webhook, order status "' . $order->get_status() . '" (flow_id=' . $flow_id . ')', $order->get_id(), null );
	}

	/**
	 * Handle payment_flow.amount_capturable_updated: move order to processing for manual-capture flows.
	 *
	 * Fires when PayPay authorises a manual-capture Payment Flow (status → requires_capture).
	 * The customer may have returned from PayPay while the flow was still requires_action,
	 * so handle_return() left the order in pending payment. This webhook completes the
	 * transition so the merchant can fulfil and then capture.
	 *
	 * The payload shows the flow as it was when the event was created. An event
	 * delivered again still says requires_capture after the payment was captured and
	 * refunded, or the authorization was voided, so the flow is read from the API
	 * before the order moves (#99).
	 *
	 * @param array<string, mixed> $flow Payment Flow object from the webhook payload.
	 * @return bool False when PAY.JP should deliver the event again, because the flow or
	 *              the order could not be read. Nothing is repeated on an order that
	 *              already moved.
	 */
	private static function handle_payment_capturable_updated( array $flow ): bool {
		$flow_id = isset( $flow['id'] ) && is_string( $flow['id'] ) ? $flow['id'] : '';
		if ( ! $flow_id ) {
			return true;
		}

		$status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';
		if ( 'requires_capture' !== $status ) {
			return true;
		}

		$order = self::find_order_by_flow_id( $flow_id );
		if ( ! $order ) {
			return self::settle_replaced_flow( $flow_id, $status, $flow );
		}

		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			// Delivered again, or the return URL was first: the customer can have started
			// over at the moment this authorization moved the order on (#114).
			if ( Payjp_Settings::is_advanced_by_flow( $order, $flow_id ) && Payjp_Replaced_Flow::has_moved_on( $order, $flow_id ) ) {
				return Payjp_Replaced_Flow::check_applied_authorization( $order, $flow_id, self::get_api_for_flow( $flow ) );
			}
			self::alert_capturable_after_final( $order, $flow_id, $flow );
			return true;
		}

		$order_id = $order->get_id();
		$api      = self::get_api_for_flow( $flow );
		if ( null === $api ) {
			self::logger()->log_error( 'authorization webhook: no API client for the flow (flow_id=' . $flow_id . ')', $order_id, null );
			return false;
		}

		try {
			$current = $api->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id );
		} catch ( RuntimeException $e ) {
			// Payjp_API already logged the request; record what was not done.
			self::logger()->log_error( 'authorization webhook: flow fetch failed, order not updated (flow_id=' . $flow_id . ')', $order_id, $e );
			return false;
		}

		$current_status = isset( $current['status'] ) && is_string( $current['status'] ) ? $current['status'] : '';

		// Captured or voided since: there is no authorization left to fulfil. A
		// capture has a payment_flow.succeeded event of its own.
		if ( in_array( $current_status, array( 'succeeded', 'canceled' ), true ) ) {
			self::logger()->log_event(
				'stale_authorization_ignored',
				$order_id,
				array(
					'flow_id'     => $flow_id,
					'flow_status' => $current_status,
					'source'      => 'webhook',
				)
			);
			return true;
		}

		// No status, or one not expected after an authorization: do not move the order
		// on it, and let PAY.JP deliver the event again.
		if ( 'requires_capture' !== $current_status ) {
			self::logger()->log_error( 'authorization webhook: unexpected flow status "' . $current_status . '", order not updated (flow_id=' . $flow_id . ')', $order_id, null );
			return false;
		}

		// The order can have changed while PAY.JP was asked (#56): read it again and
		// treat it as if the event had arrived now.
		$stored = Payjp_Settings::reload_order( $order );
		if ( null === $stored ) {
			self::logger()->log_error( 'authorization webhook: the order could not be read again (flow_id=' . $flow_id . ')', $order_id, null );
			return false;
		}
		$order = $stored;

		// The customer started a new flow or switched to another payment method, so
		// this authorization is not the one the order waits for. The transaction ID
		// can still name the old flow when the order was authorized before, and the
		// capture uses the flow in the meta. Read the transaction ID only without it.
		$order_flow_id = (string) $order->get_meta( '_payjp_payment_flow_id' );
		if ( '' === $order_flow_id ) {
			$order_flow_id = (string) $order->get_transaction_id();
		}
		if ( $flow_id !== $order_flow_id ) {
			self::logger()->log_event(
				'authorization_of_replaced_flow_ignored',
				$order_id,
				array(
					'flow_id' => $flow_id,
					'source'  => 'webhook',
				)
			);
			// Cancels the authorization when the flow is recorded as replaced (#78).
			return Payjp_Replaced_Flow::settle( $order, $flow_id, $current, $api );
		}

		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			self::alert_capturable_after_final( $order, $flow_id, $flow );
			return true;
		}

		// Delivered late or again: keep what the store changed since (#95).
		if ( Payjp_Settings::is_changed_after_authorization( $order, $flow_id ) ) {
			self::logger()->log_event(
				'authorization_of_changed_order_ignored',
				$order_id,
				array(
					'flow_id' => $flow_id,
					'source'  => 'webhook',
				)
			);
			return true;
		}

		// As for a payment that succeeded (#74).
		if ( Payjp_Flow_Amount::hold_if_different( $order, $flow_id, $current, static fn() => Payjp_Token_Manager::after_card_payment( $order, $current, $api ) ) ) {
			return Payjp_Replaced_Flow::check_applied_authorization( $order, $flow_id, $api );
		}

		// The store can have changed the payment method since the payment was started (#95).
		Payjp_Loader::restore_payment_method( $order );
		$order->set_transaction_id( $flow_id );
		$order->save();
		$order->update_status(
			'processing',
			/* translators: PAY.JP order note shown in WooCommerce admin for manual-capture orders confirmed via webhook. */
			__( 'PAY.JP authorised via webhook. Payment will be captured when the order is marked Completed.', 'payjp-for-wc' )
		);
		if ( class_exists( 'Payjp_Pending_Payment_Monitor' ) ) {
			Payjp_Pending_Payment_Monitor::clear( $order );
		}
		// The flow was just read from the API, so the card can be saved from it.
		if ( class_exists( 'Payjp_Token_Manager' ) ) {
			Payjp_Token_Manager::after_card_payment( $order, $current, $api );
		}
		self::logger()->log_event(
			'authorized',
			$order->get_id(),
			array(
				'flow_id' => $flow_id,
				'source'  => 'webhook',
			)
		);
		return Payjp_Replaced_Flow::check_applied_authorization( $order, $flow_id, $api );
	}

	/**
	 * Alert the store administrator that an 'amount_capturable_updated' webhook
	 * arrived for an order that is no longer payable, and automatically void the
	 * uncaptured authorization when the order was cancelled or failed (see D-4
	 * in the Issue #23 implementation plan: voiding only releases the customer's
	 * credit limit and moves no money, so it is safe to automate).
	 *
	 * @param WC_Order             $order   Order the webhook targets.
	 * @param string               $flow_id Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object from the webhook payload.
	 */
	private static function alert_capturable_after_final( WC_Order $order, string $flow_id, array $flow ): void {
		// Not an anomaly: a retried delivery of the same event for an order that this
		// authorization already advanced. The store can have moved it on to a status of
		// its own since (#110).
		if ( Payjp_Settings::is_advanced_by_flow( $order, $flow_id ) ) {
			return;
		}

		// Idempotency: only alert/void once per flow. An authorization of a later
		// flow must be voided too (#77). As above, the flag kept for the whole order
		// up to 1.0.3 is not read.
		if ( $order->get_meta( '_payjp_alerted_late_capturable_' . $flow_id ) ) {
			return;
		}

		$order->update_meta_data( '_payjp_alerted_late_capturable_' . $flow_id, '1' );
		$order->save();

		$voided         = false;
		$void_attempted = false;
		$void_error     = null;
		if ( $order->has_status( array( 'cancelled', 'failed' ) ) ) {
			$api = self::get_api_for_flow( $flow );
			if ( null !== $api ) {
				$void_attempted = true;
				try {
					$api->post(
						'/payment_flows/' . rawurlencode( $flow_id ) . '/cancel',
						array( 'cancellation_reason' => 'requested_by_customer' ),
						$order->get_id()
					);
					$voided = true;
				} catch ( RuntimeException $e ) {
					// PAY.JP refuses to cancel a flow twice. The authorization may be
					// voided already, as by 1.0.3 before this event was redelivered, so
					// look before reporting that the funds remain reserved (#77).
					$voided     = self::is_flow_canceled( $api, $flow_id, $order->get_id() );
					$void_error = $e;
				}
			}
		}

		if ( $voided ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: WooCommerce order status the order already had (e.g. "cancelled"), 2: PAY.JP Payment Flow ID. */
					__( 'PAY.JP: A PayPay authorization completed for this order after it was already %1$s. The authorization has been automatically voided. (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
					esc_html( $order->get_status() ),
					esc_html( $flow_id )
				)
			);
		} elseif ( $void_attempted ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: WooCommerce order status the order already had (e.g. "cancelled"), 2: PAY.JP Payment Flow ID. */
					__( "PAY.JP: A PayPay authorization completed for this order after it was already %1\$s. Automatic void FAILED — the customer's funds remain reserved. Cancel the payment on the PAY.JP dashboard. (Payment Flow ID: %2\$s)", 'payjp-for-wc' ),
					esc_html( $order->get_status() ),
					esc_html( $flow_id )
				)
			);
		} else {
			$order->add_order_note(
				sprintf(
					/* translators: 1: WooCommerce order status the order already had (e.g. "cancelled"), 2: PAY.JP Payment Flow ID. */
					__( 'PAY.JP: A PayPay authorization completed for this order after it was already %1$s. Automatic void was not attempted for this order — cancel the payment manually on the PAY.JP dashboard if needed. (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
					esc_html( $order->get_status() ),
					esc_html( $flow_id )
				)
			);
		}

		if ( $voided ) {
			$void_summary_line = __( 'The uncaptured authorization has been automatically voided.', 'payjp-for-wc' );
		} elseif ( $void_attempted ) {
			$void_summary_line = __( "Automatic void FAILED — the customer's funds remain reserved. Cancel the payment on the PAY.JP dashboard.", 'payjp-for-wc' );
		} else {
			$void_summary_line = __( 'Automatic void was not attempted for this order. Cancel the payment manually on the PAY.JP dashboard if needed.', 'payjp-for-wc' );
		}

		$lines = array(
			sprintf(
				/* translators: %s: WooCommerce order number. */
				__( 'Order: #%s', 'payjp-for-wc' ),
				$order->get_order_number()
			),
			sprintf(
				/* translators: %s: WooCommerce order status (e.g. "cancelled"). */
				__( 'Current order status: %s', 'payjp-for-wc' ),
				$order->get_status()
			),
			sprintf(
				/* translators: %s: PAY.JP Payment Flow ID. */
				__( 'Payment Flow ID: %s', 'payjp-for-wc' ),
				$flow_id
			),
			$void_summary_line,
		);

		Payjp_Admin_Notifier::send_alert(
			$order,
			__( 'PAY.JP authorization received for a closed order', 'payjp-for-wc' ),
			$lines
		);

		if ( $voided ) {
			self::logger()->log_event(
				'late_capturable_voided',
				$order->get_id(),
				array(
					'flow_id' => $flow_id,
					'source'  => 'webhook',
				)
			);
		} elseif ( $void_attempted ) {
			self::logger()->log_error( 'late capturable webhook: automatic void failed (flow_id=' . $flow_id . ')', $order->get_id(), $void_error );
		} else {
			self::logger()->log_event(
				'late_capturable_void_skipped',
				$order->get_id(),
				array(
					'flow_id' => $flow_id,
					'source'  => 'webhook',
				)
			);
		}
	}

	/**
	 * Whether PAY.JP reports the flow as canceled. False when it cannot be asked.
	 *
	 * @param Payjp_API $api      API client for the flow's environment.
	 * @param string    $flow_id  Payment Flow ID.
	 * @param int       $order_id Order ID for the log.
	 */
	private static function is_flow_canceled( Payjp_API $api, string $flow_id, int $order_id ): bool {
		try {
			$flow = $api->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id );
		} catch ( RuntimeException ) {
			return false; // Payjp_API already logged the request.
		}

		return isset( $flow['status'] ) && 'canceled' === $flow['status'];
	}

	/**
	 * Save the card and record it on the order's subscriptions after the
	 * payment_flow.succeeded webhook confirms a card payment. The authorization
	 * webhook has read the flow by then and calls Payjp_Token_Manager itself.
	 *
	 * The return URL cannot be relied on for this: the customer may never come back,
	 * and when this webhook arrives first the return handler stops at its is_paid()
	 * guard (#42).
	 *
	 * The card comes from the Payment Flow fetched from the API, not from the payload:
	 * it becomes the card that future renewals charge.
	 *
	 * @param WC_Order             $order Order whose payment was confirmed.
	 * @param array<string, mixed> $flow  Payment Flow object from the webhook payload.
	 */
	private static function after_card_payment( WC_Order $order, array $flow ): void {
		if ( 'payjp_card' !== $order->get_payment_method() || ! class_exists( 'Payjp_Token_Manager' ) ) {
			return;
		}

		// Only an order that saves its card or belongs to a subscription needs the
		// card, so other card orders make no extra API call.
		$needs_card = '1' === (string) $order->get_meta( '_payjp_save_card' )
			|| ( class_exists( 'Payjp_Subscriptions' ) && Payjp_Subscriptions::order_requires_saved_card( $order ) );
		if ( ! $needs_card ) {
			return;
		}

		$flow_id = isset( $flow['id'] ) && is_string( $flow['id'] ) ? $flow['id'] : '';
		$api     = self::get_api_for_flow( $flow );
		if ( '' === $flow_id || null === $api ) {
			self::logger()->log_error( 'Card save after webhook skipped: no API client for the flow (flow_id=' . $flow_id . ')', $order->get_id(), null );
			Payjp_Token_Manager::note_card_not_retrieved( $order );
			return;
		}

		try {
			$verified = $api->get( '/payment_flows/' . rawurlencode( $flow_id ), $order->get_id() );
		} catch ( RuntimeException $e ) {
			// Payjp_API already logged the request; record why the card was not saved.
			self::logger()->log_error( 'Card save after webhook skipped: flow fetch failed (flow_id=' . $flow_id . ')', $order->get_id(), $e );
			Payjp_Token_Manager::note_card_not_retrieved( $order );
			return;
		}

		Payjp_Token_Manager::after_card_payment( $order, $verified, $api );
	}

	/**
	 * Override the API factory used by get_api_for_flow().
	 *
	 * @internal Unit tests only.
	 *
	 * @param callable|null $factory Receives the secret key, returns a Payjp_API.
	 */
	public static function set_api_factory( ?callable $factory ): void {
		self::$api_factory = $factory;
	}

	/**
	 * Build an API client using the secret key matching the event's livemode flag.
	 * Returns null when the payload does not carry a boolean livemode flag (safer
	 * than guessing an environment) or when the corresponding key is not configured.
	 *
	 * @param array<string, mixed> $flow Payment Flow object from the webhook payload.
	 */
	private static function get_api_for_flow( array $flow ): ?Payjp_API {
		if ( ! isset( $flow['livemode'] ) || ! is_bool( $flow['livemode'] ) ) {
			return null;
		}
		$key = $flow['livemode']
			? (string) Payjp_Settings::get( 'live_secret_key' )
			: (string) Payjp_Settings::get( 'test_secret_key' );
		if ( '' === $key ) {
			return null;
		}
		if ( null !== self::$api_factory ) {
			return ( self::$api_factory )( $key );
		}
		return new Payjp_API( $key, self::logger() );
	}

	/**
	 * Handle payment_flow.payment_failed: mark the WooCommerce order as failed.
	 *
	 * @param array<string, mixed> $flow Payment Flow object from the webhook payload.
	 */
	private static function handle_payment_failed( array $flow ): void {
		$flow_id = isset( $flow['id'] ) && is_string( $flow['id'] ) ? $flow['id'] : '';
		if ( ! $flow_id ) {
			return;
		}

		$order = self::find_order_by_flow_id( $flow_id );
		if ( ! $order ) {
			return;
		}

		// Guard against a late (or out-of-order) payment_failed reverting a paid
		// order to failed. When the first attempt fails and a retry on the same
		// flow succeeds, PAY.JP redelivers undelivered webhooks, so the stale
		// failure event can arrive after the success was processed. The order can be
		// in a status the store added by then, which is_paid() does not count (#110).
		if ( $order->is_paid()
			|| $order->has_status( array( 'failed', 'cancelled' ) )
			|| Payjp_Settings::is_advanced_by_flow( $order, $flow_id )
			|| Payjp_Flow_Amount::is_held( $order )
		) {
			return;
		}

		/* translators: PAY.JP failed payment note shown in WooCommerce admin */
		$order->update_status( 'failed', __( 'PAY.JP payment failed (webhook).', 'payjp-for-wc' ) );
		if ( class_exists( 'Payjp_Pending_Payment_Monitor' ) ) {
			Payjp_Pending_Payment_Monitor::clear( $order );
		}
		self::logger()->log_event(
			'failed',
			$order->get_id(),
			array(
				'flow_id' => $flow_id,
				'source'  => 'webhook',
			)
		);
	}

	/**
	 * Handle a refund event: record the amount for its flow and add an order note.
	 *
	 * Seen in test mode on 2026-12-29: payment_refund.created and
	 * payment_refund.completed come for every refund, a few milliseconds apart and in
	 * either order, with the flow in payment_flow_id. A PayPay refund is 'pending' in
	 * the first and 'succeeded' in the second, so only 'succeeded' is handled. The
	 * guide shows refund.created with the flow in payment_flow; that form is read too.
	 *
	 * @param array<string, mixed> $refund Refund object from the webhook payload.
	 */
	private static function handle_refund( array $refund ): void {
		if ( ! isset( $refund['status'] ) || 'succeeded' !== $refund['status'] ) {
			return;
		}

		$flow_id   = $refund['payment_flow_id'] ?? $refund['payment_flow'] ?? '';
		$flow_id   = is_string( $flow_id ) ? $flow_id : '';
		$refund_id = isset( $refund['id'] ) && is_string( $refund['id'] ) ? $refund['id'] : '';
		// Accept any numeric value; cast to int for consistent formatting.
		$amount = isset( $refund['amount'] ) && is_numeric( $refund['amount'] ) ? (int) $refund['amount'] : 0;

		if ( ! $flow_id || ! $refund_id ) {
			return;
		}

		// Not marked as processed: the other event of this refund, or a redelivery,
		// can still bring the amount that is_flow_fully_refunded() needs.
		if ( $amount <= 0 ) {
			self::logger()->log_error( 'Refund webhook without a valid amount ignored (flow_id=' . $flow_id . ', refund_id=' . $refund_id . ')' );
			return;
		}

		// A replaced flow is refunded by this plugin, or on the PAY.JP dashboard (#78).
		$order = self::find_order_by_flow_id( $flow_id );
		if ( ! $order ) {
			$order = Payjp_Replaced_Flow::find_order( $flow_id );
		}
		if ( ! $order ) {
			return;
		}

		// Idempotency: skip if this refund has already been processed, by an earlier
		// event or by do_refund(). Both record the amount with this marker.
		if ( $order->get_meta( '_payjp_refund_processed_' . $refund_id ) ) {
			return;
		}

		Payjp_Settings::record_flow_refund( $order, $flow_id, $refund_id, $amount );
		$order->update_meta_data( '_payjp_refund_processed_' . $refund_id, '1' );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: PAY.JP refund ID, 2: refund amount in JPY */
				__( 'PAY.JP refund created (webhook). Refund ID: %1$s. Amount: ¥%2$s.', 'payjp-for-wc' ),
				esc_html( $refund_id ),
				number_format( $amount )
			)
		);

		self::logger()->log_event(
			'refunded',
			$order->get_id(),
			array(
				'refund_id' => $refund_id,
				'amount'    => $amount,
				'source'    => 'webhook',
			)
		);
	}

	/**
	 * Find a WooCommerce order by its PAY.JP Payment Flow ID.
	 *
	 * Strategy: query by transaction_id first (direct column on HPOS; fast), then
	 * fall back to a meta query for orders not yet completed (rare race condition
	 * where the webhook arrives before the customer's return-URL redirect is handled).
	 *
	 * @param string $flow_id PAY.JP Payment Flow ID.
	 * @return WC_Order|false WooCommerce order, or false if not found.
	 */
	private static function find_order_by_flow_id( string $flow_id ): WC_Order|false {
		// payment_complete( $flow_id ) sets transaction_id — fast indexed lookup on HPOS.
		$orders = wc_get_orders(
			array(
				'limit'          => -1,
				'transaction_id' => $flow_id,
			)
		);
		if ( 1 === count( $orders ) ) {
			return $orders[0];
		}
		if ( ! empty( $orders ) ) {
			// Up to 1.0.5 the flow could complete a renewal as well as its own order (#104).
			return self::first_not_copied( $orders, $flow_id ) ?? $orders[0];
		}

		// Fallback: meta query covers the window before payment_complete() has been called.
		return self::first_not_copied( self::find_orders_by_flow_meta( $flow_id ), $flow_id ) ?? false;
	}

	/**
	 * Get the first order that does not merely have a copy of the flow ID (#104).
	 *
	 * Renewal orders can have one, and they are newer than the order it came from.
	 *
	 * @param WC_Order[] $orders  Orders that have the flow ID.
	 * @param string     $flow_id PAY.JP Payment Flow ID.
	 * @return WC_Order|null
	 */
	private static function first_not_copied( array $orders, string $flow_id ): ?WC_Order {
		foreach ( $orders as $order ) {
			if ( ! Payjp_Replaced_Flow::is_copied( $order, $flow_id ) ) {
				return $order;
			}
		}

		return null;
	}

	/**
	 * Find all orders that have the flow ID in their meta, copies included.
	 *
	 * @param string $flow_id PAY.JP Payment Flow ID.
	 * @return WC_Order[]
	 */
	private static function find_orders_by_flow_meta( string $flow_id ): array {
		return wc_get_orders(
			array(
				'limit'      => -1,
				'meta_key'   => '_payjp_payment_flow_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $flow_id,                 // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
	}
}
