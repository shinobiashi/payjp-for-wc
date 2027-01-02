<?php
/**
 * Minimal WC_Order stub for unit tests.
 *
 * @package Payjp_For_WooCommerce
 */

/**
 * Abstract stub for WC_Order used by Mockery in PHPUnit tests.
 * Declares the methods called by Payjp_Webhook_Handler.
 */
abstract class WC_Order {

	/**
	 * @return bool
	 */
	abstract public function is_paid(): bool;

	/**
	 * @param string|string[] $status
	 * @return bool
	 */
	abstract public function has_status( string|array $status ): bool;

	/**
	 * @param string $key
	 * @return mixed
	 */
	abstract public function get_meta( string $key ): mixed;

	/**
	 * @param string $key
	 * @param mixed  $value
	 */
	abstract public function update_meta_data( string $key, mixed $value ): void;

	/**
	 * @param string $key
	 * @param mixed  $value
	 * @param bool   $unique
	 */
	abstract public function add_meta_data( string $key, mixed $value, bool $unique = false ): void;

	/**
	 * @return object[] Objects with the properties key and value, as WC_Meta_Data.
	 */
	public function get_meta_data(): array {
		return [];
	}

	/**
	 * @param string $key
	 */
	abstract public function delete_meta_data( string $key ): void;

	/**
	 * @return string
	 */
	abstract public function get_payment_method(): string;

	abstract public function save(): void;

	/**
	 * @param string $note
	 */
	abstract public function add_order_note( string $note ): void;

	/**
	 * @param string $status
	 * @param string $note
	 */
	abstract public function update_status( string $status, string $note = '' ): void;

	/**
	 * @param string $transaction_id
	 */
	abstract public function payment_complete( string $transaction_id = '' ): void;

	/**
	 * @return int
	 */
	abstract public function get_id(): int;

	/**
	 * @return string
	 */
	abstract public function get_status(): string;

	/**
	 * @param string $transaction_id
	 */
	abstract public function set_transaction_id( string $transaction_id ): void;

	/**
	 * @return string
	 */
	abstract public function get_transaction_id(): string;

	/**
	 * @return string
	 */
	abstract public function get_order_number(): string;

	/**
	 * @return string
	 */
	abstract public function get_edit_order_url(): string;

	/**
	 * @return string
	 */
	abstract public function get_currency(): string;

	/**
	 * @param string $context
	 * @return string
	 */
	abstract public function get_total( string $context = 'view' ): string;

	/**
	 * @return array<string, mixed>
	 */
	abstract public function get_base_data(): array;

	/**
	 * @return bool
	 */
	abstract public function needs_payment(): bool;

	/**
	 * @return string
	 */
	abstract public function get_checkout_payment_url(): string;
}
