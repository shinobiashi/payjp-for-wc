<?php
/**
 * Shared settings manager for all PAY.JP payment gateways.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Utilities\OrderUtil;

if ( class_exists( 'Payjp_Settings' ) ) {
	return;
}

/**
 * Static accessors for shared PAY.JP settings stored in the `payjp_settings`
 * option. All gateways read from this single source of truth.
 *
 * Settings structure:
 * [
 *   'test_mode'       => bool,
 *   'test_public_key' => string,
 *   'test_secret_key' => string,
 *   'live_public_key' => string,
 *   'live_secret_key' => string,
 *   'webhook_secret'  => string,
 *   'enabled_methods' => string[], // e.g. ['card', 'paypay']
 *   'alert_email'     => string,
 * ]
 */
class Payjp_Settings {

	/**
	 * WordPress option key for all shared PAY.JP settings.
	 *
	 * @var string
	 */
	const OPTION_KEY = 'payjp_settings';

	/**
	 * The only currency PAY.JP can charge, in the form WooCommerce reports it.
	 *
	 * @var string
	 */
	const SUPPORTED_CURRENCY = 'JPY';

	/**
	 * Order statuses from which a PAY.JP payment is always allowed to complete
	 * the order, whatever the WooCommerce status filters return.
	 *
	 * Failed stays here because a flow that failed once can still succeed on a
	 * retry (#30).
	 *
	 * @var string[]
	 */
	const ALWAYS_PAYABLE_STATUSES = array( 'pending', 'failed', 'on-hold' );

	/**
	 * Cancellation refund state: no automatic refund is recorded for the flow.
	 *
	 * @var string
	 */
	const CANCEL_REFUND_NONE = 'none';

	/**
	 * Cancellation refund state: the flow was refunded automatically.
	 *
	 * @var string
	 */
	const CANCEL_REFUND_DONE = 'done';

	/**
	 * Cancellation refund state: a refund is recorded, but not for which flow.
	 *
	 * @var string
	 */
	const CANCEL_REFUND_UNKNOWN = 'unknown';

	/**
	 * Order meta key of a refund amount, followed by the Payment Flow ID, an
	 * underscore and the refund ID.
	 *
	 * @var string
	 */
	const FLOW_REFUND_META_PREFIX = '_payjp_flow_refund_';

	/**
	 * Order statuses from which a PAY.JP payment never completes the order, even
	 * when the WooCommerce status filters list them.
	 *
	 * WooCommerce lets payment_complete() move a cancelled order to processing,
	 * so these must be refused before it is called (#22). WooCommerce Blocks adds
	 * checkout-draft to both filters for every store; such an order has not been
	 * placed yet.
	 *
	 * @var string[]
	 */
	const NEVER_PAYABLE_STATUSES = array( 'cancelled', 'refunded', 'processing', 'completed', 'checkout-draft', 'trash' );

	/**
	 * Statuses of an order that is closed, or was never placed, without the wc-
	 * prefix. No payment was meant to be applied to such an order (#22, #23).
	 *
	 * @var string[]
	 */
	const CLOSED_STATUSES = array( 'cancelled', 'refunded', 'checkout-draft', 'trash' );

	/**
	 * Seconds to wait for another request to finish saving an order in posts storage.
	 *
	 * @var int
	 */
	const ORDER_SAVE_WAIT = 2;

	/**
	 * Default of woocommerce_valid_order_statuses_for_payment_complete, as
	 * WC_Order::payment_complete() passes it (OrderStatus::PAYMENT_COMPLETE_STATUSES).
	 *
	 * @var string[]
	 */
	const WC_PAYMENT_COMPLETE_STATUSES = array( 'on-hold', 'pending', 'failed', 'cancelled' );

	/**
	 * Whether PAY.JP can charge the given currency.
	 *
	 * An empty value is rejected: it means the currency is unknown, not that
	 * the check can be skipped.
	 *
	 * @param string $currency Currency code, e.g. the result of $order->get_currency().
	 */
	public static function is_supported_currency( string $currency ): bool {
		return self::SUPPORTED_CURRENCY === strtoupper( $currency );
	}

