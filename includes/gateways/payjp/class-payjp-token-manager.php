<?php
/**
 * PAY.JP card token manager.
 *
 * Manages PAY.JP Customer and PaymentMethod objects, and integrates them
 * with the WooCommerce Payment Token API for saved card functionality.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;

if ( class_exists( 'Payjp_Token_Manager' ) ) {
	return;
}

/**
 * Handles card tokenization via PAY.JP Setup Flow, stores tokens using the
 * WooCommerce Token API, and exposes them for re-use at checkout.
 */
class Payjp_Token_Manager {

	/**
	 * WordPress user meta key for the PAY.JP Customer ID.
	 */
	const USER_META_CUSTOMER_ID = '_payjp_customer_id';

	/**
	 * Register REST and template_redirect hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_rest_routes' ) );
		add_action( 'template_redirect', array( self::class, 'handle_setup_return' ) );
		add_action( 'woocommerce_payment_token_deleted', array( self::class, 'on_token_deleted' ), 10, 2 );
	}

	/**
	 * Register the REST endpoint for creating Setup Flows.
	 */
	public static function register_rest_routes(): void {
		register_rest_route(
			'payjp/v2',
			'/setup-flow',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_create_setup_flow' ),
				'permission_callback' => static function (): bool {
					return is_user_logged_in();
				},
			)
		);
	}

	/**
	 * REST callback: create a PAY.JP Setup Flow for the logged-in user.
	 *
	 * @param WP_REST_Request $request REST request object (unused; auth handled by permission_callback).
	 * @return WP_REST_Response JSON response containing setup_flow_id and client_secret.
	 */
	public static function rest_create_setup_flow( WP_REST_Request $request ): WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		$user_id = get_current_user_id();
		$api     = new Payjp_API(
			Payjp_Settings::get_secret_key(),
			JP4WC_Logger::get_instance( 'payjp-for-wc', static fn() => (bool) Payjp_Settings::get( 'debug_log' ) )
		);

		try {
			$customer_id = self::get_or_create_customer( $user_id, $api );
		} catch ( RuntimeException $e ) {
			return new WP_REST_Response(
				array( 'error' => esc_html( $e->getMessage() ) ),
				500
			);
		}

		if ( ! $customer_id ) {
			return new WP_REST_Response(
				array( 'error' => __( 'Failed to create PAY.JP customer.', 'payjp-for-wc' ) ),
				500
			);
		}

		try {
			$setup_flow = $api->post(
				'/setup_flows',
				array(
					'payment_method_types' => array( 'card' ),
					'customer_id'          => $customer_id,
				)
			);
		} catch ( RuntimeException $e ) {
			return new WP_REST_Response(
				array( 'error' => esc_html( $e->getMessage() ) ),
				500
			);
		}

		$flow_id       = isset( $setup_flow['id'] ) && is_string( $setup_flow['id'] ) ? $setup_flow['id'] : '';
		$client_secret = isset( $setup_flow['client_secret'] ) && is_string( $setup_flow['client_secret'] ) ? $setup_flow['client_secret'] : '';

		if ( ! $flow_id || ! $client_secret ) {
			return new WP_REST_Response(
				array( 'error' => __( 'Failed to create card setup session.', 'payjp-for-wc' ) ),
				500
			);
		}

		return new WP_REST_Response(
			array(
				'setup_flow_id' => $flow_id,
				'client_secret' => $client_secret,
			)
		);
	}

	/**
	 * Handle the return redirect from PAY.JP after a Setup Flow completes.
	 *
	 * Verifies the Setup Flow server-side, fetches card details, and persists
	 * a WooCommerce Payment Token for the user. Registered on template_redirect.
	 */
	public static function handle_setup_return(): void {
		// No nonce: this URL is the return_url PAY.JP redirects the customer to after
		// the hosted Setup Flow, so the request does not originate from a WP form.
		// Security is enforced by requiring a logged-in user and by verifying the
		// setup_flow_id (status + customer ownership) against the PAY.JP API server-side.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
		if ( empty( $_GET['payjp-setup-return'] ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wc_get_page_permalink( 'myaccount' ) );
			exit;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$flow_id = isset( $_GET['setup_flow_id'] ) && is_string( $_GET['setup_flow_id'] )
			? sanitize_text_field( wp_unslash( $_GET['setup_flow_id'] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! $flow_id ) {
			wc_add_notice( __( 'Invalid card setup session.', 'payjp-for-wc' ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}

		$user_id = get_current_user_id();
		$api     = new Payjp_API(
			Payjp_Settings::get_secret_key(),
			JP4WC_Logger::get_instance( 'payjp-for-wc', static fn() => (bool) Payjp_Settings::get( 'debug_log' ) )
		);

		try {
			$flow = $api->get( '/setup_flows/' . rawurlencode( $flow_id ) );
		} catch ( RuntimeException $e ) {
			wc_add_notice( esc_html( $e->getMessage() ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}

		$status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';

		if ( 'succeeded' !== $status ) {
			wc_add_notice( __( 'Card setup was not completed. Please try again.', 'payjp-for-wc' ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}

		// Ownership check (fail closed): the Setup Flow must belong to the PAY.JP
		// Customer bound to the current WordPress user. Flows created by this plugin
		// always carry a customer_id, so a missing/non-string customer_id on either
		// side is treated as a mismatch. Prevents saving a card from someone else's
		// flow by tampering with the setup_flow_id query argument.
		$flow_customer_id = isset( $flow['customer_id'] ) && is_string( $flow['customer_id'] ) ? $flow['customer_id'] : '';
		$own_customer_id  = self::get_customer_id( $user_id );

		if ( '' === $flow_customer_id || '' === $own_customer_id || ! hash_equals( $own_customer_id, $flow_customer_id ) ) {
			wc_add_notice( __( 'Invalid card setup session.', 'payjp-for-wc' ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}

		$pm_id = isset( $flow['payment_method_id'] ) && is_string( $flow['payment_method_id'] )
			? $flow['payment_method_id']
			: '';

		if ( ! $pm_id ) {
			wc_add_notice( __( 'Card setup completed but no payment method was returned.', 'payjp-for-wc' ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}

		try {
			$pm   = $api->get( '/payment_methods/' . rawurlencode( $pm_id ) );
			$card = isset( $pm['card'] ) && is_array( $pm['card'] ) ? $pm['card'] : array();
			self::save_wc_token( $user_id, $pm_id, $card );
		} catch ( RuntimeException $e ) {
			wc_add_notice( esc_html( $e->getMessage() ), 'error' );
			wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
			exit;
		}

		wc_add_notice( __( 'Card saved successfully.', 'payjp-for-wc' ), 'success' );
		wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
		exit;
	}

	/**
	 * Get the stored PAY.JP Customer ID for a WordPress user.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return string PAY.JP Customer ID, or empty string if not found.
	 */
	public static function get_customer_id( int $user_id ): string {
		return (string) get_user_meta( $user_id, self::USER_META_CUSTOMER_ID, true );
	}

	/**
	 * Persist a PAY.JP Customer ID against a WordPress user.
	 *
	 * @param int    $user_id     WordPress user ID.
	 * @param string $customer_id PAY.JP Customer ID.
	 */
	public static function save_customer_id( int $user_id, string $customer_id ): void {
		update_user_meta( $user_id, self::USER_META_CUSTOMER_ID, $customer_id );
	}

	/**
	 * Return the existing PAY.JP Customer ID for the user, or create one via the API.
	 *
	 * @param int       $user_id         WordPress user ID.
	 * @param Payjp_API $api             Initialised API client.
	 * @param string    $idempotency_key Optional Idempotency-Key for creating the Customer.
	 *                                   Callers that can run at the same time pass the same
	 *                                   key, so PAY.JP creates one Customer for all of them.
	 * @return string PAY.JP Customer ID, or empty string on failure.
	 * @throws RuntimeException If the PAY.JP API returns an error.
	 */
	public static function get_or_create_customer( int $user_id, Payjp_API $api, string $idempotency_key = '' ): string {
		$customer_id = self::get_customer_id( $user_id );
		if ( $customer_id ) {
			return $customer_id;
		}

		$body = array();
		$user = get_userdata( $user_id );
		if ( $user instanceof WP_User ) {
			$body['email'] = $user->user_email;
		}

		$customer    = $api->post( '/customers', $body, null, $idempotency_key );
		$customer_id = isset( $customer['id'] ) && is_string( $customer['id'] ) ? $customer['id'] : '';

		if ( '' === $customer_id ) {
			return '';
		}

		// Keep a Customer that another request saved in the meantime. This is only a
		// fallback: add_user_meta() checks and inserts in two queries, so two requests
		// can both insert. Requests that must not create two Customers send the same
		// idempotency key instead (see customer_idempotency_key()).
		if ( false === add_user_meta( $user_id, self::USER_META_CUSTOMER_ID, $customer_id, true ) ) {
			wp_cache_delete( $user_id, 'user_meta' );
			$saved = self::get_customer_id( $user_id );
			if ( '' !== $saved ) {
				return $saved;
			}
			self::save_customer_id( $user_id, $customer_id );
		}

		return $customer_id;
	}

	/**
	 * Detach the PAY.JP PaymentMethod from the customer when its WC token is deleted.
	 *
	 * Fires on the woocommerce_payment_token_deleted action. Only acts on payjp_card tokens.
	 * Logs errors silently — WC has already removed the local token, so we don't block the user.
	 *
	 * @param int              $token_id WooCommerce token ID (unused; token object carries all needed data).
	 * @param WC_Payment_Token $token    The deleted WooCommerce token object.
	 */
	public static function on_token_deleted( int $token_id, WC_Payment_Token $token ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		if ( 'payjp_card' !== $token->get_gateway_id() ) {
			return;
		}

		$pm_id = $token->get_token();
		if ( ! $pm_id ) {
			return;
		}

		$api = new Payjp_API(
			Payjp_Settings::get_secret_key(),
			JP4WC_Logger::get_instance( 'payjp-for-wc', static fn() => (bool) Payjp_Settings::get( 'debug_log' ) )
		);

		try {
			$api->post( '/payment_methods/' . rawurlencode( $pm_id ) . '/detach', array() );
		} catch ( RuntimeException $e ) {
			// Log only; the WC token is already deleted so the user should not be blocked.
			JP4WC_Logger::get_instance( 'payjp-for-wc', static fn() => true )
				->log_error( 'Failed to detach PAY.JP payment method ' . $pm_id, null, $e );
		}
	}

	/**
	 * Create and persist a WooCommerce payment token from PAY.JP card data.
	 *
	 * @param int                  $user_id WordPress user ID.
	 * @param string               $pm_id   PAY.JP PaymentMethod ID.
	 * @param array<string, mixed> $card    Card data from PAY.JP API (brand, last4, exp_month, exp_year).
	 * @return WC_Payment_Token_CC The saved WooCommerce token.
	 */
	public static function save_wc_token( int $user_id, string $pm_id, array $card ): WC_Payment_Token_CC {
		// Return the existing WC token if this PM ID is already saved to avoid duplicates.
		$existing_tokens = WC_Payment_Tokens::get_customer_tokens( $user_id, 'payjp_card' );
		foreach ( $existing_tokens as $existing ) {
			if ( $existing instanceof WC_Payment_Token_CC && $existing->get_token() === $pm_id ) {
				return $existing;
			}
		}

		$token = new WC_Payment_Token_CC();
		$token->set_token( $pm_id );
		$token->set_gateway_id( 'payjp_card' );
		$token->set_user_id( $user_id );
		$token->set_card_type(
			strtolower(
				isset( $card['brand'] ) && is_string( $card['brand'] ) ? $card['brand'] : 'unknown'
			)
		);
		$token->set_last4(
			isset( $card['last4'] ) && is_string( $card['last4'] ) ? $card['last4'] : ''
		);
		$token->set_expiry_month(
			isset( $card['exp_month'] ) ? (string) $card['exp_month'] : ''
		);
		$token->set_expiry_year(
			isset( $card['exp_year'] ) ? (string) $card['exp_year'] : ''
		);
		$token->save();

		return $token;
	}

	/**
	 * Run the card steps that follow a confirmed payment: save the card when the
	 * order is flagged for it, and record the PaymentMethod on the order's subscriptions.
	 *
	 * Every path that confirms a card payment calls this: the return URL
	 * (WC_Gateway_Payjp_Card::after_payment_complete()), the payment_flow.succeeded and
	 * amount_capturable_updated webhooks, and the pending-payment poller. Whichever
	 * arrives first marks the order paid and the others stop at their is_paid() guards,
	 * so each path must run these steps itself (#42).
	 *
	 * @param WC_Order             $order WooCommerce order whose payment was confirmed.
	 * @param array<string, mixed> $flow  PAY.JP Payment Flow object.
	 * @param Payjp_API            $api   API client for the flow's environment.
	 */
	public static function after_card_payment( WC_Order $order, array $flow, Payjp_API $api ): void {
		if ( 'payjp_card' !== $order->get_payment_method() ) {
			return;
		}

		// A confirmed card payment always has a PaymentMethod. Without one there is
		// nothing to save or record, so make the gap visible instead of skipping it.
		if ( ! isset( $flow['payment_method_id'] ) || ! is_string( $flow['payment_method_id'] ) || '' === $flow['payment_method_id'] ) {
			if ( '1' === (string) $order->get_meta( '_payjp_save_card' ) && function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning(
					'PAY.JP: Card not saved after payment: the Payment Flow has no payment_method_id (order_id=' . $order->get_id() . ')',
					array( 'source' => 'payjp-for-wc' )
				);
			}
			self::note_card_not_retrieved( $order );
			return;
		}

		self::maybe_save_card_after_payment( $order, $flow, $api );

		if ( class_exists( 'Payjp_Subscriptions' ) ) {
			Payjp_Subscriptions::store_payment_method_on_subscriptions( $order, $flow );
		}
	}

	/**
	 * Tell the merchant that the card of a confirmed payment was not saved because
	 * PAY.JP did not give its details: the Payment Flow had no payment_method_id, or
	 * the webhook could not fetch the flow.
	 *
	 * Only subscription orders get notes. Their subscription is left without a card
	 * to renew with until the customer updates the payment method, and no other path
	 * records it: the rest stop at their is_paid() guards.
	 *
	 * @param WC_Order $order Order whose payment was confirmed.
	 */
	public static function note_card_not_retrieved( WC_Order $order ): void {
		if ( ! class_exists( 'Payjp_Subscriptions' ) || ! Payjp_Subscriptions::order_requires_saved_card( $order ) ) {
			return;
		}

		$note = __( 'PAY.JP: The card used for this payment could not be saved for subscription renewals, because its details could not be retrieved from PAY.JP. Ask the customer to update the payment method of the subscription.', 'payjp-for-wc' );
		$order->add_order_note( $note );
		Payjp_Subscriptions::add_note_to_subscriptions( $order, $note );
	}

	/**
	 * Attach the payment method from a completed order to the customer's saved cards,
	 * if the order is flagged for it: the customer ticked "save card", or the order
	 * belongs to a subscription that renews automatically (process_payment() forces it).
	 *
	 * Called through after_card_payment(). The flag is removed once the card is saved,
	 * so a second confirming path does nothing.
	 *
	 * @param WC_Order             $order WooCommerce order that just completed.
	 * @param array<string, mixed> $flow  PAY.JP Payment Flow object returned by the API.
	 * @param Payjp_API            $api   Initialised API client.
	 */
	public static function maybe_save_card_after_payment( WC_Order $order, array $flow, Payjp_API $api ): void {
		if ( '1' !== (string) $order->get_meta( '_payjp_save_card' ) ) {
			return;
		}

		$user_id = (int) $order->get_customer_id();
		if ( ! $user_id ) {
			return;
		}

		$pm_id = isset( $flow['payment_method_id'] ) && is_string( $flow['payment_method_id'] )
			? $flow['payment_method_id']
			: '';

		if ( ! $pm_id ) {
			return;
		}

		try {
			$attached = self::ensure_payment_method_attached( $user_id, $pm_id, $api );
			self::save_wc_token( $user_id, $pm_id, $attached['card'] );
		} catch ( RuntimeException $e ) {
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->warning(
					sprintf(
						/* translators: 1: PAY.JP PaymentMethod ID, 2: error message */
						__( 'PAY.JP: Failed to save card %1$s after payment: %2$s', 'payjp-for-wc' ),
						esc_html( $pm_id ),
						esc_html( $e->getMessage() )
					),
					array( 'source' => 'payjp-for-wc' )
				);
			}

			// A subscription renews with this card, so the merchant must see the failure.
			if ( class_exists( 'Payjp_Subscriptions' ) && Payjp_Subscriptions::order_requires_saved_card( $order ) ) {
				$note = sprintf(
					/* translators: %s: error message from PAY.JP */
					__( 'PAY.JP: The card used for this payment could not be saved for subscription renewals. The next renewal will try to save it again before charging. If that also fails, ask the customer to update the payment method of the subscription. Error: %s', 'payjp-for-wc' ),
					esc_html( $e->getMessage() )
				);
				$order->add_order_note( $note );
				Payjp_Subscriptions::add_note_to_subscriptions( $order, $note );
			}
			return;
		}

		$order->delete_meta_data( '_payjp_save_card' );
		$order->save();
	}

	/**
	 * Idempotency-Key for creating the Customer that a card is attached to.
	 *
	 * The return URL and the webhook can save the same card at the same time, before
	 * either has saved a Customer. Both derive this key from the card, so PAY.JP runs
	 * the creation once and returns that Customer to both: two Customers would leave
	 * the card on one and the user meta on the other, and every renewal would fail
	 * (#42). PAY.JP keeps a key for at least 24 hours; a key holds letters, digits,
	 * '-' and '_' only, up to 255 characters.
	 *
	 * @param int    $user_id WordPress user ID.
	 * @param string $pm_id   PAY.JP PaymentMethod ID.
	 * @return string Idempotency-Key.
	 */
	private static function customer_idempotency_key( int $user_id, string $pm_id ): string {
		$pm_part = (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $pm_id );
		return substr( 'payjp-for-wc-customer-' . $user_id . '-' . $pm_part, 0, 255 );
	}

	/**
	 * Make sure a PaymentMethod is attached to the user's PAY.JP Customer, so that it
	 * can be charged with customer_id while the customer is away (subscription renewals).
	 *
	 * The PaymentMethod's state decides what happens:
	 *   - Never attached: create the Customer if needed and attach the PaymentMethod.
	 *   - Attached to the user's Customer: nothing to do.
	 *   - Detached (the customer removed the card) or attached to another Customer:
	 *     throw. PAY.JP keeps customer_id after a detach and refuses to attach the
	 *     PaymentMethod again, so neither can be repaired.
	 *   - A response whose customer_id is missing or malformed: throw.
	 *
	 * If the attach call fails, the PaymentMethod is fetched again: another confirming
	 * path (webhook or return URL) may have attached it in the meantime.
	 *
	 * @param int       $user_id WordPress user ID.
	 * @param string    $pm_id   PAY.JP PaymentMethod ID.
	 * @param Payjp_API $api     Initialised API client.
	 * @return array{customer_id: string, card: array<string, mixed>, attached_now: bool}
	 *         The Customer ID, the card details, and whether this call attached the PaymentMethod.
	 * @throws RuntimeException If the PaymentMethod cannot be used with the user's Customer.
	 */
	public static function ensure_payment_method_attached( int $user_id, string $pm_id, Payjp_API $api ): array {
		$endpoint = '/payment_methods/' . rawurlencode( $pm_id );
		$pm       = $api->get( $endpoint );
		$card     = isset( $pm['card'] ) && is_array( $pm['card'] ) ? $pm['card'] : array();
		$state    = self::get_attachment_state( $pm, self::get_customer_id( $user_id ) );

		if ( 'attached' === $state ) {
			return array(
				'customer_id'  => self::get_customer_id( $user_id ),
				'card'         => $card,
				'attached_now' => false,
			);
		}

		if ( 'unattached' !== $state ) {
			throw new RuntimeException( self::get_attachment_error( $state ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where displayed.
		}

		$customer_id = self::get_or_create_customer( $user_id, $api, self::customer_idempotency_key( $user_id, $pm_id ) );
		if ( '' === $customer_id ) {
			throw new RuntimeException( __( 'Failed to create PAY.JP customer.', 'payjp-for-wc' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where displayed.
		}

		try {
			$api->post( $endpoint . '/attach', array( 'customer_id' => $customer_id ) );
		} catch ( RuntimeException $e ) {
			if ( 'attached' !== self::get_attachment_state( $api->get( $endpoint ), $customer_id ) ) {
				throw $e;
			}
		}

		return array(
			'customer_id'  => $customer_id,
			'card'         => $card,
			'attached_now' => true,
		);
	}

	/**
	 * Classify a PaymentMethod against the user's PAY.JP Customer.
	 *
	 * Fails closed: a PaymentMethod counts as attached only when its customer_id is a
	 * string equal to the user's Customer ID and it has not been detached. Only an
	 * explicit null customer_id means "never attached"; a missing or malformed field
	 * is 'invalid', so that nothing is attached or charged on a response we do not
	 * understand.
	 *
	 * @param array<string, mixed> $pm          PaymentMethod object from the PAY.JP API.
	 * @param string               $customer_id The user's PAY.JP Customer ID, or empty string.
	 * @return string 'attached', 'unattached', 'detached', 'other_customer' or 'invalid'.
	 */
	private static function get_attachment_state( array $pm, string $customer_id ): string {
		// PAY.JP sets detached_at when the card is detached; any value but null counts.
		if ( isset( $pm['detached_at'] ) ) {
			return 'detached';
		}

		if ( ! array_key_exists( 'customer_id', $pm ) ) {
			return 'invalid';
		}

		$owner = $pm['customer_id'];
		if ( null === $owner ) {
			return 'unattached';
		}

		if ( ! is_string( $owner ) || '' === $owner ) {
			return 'invalid';
		}

		if ( '' !== $customer_id && hash_equals( $customer_id, $owner ) ) {
			return 'attached';
		}

		return 'other_customer';
	}

	/**
	 * Message for a PaymentMethod that cannot be attached to the user's Customer.
	 *
	 * @param string $state 'detached', 'other_customer' or 'invalid' from get_attachment_state().
	 * @return string Translated message.
	 */
	private static function get_attachment_error( string $state ): string {
		if ( 'detached' === $state ) {
			return __( 'The card was removed from the customer\'s account.', 'payjp-for-wc' );
		}

		if ( 'invalid' === $state ) {
			return __( 'PAY.JP returned card details in an unexpected format.', 'payjp-for-wc' );
		}

		return __( 'The card belongs to a different PAY.JP customer.', 'payjp-for-wc' );
	}
}
