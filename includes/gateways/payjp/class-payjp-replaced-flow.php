<?php
/**
 * Payment Flows that an order no longer uses.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;
use Automattic\WooCommerce\Utilities\OrderUtil;

if ( class_exists( 'Payjp_Replaced_Flow' ) ) {
	return;
}

/**
 * Records, cancels and refunds the Payment Flows an order was started with before
 * the customer started over or chose another payment method (#78).
 *
 * Starting a payment creates a new flow, and the order keeps only that one in
 * _payjp_payment_flow_id. The customer can still finish the earlier flow, for
 * example on a PayPay screen left open. So the earlier flow is recorded on the
 * order and cancelled at PAY.JP. Cancelling can fail (PAY.JP refuses it while the
 * payment is 'processing' and once it succeeded), and it never stops the new
 * payment. An earlier flow that succeeds after all is refunded in full.
 *
 * A flow that already completed the order is left alone: the store received that
 * payment and decides about it, also when the order is paid again. When it cannot be
 * told whether it did, the store is asked instead of refunding (#114).
 */
class Payjp_Replaced_Flow {

	/**
	 * Order meta key with the ID of a replaced flow. One row for each flow.
	 *
	 * @var string
	 */
	const META_KEY = '_payjp_replaced_flow_id';

	/**
	 * Prefix of the order meta key set once the refund of a replaced flow, made or
	 * failed, was reported. The flow ID follows.
	 *
	 * @var string
	 */
	const REPORTED_META_PREFIX = '_payjp_replaced_flow_reported_';

	/**
	 * Prefix of the order meta key set once the store was asked to look after a flow on
	 * the PAY.JP dashboard. Apart from the one above: an authorization reported this
	 * way can be captured later, and that payment must still be refunded.
	 *
	 * @var string
	 */
	const ALERTED_META_PREFIX = '_payjp_replaced_flow_alerted_';

	/**
	 * Prefix of the order meta key set once the store was told that the authorization
	 * the order moved on with was cancelled. Apart from the one above: it can be
	 * cancelled after the store was asked to look after it, and the goods must not be
	 * shipped then (#114).
	 *
	 * @var string
	 */
	const VOIDED_META_PREFIX = '_payjp_replaced_flow_voided_';

	/**
	 * Seconds to wait for PAY.JP to cancel a flow. The customer waits too, and can have
	 * switched to another gateway because PAY.JP does not answer.
	 *
	 * @var int
	 */
	const CANCEL_TIMEOUT = 10;

	/**
	 * Flows to cancel once their order is saved, by order object.
	 *
	 * @var WeakMap<WC_Order, array{flow_id: string, livemode: string}>|null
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
		add_action( 'woocommerce_after_order_object_save', array( self::class, 'cancel_after_save' ) );
		add_filter( 'wc_subscriptions_object_data', array( self::class, 'leave_out_of_copies' ) );
	}

	/**
	 * Keep the flows of an order out of the subscriptions and renewal orders that
	 * WooCommerce Subscriptions makes from it.
	 *
	 * With the flow ID of the parent order, a renewal would be completed by an event
	 * for that flow, and cancelling the renewal would refund the parent order.
	 *
	 * @param mixed $data Data to copy, by meta key (typed loosely: hook argument).
	 * @return mixed
	 */
	public static function leave_out_of_copies( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		return array_filter(
			$data,
			static fn( $key ): bool => ! in_array( $key, array( '_payjp_payment_flow_id', '_payjp_client_secret', self::META_KEY ), true )
				&& ! str_starts_with( (string) $key, self::REPORTED_META_PREFIX )
				&& ! str_starts_with( (string) $key, self::ALERTED_META_PREFIX )
				&& ! str_starts_with( (string) $key, self::VOIDED_META_PREFIX )
				&& ! str_starts_with( (string) $key, Payjp_Flow_Amount::HELD_META_PREFIX ),
			ARRAY_FILTER_USE_KEY
		);
	}

	/**
	 * Get the ID of the order's current flow, unless it was copied from another order.
	 *
	 * Use it wherever the flow is charged, captured, cancelled or refunded for the
	 * order, or completes it. With a copied ID, that would reach the payment of the
	 * parent order (#104).
	 *
	 * @param WC_Order $order Order.
	 * @return string Empty when the order has no flow of its own.
	 */
	public static function get_own_flow_id( WC_Order $order ): string {
		$flow_id = (string) $order->get_meta( '_payjp_payment_flow_id' );

		return '' !== $flow_id && self::is_copied( $order, $flow_id ) ? '' : $flow_id;
	}