	/**
	 * Order statuses from which a PAY.JP payment may complete the order.
	 *
	 * Pending, failed and on-hold are always included. A status that the store
	 * adds is included too (#58) when it is in both WooCommerce status filters:
	 * woocommerce_valid_order_statuses_for_payment, which WC_Order::needs_payment()
	 * reads, and woocommerce_valid_order_statuses_for_payment_complete, without
	 * which WC_Order::payment_complete() leaves the order as it is. A status in
	 * only one of them is refused as before #58, so the late-webhook alert (#23)
	 * still reports a payment on such an order. A closed, paid or draft status
	 * is never included (see NEVER_PAYABLE_STATUSES).
	 *
	 * @param WC_Order $order Order the payment is for. Passed to the filters.
	 * @return string[] Statuses without the wc- prefix.
	 */
	public static function get_payable_statuses( WC_Order $order ): array {
		$payable = self::string_list(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied with the default and arguments of WC_Order::needs_payment().
			apply_filters( 'woocommerce_valid_order_statuses_for_payment', array( 'pending', 'failed' ), $order )
		);
		$completable = self::string_list(
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter, applied with the default and arguments of WC_Order::payment_complete().
			apply_filters( 'woocommerce_valid_order_statuses_for_payment_complete', self::WC_PAYMENT_COMPLETE_STATUSES, $order )
		);

		$statuses = array_unique( array_merge( self::ALWAYS_PAYABLE_STATUSES, array_intersect( $payable, $completable ) ) );

		return array_values( array_diff( $statuses, self::NEVER_PAYABLE_STATUSES ) );
	}

	/**
	 * Keep the strings of a filtered status list; anything that is not an array
	 * gives an empty list.
	 *
	 * @param mixed $value Value returned by a status filter.
	 * @return string[]
	 */
	private static function string_list( mixed $value ): array {
		return is_array( $value ) ? array_filter( $value, 'is_string' ) : array();
	}

	/**
	 * Whether a PAY.JP payment may complete the order in its current status.
	 *
	 * The paths that complete an order after the payment was made (the return
	 * URL, the payment_flow.succeeded webhook and subscription renewals) check
	 * this before payment_complete() (#22, #58). process_payment() checks it
	 * before it asks PAY.JP for a payment, so that an order these paths would
	 * refuse is not charged (#79).
	 *
	 * @param WC_Order $order Order the payment is for.
	 */
	public static function is_payable_status( WC_Order $order ): bool {
		return $order->has_status( self::get_payable_statuses( $order ) );
	}

	/**
	 * Whether the order is in a status the store added that is neither paid, closed nor
	 * payable, such as "shipped" (#110). A store can make payment_complete() move the
	 * order there, or move it there by hand, so the status does not tell whether, or
	 * how, the order was paid.
	 *
	 * @param WC_Order $order Order the payment is for.
	 */
	public static function is_in_store_status( WC_Order $order ): bool {
		return ! $order->has_status( self::CLOSED_STATUSES )
			&& ! self::is_payable_status( $order )
			&& ! $order->is_paid();
	}

	/**
	 * Whether the order is past awaiting payment and not closed: it is paid, or in a
	 * status the store added (see is_in_store_status()).
	 *
	 * It does not tell whether, or how, the order was paid.
	 *
	 * @param WC_Order $order Order the payment is for.
	 */
	public static function is_past_payment( WC_Order $order ): bool {
		return $order->is_paid()
			|| ( ! $order->has_status( self::CLOSED_STATUSES ) && ! self::is_payable_status( $order ) );
	}

