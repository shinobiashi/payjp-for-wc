<?php
/**
 * Block Checkout integration for PAY.JP credit card payments.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Payjp_Blocks_Integration' ) ) {
	return;
}

if ( class_exists( 'Payjp_Blocks_Integration_Card' ) ) {
	return;
}

/**
 * Registers the PAY.JP card payment method with the WooCommerce Blocks registry.
 * The name must match the gateway ID ('payjp_card'); the JS getSetting() key is
 * the derived "{$name}_data" value ('payjp_card_data').
 */
class Payjp_Blocks_Integration_Card extends Payjp_Blocks_Integration {

	/**
	 * Payment method name — matches the gateway ID; the JS getSetting() key is
	 * "{$name}_data" ('payjp_card_data'), not the raw name itself.
	 *
	 * @var string
	 */
	protected $name = 'payjp_card';

	/**
	 * Return the payment method name.
	 */
	public function get_name(): string {
		return $this->name;
	}

	/**
	 * Data passed to the payment method JS component via getSetting().
	 * Passes showSaveOption so the JS component can show the "save for later"
	 * checkbox when tokenization is enabled. showSavedCards is intentionally
	 * omitted: the Content component renders saved cards inline itself so
	 * WC Blocks' global saved-token section is suppressed (showSavedCards: false).
	 *
	 * When the cart holds a subscription, the card is saved whatever the customer
	 * chooses (#42): the checkbox is hidden and saveCardNotice says so instead.
	 *
	 * @return array<string, mixed>
	 */
	public function get_payment_method_data(): array {
		$save_enabled = null !== $this->gateway && $this->gateway->supports( 'tokenization' );
		$force_save   = Payjp_Subscriptions::cart_requires_saved_card();
		return array_merge(
			parent::get_payment_method_data(),
			array(
				'showSaveOption' => $save_enabled && ! $force_save,
				'saveCardNotice' => $force_save ? Payjp_Subscriptions::get_save_card_notice() : '',
			)
		);
	}
}
