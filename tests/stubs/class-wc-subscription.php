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