	/**
	 * Whether this flow paid or authorized the order, and the order is neither closed
	 * nor set back to pending, failed or on-hold.
	 *
	 * An event that reports an earlier state of the flow must not change such an
	 * order. A status in both WooCommerce payment filters counts too: payment_complete()
	 * can move an order there (#58). Unlike is_completed_by_flow(), no paid date is asked
	 * for: an authorized order for downloads only has none (#110).
	 *
	 * @param WC_Order $order   Order the payment is for.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	public static function is_advanced_by_flow( WC_Order $order, string $flow_id ): bool {
		return '' !== $flow_id
			&& $flow_id === (string) $order->get_transaction_id()
			&& ! $order->has_status( array_merge( self::ALWAYS_PAYABLE_STATUSES, self::CLOSED_STATUSES ) );
	}

	/**
	 * Whether the store moved the order to a payment method other than PAY.JP after an
	 * authorization of this flow was recorded on it (#95).
	 *
	 * A late or repeated report of that authorization must not take the change back: the
	 * customer can be paying in the other way. The store is told when it completes the
	 * order, and cancelling the order voids the authorization.
	 *
	 * @param WC_Order $order   Order the payment is for.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	public static function is_changed_after_authorization( WC_Order $order, string $flow_id ): bool {
		return '' !== $flow_id
			&& $flow_id === (string) $order->get_transaction_id()
			&& ! in_array( $order->get_payment_method(), array( 'payjp_card', 'payjp_paypay' ), true );
	}

	/**
	 * Whether this Payment Flow already completed the order: the order is not
	 * pending, failed or on hold, has a paid date and has the flow as its
	 * transaction ID.
	 *
	 * Before a request to PAY.JP, call it only after is_payable_status(), which
	 * leaves the statuses a store adds to both payment filters. Called before it,
	 * a cancelled or processing order paid with this flow would match too, and
	 * skip the checks for those. After the request, on the order read again with
	 * reload_order(), the return URL and the poller call it first: an order this
	 * flow completed meanwhile must be kept, not released (#56).
	 *
	 * A store can make payment_complete() move the order to a status it adds to
	 * both payment filters. is_paid() does not count that status, so the other
	 * path for the same flow would complete the order a second time, re-applying
	 * the status after payment and firing woocommerce_payment_complete again (#58).
	 *
	 * Pending, failed and on-hold orders are never matched, so stores without
	 * such a status keep their behaviour: an authorised order also has the flow
	 * as its transaction ID and a paid date (set when it moved to processing),
	 * and the capture's webhook must still complete it. An authorised order moved
	 * by hand to a status the store adds is matched, so a capture made in the
	 * PAY.JP dashboard does not complete it.
	 *
	 * @param WC_Order $order   Order the payment is for.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	public static function is_completed_by_flow( WC_Order $order, string $flow_id ): bool {
		return '' !== $flow_id
			&& $flow_id === $order->get_transaction_id()
			&& null !== $order->get_date_paid()
			&& ! $order->has_status( self::ALWAYS_PAYABLE_STATUSES );
	}

	/**
	 * Whether the order holds a payment, so that another one must not be taken for it.
	 *
	 * True for an order that its own transaction completed (see is_completed_by_flow()),
	 * unless cancelling the order refunded that transaction: a store can reopen such an
	 * order, and it must be payable again (#77). The transaction can be another gateway's.
	 * An order paid without a transaction ID, as by bank transfer, is not recognised.
	 * With only the refund flag of 1.0.3 and earlier, which names no flow, the payment
	 * counts as held: refusing a payment is safer than taking a second one.
	 *
	 * It does not tell which payment completed the order. To see whether a given flow
	 * did, use is_completed_by_flow() (#79).
	 *
	 * @param WC_Order $order Order a payment is asked for.
	 */
	public static function is_already_paid( WC_Order $order ): bool {
		$transaction_id = (string) $order->get_transaction_id();

		return self::is_completed_by_flow( $order, $transaction_id )
			&& self::CANCEL_REFUND_DONE !== self::get_cancel_refund_state( $order, $transaction_id );
	}

	/**
	 * Whether cancelling the order already refunded this Payment Flow automatically.
	 *
	 * The order keeps one `_payjp_cancel_refund_processed_{flow ID}` for each flow
	 * refunded that way. An order can be paid again with a new flow after it was
	 * cancelled and refunded, and that payment must be refunded too (#77). Up to
	 * 1.0.3 there was one `_payjp_cancel_refund_processed` for the whole order,
	 * which does not say which flow was refunded; the caller must not treat it as
	 * either answer.
	 *
	 * @param WC_Order $order   Order the payment is for.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 * @return string One of the CANCEL_REFUND_* constants.
	 */
	public static function get_cancel_refund_state( WC_Order $order, string $flow_id ): string {
		if ( '1' === (string) $order->get_meta( '_payjp_cancel_refund_processed_' . $flow_id ) ) {
			return self::CANCEL_REFUND_DONE;
		}

		return '1' === (string) $order->get_meta( '_payjp_cancel_refund_processed' )
			? self::CANCEL_REFUND_UNKNOWN
			: self::CANCEL_REFUND_NONE;
	}

	/**
	 * Record a refund of a Payment Flow on the order, without saving the order.
	 *
	 * PAY.JP leaves a refunded flow at 'succeeded', and neither the flow nor the
	 * refund list tells whether it was refunded, so the order keeps the amounts (#89).
	 * Each refund has a meta of its own instead of adding to a total: a refund can be
	 * reported twice, and two refunds at the same time would overwrite a total.
	 *
	 * @param WC_Order $order     Order the payment is for.
	 * @param string   $flow_id   PAY.JP Payment Flow ID.
	 * @param string   $refund_id PAY.JP refund ID.
	 * @param int      $amount    Refunded amount in JPY.
	 */
	public static function record_flow_refund( WC_Order $order, string $flow_id, string $refund_id, int $amount ): void {
		$order->update_meta_data( self::FLOW_REFUND_META_PREFIX . $flow_id . '_' . $refund_id, (string) $amount );
	}

