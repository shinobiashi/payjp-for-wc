<?php
/**
 * Minimal WC_Payment_Tokens stub for unit tests.
 *
 * @package Payjp_For_WooCommerce
 */

/**
 * Stub for WC_Payment_Tokens. Tokens saved through WC_Payment_Token::save() are
 * collected in $saved; get_customer_tokens() answers them and $customer_tokens,
 * as WooCommerce answers the tokens it has stored.
 * Call reset() in setUp() when relying on them.
 */
class WC_Payment_Tokens {

	/**
	 * Tokens returned by get_customer_tokens() and get(), by token ID.
	 *
	 * @var array<int, WC_Payment_Token>
	 */
	public static array $customer_tokens = array();

	/**
	 * Tokens persisted through WC_Payment_Token::save().
	 *
	 * @var array<int, WC_Payment_Token>
	 */
	public static array $saved = array();

	/**
	 * Clear the stored tokens.
	 */
	public static function reset(): void {
		self::$customer_tokens = array();
		self::$saved           = array();
	}

	/**
	 * The customer's tokens, including those saved during the test, filtered like
	 * WooCommerce: by user, and by gateway when one is given.
	 *
	 * @param int    $customer_id WordPress user ID.
	 * @param string $gateway_id  Gateway ID filter; '' for all gateways.
	 * @return array<int, WC_Payment_Token>
	 */
	public static function get_customer_tokens( int $customer_id, string $gateway_id = '' ): array {
		return array_values(
			array_filter(
				array_merge( array_values( self::$customer_tokens ), self::$saved ),
				static fn( WC_Payment_Token $token ): bool => $token->get_user_id() === $customer_id
					&& ( '' === $gateway_id || $token->get_gateway_id() === $gateway_id )
			)
		);
	}

	/**
	 * @param int $token_id Token ID.
	 * @return WC_Payment_Token|null
	 */
	public static function get( int $token_id ): ?WC_Payment_Token {
		return self::$customer_tokens[ $token_id ] ?? null;
	}

	/**
	 * @param int $customer_id WordPress user ID.
	 * @return WC_Payment_Token|null
	 */
	public static function get_customer_default_token( int $customer_id ): ?WC_Payment_Token {
		return null;
	}
}