	/**
	 * Whether WooCommerce Subscriptions copied the flow ID to the order (#104).
	 *
	 * Until 1.0.5 a renewal order could get the flow ID of the parent order, by way of
	 * the subscription (see leave_out_of_copies()). The subscription still has it, and
	 * nothing else writes a flow ID there, so the same ID on both is a copy. When the
	 * subscription is gone, a flow that paid another order is one too.
	 *
	 * A flow that completed this order and no older one counts as its own, whoever
	 * started it: the payment was applied here, and is refunded from here. Up to 1.0.5
	 * the return URL could also complete a renewal with the flow that paid the parent.
	 * That parent can itself be made by resubscribing, so only an older order counts
	 * then: a copy always goes to an order made later (#107). For an order that the flow
	 * did not complete, a newer one counts too: the payment was applied there.
	 *
	 * A subscription is an order object too, and its ID can reach the return URL. It has
	 * no flow of its own, and WooCommerce Subscriptions would pass the payment on to
	 * the renewal.
	 *
	 * @param WC_Order $order   Order that has the flow ID.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	public static function is_copied( WC_Order $order, string $flow_id ): bool {
		if ( $order instanceof WC_Subscription ) {
			return true;
		}

		if ( ! self::is_made_from_subscription( $order ) ) {
			return false;
		}

		$is_applied = $flow_id === (string) $order->get_transaction_id();

		return self::belongs_to_another_order( $order, $flow_id, $is_applied )
			|| ( ! $is_applied && null !== self::find_subscription_with_flow( $order, $flow_id ) );
	}

	/**
	 * Find the parent order that a copied flow ID came from.
	 *
	 * @param WC_Order $order   Order with the copied flow ID.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 * @return WC_Order|null
	 */
	public static function get_source_order( WC_Order $order, string $flow_id ): ?WC_Order {
		$subscription = self::find_subscription_with_flow( $order, $flow_id );
		$parent       = null === $subscription ? false : $subscription->get_parent();

		return $parent instanceof WC_Order ? $parent : null;
	}

	/**
	 * Record the order's current flow as replaced, without saving the order.
	 *
	 * Call it before the new flow ID is written to the order (or the old one is
	 * deleted), so that both are saved together, and pass the result to cancel()
	 * after the order is saved.
	 *
	 * @param WC_Order $order       Order a new payment is started for.
	 * @param string   $new_flow_id Flow ID that takes the place of the current one; empty for none.
	 * @return array{flow_id: string, livemode: string}|null The replaced flow, or null when there is none to deal with.
	 */
	public static function record( WC_Order $order, string $new_flow_id = '' ): ?array {
		$flow_id = (string) $order->get_meta( '_payjp_payment_flow_id' );
		if ( '' === $flow_id || $flow_id === $new_flow_id ) {
			return null;
		}

		// The flow took a payment for this order, or its authorization moved the order
		// to processing. An order set back to awaiting payment keeps its paid date.
		if ( $flow_id === (string) $order->get_transaction_id() && null !== $order->get_date_paid() ) {
			return null;
		}

		if ( null !== self::find_subscription_with_flow( $order, $flow_id ) || self::belongs_to_another_order( $order, $flow_id ) ) {
			return null;
		}

		if ( ! self::is_recorded( $order, $flow_id ) ) {
			$order->add_meta_data( self::META_KEY, $flow_id );
		}

		return array(
			'flow_id'  => $flow_id,
			'livemode' => (string) $order->get_meta( '_payjp_flow_livemode' ),
		);
	}

	/**
	 * Record the order's current flow as replaced, and cancel it once this order
	 * object is saved. For woocommerce_before_order_object_save, where a request to
	 * PAY.JP would hold up the save.
	 *
	 * @param WC_Order $order Order being saved.
	 */
	public static function record_and_cancel_after_save( WC_Order $order ): void {
		$replaced = self::record( $order );
		if ( null === $replaced ) {
			return;
		}

		self::$after_save         ??= new WeakMap();
		self::$after_save[ $order ] = $replaced;
	}

	/**
	 * Cancel the flow that record_and_cancel_after_save() kept for this order object.
	 *
	 * @param mixed $order Order that was saved (typed loosely: hook argument).
	 */
	public static function cancel_after_save( $order ): void {
		if ( ! $order instanceof WC_Order || null === self::$after_save || ! isset( self::$after_save[ $order ] ) ) {
			return;
		}

		$replaced = self::$after_save[ $order ];
		unset( self::$after_save[ $order ] );
		self::cancel( $order, $replaced );
	}

	/**
	 * Cancel a replaced flow at PAY.JP. Never throws: the new payment goes on.
	 *
	 * The order is read again first. The earlier flow can have been authorized, and have
	 * moved the order to processing, since the copy given to record() was loaded. PAY.JP
	 * would still cancel it, and the store would ship an order it cannot capture.
	 *
	 * @param WC_Order                                      $order    Order, already saved.
	 * @param array{flow_id: string, livemode: string}|null $replaced Result of record().
	 */
	public static function cancel( WC_Order $order, ?array $replaced ): void {
		if ( null === $replaced ) {
			return;
		}

		$order = Payjp_Settings::reload_order( $order ) ?? $order;
		if ( self::pays_order( $order, $replaced['flow_id'] ) ) {
			self::report_detached_payment( $order, $replaced['flow_id'] );
			return;
		}

		$key = Payjp_Settings::get_secret_key_by_livemode( $replaced['livemode'] );
		if ( '' === $key ) {
			self::logger()->log_error( 'Replaced flow not cancelled: secret key unavailable (flow_id=' . $replaced['flow_id'] . ')', $order->get_id(), null );
			return;
		}

		$api = null !== self::$api_factory
			? ( self::$api_factory )( $key )
			: new Payjp_API( $key, self::logger() );

		self::release( $order, $replaced['flow_id'], $api );
	}