	/**
	 * Whether this Payment Flow was refunded in full, so that it must not complete
	 * the order (#89).
	 *
	 * The recorded refunds are compared with the amount of the flow, not with the
	 * order total, which can change after the payment. A partial refund does not count.
	 * When a refund is recorded but the flow has no readable amount, the answer is
	 * yes: an order left unpaid can be corrected, goods sent without a payment cannot.
	 *
	 * Refunds made before the amounts were recorded are only known when cancelling
	 * the order made them (see get_cancel_refund_state()).
	 *
	 * @param WC_Order             $order   Order the payment is for.
	 * @param string               $flow_id PAY.JP Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object, from the API or a webhook.
	 */
	public static function is_flow_fully_refunded( WC_Order $order, string $flow_id, array $flow ): bool {
		if ( '' === $flow_id ) {
			return false;
		}

		if ( self::CANCEL_REFUND_DONE === self::get_cancel_refund_state( $order, $flow_id ) ) {
			return true;
		}

		// By key: two requests recording the same refund can each add a row.
		$prefix  = self::FLOW_REFUND_META_PREFIX . $flow_id . '_';
		$refunds = array();
		foreach ( $order->get_meta_data() as $meta ) {
			if ( str_starts_with( (string) $meta->key, $prefix ) && is_numeric( $meta->value ) ) {
				$refunds[ $meta->key ] = (int) $meta->value;
			}
		}

		$refunded = array_sum( $refunds );
		if ( $refunded <= 0 ) {
			return false;
		}

		foreach ( array( 'amount_received', 'amount' ) as $key ) {
			if ( isset( $flow[ $key ] ) && is_numeric( $flow[ $key ] ) && (int) $flow[ $key ] > 0 ) {
				return $refunded >= (int) $flow[ $key ];
			}
		}

		return true;
	}

	/**
	 * Read the order again as it is stored now, past the copies this request holds.
	 *
	 * Call it after a PAY.JP request and before completing the order with its
	 * result (#56). Another request can change the order while PAY.JP is asked,
	 * as when an administrator cancels it, and wc_get_order() alone does not show
	 * that change: with HPOS it returns the copy in WooCommerce's order cache for
	 * this request, and with posts storage the post and its meta come from the
	 * object cache. Those copies are dropped here, as WooCommerce drops them when
	 * it saves an order, and the meta is read from the database.
	 *
	 * Nothing is locked: a change saved after this read is not seen.
	 *
	 * @param WC_Order $order Order the PAY.JP request was made for.
	 * @return WC_Order|null The stored order, or null when it can no longer be read.
	 */
	public static function reload_order( WC_Order $order ): ?WC_Order {
		$order_id = $order->get_id();

		clean_post_cache( $order_id );

		if ( class_exists( OrderUtil::class ) ) {
			if ( OrderUtil::orders_cache_usage_is_enabled() && class_exists( OrderCache::class ) ) {
				wc_get_container()->get( OrderCache::class )->remove( $order_id );
			}

			// HPOS data caching, an opt-in feature, keeps the order data in a cache
			// group of its own. Only the HPOS data store has it; it clears it, and
			// does nothing while the feature is off.
			if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
				$data_store = $order->get_data_store();
				if ( method_exists( $data_store->get_current_class_name(), 'clear_cached_data' ) ) {
					call_user_func( array( $data_store, 'clear_cached_data' ), array( $order_id ) );
				}
			}
		}

		$stored = wc_get_order( $order_id );
		if ( ! $stored instanceof WC_Order ) {
			return null;
		}

		$stored->read_meta_data( true );

