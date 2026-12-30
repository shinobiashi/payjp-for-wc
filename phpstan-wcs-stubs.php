<?php
/**
 * Minimal WooCommerce Subscriptions stubs for PHPStan static analysis.
 * NOT loaded at runtime — only referenced via phpstan.neon bootstrapFiles.
 *
 * @package Payjp_For_WooCommerce
 */

/**
 * Stub for WC_Subscription (WooCommerce Subscriptions plugin).
 * Extends WC_Order; only the methods used by Payjp_Subscriptions are declared.
 */
class WC_Subscription extends WC_Order {

	/**
	 * Get the order the subscription was bought with.
	 *
	 * @return WC_Order|false
	 */
	public function get_parent() {
		return false;
	}
}

/**
 * Stub for WC_Subscriptions_Change_Payment_Gateway (WooCommerce Subscriptions plugin).
 */
class WC_Subscriptions_Change_Payment_Gateway {
	/**
	 * Whether the request is for the "Change payment" page of a subscription.
	 *
	 * @var bool
	 */
	public static $is_request_to_change_payment = false;
}

/**
 * Minimal stub for WC_Subscriptions (used only for class_exists() guard).
 */
class WC_Subscriptions {}

/**
 * Return all subscriptions associated with a renewal order.
 *
 * @param WC_Order $renewal_order The renewal order.
 * @return WC_Subscription[]
 */
function wcs_get_subscriptions_for_renewal_order( WC_Order $renewal_order ): array {
	return [];
}

/**
 * Whether the order is the latest renewal order of the subscription.
 *
 * @param WC_Order|int        $order        WooCommerce order object or order ID.
 * @param WC_Subscription|int $subscription Subscription object or ID.
 * @return bool
 */
function wcs_is_order_last_renewal_of_subscription( $order, $subscription ) {
	return false;
}

/**
 * Minimal stub for WC_Subscriptions_Cart (cart checks at checkout).
 */
class WC_Subscriptions_Cart {
	/**
	 * Whether the cart holds a subscription product (renewal carts excluded).
	 *
	 * @return bool
	 */
	public static function cart_contains_subscription() {
		return false;
	}
}

/**
 * Return all subscriptions associated with a given order.
 *
 * @param WC_Order|int         $order WooCommerce order object or order ID.
 * @param array<string, mixed> $args  Query arguments, e.g. 'order_type'.
 * @return WC_Subscription[]
 */
function wcs_get_subscriptions_for_order( WC_Order|int $order, array $args = array() ): array {
	return [];
}

/**
 * Whether an order belongs to a subscription in one of the given relations.
 *
 * @param WC_Order|int    $order      WooCommerce order object or order ID.
 * @param string|string[] $order_type 'parent', 'renewal', 'resubscribe', 'switch' or 'any'.
 * @return bool
 */
function wcs_order_contains_subscription( $order, $order_type = array( 'parent', 'resubscribe', 'switch' ) ) {
	return false;
}

/**
 * The cart item holding a subscription renewal, or false.
 *
 * @return bool|array<string, mixed>
 */
function wcs_cart_contains_renewal() {
	return apply_filters( 'wcs_cart_contains_renewal', false );
}

/**
 * Whether the store setting turns off automatic subscription payments.
 *
 * @return bool
 */
function wcs_is_manual_renewal_required() {
	return false;
}