	/**
	 * Cancel a flow just created for an order that can no longer take it.
	 *
	 * It is recorded on the order like a replaced one, so that it is refunded if it
	 * took a payment after all. The order keeps the flow it has.
	 *
	 * @param WC_Order $order   Order the flow was created for.
	 * @param string   $flow_id ID of the new flow, created in the current environment.
	 */
	public static function discard( WC_Order $order, string $flow_id ): void {
		$stored = Payjp_Settings::reload_order( $order );
		if ( null !== $stored ) {
			$stored->add_meta_data( self::META_KEY, $flow_id );
			$stored->save();
		}

		self::cancel(
			$stored ?? $order,
			array(
				'flow_id'  => $flow_id,
				'livemode' => Payjp_Settings::is_test_mode() ? '0' : '1',
			)
		);
	}

	/**
	 * Find the order a flow was replaced on.
	 *
	 * Kept apart from the lookup by the current flow: an order found here must not
	 * be completed or failed by the flow.
	 *
	 * @param string $flow_id PAY.JP Payment Flow ID.
	 * @return WC_Order|null
	 */
	public static function find_order( string $flow_id ): ?WC_Order {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $flow_id,       // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		return ! empty( $orders ) && $orders[0] instanceof WC_Order ? $orders[0] : null;
	}

	/**
	 * Whether the order was started with the flow, and has another flow or none now.
	 *
	 * The transaction ID says nothing about that: it can still name the earlier flow.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	public static function has_moved_on( WC_Order $order, string $flow_id ): bool {
		return self::is_recorded( $order, $flow_id )
			&& (string) $order->get_meta( '_payjp_payment_flow_id' ) !== $flow_id;
	}

	/**
	 * Deal with a payment or an authorization of a flow the order no longer uses.
	 *
	 * Called by the webhook, and by the return URL and the poller when the order
	 * changed to another flow while PAY.JP was asked. A payment is refunded, an
	 * authorization is cancelled. The order keeps its status.
	 *
	 * @param WC_Order             $order   Order.
	 * @param string               $flow_id PAY.JP Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object, from the API or a webhook.
	 * @param Payjp_API|null       $api     API client for the flow's environment, or null when its key is unknown.
	 * @return bool False when nothing could be done now and it should be tried again.
	 */
	public static function settle( WC_Order $order, string $flow_id, array $flow, ?Payjp_API $api ): bool {
		$status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';

		if ( 'succeeded' === $status ) {
			return self::refund( $order, $flow_id, $flow, $api );
		}

		if ( 'requires_capture' !== $status || ! self::is_replaced( $order, $flow_id ) ) {
			return true;
		}

		if ( null === $api ) {
			// Tried again in case the key comes back, but the store has to hear of it now:
			// the deliveries end, and the funds stay reserved.
			self::report_authorization( $order, $flow_id, new RuntimeException( __( 'The PAY.JP secret key for this payment is not available.', 'payjp-for-wc' ) ) );
			return false;
		}

		return self::release( $order, $flow_id, $api, true );
	}

	/**
	 * Check an order that an authorization just moved on, and tell the store when the
	 * authorization was cancelled at that moment (#114).
	 *
	 * The customer can start over between the last look at the order and its save. The
	 * flow is then cancelled as replaced, and the order waits for a capture that cannot
	 * be made. release() looks at the order after it cancelled the flow, but misses one
	 * that is saved later; this finds that one. Having another flow is not enough: when
	 * the order was saved first, cancel() kept the authorization.
	 *
	 * Choosing another payment method also clears the transaction ID. When that is saved
	 * between the two saves of the caller (the transaction ID, then the status), the
	 * order has moved on and names no payment, so an empty one counts here as well.
	 *
	 * The flow is also cancelled when the order total changes (#74). The order keeps the
	 * flow ID then, and has no client secret any more.
	 *
	 * Call it after the order was saved, wherever an authorization moves an order.
	 *
	 * @param WC_Order       $order   Order, moved on by the flow.
	 * @param string         $flow_id PAY.JP Payment Flow ID.
	 * @param Payjp_API|null $api     API client for the flow's environment, or null when its key is unknown.
	 * @return bool False when the order or the flow could not be read and it should be tried again.
	 */
	public static function check_applied_authorization( WC_Order $order, string $flow_id, ?Payjp_API $api ): bool {
		$stored = Payjp_Settings::reload_order( $order );
		if ( null === $stored ) {
			self::logger()->log_error( 'Authorized order could not be read again (flow_id=' . $flow_id . ')', $order->get_id(), null );
			return false;
		}

		if ( ( ! self::has_moved_on( $stored, $flow_id ) && '' !== (string) $stored->get_meta( '_payjp_client_secret' ) )
			|| ! self::is_moved_by_authorization( $stored, $flow_id )
			|| self::is_marked( $stored, self::VOIDED_META_PREFIX, $flow_id )
		) {
			return true;
		}

		if ( null === $api ) {
			self::logger()->log_error( 'Authorization of a replaced flow not checked: no API client (flow_id=' . $flow_id . ')', $order->get_id(), null );
			return false;
		}

		try {
			$flow = $api->get( '/payment_flows/' . rawurlencode( $flow_id ), $order->get_id(), self::CANCEL_TIMEOUT );
		} catch ( RuntimeException $e ) {
			self::logger()->log_error( 'Authorization of a replaced flow not checked (flow_id=' . $flow_id . ')', $order->get_id(), $e );
			return false;
		}

		// Payjp_API gives an empty array for an answer without a JSON object.
		if ( ! isset( $flow['status'] ) || ! is_string( $flow['status'] ) || '' === $flow['status'] ) {
			self::logger()->log_error( 'Authorization of a replaced flow not checked: no status in the answer (flow_id=' . $flow_id . ')', $order->get_id(), null );
			return false;
		}

		if ( 'canceled' !== $flow['status'] ) {
			return true;
		}

		// The request that cancelled the flow can have reported it meanwhile, and the
		// store can have closed the order.
		$stored = Payjp_Settings::reload_order( $stored ) ?? $stored;
		if ( self::is_moved_by_authorization( $stored, $flow_id ) ) {
			self::report_voided_authorization( $stored, $flow_id );
		}

		return true;
	}

