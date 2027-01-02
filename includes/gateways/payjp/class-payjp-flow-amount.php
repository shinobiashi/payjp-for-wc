<?php
/**
 * Keeps the amount of a Payment Flow in step with the order it pays.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;

if ( class_exists( 'Payjp_Flow_Amount' ) ) {
	return;
}

/**
 * Compares the amount and currency of a Payment Flow with the order (#74).
 *
 * A flow is created with the order total of that moment, and the customer pays it on
 * a screen of PAY.JP. The store can change the total meanwhile. Two things follow:
 *
 * - When an unpaid order is saved with another total, its flow is cancelled at PAY.JP.
 *   Cancelling can fail, and never stops the save.
 * - Every path that completes an order compares the flow first. A payment of another
 *   amount puts the order on hold, and the store is told. Nothing is refunded: the
 *   store decides whether it accepts the payment.
 *
 * The flow is not handed to Payjp_Replaced_Flow when the total changes: a replaced flow
 * that succeeds after all is refunded. It stays on the order, so that a late payment
 * still finds the order and is compared.
 */
class Payjp_Flow_Amount {

	/**
	 * Prefix of the order meta key set once the order was put on hold for a flow of
	 * another amount. The flow ID follows.
	 *
	 * @var string
	 */
	const HELD_META_PREFIX = '_payjp_amount_mismatch_';

	/**
	 * Seconds to wait for each answer of PAY.JP. The store or the customer waits for the save.
	 *
	 * @var int
	 */
	const TIMEOUT = 10;

	/**
	 * Flows to cancel once their order is saved, by order object.
	 *
	 * @var WeakMap<WC_Order, string>|null
	 */
	private static ?WeakMap $after_save = null;

	/**
	 * Test seam: when set, used instead of constructing Payjp_API directly.
	 *
	 * @var callable(string):Payjp_API|null
	 */
	private static $api_factory = null;

	/**
	 * Register the hooks.
	 */
	public static function init(): void {
		// After Payjp_Loader::correct_payment_method_before_save(), which takes the flow off
		// an order the customer pays in another way.
		add_action( 'woocommerce_before_order_object_save', array( self::class, 'prepare_cancellation' ), 20 );
		add_action( 'woocommerce_after_order_object_save', array( self::class, 'cancel_after_save' ) );
	}

	/**
	 * Amount in yen that PAY.JP is asked to charge for the order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function get_charge_amount( WC_Order $order ): int {
		return (int) round( (float) $order->get_total() );
	}

	/**
	 * Whether the flow has the amount and the currency of the order.
	 *
	 * A flow without a readable amount or currency does not match: an order on hold can
	 * be looked at, goods sent for too small a payment cannot be taken back.
	 *
	 * @param WC_Order             $order Order as stored now.
	 * @param array<string, mixed> $flow  Payment Flow object, from the API or a webhook.
	 */
	public static function matches( WC_Order $order, array $flow ): bool {
		return isset( $flow['amount'], $flow['currency'] )
			&& is_int( $flow['amount'] )
			&& is_string( $flow['currency'] )
			&& self::get_charge_amount( $order ) === $flow['amount']
			&& strtoupper( $order->get_currency() ) === strtoupper( $flow['currency'] );
	}

