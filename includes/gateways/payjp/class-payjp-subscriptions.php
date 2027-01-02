<?php
/**
 * WooCommerce Subscriptions integration for PAY.JP.
 *
 * Handles scheduled renewal payments, subscription status changes,
 * and payment method updates for recurring billing.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;

if ( class_exists( 'Payjp_Subscriptions' ) ) {
	return;
}

/**
 * Wires up WooCommerce Subscriptions hooks for automatic renewal processing
 * using the customer's saved PAY.JP PaymentMethod.
 * All hooks are registered only when WooCommerce Subscriptions is installed.
 *
 * Renewal flow:
 *   1. WCS fires woocommerce_scheduled_subscription_payment_payjp_card. A renewal
 *      order that is neither awaiting payment nor on hold
 *      (Payjp_Settings::is_payable_status()), or that is already paid in a
 *      status the store adds (Payjp_Settings::is_completed_by_flow()), is
 *      neither charged nor completed; it only receives a note and keeps its
 *      status (#53, #58).
 *   2. handle_scheduled_payment() resolves the PAY.JP PaymentMethod ID stored on
 *      the subscription and makes sure it is attached to the customer's PAY.JP
 *      Customer, attaching it if it never was (#42).
 *   3. Creates a Payment Flow with confirm:true for an immediate charge. The request
 *      carries an Idempotency-Key, so calls for the same renewal that overlap make one
 *      charge; a later attempt gets a new key once the charge has ended (#57).
 *   4. On success: reads the renewal order again and, if it can still be paid,
 *      calls payment_complete() on it. If an overlapping call already completed it
 *      with this charge, nothing more is done. If it was cancelled or paid in another
 *      way during the charge, the charge is refunded and the order keeps its
 *      status (#56).
 *   5. On failure: reads the renewal order again and marks it as failed. When it is
 *      the subscription's latest renewal order, WCS records the failure from that
 *      status change (woocommerce_order_status_changed →
 *      woocommerce_subscription_renewal_payment_failed) and, if failed-payment
 *      retries are enabled, applies its retry rules to a scheduled attempt.
 *      - Already failed when the hook was fired, as when an admin retries it: only
 *        the note (#47).
 *      - Failed by another call during the charge: the status no longer changes,
 *        so the failure is passed to WCS directly (#63).
 *      - Cancelled or paid during the charge: keeps its status, only the note (#57).
 */
class Payjp_Subscriptions {

	/**
	 * Order meta that counts the renewal charges that have ended for a renewal
	 * order. It is part of the charge's Idempotency-Key (#57).
	 */
	private const ATTEMPT_META = '_payjp_renewal_attempt';

	/**
	 * Field of the subscription edit screen that holds the card shown when the screen
	 * was opened (#84).
	 */
	private const SHOWN_CARD_FIELD = 'payjp_shown_payment_method_id';

	/**
	 * Register WooCommerce Subscriptions hooks.
	 * No-op when WooCommerce Subscriptions is not active.
	 */
	public static function init(): void {
		if ( ! class_exists( 'WC_Subscriptions' ) ) {
			return;
		}

		add_action(
			'woocommerce_scheduled_subscription_payment_payjp_card',
			array( self::class, 'handle_scheduled_payment' ),
			10,
			2
		);

		add_action(
			'woocommerce_subscription_payment_method_updated',
			array( self::class, 'on_payment_method_updated' ),
			10,
			2
		);

		add_filter(
			'woocommerce_subscriptions_update_payment_via_pay_shortcode',
			array( self::class, 'keep_payment_method_without_usable_card' ),
			10,
			3
		);

		add_filter(
			'woocommerce_subscription_payment_meta',
			array( self::class, 'add_payment_meta' ),
			10,
			2
		);

		add_action(
			'woocommerce_subscription_validate_payment_meta_payjp_card',
			array( self::class, 'validate_payment_meta' ),
			10,
			2
		);

		add_action(
			'woocommerce_subscription_payment_meta_input_payjp_card_post_meta__payjp_payment_method_id',
			array( self::class, 'render_card_field' ),
			10,
			3
		);
	}