	/**
	 * Tell the store when a flow that was just cancelled is the authorization its order
	 * stands on. The customer can have finished between the last look at the flow and the
	 * cancellation.
	 *
	 * For Payjp_Flow_Amount, which cancels the flow an order still uses (#74).
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID, cancelled.
	 * @return bool Whether the order stands on it.
	 */
	public static function report_if_voided( WC_Order $order, string $flow_id ): bool {
		$stored = Payjp_Settings::reload_order( $order ) ?? $order;
		if ( ! self::stands_on( $stored, $flow_id ) ) {
			return false;
		}

		self::report_voided_authorization( $stored, $flow_id );
		return true;
	}

	/**
	 * Override the API factory used by cancel().
	 *
	 * @internal Unit tests only.
	 *
	 * @param callable|null $factory Receives the secret key, returns a Payjp_API.
	 */
	public static function set_api_factory( ?callable $factory ): void {
		self::$api_factory = $factory;
	}

	/**
	 * Whether WooCommerce Subscriptions made the order from a subscription.
	 *
	 * Read from the order, so that it is also known without the subscription, or while
	 * WooCommerce Subscriptions is not active.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function is_made_from_subscription( WC_Order $order ): bool {
		return '' !== (string) $order->get_meta( '_subscription_renewal' )
			|| '' !== (string) $order->get_meta( '_subscription_resubscribe' );
	}

	/**
	 * Find a subscription the order was made from that has the same flow ID.
	 *
	 * @param WC_Order $order   Order that has the flow ID.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 * @return WC_Subscription|null
	 */
	private static function find_subscription_with_flow( WC_Order $order, string $flow_id ): ?WC_Subscription {
		if ( ! function_exists( 'wcs_get_subscriptions_for_order' ) || ! self::is_made_from_subscription( $order ) ) {
			return null;
		}

		foreach ( wcs_get_subscriptions_for_order( $order, array( 'order_type' => array( 'renewal', 'resubscribe' ) ) ) as $subscription ) {
			if ( $flow_id === (string) $subscription->get_meta( '_payjp_payment_flow_id' ) ) {
				return $subscription;
			}
		}

		return null;
	}

