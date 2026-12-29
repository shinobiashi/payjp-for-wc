<?php
/**
 * Minimal WC_Subscription stub for unit tests.
 *
 * @package Payjp_For_WooCommerce
 */

/**
 * Abstract stub for WC_Subscription used by Mockery in PHPUnit tests.
 * Extends WC_Order as the real class does; adds the methods called by Payjp_Subscriptions.
 */
abstract class WC_Subscription extends WC_Order {

	/**
	 * @return int
	 */
	abstract public function get_customer_id(): int;

	/**
	 * @return WC_Order|false
	 */
	public function get_parent() {
		return false;
	}

	/**
	 * Since WooCommerce Subscriptions 7.9.0.
	 *
	 * @param string        $new_status    Status to set on the subscription.
	 * @param WC_Order|bool $related_order Related order that failed.
	 * @return void
	 */
	abstract public function payment_failed_for_related_order( $new_status = 'on-hold', $related_order = false );
}

/**
 * Stub for WC_Subscriptions_Change_Payment_Gateway. Set the flag to simulate a
 * request for the "Change payment" page.
 */
class WC_Subscriptions_Change_Payment_Gateway {

	/**
	 * Whether the request is for the "Change payment" page.
	 *
	 * @var bool
	 */
	public static $is_request_to_change_payment = false;
}

/**
 * Stub for WC_Subscriptions_Cart. Set $contains_subscription to choose the answer.
 */
class WC_Subscriptions_Cart {

	/**
	 * Answer of cart_contains_subscription().
	 *
	 * @var bool
	 */
	public static bool $contains_subscription = false;

	/**
	 * @return bool
	 */
	public static function cart_contains_subscription(): bool {
		return self::$contains_subscription;
	}
}