		return $stored;
	}

	/**
	 * Read an order again after a wait when another request may be completing it with
	 * this flow right now.
	 *
	 * Posts storage writes the status first and the transaction ID after the save_post
	 * hooks. In between, the order looks as if it had moved on without a transaction, or
	 * with the earlier one when it was reopened (#94, #112). HPOS writes both at once, so
	 * it needs no wait.
	 *
	 * Call it for an order past payment, as reload_order() returned it. A save that takes
	 * longer than ORDER_SAVE_WAIT is still not seen: do not refund on the result.
	 *
	 * @param WC_Order $order   Order as stored a moment ago.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 * @return WC_Order|null The order to go on with, or null when it can no longer be read.
	 */
	public static function wait_for_transaction( WC_Order $order, string $flow_id ): ?WC_Order {
		if ( $flow_id === (string) $order->get_transaction_id() || OrderUtil::custom_orders_table_usage_is_enabled() ) {
			return $order;
		}

		sleep( self::ORDER_SAVE_WAIT );
		return self::reload_order( $order );
	}

	/**
	 * Get a single setting value.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Value returned when the key is absent.
	 * @return mixed
	 */
	public static function get( string $key, mixed $fallback = '' ): mixed {
		return self::get_all()[ $key ] ?? $fallback;
	}

	/**
	 * In-memory cache: avoids repeated get_option() calls within the same request.
	 * Invalidated by flush_cache() whenever the option is updated.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Get all settings as an associative array.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_all(): array {
		if ( null === self::$cache ) {
			$settings    = get_option( self::OPTION_KEY, array() );
			self::$cache = is_array( $settings ) ? $settings : array();
		}
		return self::$cache;
	}

	/**
	 * Invalidate the in-memory settings cache.
	 * Must be called after any update_option( self::OPTION_KEY, ... ) to ensure
	 * subsequent reads within the same request see the updated values.
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}

	/**
	 * Whether test mode is currently active.
	 */
	public static function is_test_mode(): bool {
		return (bool) self::get( 'test_mode', true );
	}

	/**
	 * Get the active public key (test or live), selected by mode.
	 */
	public static function get_public_key(): string {
		return self::is_test_mode()
			? (string) self::get( 'test_public_key' )
			: (string) self::get( 'live_public_key' );
	}

	/**
	 * Get the active secret key (test or live), selected by mode.
	 */
	public static function get_secret_key(): string {
		return self::is_test_mode()
			? (string) self::get( 'test_secret_key' )
			: (string) self::get( 'live_secret_key' );
	}

	/**
	 * Get the secret key for the environment a Payment Flow was created in.
	 *
	 * @param string $livemode Value of the order's _payjp_flow_livemode meta: '1' for live, '0' for
	 *                         test. Orders from before that meta get the currently active key.
	 * @return string Empty when the key is not configured.
	 */
	public static function get_secret_key_by_livemode( string $livemode ): string {
		if ( '1' === $livemode ) {
			return (string) self::get( 'live_secret_key' );
		}

		if ( '0' === $livemode ) {
			return (string) self::get( 'test_secret_key' );
		}

		return self::get_secret_key();
	}

	/**
	 * Get the list of enabled payment method slugs.
	 *
	 * @return string[] e.g. ['card', 'paypay']
	 */
	public static function get_enabled_methods(): array {
		$settings = self::get_all();

		if ( array_key_exists( 'enabled_methods', $settings ) ) {
			return is_array( $settings['enabled_methods'] ) ? $settings['enabled_methods'] : array();
		}

		// When enabled_methods has never been saved, derive from the individual gateway
		// options so that an upgrade from a pre-unified-settings version preserves
		// which gateways were already enabled. On a genuine fresh install (no gateway
		// options exist yet) return [] — payment methods are opt-in, not opt-out.
		$derived         = array();
		$gateway_methods = array(
			'woocommerce_payjp_card_settings'   => 'card',
			'woocommerce_payjp_paypay_settings' => 'paypay',
		);
		foreach ( $gateway_methods as $option_key => $method ) {
			$gateway_settings = get_option( $option_key, null );
			if ( is_array( $gateway_settings ) && 'yes' === ( $gateway_settings['enabled'] ?? 'no' ) ) {
				$derived[] = $method;
			}
		}
		return $derived;
	}

	/**
	 * Whether a given payment method slug is enabled.
	 *
	 * @param string $method 'card' or 'paypay'.
	 */
	public static function is_method_enabled( string $method ): bool {
		return in_array( $method, self::get_enabled_methods(), true );
	}

	/**
	 * Get the Webhook verification token.
	 */
	public static function get_webhook_secret(): string {
		return (string) self::get( 'webhook_secret' );
	}

	/**
	 * Get the alert notification email address.
	 * Falls back to the site administrator email when unset or invalid.
	 */
	public static function get_alert_email(): string {
		$email = (string) self::get( 'alert_email' );
		if ( $email && is_email( $email ) ) {
			return $email;
		}
		return (string) get_option( 'admin_email' );
	}
}