	/**
	 * Whether the flow paid another order, or was replaced on another order.
	 *
	 * WooCommerce Subscriptions copies the meta of an order to its subscription, and
	 * from there to each renewal order. Until 1.0.5 that included the flow ID, when a
	 * checkout was submitted again or a subscription was made from a paid order over
	 * the REST API (see leave_out_of_copies()). Treating the flow in such a renewal as
	 * replaced would refund the payment of the parent order.
	 *
	 * Age is told by the order ID, as the date of an order can be edited. Without the
	 * sort order, the lookup would return the newest order, which can hide an older one.
	 *
	 * @param WC_Order $order      Order that has the flow ID.
	 * @param string   $flow_id    PAY.JP Payment Flow ID.
	 * @param bool     $older_only Whether to look only at orders made before this one.
	 */
	private static function belongs_to_another_order( WC_Order $order, string $flow_id, bool $older_only = false ): bool {
		$lookups = array(
			array( 'transaction_id' => $flow_id ),
			array(
				'meta_key'   => self::META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $flow_id,       // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			),
		);

		foreach ( $lookups as $lookup ) {
			$ids = wc_get_orders(
				$lookup + array(
					'limit'   => 1,
					'orderby' => 'ID',
					'order'   => 'ASC',
					'return'  => 'ids',
					'exclude' => array( $order->get_id() ),
				)
			);
			if ( ! empty( $ids ) && ( ! $older_only || $ids[0] < $order->get_id() ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the flow is recorded as replaced on the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function is_recorded( WC_Order $order, string $flow_id ): bool {
		foreach ( $order->get_meta_data() as $meta ) {
			if ( self::META_KEY === $meta->key && $flow_id === $meta->value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the flow was replaced and does not pay the order.
	 *
	 * The return URL or the webhook can complete the order with the flow at the same
	 * moment as the customer starts over. The payment then belongs to the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function is_replaced( WC_Order $order, string $flow_id ): bool {
		return self::has_moved_on( $order, $flow_id ) && ! self::pays_order( $order, $flow_id );
	}

	/**
	 * Whether the order moved on with this flow, by its payment or its authorization.
	 *
	 * Payjp_Settings::is_completed_by_flow() needs a paid date. WooCommerce sets none
	 * when an authorization moves an order without anything to process, such as one for
	 * downloads only, to processing. The store can have moved such an order to a status
	 * of its own, which is_paid() does not count either (#114).
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function pays_order( WC_Order $order, string $flow_id ): bool {
		return Payjp_Settings::is_completed_by_flow( $order, $flow_id )
			|| self::stands_on( $order, $flow_id )
			|| ( $flow_id === (string) $order->get_transaction_id() && $order->is_paid() );
	}

	/**
	 * Whether the flow moved the order on, or put it on hold for its other amount (#74).
	 * The store decides about such a payment, so it is neither refunded nor cancelled here.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function stands_on( WC_Order $order, string $flow_id ): bool {
		return Payjp_Settings::is_advanced_by_flow( $order, $flow_id )
			|| ( $flow_id === (string) $order->get_transaction_id() && Payjp_Flow_Amount::is_held( $order ) );
	}

	/**
	 * Whether an order that an authorization just moved on still stands on it: no other
	 * payment is on the order, and it was neither closed nor set back.
	 *
	 * Only for the request that moved the order. Elsewhere an empty transaction ID can
	 * also be an order paid in a way that sets none.
	 *
	 * @param WC_Order $order   Order as stored now.
	 * @param string   $flow_id PAY.JP Payment Flow ID of the authorization.
	 */
	private static function is_moved_by_authorization( WC_Order $order, string $flow_id ): bool {
		return self::stands_on( $order, $flow_id )
			|| ( '' === (string) $order->get_transaction_id() && Payjp_Settings::is_past_payment( $order ) );
	}

	/**
	 * Whether the order is past payment, but nothing on it tells whether this flow or
	 * another payment moved it on (#114).
	 *
	 * Posts storage writes the status before the transaction ID. In between, an order
	 * that this flow completes has none, or the one of an earlier payment when it was
	 * reopened. An order paid in a way that sets no transaction ID looks the same. With
	 * the flow it uses now as the transaction ID, the order was paid by that one. HPOS
	 * writes both at once, so a missing ID means there that this flow did not pay.
	 *
	 * @param WC_Order $order   Order as stored now.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function is_payment_unclear( WC_Order $order, string $flow_id ): bool {
		if ( OrderUtil::custom_orders_table_usage_is_enabled() || ! Payjp_Settings::is_past_payment( $order ) ) {
			return false;
		}

		$transaction_id = (string) $order->get_transaction_id();

		// Without a flow on the order, an empty transaction ID would match it.
		return '' === $transaction_id
			|| ! in_array( $transaction_id, array( $flow_id, (string) $order->get_meta( '_payjp_payment_flow_id' ) ), true );
	}

	/**
	 * Whether the store has to decide about a payment that is_payment_unclear() still
	 * says so of after the wait.
	 *
	 * Another gateway's transaction ID means that the order was paid there, and this
	 * payment is the second one. On an order that uses PAY.JP, it can be the ID of an
	 * earlier payment, left while the order is completed with this flow.
	 *
	 * @param WC_Order $order   Order as stored after the wait.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function is_left_to_store( WC_Order $order, string $flow_id ): bool {
		return self::is_payment_unclear( $order, $flow_id )
			&& ( '' === (string) $order->get_transaction_id()
				|| in_array( $order->get_payment_method(), array( 'payjp_card', 'payjp_paypay' ), true ) );
	}

	/**
	 * Cancel the flow at PAY.JP. When PAY.JP refuses, look at the flow and refund it
	 * if it succeeded meanwhile.
	 *
	 * @param WC_Order  $order      Order.
	 * @param string    $flow_id    PAY.JP Payment Flow ID.
	 * @param Payjp_API $api        API client for the flow's environment.
	 * @param bool      $authorized Whether the flow is known to have been authorized; its cancellation is noted.
	 * @return bool False when the flow could not be cancelled and is not finished either.
	 */
	private static function release( WC_Order $order, string $flow_id, Payjp_API $api, bool $authorized = false ): bool {
		$order_id = $order->get_id();

		try {
			$api->post(
				'/payment_flows/' . rawurlencode( $flow_id ) . '/cancel',
				array( 'cancellation_reason' => 'requested_by_customer' ),
				$order_id,
				'',
				self::CANCEL_TIMEOUT
			);
			// The authorization can have moved the order on after the order was read (#114).
			$stored = Payjp_Settings::reload_order( $order ) ?? $order;
			if ( self::stands_on( $stored, $flow_id ) ) {
				self::report_voided_authorization( $stored, $flow_id );
			} elseif ( $authorized ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: PAY.JP Payment Flow ID. */
						__( 'PAY.JP: An earlier payment for this order was authorized, but the order now uses a new payment or another payment method. It was not applied to the order, and the authorization was cancelled automatically. (Payment Flow ID: %s)', 'payjp-for-wc' ),
						esc_html( $flow_id )
					)
				);
			}
			self::logger()->log_event( 'replaced_flow_cancelled', $order_id, array( 'flow_id' => $flow_id ) );
			return true;
		} catch ( RuntimeException $e ) {
			$cancel_error = $e;
		}

		// No answer at all (see Payjp_API::parse_response()): do not make the customer wait
		// for a second one. If the flow succeeds, the webhook refunds it. An authorization
		// is looked at all the same: the store has to hear of it. So is one that moved the
		// order on meanwhile (#114), and one the order was on hold for before the store
		// reopened it: its webhook has come already, and nothing else would refund it (#74).
		$stored   = Payjp_Settings::reload_order( $order ) ?? $order;
		$was_held = Payjp_Flow_Amount::was_held( $stored, $flow_id );
		if ( 0 === $cancel_error->getCode() && ! $authorized && ! $was_held && ! self::stands_on( $stored, $flow_id ) ) {
			self::logger()->log_error( 'Replaced flow not cancelled: no answer (flow_id=' . $flow_id . ')', $order_id, $cancel_error );
			return false;
		}

		try {
			$flow = $api->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id, self::CANCEL_TIMEOUT );
		} catch ( RuntimeException $e ) {
			self::logger()->log_error( 'Replaced flow neither cancelled nor read (flow_id=' . $flow_id . ')', $order_id, $e );
			if ( $was_held ) {
				self::report_unreleased_payment( $stored, $flow_id );
			}
			return false;
		}

		$status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';

		if ( 'succeeded' === $status ) {
			return self::refund( $order, $flow_id, $flow, $api );
		}

		$stored      = Payjp_Settings::reload_order( $order ) ?? $order;
		$is_advanced = self::stands_on( $stored, $flow_id );

		if ( in_array( $status, array( 'canceled', 'payment_failed' ), true ) ) {
			// PAY.JP cancelled the flow, and only the answer was lost.
			if ( 'canceled' === $status && $is_advanced ) {
				self::report_voided_authorization( $stored, $flow_id );
			}
			return true;
		}

		if ( 'requires_capture' === $status ) {
			// The order stands on this authorization: the store must not cancel it.
			if ( $is_advanced ) {
				self::report_detached_payment( $stored, $flow_id );
				return true;
			}
			self::report_authorization( $order, $flow_id, $cancel_error );
			return true;
		}

		// Still open, for example 'processing'. If it succeeds, the webhook refunds it.
		self::logger()->log_error( 'Replaced flow not cancelled, status "' . $status . '" (flow_id=' . $flow_id . ')', $order_id, $cancel_error );
		return false;
	}

	/**
	 * Refund a replaced flow in full, add an order note and alert the administrator.
	 *
	 * The webhook, the return URL, the poller and a refused cancellation can all get
	 * here for one flow, at the same time too. They send the same Idempotency-Key, so
	 * PAY.JP makes one refund, and the first to finish reports it.
	 *
	 * Another request can be completing the order with this flow right now. With posts
	 * storage that is not seen at once, so the order is read again after a wait. When it
	 * is still unclear, the store is told and nothing is refunded (#114).
	 *
	 * @param WC_Order             $order   Order.
	 * @param string               $flow_id PAY.JP Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object, status 'succeeded'.
	 * @param Payjp_API|null       $api     API client for the flow's environment, or null when its key is unknown.
	 * @return bool False when the order could not be read, so nothing was done.
	 */
	private static function refund( WC_Order $order, string $flow_id, array $flow, ?Payjp_API $api ): bool {
		$order_id = $order->get_id();

		$stored = Payjp_Settings::reload_order( $order );
		if ( null === $stored ) {
			self::logger()->log_error( 'Replaced flow succeeded, but the order could not be read again (flow_id=' . $flow_id . ')', $order_id, null );
			return false;
		}

		// Not again once the store was told: it does not become clearer.
		if ( self::is_replaced( $stored, $flow_id )
			&& self::is_payment_unclear( $stored, $flow_id )
			&& ! self::is_reported( $stored, $flow_id )
			&& ! Payjp_Webhook_Handler::is_payment_alerted( $stored, $flow_id )
		) {
			$stored = Payjp_Settings::wait_for_transaction( $stored, $flow_id );
			if ( null === $stored ) {
				self::logger()->log_error( 'Replaced flow succeeded, but the order could not be read after the wait (flow_id=' . $flow_id . ')', $order_id, null );
				return false;
			}
		}

		// The payment completed the order while PAY.JP was asked to cancel the flow.
		if ( self::has_moved_on( $stored, $flow_id ) && self::pays_order( $stored, $flow_id ) ) {
			self::report_detached_payment( $stored, $flow_id );
			return true;
		}

		if ( ! self::is_replaced( $stored, $flow_id )
			|| self::is_reported( $stored, $flow_id )
			|| Payjp_Settings::is_flow_fully_refunded( $stored, $flow_id, $flow )
		) {
			self::logger()->log_event( 'replaced_flow_ignored', $order_id, array( 'flow_id' => $flow_id ) );
			return true;
		}

		if ( self::is_left_to_store( $stored, $flow_id ) ) {
			Payjp_Webhook_Handler::alert_payment_not_applied( $stored, $flow_id, $flow );
			return true;
		}

		$refund    = array();
		$refund_id = '';
		$failure   = null;
		if ( null === $api ) {
			$failure = new RuntimeException( __( 'The PAY.JP secret key for this payment is not available.', 'payjp-for-wc' ) );
		} else {
			try {
				$refund    = $api->post(
					'/payment_refunds',
					array( 'payment_flow_id' => $flow_id ),
					$order_id,
					'payjp-for-wc-replaced-' . preg_replace( '/[^A-Za-z0-9_-]/', '', $flow_id )
				);
				$refund_id = isset( $refund['id'] ) && is_string( $refund['id'] ) ? $refund['id'] : '';
				if ( '' === $refund_id ) {
					$failure = new RuntimeException( __( 'PAY.JP returned an incomplete refund response.', 'payjp-for-wc' ) );
				}
			} catch ( RuntimeException $e ) {
				// The key always carries the same body, so a 409 means that another
				// request is making this refund and reports it.
				if ( 409 === $e->getCode() ) {
					self::logger()->log_event( 'replaced_flow_refund_in_progress', $order_id, array( 'flow_id' => $flow_id ) );
					return true;
				}
				$failure = $e;
			}
		}

		// The order can have changed during the request, also by a caller that got the
		// same refund back and reported it.
		$stored = Payjp_Settings::reload_order( $stored ) ?? $stored;
		if ( self::is_reported( $stored, $flow_id ) ) {
			return true;
		}

		$stored->update_meta_data( self::REPORTED_META_PREFIX . $flow_id, '1' );
		if ( null === $failure ) {
			// Without an amount in the answer, record one that covers any flow (see do_refund()).
			$amount = isset( $refund['amount'] ) && is_numeric( $refund['amount'] ) ? (int) $refund['amount'] : 0;
			Payjp_Settings::record_flow_refund( $stored, $flow_id, $refund_id, 0 < $amount ? $amount : PHP_INT_MAX );
			$stored->update_meta_data( '_payjp_refund_processed_' . $refund_id, '1' );
		}
		$stored->save();

		if ( null !== $failure ) {
			$stored->add_order_note(
				sprintf(
					/* translators: 1: Error message. 2: PAY.JP Payment Flow ID. */
					__( 'PAY.JP: An earlier payment for this order succeeded, but the order now uses a new payment or another payment method. It was not applied to the order, and the automatic refund failed — %1$s. Check the payment on the PAY.JP dashboard, and refund it there if it has not been refunded. (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
					esc_html( $failure->getMessage() ),
					esc_html( $flow_id )
				)
			);
			self::alert(
				$stored,
				$flow_id,
				$flow,
				__( 'PAY.JP earlier payment could not be refunded — action required', 'payjp-for-wc' ),
				__( 'An earlier payment for this order succeeded, but the order now uses a new payment or another payment method. It was not applied to the order, and the automatic refund failed. Check the payment on the PAY.JP dashboard, and refund it there if it has not been refunded.', 'payjp-for-wc' )
			);
			self::logger()->log_error( 'Replaced flow could not be refunded (flow_id=' . $flow_id . ')', $order_id, $failure );
			return true;
		}

		$stored->add_order_note(
			sprintf(
				/* translators: 1: PAY.JP Payment Flow ID. 2: PAY.JP refund ID. */
				__( 'PAY.JP: An earlier payment for this order succeeded, but the order now uses a new payment or another payment method. It was not applied to the order, and it was refunded in full automatically. (Payment Flow ID: %1$s, Refund ID: %2$s)', 'payjp-for-wc' ),
				esc_html( $flow_id ),
				esc_html( $refund_id )
			)
		);
		self::alert(
			$stored,
			$flow_id,
			$flow,
			__( 'PAY.JP earlier payment refunded automatically', 'payjp-for-wc' ),
			__( 'An earlier payment for this order succeeded, but the order now uses a new payment or another payment method. It was not applied to the order, and it was refunded in full automatically. If the order is still unpaid, the customer needs to pay again.', 'payjp-for-wc' )
		);
		self::logger()->log_event(
			'replaced_flow_refunded',
			$order_id,
			array(
				'flow_id'   => $flow_id,
				'refund_id' => $refund_id,
			)
		);

		return true;
	}

	/**
	 * Report an authorization of a replaced flow that could not be cancelled.
	 *
	 * @param WC_Order         $order   Order.
	 * @param string           $flow_id PAY.JP Payment Flow ID.
	 * @param RuntimeException $error   Why the cancellation failed.
	 */
	private static function report_authorization( WC_Order $order, string $flow_id, RuntimeException $error ): void {
		if ( ! self::mark_alerted( $order, $flow_id ) ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: Error message. 2: PAY.JP Payment Flow ID. */
				__( "PAY.JP: An earlier payment for this order was authorized, but the order now uses a new payment or another payment method. It could not be cancelled automatically — %1\$s. The customer's funds remain reserved: cancel the payment on the PAY.JP dashboard. (Payment Flow ID: %2\$s)", 'payjp-for-wc' ),
				esc_html( $error->getMessage() ),
				esc_html( $flow_id )
			)
		);
		self::alert(
			$order,
			$flow_id,
			array(),
			__( 'PAY.JP earlier authorization could not be cancelled — action required', 'payjp-for-wc' ),
			__( "An earlier payment for this order was authorized, but the order now uses a new payment or another payment method. It could not be cancelled automatically, and the customer's funds remain reserved. Cancel the payment on the PAY.JP dashboard.", 'payjp-for-wc' )
		);
		self::logger()->log_error( 'Authorization of a replaced flow could not be cancelled (flow_id=' . $flow_id . ')', $order->get_id(), $error );
	}

	/**
	 * Report a payment the order was on hold for (#74) and that could not be given back,
	 * because PAY.JP did not answer, when the customer paid again.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function report_unreleased_payment( WC_Order $order, string $flow_id ): void {
		if ( ! self::mark_alerted( $order, $flow_id ) ) {
			return;
		}

		$message = __( 'The customer started a new payment for this order, but PAY.JP did not answer when the earlier payment of a different amount was to be returned. The customer may pay twice. Check the earlier payment on the PAY.JP dashboard, and refund or cancel it there.', 'payjp-for-wc' );
		$order->add_order_note(
			sprintf(
				/* translators: 1: Explanation of a problem with a payment, 2: PAY.JP Payment Flow ID. */
				__( 'PAY.JP: %1$s (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
				esc_html( $message ),
				esc_html( $flow_id )
			)
		);
		self::alert(
			$order,
			$flow_id,
			array(),
			__( 'PAY.JP earlier payment could not be refunded — action required', 'payjp-for-wc' ),
			$message
		);
	}

	/**
	 * Report a payment that completed the order while the order was moved off it.
	 *
	 * The payment is kept, but the order was saved without its flow ID, or with that of
	 * another flow, so capturing, refunding and cancelling do not reach it.
	 *
	 * @param WC_Order $order   Order, completed by the flow.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function report_detached_payment( WC_Order $order, string $flow_id ): void {
		if ( ! self::mark_alerted( $order, $flow_id ) ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: PAY.JP Payment Flow ID. */
				__( 'PAY.JP: An earlier payment completed this order at the moment the customer chose a new payment or another payment method. The payment was kept, but capturing, refunding or cancelling it from this order is not possible. Manage it on the PAY.JP dashboard. (Payment Flow ID: %s)', 'payjp-for-wc' ),
				esc_html( $flow_id )
			)
		);
		self::alert(
			$order,
			$flow_id,
			array(),
			__( 'PAY.JP payment must be managed on the dashboard — action required', 'payjp-for-wc' ),
			__( 'An earlier payment completed this order at the moment the customer chose a new payment or another payment method. The payment was kept, but capturing, refunding or cancelling it from this order is not possible. Manage it on the PAY.JP dashboard.', 'payjp-for-wc' )
		);
		self::logger()->log_error( 'Order completed by a flow it no longer refers to (flow_id=' . $flow_id . ')', $order->get_id(), null );
	}

