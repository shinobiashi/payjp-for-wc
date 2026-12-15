<?php
/**
 * Minimal stubs of the WooCommerce order cache classes for unit tests.
 *
 * Payjp_Settings::reload_order() drops an order from these caches (#56). Both
 * caches are off by default, so reload_order() reads the order as it would
 * without them; a test turns them on through the public static properties and
 * resets them in tearDown().
 *
 * @package Payjp_For_WooCommerce
 */

namespace Automattic\WooCommerce\Utilities {

	/**
	 * Stub of OrderUtil: answers what the test set.
	 */
	class OrderUtil {

		/**
		 * Whether WooCommerce's order cache is in use.
		 *
		 * @var bool
		 */
		public static bool $orders_cache = false;

		/**
		 * Whether orders are stored in the HPOS tables.
		 *
		 * @var bool
		 */
		public static bool $hpos = false;

		/**
		 * @return bool
		 */
		public static function orders_cache_usage_is_enabled(): bool {
			return self::$orders_cache;
		}

		/**
		 * @return bool
		 */
		public static function custom_orders_table_usage_is_enabled(): bool {
			return self::$hpos;
		}

		/**
		 * Turn both caches off again.
		 */
		public static function reset(): void {
			self::$orders_cache = false;
			self::$hpos         = false;
		}
	}
}

namespace Automattic\WooCommerce\Caches {

	/**
	 * Stub of OrderCache: records the order IDs removed from it.
	 */
	class OrderCache {

		/**
		 * Order IDs passed to remove().
		 *
		 * @var array<int, int>
		 */
		public array $removed = array();

		/**
		 * @param int $id Order ID.
		 * @return bool
		 */
		public function remove( $id ): bool {
			$this->removed[] = (int) $id;
			return true;
		}
	}
}