	/**
	 * Put the order on hold when the flow that would complete it has another amount.
	 *
	 * Call it on the order read again, right before the flow completes it, and do not
	 * complete the order when it returns true. After an authorization, call
	 * Payjp_Replaced_Flow::check_applied_authorization() then too.
	 *
	 * The flow becomes the transaction ID, so that the order is processed, refunded,
	 * captured and cancelled like a paid one once the store has decided.
	 *
	 * @param WC_Order             $order   Order as stored now.
	 * @param string               $flow_id PAY.JP Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object, status 'succeeded' or 'requires_capture'.
	 * @param callable|null        $on_hold Steps for the card (see Payjp_Token_Manager::after_card_payment()).
	 *                                      They are due for an order on hold as well: the customer has paid, and
	 *                                      the store can accept the payment. Not run when the flow is reported
	 *                                      again, since the customer can have changed the card.
	 * @return bool Whether the flow must not complete the order.
	 */
	public static function hold_if_different( WC_Order $order, string $flow_id, array $flow, ?callable $on_hold = null ): bool {
		if ( self::matches( $order, $flow ) ) {
			return false;
		}

		// Reported again by another path or delivered again: the store knows, and may
		// have changed the order since.
		if ( self::was_held( $order, $flow_id ) ) {
			Payjp_Pending_Payment_Monitor::clear( $order );
			return true;
		}

		// As before an authorization moves the order on (#95): capture, void and refund
		// run only for an order with a PAY.JP payment method.
		Payjp_Loader::restore_payment_method( $order );
		$order->set_transaction_id( $flow_id );
		$order->update_meta_data( self::HELD_META_PREFIX . $flow_id, '1' );
		$order->update_status( 'on-hold' );
		Payjp_Pending_Payment_Monitor::clear( $order );

		$paid    = self::format_flow_amount( $flow );
		$total   = self::format_order_total( $order );
		$message = isset( $flow['status'] ) && 'requires_capture' === $flow['status']
			? sprintf(
				/* translators: 1: Authorized amount with currency, e.g. "1,000 JPY", 2: Order total with currency. */
				__( 'The customer authorized %1$s, but the order total is %2$s. The order was put on hold, and the payment was not captured. To accept it, change the order status to Processing; completing the order then captures the authorized amount. To decline it, cancel the order, which cancels the authorization.', 'payjp-for-wc' ),
				$paid,
				$total
			)
			: sprintf(
				/* translators: 1: Paid amount with currency, e.g. "1,000 JPY", 2: Order total with currency. */
				__( 'The customer paid %1$s, but the order total is %2$s. The order was put on hold, and nothing was refunded. To accept the payment, change the order status to Processing. To return it, cancel the order, which refunds the payment in full.', 'payjp-for-wc' ),
				$paid,
				$total
			);

		// Not as the note of update_status(): WooCommerce drops that one when the order
		// is on hold already (#47).
		$order->add_order_note(
			sprintf(
				/* translators: 1: Explanation of a problem with a payment, 2: PAY.JP Payment Flow ID. */
				__( 'PAY.JP: %1$s (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
				esc_html( $message ),
				esc_html( $flow_id )
			)
		);
		Payjp_Admin_Notifier::send_alert(
			$order,
			__( 'PAY.JP payment differs from the order total — action required', 'payjp-for-wc' ),
			array(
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
				$message,
			)
		);
		self::logger()->log_error( 'Order put on hold: the flow has ' . $paid . ', the order ' . $total . ' (flow_id=' . $flow_id . ')', $order->get_id(), null );

		if ( null !== $on_hold ) {
			$on_hold();
		}

		return true;
	}

	/**
	 * Whether the order is on hold for its payment of another amount, and the store has
	 * not decided yet.
	 *
	 * On hold counts as awaiting payment, so the paths that charge or fail such an order
	 * have to ask. The store reopens the order for a new payment by changing its status.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function is_held( WC_Order $order ): bool {
		$flow_id = (string) $order->get_transaction_id();

		return '' !== $flow_id && $order->has_status( 'on-hold' ) && self::was_held( $order, $flow_id );
	}

	/**
	 * Before an unpaid order is saved with another total, close its payment page and
	 * keep the flow to cancel after the save.
	 *
	 * For every save, in wp-admin too: that is where the store changes the total. The
	 * amounts are compared in yen, so recalculating without a change keeps the flow.
	 *
	 * Without the client secret the payment page shows a link in place of the form. It
	 * also tells that the flow was dealt with, so later changes ask PAY.JP nothing.
	 *
	 * @param mixed $order Order being saved (typed loosely: hook argument).
	 */
	public static function prepare_cancellation( $order ): void {
		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( '_payjp_client_secret' ) ) {
			return;
		}

		$stored = $order->get_base_data();
		if ( (int) round( (float) ( $stored['total'] ?? 0 ) ) === (int) round( (float) $order->get_total( 'edit' ) )
			&& (string) ( $stored['currency'] ?? '' ) === (string) $order->get_currency( 'edit' )
		) {
			return;
		}

		$flow_id = Payjp_Replaced_Flow::get_own_flow_id( $order );
		if ( '' === $flow_id
			|| $flow_id === (string) $order->get_transaction_id()
			|| ! Payjp_Settings::is_payable_status( $order )
		) {
			return;
		}

		$order->delete_meta_data( '_payjp_client_secret' );
		self::$after_save         ??= new WeakMap();
		self::$after_save[ $order ] = $flow_id;
	}

	/**
	 * Cancel the flow that prepare_cancellation() kept for this order object.
	 *
	 * @param mixed $order Order that was saved (typed loosely: hook argument).
	 */
	public static function cancel_after_save( $order ): void {
		if ( ! $order instanceof WC_Order || null === self::$after_save || ! isset( self::$after_save[ $order ] ) ) {
			return;
		}

		$flow_id = self::$after_save[ $order ];
		unset( self::$after_save[ $order ] );
		self::cancel( $order, $flow_id );
	}

	/**
	 * Override how the API client is made.
	 *
	 * @internal Unit tests only.
	 *
	 * @param callable|null $factory Receives the secret key, returns a Payjp_API.
	 */
	public static function set_api_factory( ?callable $factory ): void {
		self::$api_factory = $factory;
	}