	/**
	 * Report an authorization that moved the order on and was cancelled at that moment.
	 *
	 * The order keeps its status: it can have been paid in another way, and the store
	 * decides (#114).
	 *
	 * @param WC_Order $order   Order, moved on by the authorization.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function report_voided_authorization( WC_Order $order, string $flow_id ): void {
		if ( ! self::mark_alerted( $order, $flow_id, self::VOIDED_META_PREFIX ) ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: PAY.JP Payment Flow ID. */
				__( 'PAY.JP: This order moved on with an authorization that was cancelled automatically, because the customer chose a new payment or another payment method, or the order total changed, at the same moment. The authorization can no longer be captured. Do not ship the goods unless the order was paid in another way. To let the customer pay again, set the order back to pending payment. (Payment Flow ID: %s)', 'payjp-for-wc' ),
				esc_html( $flow_id )
			)
		);
		self::alert(
			$order,
			$flow_id,
			array(),
			__( 'PAY.JP authorization was cancelled for an order in progress — action required', 'payjp-for-wc' ),
			__( 'This order moved on with an authorization that was cancelled automatically, because the customer chose a new payment or another payment method, or the order total changed, at the same moment. The authorization can no longer be captured. Do not ship the goods unless the order was paid in another way. To let the customer pay again, set the order back to pending payment.', 'payjp-for-wc' )
		);
		self::logger()->log_error( 'Order moved on with an authorization that was cancelled (flow_id=' . $flow_id . ')', $order->get_id(), null );
	}

	/**
	 * Note on the order that the store is asked to look after the flow, or told that its
	 * authorization was cancelled.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 * @param string   $prefix  ALERTED_META_PREFIX or VOIDED_META_PREFIX.
	 * @return bool False when it was noted before.
	 */
	private static function mark_alerted( WC_Order $order, string $flow_id, string $prefix = self::ALERTED_META_PREFIX ): bool {
		if ( self::is_marked( $order, $prefix, $flow_id ) ) {
			return false;
		}

		$order->update_meta_data( $prefix . $flow_id, '1' );
		$order->save();
		return true;
	}

	/**
	 * Whether a marker of the flow is on the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $prefix  One of the *_META_PREFIX constants.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function is_marked( WC_Order $order, string $prefix, string $flow_id ): bool {
		return '1' === (string) $order->get_meta( $prefix . $flow_id );
	}

	/**
	 * Whether the refund of the flow was already reported on the order.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $flow_id PAY.JP Payment Flow ID.
	 */
	private static function is_reported( WC_Order $order, string $flow_id ): bool {
		return self::is_marked( $order, self::REPORTED_META_PREFIX, $flow_id );
	}

	/**
	 * Send the alert email about a replaced flow.
	 *
	 * @param WC_Order             $order   Order.
	 * @param string               $flow_id PAY.JP Payment Flow ID.
	 * @param array<string, mixed> $flow    Payment Flow object, for its amount.
	 * @param string               $subject Translated subject.
	 * @param string               $message Translated closing line.
	 */
	private static function alert( WC_Order $order, string $flow_id, array $flow, string $subject, string $message ): void {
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