	/**
	 * Process an automatic renewal payment for a WooCommerce Subscription.
	 *
	 * Called by WCS when a scheduled renewal is due. 3DS redirects cannot be
	 * completed during automatic renewals, so any non-immediate status is
	 * treated as a failure. See fail_renewal() for what WCS does with it.
	 * Only a renewal order that is awaiting payment or on hold is charged and
	 * completed (see Payjp_Settings::get_payable_statuses()); any other order,
	 * and one already paid in a status the store adds, only receives a note
	 * (#53, #58).
	 *
	 * WooCommerce Subscriptions can fire this for one renewal order more than once at
	 * a time (an automatic retry and the admin "Retry Renewal Payment" action, or that
	 * action submitted twice), and none of the checks above locks anything. The charge
	 * therefore carries an Idempotency-Key (see charge_idempotency_key()): PAY.JP runs
	 * overlapping calls once and gives each the same answer (#57).
	 *
	 * @param float    $amount        Amount to charge in the renewal order's currency.
	 * @param WC_Order $renewal_order WooCommerce renewal order.
	 */
	public static function handle_scheduled_payment( float $amount, WC_Order $renewal_order ): void {
		// WooCommerce lets payment_complete() move a cancelled order to processing (#22).
		// The callers in WooCommerce Subscriptions reach here only for a renewal order
		// that still needs payment, but the hook is public: charge nothing and leave
		// the status of any other order as it is (#53). The order is read again and
		// checked the same way after the charge, as it can change during it (#56).
		// A status the store adds to both WooCommerce payment status filters is
		// accepted too, as WooCommerce Subscriptions fires the hook for it (#58).
		if ( ! Payjp_Settings::is_payable_status( $renewal_order ) ) {
			$renewal_order->add_order_note(
				sprintf(
					/* translators: %s: Current status of the renewal order, e.g. Cancelled. */
					__( 'PAY.JP: This renewal payment was not processed because the order status is %s. Only renewal orders that are pending, failed or on hold are processed, and orders in another status only when that status is in both the woocommerce_valid_order_statuses_for_payment and woocommerce_valid_order_statuses_for_payment_complete filters.', 'payjp-for-wc' ),
					esc_html( wc_get_order_status_name( $renewal_order->get_status() ) )
				)
			);
			return;
		}

		// A store can make payment_complete() move the renewal to a status it adds to
		// both filters, so the check above accepts a renewal that is already paid. The
		// hook fired again for it (WooCommerce Subscriptions offers "Retry Renewal
		// Payment" while needs_payment() is true) would charge the customer twice.
		// WooCommerce Subscriptions does not copy the transaction ID or the paid date
		// to a new renewal order, so this matches only an order paid since (#58).
		$transaction_id = (string) $renewal_order->get_transaction_id();
		if ( Payjp_Settings::is_completed_by_flow( $renewal_order, $transaction_id ) ) {
			$renewal_order->add_order_note(
				sprintf(
					/* translators: %s: Transaction ID of the payment, e.g. a PAY.JP Payment Flow ID. */
					__( 'PAY.JP: This renewal payment was not processed because the order has already been paid (transaction ID: %s).', 'payjp-for-wc' ),
					esc_html( $transaction_id )
				)
			);
			return;
		}

		// Charged before with another amount than the order total: on hold until the
		// store decides, and not to be charged again (#74).
		if ( Payjp_Flow_Amount::is_held( $renewal_order ) ) {
			$renewal_order->add_order_note(
				sprintf(
					/* translators: %s: Transaction ID of the payment, e.g. a PAY.JP Payment Flow ID. */
					__( 'PAY.JP: This renewal payment was not processed because the order is on hold for a payment that differs from the order total (transaction ID: %s).', 'payjp-for-wc' ),
					esc_html( $transaction_id )
				)
			);
			return;
		}

		// Free trials or $0 renewals: complete immediately without charging.
		if ( $amount <= 0.0 ) {
			$renewal_order->payment_complete();
			return;
		}

		// The amount would otherwise be charged as yen, unconverted.
		if ( ! Payjp_Settings::is_supported_currency( $renewal_order->get_currency() ) ) {
			self::fail_renewal(
				$renewal_order,
				sprintf(
					/* translators: %s: Currency code of the renewal order, e.g. USD. */
					__( 'PAY.JP: This renewal was not charged because PAY.JP supports only Japanese yen (JPY). The order currency is %s.', 'payjp-for-wc' ),
					esc_html( $renewal_order->get_currency() )
				)
			);
			return;
		}

		$subscriptions = function_exists( 'wcs_get_subscriptions_for_renewal_order' )
			? wcs_get_subscriptions_for_renewal_order( $renewal_order )
			: array();

		/* @var WC_Subscription|false $subscription */ // phpcs:ignore Squiz.PHP.CommentedOutCode.Found
		$subscription = ! empty( $subscriptions ) ? reset( $subscriptions ) : false;

		if ( ! $subscription ) {
			self::fail_renewal(
				$renewal_order,
				__( 'PAY.JP: No subscription found for this renewal order.', 'payjp-for-wc' )
			);
			return;
		}

		$pm_id   = self::resolve_payment_method_id( $subscription );
		$user_id = (int) $renewal_order->get_customer_id();

		if ( ! $pm_id || ! $user_id ) {
			/* translators: WooCommerce renewal order failure note visible in admin */
			self::fail_renewal(
				$renewal_order,
				__( 'PAY.JP: No saved payment method found for this subscription. Please update the payment method.', 'payjp-for-wc' )
			);
			return;
		}

		$api = new Payjp_API(
			Payjp_Settings::get_secret_key(),
			JP4WC_Logger::get_instance( 'payjp-for-wc', static fn() => (bool) Payjp_Settings::get( 'debug_log' ) )
		);

		// The card must be attached to the customer's PAY.JP Customer to be charged
		// with customer_id. Subscriptions bought before 1.0.2 without ticking "save card"
		// hold a card that was never attached; attach it now (#42). A card the customer
		// removed, or one attached to another Customer, fails here without a charge.
		try {
			$attached = Payjp_Token_Manager::ensure_payment_method_attached( $user_id, $pm_id, $api );
		} catch ( RuntimeException $e ) {
			self::fail_renewal(
				$renewal_order,
				sprintf(
					/* translators: %s: error message from PAY.JP */
					__( 'PAY.JP: The saved card for this subscription could not be used. If this happens again, ask the customer to update the payment method. Error: %s', 'payjp-for-wc' ),
					esc_html( $e->getMessage() )
				)
			);
			return;
		}

		$customer_id = $attached['customer_id'];

		if ( $attached['attached_now'] ) {
			// The card is now stored on PAY.JP for this customer; list it under their
			// saved payment methods so that they can see and remove it.
			Payjp_Token_Manager::save_wc_token( $user_id, $pm_id, $attached['card'] );
			$subscription->update_meta_data( '_payjp_customer_id', $customer_id );
			$subscription->save();
			$subscription->add_order_note(
				__( 'PAY.JP: The card for this subscription had not been saved to the customer\'s PAY.JP account. It was saved before this renewal was charged, and now appears in the customer\'s saved payment methods.', 'payjp-for-wc' )
			);
		}

		$charge  = (int) round( $amount );
		$attempt = self::get_charge_attempt( $renewal_order );

		try {
			$flow = $api->post(
				'/payment_flows',
				array(
					'amount'            => $charge,
					'currency'          => 'jpy',
					'payment_method_id' => $pm_id,
					'customer_id'       => $customer_id,
					'confirm'           => true,
					'capture_method'    => 'automatic',
				),
				$renewal_order->get_id(),
				self::charge_idempotency_key( $renewal_order, $attempt, $charge, $pm_id )
			);
		} catch ( RuntimeException $e ) {
			// One key always carries one body (charge_idempotency_key()), so a 409 is
			// idempotency_timeout: PAY.JP waited for an earlier request with this key
			// and gave up. That request is still charging the renewal and records its
			// result here; marking the order failed now could start a retry beside it.
			if ( 409 === $e->getCode() ) {
				$renewal_order->add_order_note(
					sprintf(
						/* translators: %s: error message from PAY.JP */
						__( 'PAY.JP: This renewal payment was not processed because another request for the same renewal charge is still in progress, and that request records the result on this order. Error: %s', 'payjp-for-wc' ),
						esc_html( $e->getMessage() )
					)
				);
				return;
			}

			// PAY.JP keeps a declined or rejected charge for its key and would answer a
			// retry with the same error. With no answer (a timeout, a 502, 503 or 504),
			// the key moves on too, as charges did before #57: PAY.JP would answer the
			// same key with the first result, and a succeeded flow still reads succeeded
			// after it is refunded, so a charge refunded in the PAY.JP dashboard before
			// the next attempt would complete the renewal unpaid.
			self::fail_charge( $renewal_order, $attempt, esc_html( $e->getMessage() ) );
			return;
		}

		$flow_id = isset( $flow['id'] ) && is_string( $flow['id'] ) ? $flow['id'] : '';
		$status  = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';

		if ( 'succeeded' === $status && $flow_id ) {
			// The checks at the start ran before the charge. Meanwhile the renewal can
			// have been cancelled, or paid in another way, and completing the copy
			// passed to this hook would undo that (#56). Read it again and check it
			// the same way; a charge the order can no longer take is refunded.
			$stored = Payjp_Settings::reload_order( $renewal_order );

			// An overlapping call for this renewal sent the same key and got this flow
			// too (#57). It may be completing the order with it right now: what follows
			// looks at the order as it is after the wait (#112).
			if ( null !== $stored && self::is_taken_by_overlapping_call( $stored, $flow_id ) ) {
				$stored = Payjp_Settings::wait_for_transaction( $stored, $flow_id );
			}

			// If the other call has completed the order, this is the payment on the
			// order: refunding it would leave a renewal marked paid with its money
			// returned. Checked first, as the return URL and the poller do (#56).
			if ( null !== $stored
				&& ( Payjp_Settings::is_completed_by_flow( $stored, $flow_id ) || Payjp_Settings::is_advanced_by_flow( $stored, $flow_id ) )
			) {
				$stored->add_order_note(
					sprintf(
						/* translators: %s: PAY.JP Payment Flow ID. */
						__( 'PAY.JP: Another request for this renewal completed it with the same charge (Payment Flow ID: %s). The customer was not charged again.', 'payjp-for-wc' ),
						esc_html( $flow_id )
					)
				);
				return;
			}

			// Saving the order takes longer than the wait, or the other call stopped
			// before it completed the order and the order was paid in another way. The
			// store is told and decides, as on the return URL (#112): refunding could
			// return a good payment, and completing could replace the other one. An order
			// that still awaits payment and has no other one is completed below.
			if ( null !== $stored
				&& self::is_taken_by_overlapping_call( $stored, $flow_id )
				&& ( Payjp_Settings::is_past_payment( $stored )
					|| Payjp_Settings::is_completed_by_flow( $stored, (string) $stored->get_transaction_id() ) )
			) {
				self::advance_charge_attempt( $stored, $attempt );
				Payjp_Webhook_Handler::alert_payment_not_applied( $stored, $flow_id, $flow );
				return;
			}

			if ( null === $stored
				|| ! Payjp_Settings::is_payable_status( $stored )
				|| Payjp_Settings::is_completed_by_flow( $stored, (string) $stored->get_transaction_id() )
				// Put on hold by an overlapping call that charged another amount. With this
				// very charge, the order stays on hold below (#74).
				|| ( $flow_id !== (string) $stored->get_transaction_id() && Payjp_Flow_Amount::is_held( $stored ) )
			) {
				if ( null !== $stored ) {
					self::advance_charge_attempt( $stored, $attempt );
				}
				WC_Gateway_Payjp::refund_unapplied_payment( $stored ?? $renewal_order, $flow_id, $api, 'PAY.JP' );
				return;
			}

			// The customer can have opened the payment page of an unpaid renewal (#78).
			$replaced = Payjp_Replaced_Flow::record( $stored, $flow_id );
			$stored->update_meta_data( '_payjp_payment_flow_id', $flow_id );
			$stored->update_meta_data( '_payjp_payment_method', 'card' );
			$stored->update_meta_data( '_payjp_capture_method', 'automatic' );
			$stored->save();
			// The store can have changed the total during the charge (#74).
			if ( ! Payjp_Flow_Amount::hold_if_different( $stored, $flow_id, $flow ) ) {
				$stored->payment_complete( $flow_id );
			}
			// Only after the order is paid: an overlapping call that reads the order
			// before then still sends this charge's key and gets this flow back.
			self::advance_charge_attempt( $stored, $attempt );
			// An earlier payment attempt on the order-pay page can have left the
			// renewal under watch.
			Payjp_Pending_Payment_Monitor::clear( $stored );
			Payjp_Replaced_Flow::cancel( $stored, $replaced );
			return;
		}

		// Automatic renewals cannot redirect for 3DS — treat any non-success as a failure.
		// WCS records it as a failed renewal and, if failed-payment retries are enabled,
		// WCS_Retry_Manager applies its retry rules to a scheduled attempt; no explicit
		// retry call is needed here. See fail_charge() for how WCS hears of it.
		self::fail_charge(
			$renewal_order,
			$attempt,
			__( 'PAY.JP: Renewal payment failed or requires additional authentication.', 'payjp-for-wc' )
		);
	}