	/**
	 * Cancel a flow that still has the earlier total of the order. Never throws.
	 *
	 * A flow the customer has finished is left alone: the path that reports it compares
	 * it with the order and puts the order on hold.
	 *
	 * @param WC_Order $order   Order, already saved.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function cancel( WC_Order $order, string $flow_id ): void {
		$order_id = $order->get_id();
		$key      = Payjp_Settings::get_secret_key_by_livemode( (string) $order->get_meta( '_payjp_flow_livemode' ) );
		if ( '' === $key ) {
			self::logger()->log_error( 'Order total changed, flow not cancelled: secret key unavailable (flow_id=' . $flow_id . ')', $order_id, null );
			self::note_not_cancelled( $order, $flow_id );
			return;
		}

		$api = null !== self::$api_factory
			? ( self::$api_factory )( $key )
			: new Payjp_API( $key, self::logger() );

		try {
			$flow   = $api->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id, self::TIMEOUT );
			$status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';
			if ( in_array( $status, array( 'succeeded', 'requires_capture', 'canceled', 'payment_failed' ), true ) ) {
				self::logger()->log_event(
					'outdated_flow_not_cancelled',
					$order_id,
					array(
						'flow_id'     => $flow_id,
						'flow_status' => $status,
					)
				);
				// Nothing is pending any more. The report of a finished payment stays awaited.
				if ( in_array( $status, array( 'canceled', 'payment_failed' ), true ) ) {
					self::stop_polling( $order );
				}
				return;
			}

			$api->post(
				'/payment_flows/' . rawurlencode( $flow_id ) . '/cancel',
				array( 'cancellation_reason' => 'requested_by_customer' ),
				$order_id,
				'',
				self::TIMEOUT
			);
		} catch ( RuntimeException $e ) {
			self::logger()->log_error( 'Order total changed, flow not cancelled (flow_id=' . $flow_id . ')', $order_id, $e );
			self::note_not_cancelled( $order, $flow_id );
			return;
		}

		// Authorized after the flow was read, and the order was moved on or put on hold for
		// it: the customer cannot pay again from there, and nothing can be captured.
		if ( Payjp_Replaced_Flow::report_if_voided( $order, $flow_id ) ) {
			self::logger()->log_event( 'outdated_flow_cancelled', $order_id, array( 'flow_id' => $flow_id ) );
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: PAY.JP Payment Flow ID. */
				__( 'PAY.JP: The order total changed, so the payment the customer had started with the earlier total was cancelled. The customer can pay the new total from the payment page of the order. (Payment Flow ID: %s)', 'payjp-for-wc' ),
				esc_html( $flow_id )
			)
		);
		self::logger()->log_event( 'outdated_flow_cancelled', $order_id, array( 'flow_id' => $flow_id ) );

		self::stop_polling( $order );
	}

	/**
	 * Stop waiting for a flow that cannot be paid any more, which also holds back the
	 * automatic cancellation of the unpaid order. On the order read again: the object
	 * being saved belongs to the caller.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function stop_polling( WC_Order $order ): void {
		$stored = Payjp_Settings::reload_order( $order );
		if ( null !== $stored ) {
			Payjp_Pending_Payment_Monitor::clear( $stored );
		}
	}

	/**
	 * Tell the store that the customer can still finish the payment of the earlier total.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function note_not_cancelled( WC_Order $order, string $flow_id ): void {
		$order->add_order_note(
			sprintf(
				/* translators: %s: PAY.JP Payment Flow ID. */
				__( 'PAY.JP: The order total changed, but the payment the customer had started with the earlier total could not be cancelled. If the customer still completes it, the order is put on hold and you are notified. (Payment Flow ID: %s)', 'payjp-for-wc' ),
				esc_html( $flow_id )
			)
		);
	}

	/**
	 * Whether the order was put on hold for this flow before, whatever its status is now.
	 * The customer has finished such a flow.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	public static function was_held( WC_Order $order, string $flow_id ): bool {
		return '1' === (string) $order->get_meta( self::HELD_META_PREFIX . $flow_id );
	}

	/**
	 * Amount and currency of the flow for a message, e.g. "1,000 JPY".
	 *
	 * @param array<string, mixed> $flow Payment Flow object.
	 */
	private static function format_flow_amount( array $flow ): string {
		if ( ! isset( $flow['amount'] ) || ! is_int( $flow['amount'] ) ) {
			return __( 'an unknown amount', 'payjp-for-wc' );
		}

		$currency = isset( $flow['currency'] ) && is_string( $flow['currency'] ) ? strtoupper( $flow['currency'] ) : '';

		return trim( number_format( $flow['amount'] ) . ' ' . $currency );
	}

	/**
	 * Total and currency of the order for a message, e.g. "1,000 JPY".
	 *
	 * @param WC_Order $order Order.
	 */
	private static function format_order_total( WC_Order $order ): string {
		$currency = strtoupper( $order->get_currency() );
		$total    = Payjp_Settings::is_supported_currency( $currency )
			? number_format( self::get_charge_amount( $order ) )
			: (string) $order->get_total();

		return $total . ' ' . $currency;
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
}