	/**
	 * Whether an overlapping call for this renewal may have completed the order with
	 * this charge, or be doing so: the call stores the flow on the order just before
	 * it completes it, and the order is neither closed nor pending, failed or on hold
	 * (#112).
	 *
	 * The transaction ID tells whether it did. Posts storage writes that after the
	 * status, so until then the order has none, or the one of an earlier payment.
	 *
	 * @param WC_Order $order   Renewal order as stored now.
	 * @param string   $flow_id PAY.JP Payment Flow ID of the charge.
	 */
	private static function is_taken_by_overlapping_call( WC_Order $order, string $flow_id ): bool {
		return $flow_id === (string) $order->get_meta( '_payjp_payment_flow_id' )
			&& ! $order->has_status( array_merge( Payjp_Settings::ALWAYS_PAYABLE_STATUSES, Payjp_Settings::CLOSED_STATUSES ) );
	}

	/**
	 * Record a renewal charge that did not succeed, on the order read again (#57, #63).
	 *
	 * The order passed to the hook was read before the charge, and another call for
	 * the same renewal can have changed it since: WooCommerce Subscriptions can run an
	 * automatic retry and the admin "Retry Renewal Payment" at the same time. The
	 * failure is therefore recorded on the stored order, and the attempt moves on from
	 * its stored value, so that it does not go back.
	 *
	 * - An order that is not failed changes to failed. WooCommerce Subscriptions
	 *   records the failed renewal from that change and, if failed-payment retries are
	 *   enabled, applies its retry rules.
	 * - An order another call failed during the charge no longer changes status, so
	 *   WooCommerce Subscriptions would not hear of this failure. When this call is the
	 *   automatic retry, no further retry would be scheduled, and the renewal would stay
	 *   failed. The failure is passed to it directly instead (record_failed_renewal()).
	 * - An order that was already failed when the hook was fired (the admin "Retry
	 *   Renewal Payment" on a failed renewal) only receives the note, as it did before
	 *   this charge (#47).
	 *
	 * An order cancelled, paid in another way or put on hold for a payment of another
	 * amount (#74) during the charge keeps its status and only receives the note:
	 * failing it would make it payable again (#53, #56).
	 * A deleted order receives nothing.
	 *
	 * @param WC_Order $renewal_order WooCommerce renewal order passed to the hook.
	 * @param int      $attempt       Attempt the charge was sent with.
	 * @param string   $note          Note text (already escaped).
	 */
	private static function fail_charge( WC_Order $renewal_order, int $attempt, string $note ): void {
		$stored = Payjp_Settings::reload_order( $renewal_order );
		if ( null === $stored ) {
			return;
		}

		self::advance_charge_attempt( $stored, $attempt );

		if ( ! Payjp_Settings::is_payable_status( $stored )
			|| Payjp_Settings::is_completed_by_flow( $stored, (string) $stored->get_transaction_id() )
			|| Payjp_Flow_Amount::is_held( $stored )
		) {
			$stored->add_order_note( $note );
			return;
		}

		if ( $stored->has_status( 'failed' ) && ! $renewal_order->has_status( 'failed' ) ) {
			$stored->add_order_note( $note );
			self::record_failed_renewal( $stored );
			return;
		}

		self::fail_renewal( $stored, $note );
	}

	/**
	 * Tell WooCommerce Subscriptions that a renewal order already failed has failed
	 * again (#63).
	 *
	 * WooCommerce Subscriptions records a failed renewal when the order changes to
	 * failed, for each subscription whose latest renewal order it is
	 * (WC_Subscriptions_Renewal_Order::maybe_record_subscription_payment()). When
	 * another call failed the order during this charge, there is no such change, so the
	 * failure is recorded here the same way. WooCommerce Subscriptions then decides what
	 * follows: during the automatic retry it applies the next retry rule, which sets the
	 * order back to pending and schedules the next retry; outside a scheduled attempt it
	 * applies the last rule again if a retry is waiting. The order read again is passed,
	 * as the rule changes the order's status only when it differs from the rule's.
	 *
	 * WC_Subscription::payment_failed_for_related_order() exists since WooCommerce
	 * Subscriptions 7.9.0. With an earlier version, the order only keeps the note.
	 *
	 * WooCommerce Subscriptions throws when it cannot set a status, as when a retry
	 * rule puts a subscription cancelled meanwhile on hold. On the status-change path
	 * WooCommerce catches that (WC_Order::status_transition()), and WooCommerce
	 * Subscriptions catches it around its own call of this method, so it is caught
	 * here too and left as a note on the order.
	 *
	 * @param WC_Order $renewal_order Renewal order read again, already failed.
	 */
	private static function record_failed_renewal( WC_Order $renewal_order ): void {
		if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' )
			|| ! function_exists( 'wcs_is_order_last_renewal_of_subscription' )
		) {
			return;
		}

		foreach ( wcs_get_subscriptions_for_renewal_order( $renewal_order ) as $subscription ) {
			if ( ! method_exists( $subscription, 'payment_failed_for_related_order' )
				|| ! wcs_is_order_last_renewal_of_subscription( $renewal_order, $subscription )
			) {
				continue;
			}

			try {
				$subscription->payment_failed_for_related_order( 'on-hold', $renewal_order );
			} catch ( Exception $e ) {
				$renewal_order->add_order_note(
					sprintf(
						/* translators: 1: Subscription ID, 2: error message from WooCommerce Subscriptions */
						__( 'PAY.JP: WooCommerce Subscriptions could not record this failed renewal payment for subscription #%1$d. Error: %2$s', 'payjp-for-wc' ),
						$subscription->get_id(),
						esc_html( $e->getMessage() )
					)
				);
				JP4WC_Logger::get_instance( 'payjp-for-wc', static fn() => (bool) Payjp_Settings::get( 'debug_log' ) )->log_error(
					'record_failed_renewal: WooCommerce Subscriptions could not record the failed renewal (subscription_id=' . $subscription->get_id() . ')',
					$renewal_order->get_id(),
					$e
				);
			}
		}
	}

	/**
	 * Mark a renewal order as failed and leave the reason as an order note.
	 *
	 * WooCommerce keeps the note passed to update_status() only when the status
	 * changes (WC_Order::set_status()). The admin "Retry Renewal Payment" action of
	 * WooCommerce Subscriptions can run on an order that is already failed, so the
	 * note is added on its own there (#47). Otherwise the status changes as before:
	 * WooCommerce Subscriptions records the failed renewal from that change
	 * (woocommerce_order_status_changed) and, if failed-payment retries are enabled,
	 * applies its retry rules to a scheduled attempt.
	 *
	 * @param WC_Order $renewal_order WooCommerce renewal order.
	 * @param string   $note          Note text (already escaped).
	 */
	private static function fail_renewal( WC_Order $renewal_order, string $note ): void {
		if ( $renewal_order->has_status( 'failed' ) ) {
			$renewal_order->add_order_note( $note );
			return;
		}

		$renewal_order->update_status( 'failed', $note );
	}

	/**
	 * Idempotency-Key for charging a renewal order (#57).
	 *
	 * Calls for the same renewal that overlap read the same attempt and send the same
	 * key, so PAY.JP runs the charge once: a call made while the first one runs waits
	 * for it and gets its answer. PAY.JP keeps a key for at least 24 hours and answers
	 * it with the first response, a declined charge included, so the attempt moves on
	 * once the charge has ended (advance_charge_attempt()): WooCommerce Subscriptions
	 * retries a failed renewal 12 hours later by default.
	 *
	 * The amount and the PaymentMethod are the values of the request body that can
	 * change; the Customer follows from the PaymentMethod and the rest is fixed. With
	 * both in the key, one key always carries one body, so PAY.JP never answers it with
	 * idempotency_conflict. The PaymentMethod also keeps two stores that share a PAY.JP
	 * account, and use the same order IDs, apart. A key holds letters, digits, '-' and
	 * '_' only, up to 255 characters.
	 *
	 * @param WC_Order $renewal_order WooCommerce renewal order.
	 * @param int      $attempt       Attempt read before the charge (get_charge_attempt()).
	 * @param int      $amount        Amount charged, in yen.
	 * @param string   $pm_id         PAY.JP PaymentMethod ID charged.
	 * @return string Idempotency-Key.
	 */
	private static function charge_idempotency_key( WC_Order $renewal_order, int $attempt, int $amount, string $pm_id ): string {
		$pm_part = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $pm_id );
		return substr( 'payjp-for-wc-renewal-' . $renewal_order->get_id() . '-' . $attempt . '-' . $amount . '-' . $pm_part, 0, 255 );
	}

	/**
	 * Number of renewal charges that have ended for this renewal order.
	 *
	 * @param WC_Order $renewal_order WooCommerce renewal order.
	 * @return int 0 when no charge has ended.
	 */
	private static function get_charge_attempt( WC_Order $renewal_order ): int {
		$attempt = $renewal_order->get_meta( self::ATTEMPT_META );
		return is_numeric( $attempt ) ? max( 0, (int) $attempt ) : 0;
	}

	/**
	 * Count a charge that has ended, so that the next attempt for this renewal order
	 * sends a new Idempotency-Key.
	 *
	 * Called only once the charge has ended, on the order read again after it:
	 * moving on before the charge would give a call that overlaps it a different
	 * key. Takes the larger of the stored value and the attempt used, so that a
	 * value another call has moved on meanwhile does not move back.
	 *
	 * @param WC_Order $renewal_order WooCommerce renewal order.
	 * @param int      $attempt       Attempt the charge was sent with.
	 */
	private static function advance_charge_attempt( WC_Order $renewal_order, int $attempt ): void {
		$next = max( self::get_charge_attempt( $renewal_order ), $attempt ) + 1;
		$renewal_order->update_meta_data( self::ATTEMPT_META, (string) $next );
		$renewal_order->save();
	}

	/**
	 * Whether the card used to pay this order must be saved, so that a subscription
	 * can renew with it.
	 *
	 * True for an order of a registered customer that belongs to a subscription in any
	 * way (parent, switch, resubscribe, or a renewal the customer pays at checkout),
	 * unless the store requires manual renewals. Keep in step with
	 * cart_requires_saved_card(), which decides what the checkout tells the customer.
	 *
	 * @param WC_Order $order WooCommerce order being paid.
	 * @return bool
	 */
	public static function order_requires_saved_card( WC_Order $order ): bool {
		if ( ! function_exists( 'wcs_order_contains_subscription' ) || self::is_manual_renewal_required() ) {
			return false;
		}

		return $order->get_customer_id() > 0 && wcs_order_contains_subscription( $order, 'any' );
	}

	/**
	 * Whether the current cart will create or pay for a subscription that renews
	 * automatically, so the card entered at checkout will be saved.
	 *
	 * The cart-side counterpart of order_requires_saved_card(): a subscription product
	 * (new, switch or resubscribe) or a renewal in the cart.
	 *
	 * @return bool
	 */
	public static function cart_requires_saved_card(): bool {
		if ( ! class_exists( 'WC_Subscriptions_Cart' ) || self::is_manual_renewal_required() ) {
			return false;
		}

		// WC()->cart is null where no cart is loaded (block editor, REST, cron).
		// WooCommerce fires this action once the cart has been read from the session.
		if ( ! did_action( 'woocommerce_cart_loaded_from_session' ) ) {
			return false;
		}

		return WC_Subscriptions_Cart::cart_contains_subscription()
			|| ( function_exists( 'wcs_cart_contains_renewal' ) && false !== wcs_cart_contains_renewal() );
	}

	/**
	 * Text telling the customer that the card will be saved for renewals.
	 * Shared by Classic Checkout, Block Checkout and the order-pay page.
	 *
	 * @return string Translated notice.
	 */
	public static function get_save_card_notice(): string {
		return __( 'Your card will be saved to your account so that subscription renewals can be charged automatically.', 'payjp-for-wc' );
	}

	/**
	 * Add the same note to every subscription related to an order.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @param string   $note  Note text (already escaped).
	 */
	public static function add_note_to_subscriptions( WC_Order $order, string $note ): void {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		foreach ( wcs_get_subscriptions_for_order( $order->get_id(), array( 'order_type' => 'any' ) ) as $subscription ) {
			$subscription->add_order_note( $note );
		}
	}

	/**
	 * Whether WooCommerce Subscriptions is set to turn off automatic payments.
	 *
	 * @return bool
	 */
	private static function is_manual_renewal_required(): bool {
		return function_exists( 'wcs_is_manual_renewal_required' ) && wcs_is_manual_renewal_required();
	}

	/**
	 * Store the PAY.JP PaymentMethod ID on all subscriptions belonging to an order.
	 *
	 * Called through Payjp_Token_Manager::after_card_payment() so that the
	 * PM ID is available immediately for future renewals without an extra API call.
	 * A renewal order only gets here when the customer pays it at checkout (a failed
	 * or early renewal); the subscription then renews with the card just used, as
	 * WooCommerce Subscriptions expects after a failed renewal is paid.
	 *
	 * @param WC_Order             $order WooCommerce order that just completed payment.
	 * @param array<string, mixed> $flow  PAY.JP Payment Flow object.
	 */
	public static function store_payment_method_on_subscriptions( WC_Order $order, array $flow ): void {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) ) {
			return;
		}

		if ( 'payjp_card' !== $order->get_payment_method() ) {
			return;
		}

		// Guest orders cannot have a PAY.JP Customer ID, so renewal payments would fail.
		// WCS should prevent guest subscriptions, but guard explicitly for safety.
		if ( ! $order->get_customer_id() ) {
			return;
		}

		$pm_id = isset( $flow['payment_method_id'] ) && is_string( $flow['payment_method_id'] )
			? $flow['payment_method_id']
			: '';

		if ( ! $pm_id ) {
			return;
		}

		$subscriptions = wcs_get_subscriptions_for_order(
			$order->get_id(),
			array( 'order_type' => array( 'parent', 'switch', 'resubscribe', 'renewal' ) )
		);

		foreach ( $subscriptions as $subscription ) {
			self::store_card_on_subscription( $subscription, $pm_id, (int) $order->get_customer_id() );
		}
	}

	/**
	 * Record the card a subscription renews with.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 * @param string          $pm_id        PAY.JP PaymentMethod ID.
	 * @param int             $user_id      WordPress user ID of the customer the card belongs to.
	 */
	public static function store_card_on_subscription( WC_Subscription $subscription, string $pm_id, int $user_id ): void {
		$customer_id = Payjp_Token_Manager::get_customer_id( $user_id );

		$subscription->update_meta_data( '_payjp_payment_method_id', $pm_id );
		if ( $customer_id ) {
			$subscription->update_meta_data( '_payjp_customer_id', $customer_id );
		}
		$subscription->save();
	}

	/**
	 * Find a saved PAY.JP card by its WC token ID.
	 *
	 * The card must belong both to the current user, who selected it, and to the
	 * customer of the subscription, whose PAY.JP Customer is charged at renewal.
	 *
	 * @param string $raw_token_id WC payment token ID from the request; empty or 'new' matches no card.
	 * @param int    $customer_id  WordPress user ID of the subscription's customer.
	 * @return WC_Payment_Token|null
	 */
	public static function find_customer_card( string $raw_token_id, int $customer_id ): ?WC_Payment_Token {
		$token_id = absint( $raw_token_id );
		if ( ! $token_id || ! $customer_id || get_current_user_id() !== $customer_id ) {
			return null;
		}

		$token = WC_Payment_Tokens::get( $token_id );
		if ( ! $token
			|| (int) $token->get_user_id() !== $customer_id
			|| 'payjp_card' !== $token->get_gateway_id()
			|| '' === (string) $token->get_token()
		) {
			return null;
		}

		return $token;
	}

	/**
	 * Leave the subscription as it is when "Change payment" is submitted without a
	 * saved card that can be used.
	 *
	 * WooCommerce Subscriptions switches the payment method and adds the note "Payment
	 * method changed" before it calls the gateway. When the gateway then refuses (a new
	 * card, or a card that is not the customer's), a subscription paid in another way
	 * would stay on PAY.JP with a card the customer did not choose. The gateway shows
	 * the reason: see WC_Gateway_Payjp_Card::process_subscription_card_change() (#75).
	 *
	 * @param mixed  $update         Whether WooCommerce Subscriptions updates the payment method now.
	 * @param string $payment_method New gateway ID.
	 * @param mixed  $subscription   Subscription being changed.
	 * @return mixed
	 */
	public static function keep_payment_method_without_usable_card( $update, $payment_method, $subscription ) {
		// The filter also decides whether the form offers "all of my current
		// subscriptions"; only the submission, handled on wp_loaded, is meant here.
		if ( 'payjp_card' !== $payment_method || ! $subscription instanceof WC_Subscription || ! doing_action( 'wp_loaded' ) ) {
			return $update;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce Subscriptions verifies its nonce before applying the filter.
		$raw_token_id = isset( $_POST['wc-payjp_card-payment-token'] ) && is_string( $_POST['wc-payjp_card-payment-token'] )
			? sanitize_text_field( wp_unslash( $_POST['wc-payjp_card-payment-token'] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return self::find_customer_card( $raw_token_id, (int) $subscription->get_customer_id() ) ? $update : false;
	}

	/**
	 * Update the stored PAY.JP PaymentMethod ID when a subscription payment method changes.
	 *
	 * WCS fires this hook when the gateway of a subscription is set, including when it
	 * stays the same. The card already recorded is kept; a subscription that has none
	 * gets the customer's default card. On the "Change payment" page this runs before
	 * the gateway is called, which then records the card the customer selected (#75).
	 *
	 * @param WC_Subscription $subscription       Updated subscription.
	 * @param string          $new_payment_method New gateway ID.
	 */
	public static function on_payment_method_updated( WC_Subscription $subscription, string $new_payment_method ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( 'payjp_card' !== $subscription->get_payment_method() ) {
			return;
		}

		$pm_id = self::resolve_payment_method_id( $subscription );
		if ( ! $pm_id ) {
			return;
		}

		$subscription->update_meta_data( '_payjp_payment_method_id', $pm_id );
		$subscription->save();
	}

	/**
	 * Tell WooCommerce Subscriptions which subscription meta holds the card.
	 *
	 * WooCommerce Subscriptions replaces the card itself when the customer deletes it,
	 * chooses a new default card, or changes the card of all subscriptions at once. It
	 * finds the meta key here; without it, the customer was told that the subscription
	 * had been moved to another card while the meta kept the deleted one (#76).
	 *
	 * The value is the stored one, without the fallbacks of resolve_payment_method_id():
	 * WooCommerce Subscriptions compares it with the card being replaced, and writes it
	 * back when an administrator saves the subscription. Nothing is declared for a save
	 * that leaves the card alone: see is_edit_screen_save_without_card_change() (#84).
	 *
	 * @param mixed $payment_meta Payment meta by gateway ID, table and meta key.
	 * @param mixed $subscription Subscription the meta is read from.
	 * @return mixed
	 */
	public static function add_payment_meta( $payment_meta, $subscription ) {
		if ( ! is_array( $payment_meta ) || ! $subscription instanceof WC_Subscription ) {
			return $payment_meta;
		}

		if ( self::is_edit_screen_save_without_card_change( $subscription ) ) {
			return $payment_meta;
		}

		$payment_meta['payjp_card'] = array(
			'post_meta' => array(
				'_payjp_payment_method_id' => array(
					'value' => (string) $subscription->get_meta( '_payjp_payment_method_id' ),
					'label' => __( 'PAY.JP saved card (PaymentMethod ID)', 'payjp-for-wc' ),
				),
			),
		);

		return $payment_meta;
	}

	/**
	 * Output the card field of the subscription edit screen.
	 *
	 * The text field that WooCommerce Subscriptions outputs for a meta that is not disabled,
	 * plus the card it shows, so that the save can tell whether the administrator changed the
	 * field (#84).
	 *
	 * @param mixed $subscription Subscription being edited.
	 * @param mixed $field_id     Name and ID of the field.
	 * @param mixed $field_value  Recorded card, or null when there is none.
	 */
	public static function render_card_field( $subscription, $field_id, $field_value ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed
		printf(
			'<input type="text" class="short" name="%1$s" id="%1$s" value="%2$s" placeholder=""><input type="hidden" name="%3$s" value="%2$s">',
			esc_attr( (string) $field_id ),
			esc_attr( (string) $field_value ),
			esc_attr( self::SHOWN_CARD_FIELD )
		);
	}

	/**
	 * Whether the subscription edit screen is being saved without a change to the card.
	 *
	 * WooCommerce Subscriptions records the submitted card on every save, whatever the
	 * administrator changed. A screen that was opened before the customer replaced the card
	 * would put the old card back, or be refused when that card was deleted; a screen without
	 * the field (opened before the update to 1.0.4) would empty it. When no payment meta is
	 * declared, WooCommerce Subscriptions neither checks nor writes the card (#84).
	 *
	 * A switch from another gateway always declares the card: validate_payment_meta() must
	 * check it and the currency.
	 *
	 * @param WC_Subscription $subscription Subscription the meta is read from.
	 * @return bool
	 */
	private static function is_edit_screen_save_without_card_change( WC_Subscription $subscription ): bool {
		// WooCommerce Subscriptions saves the screen on the first action, and fires the second at the end of
		// that save. A status change in the same save comes before the second one; nothing in WooCommerce
		// Subscriptions reads the payment meta then.
		if (
			! doing_action( 'woocommerce_process_shop_order_meta' )
			|| did_action( 'woocommerce_process_shop_subscription_meta' )
			|| 'payjp_card' !== $subscription->get_payment_method()
		) {
			return false;
		}

		// The nonce WCS_Change_Payment_Method_Admin::save_meta() checks before it reads the card.
		$nonce = isset( $_POST['_wcsnonce'] ) && is_string( $_POST['_wcsnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wcsnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'wcs_change_payment_method_admin' ) ) {
			return false;
		}

		if ( ! isset( $_POST['_payment_method_meta']['payjp_card']['post_meta']['_payjp_payment_method_id'] ) ) {
			return true;
		}

		// Without the shown card, or with a value that is not text, the field counts as changed and is checked.
		if (
			! isset( $_POST[ self::SHOWN_CARD_FIELD ] )
			|| ! is_string( $_POST[ self::SHOWN_CARD_FIELD ] )
			|| ! is_string( $_POST['_payment_method_meta']['payjp_card']['post_meta']['_payjp_payment_method_id'] )
		) {
			return false;
		}

		$shown     = sanitize_text_field( wp_unslash( $_POST[ self::SHOWN_CARD_FIELD ] ) );
		$submitted = sanitize_text_field( wp_unslash( $_POST['_payment_method_meta']['payjp_card']['post_meta']['_payjp_payment_method_id'] ) );

		return $shown === $submitted;
	}

	/**
	 * Check the card that WooCommerce Subscriptions is about to record on a subscription.
	 *
	 * Runs when an administrator changes the card or switches to PAY.JP on the edit screen, for
	 * REST API requests, and for each subscription changed by "use for all of my current
	 * subscriptions". An exception has side effects: the edit screen skips the status change, and the REST API
	 * turns off automatic renewals. A request can also send the card without changing it. The
	 * recorded card is therefore accepted as it is, even one that is not among the customer's
	 * saved cards (it was not saved before 1.0.2).
	 *
	 * Nothing is sent to PAY.JP. The renewal checks the card there before it is charged:
	 * see Payjp_Token_Manager::ensure_payment_method_attached().
	 *
	 * @param mixed           $payment_meta Payment meta by table and meta key.
	 * @param WC_Subscription $subscription Subscription being changed. It still has its current gateway.
	 * @throws RuntimeException If the subscription cannot renew with the card.
	 */
	public static function validate_payment_meta( $payment_meta, WC_Subscription $subscription ): void {
		$pm_id = $payment_meta['post_meta']['_payjp_payment_method_id']['value'] ?? '';
		if ( ! is_string( $pm_id ) ) {
			throw new RuntimeException( esc_html__( 'The PAY.JP PaymentMethod ID must be a text value.', 'payjp-for-wc' ) );
		}

		$is_switch = 'payjp_card' !== $subscription->get_payment_method();
		if ( ! $is_switch && (string) $subscription->get_meta( '_payjp_payment_method_id' ) === $pm_id ) {
			return;
		}

		// Every renewal of such a subscription would fail: see handle_scheduled_payment().
		if ( $is_switch && ! Payjp_Settings::is_supported_currency( $subscription->get_currency() ) ) {
			throw new RuntimeException( esc_html__( 'PAY.JP supports only Japanese yen (JPY). Please choose another payment method.', 'payjp-for-wc' ) );
		}

		// Without a recorded card, the subscription renews with the customer's default card.
		if ( '' === $pm_id ) {
			return;
		}

		if ( ! self::is_saved_card( $pm_id, (int) $subscription->get_customer_id() ) ) {
			throw new RuntimeException( esc_html__( 'The PAY.JP PaymentMethod ID is not one of the saved cards of the customer of this subscription.', 'payjp-for-wc' ) );
		}
	}

	/**
	 * Leave subscriptions PAY.JP cannot renew out of "use for all of my current subscriptions".
	 *
	 * WooCommerce Subscriptions first tells the current gateway that the subscription was
	 * cancelled, and only then calls validate_payment_meta(). Refusing the currency there
	 * is too late: a gateway that ends its agreement on that hook, such as PayPal Standard,
	 * would no longer pay for a subscription that stays with it. Subscriptions that do not
	 * support cancellation are skipped before that.
	 *
	 * Only added once the customer has changed the card of a subscription, for the rest of
	 * that request: see WC_Gateway_Payjp_Card::process_subscription_card_change().
	 *
	 * @param mixed $supports     Whether the subscription's payment method supports the feature.
	 * @param mixed $feature      Feature.
	 * @param mixed $subscription Subscription.
	 * @return mixed
	 */
	public static function leave_out_unsupported_currency( $supports, $feature, $subscription ) {
		if ( 'subscription_cancellation' !== $feature || ! $subscription instanceof WC_Subscription || 'payjp_card' === $subscription->get_payment_method() ) {
			return $supports;
		}

		return Payjp_Settings::is_supported_currency( $subscription->get_currency() ) ? $supports : false;
	}

	/**
	 * Whether a PAY.JP PaymentMethod is one of a customer's saved cards.
	 *
	 * Unlike find_customer_card(), the current user can be somebody else, such as an
	 * administrator who edits the subscription.
	 *
	 * @param string $pm_id       PAY.JP PaymentMethod ID.
	 * @param int    $customer_id WordPress user ID.
	 * @return bool
	 */
	private static function is_saved_card( string $pm_id, int $customer_id ): bool {
		// WooCommerce reads a user ID of 0 as "any user".
		if ( ! $customer_id ) {
			return false;
		}

		// WC_Payment_Tokens::get_customer_tokens() stops at the "posts per page" setting.
		$tokens = WC_Payment_Tokens::get_tokens(
			array(
				'user_id'    => $customer_id,
				'gateway_id' => 'payjp_card',
				'limit'      => PHP_INT_MAX,
			)
		);

		foreach ( $tokens as $token ) {
			// WooCommerce also returns tokens that have no gateway.
			if ( 'payjp_card' === $token->get_gateway_id() && $token->get_token() === $pm_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolve the PAY.JP PaymentMethod ID for a subscription.
	 *
	 * Resolution order:
	 *   1. _payjp_payment_method_id meta stored by this plugin.
	 *   2. WC token ID stored by WooCommerce Subscriptions in _payment_method_token.
	 *   3. The user's default PAY.JP card token.
	 *
	 * @param WC_Subscription $subscription WooCommerce subscription.
	 * @return string PAY.JP PaymentMethod ID, or empty string if not found.
	 */
	private static function resolve_payment_method_id( WC_Subscription $subscription ): string {
		// 1. Direct meta stored after payment completion.
		$pm_id = (string) $subscription->get_meta( '_payjp_payment_method_id' );
		if ( $pm_id ) {
			return $pm_id;
		}

		// 2. WC token ID stored by WCS when the customer changes payment method.
		$token_id = (string) $subscription->get_meta( '_payment_method_token' );
		if ( $token_id ) {
			$token = WC_Payment_Tokens::get( absint( $token_id ) );
			if ( $token instanceof WC_Payment_Token_CC && 'payjp_card' === $token->get_gateway_id() ) {
				return $token->get_token();
			}
		}

		// 3. Fall back to the user's default PAY.JP card token.
		$user_id = (int) $subscription->get_customer_id();
		if ( ! $user_id ) {
			return '';
		}

		$default = WC_Payment_Tokens::get_customer_default_token( $user_id );
		if (
			$default instanceof WC_Payment_Token_CC &&
			'payjp_card' === $default->get_gateway_id() &&
			(int) $default->get_user_id() === $user_id
		) {
			return $default->get_token();
		}

		return '';
	}
}
