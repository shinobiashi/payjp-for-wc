<?php
/**
 * Credit card payment gateway via PAY.JP v2 Payment Widgets.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( class_exists( 'WC_Gateway_Payjp_Card' ) ) {
	return;
}

/**
 * Handles credit card payments using PAY.JP v2 Payment Widgets (embedded).
 *
 * Payment flow:
 *   1. process_payment() creates a PAY.JP Payment Flow and redirects to the
 *      WooCommerce order-pay page.
 *   2. payment_scripts() (base class) localises the client_secret on the
 *      order-pay page; receipt_page() renders the widget mount point.
 *   3. checkout-card.js mounts the payments.js widget and calls
 *      widgets.confirmPayment({ return_url }) on the "Pay now" button.
 *   4. PAY.JP handles 3-D Secure (if required) and redirects to the return URL.
 *   5. handle_return() (base class, template_redirect) verifies the Payment Flow
 *      server-side and calls $order->payment_complete().
 *
 * Saved card flow:
 *   - Logged-in customers may save cards via PAY.JP Setup Flow (add-payment-method page).
 *   - At checkout, saved tokens are listed; selecting one creates a Payment Flow
 *     with payment_method + confirm:true, succeeding immediately or falling back to 3DS.
 */
class WC_Gateway_Payjp_Card extends WC_Gateway_Payjp {

	/**
	 * Constructor: set gateway properties and initialize settings.
	 */
	public function __construct() {
		$this->id                 = 'payjp_card';
		$this->payjp_method       = 'card';
		$this->has_fields         = true;
		$this->method_title       = __( 'PAY.JP Credit Card', 'payjp-for-wc' );
		$this->method_description = __( 'Accept credit card payments via PAY.JP v2 Payment Widgets.', 'payjp-for-wc' );
		$this->supports           = array( 'products', 'refunds', 'tokenization', 'add_payment_method' );

		// Extend supports when WooCommerce Subscriptions is active.
		if ( class_exists( 'WC_Subscriptions' ) ) {
			$this->supports = array_merge(
				$this->supports,
				array(
					'subscriptions',
					'subscription_cancellation',
					'subscription_suspension',
					'subscription_reactivation',
					'subscription_amount_changes',
					'subscription_date_changes',
					'subscription_payment_method_change',
					'subscription_payment_method_change_customer',
					'subscription_payment_method_change_admin',
					'multiple_subscriptions',
				)
			);
		}

		$this->setup();

		// Remove tokenization support when the merchant has disabled card saving.
		if ( 'yes' !== $this->get_option( 'save_payment_methods', 'yes' ) ) {
			$this->supports = array_values(
				array_diff( $this->supports, array( 'tokenization', 'add_payment_method' ) )
			);
		}

		// payment_scripts() and handle_return() are registered by setup() via the base class.
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'setup_card_scripts' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'capture_payment' ) );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'cancel_order' ) );
	}

	// ── Template-method implementations ──────────────────────────────────────

	/**
	 * Initialize form fields, overriding the description default and adding a
	 * "save payment methods" toggle specific to card payments.
	 */
	public function init_form_fields(): void {
		parent::init_form_fields();
		$this->form_fields['description']['default'] = __(
			'After clicking "Place order", you will be taken to a secure page to enter your card details.',
			'payjp-for-wc'
		);
		$this->form_fields['save_payment_methods']   = array(
			'title'   => __( 'Save payment methods', 'payjp-for-wc' ),
			'type'    => 'checkbox',
			'label'   => __( 'Allow customers to save their card for future purchases', 'payjp-for-wc' ),
			'default' => 'yes',
		);
		$this->form_fields['capture_method']         = array(
			'title'    => __( 'Payment capture', 'payjp-for-wc' ),
			'type'     => 'select',
			'options'  => array(
				'automatic' => __( 'Capture immediately (recommended)', 'payjp-for-wc' ),
				'manual'    => __( 'Authorize only — capture when order is marked Completed', 'payjp-for-wc' ),
			),
			'default'  => 'automatic',
			'desc_tip' => false,
			'desc'     => __( 'Immediate: the card is charged at checkout. Authorize only: funds are reserved now and captured automatically when you set the order to Completed.', 'payjp-for-wc' ),
		);
	}

	/**
	 * Returns the script handle for the card checkout widget.
	 *
	 * @return string
	 */
	protected function get_checkout_script_handle(): string {
		return 'payjp-checkout-card';
	}

	/**
	 * Returns the compiled JS filename basename under build/frontend/.
	 *
	 * @return string
	 */
	protected function get_checkout_script_filename(): string {
		return 'checkout-card';
	}

	/**
	 * Returns the JS variable name for wp_localize_script.
	 *
	 * @return string
	 */
	protected function get_script_localize_var(): string {
		return 'payjpCardData';
	}

	/**
	 * Returns i18n strings passed to the card payment widget JS.
	 *
	 * @return array{payNow: string, processing: string}
	 */
	protected function get_script_i18n(): array {
		return array(
			'payNow'     => __( 'Pay now', 'payjp-for-wc' ),
			'processing' => __( 'Processing…', 'payjp-for-wc' ),
		);
	}

	/**
	 * Return the configured capture method: 'automatic' or 'manual'.
	 *
	 * @return string
	 */
	private function get_capture_method(): string {
		return 'manual' === $this->get_option( 'capture_method', 'automatic' ) ? 'manual' : 'automatic';
	}

	// ── Gateway-specific methods ──────────────────────────────────────────────

	/**
	 * Enqueue setup-card.js and localise it on the My Account add-payment-method page.
	 */
	public function setup_card_scripts(): void {
		if ( ! is_wc_endpoint_url( 'add-payment-method' ) ) {
			return;
		}
		if ( ! $this->is_available() ) {
			return;
		}
		if ( ! is_user_logged_in() ) {
			return;
		}

		$return_url = add_query_arg(
			'payjp-setup-return',
			'1',
			wc_get_account_endpoint_url( 'payment-methods' )
		);

		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external CDN; versioned by PAY.JP.
		wp_enqueue_script( 'payjp-payments-js', 'https://js.pay.jp/payments.js', array(), null, true );
		wp_enqueue_script(
			'payjp-setup-card',
			PAYJP_FOR_WC_URL . 'build/frontend/setup-card.js',
			array( 'payjp-payments-js' ),
			PAYJP_FOR_WC_VERSION,
			true
		);
		wp_localize_script(
			'payjp-setup-card',
			'payjpSetupData',
			array(
				'publicKey' => Payjp_Settings::get_public_key(),
				'returnUrl' => $return_url,
				'restUrl'   => rest_url( 'payjp/v2/setup-flow' ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'i18n'      => array(
					'addCard'      => __( 'Add card', 'payjp-for-wc' ),
					'processing'   => __( 'Processing…', 'payjp-for-wc' ),
					'errorGeneric' => __( 'An error occurred. Please try again.', 'payjp-for-wc' ),
				),
			)
		);
	}

	/**
	 * Render the payment form placeholder shown at WooCommerce checkout.
	 *
	 * On the checkout page, shows saved tokens and a "save for later" checkbox
	 * when the customer is logged in. The actual widget mounts on the order-pay
	 * page via receipt_page(). On the add-payment-method page, renders the
	 * setup widget mount point for setup-card.js.
	 */
	public function payment_fields(): void {
		if ( is_wc_endpoint_url( 'add-payment-method' ) ) {
			echo '<div id="payjp-setup-form"></div>';
			echo '<div id="payjp-setup-errors" role="alert" aria-live="polite"></div>';
			return;
		}

		if ( $this->description ) {
			echo wp_kses_post( wpautop( $this->description ) );
		}

		// A subscription saves the card anyway (#42); a checkbox would suggest a choice.
		$force_save = $this->checkout_requires_saved_card();

		if ( is_user_logged_in() && $this->supports( 'tokenization' ) ) {
			$this->tokenization_script();
			$this->saved_payment_methods();
			if ( ! $force_save ) {
				$this->save_payment_method_checkbox();
			}
		}

		if ( $force_save ) {
			$this->render_save_card_notice();
		}

		echo '<div class="wc-payment-form">';
		echo '<div id="payjp-card-form"></div>';
		echo '<div id="payjp-card-errors" role="alert" aria-live="polite"></div>';
		echo '</div>';
	}

	/**
	 * Create a PAY.JP Payment Flow for the order and redirect to the order-pay
	 * page where the payments.js widget will be rendered.
	 *
	 * When a saved token is selected, creates a Payment Flow with confirm:true
	 * for an immediate charge (or 3DS fallback via order-pay page).
	 *
	 * @param int $order_id WooCommerce order ID.
	 * @return array{result: string, redirect?: string}
	 */
	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( esc_html__( 'Unable to load the order for payment.', 'payjp-for-wc' ), 'error' );
			return array( 'result' => 'failure' );
		}

		// Checked ahead of every branch below, so saved-card charges and
		// subscription payment method changes are covered as well.
		if ( ! $this->ensure_supported_currency( $order ) ) {
			return array( 'result' => 'failure' );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce and WooCommerce Subscriptions verify their nonce before calling process_payment().
		$raw_token_id = isset( $_POST['wc-payjp_card-payment-token'] ) && is_string( $_POST['wc-payjp_card-payment-token'] )
			? sanitize_text_field( wp_unslash( $_POST['wc-payjp_card-payment-token'] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// "Change payment" in My Account passes the subscription itself. It is never
		// charged, whatever its total is (#75).
		if ( $order instanceof WC_Subscription ) {
			return $this->process_subscription_card_change( $order, $raw_token_id );
		}

		if ( ! $this->ensure_payable_order( $order ) ) {
			return array( 'result' => 'failure' );
		}

		// Always overwrite payment_method and payment_method_title to guarantee the
		// correct values are persisted. Block Checkout's update_order_from_request()
		// may fix the gateway ID (string call) without updating payment_method_title,
		// leaving a stale title even though the ID is already correct.
		$order->set_payment_method( $this->id );
		$order->set_payment_method_title( $this->get_title() );

		// WC checkout verifies nonce before calling process_payment; no further nonce check needed here.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		// Flag the order for card saving if the customer checked the checkbox.
		// Classic checkout sends the string 'true'; Block checkout (WC Blocks Store API)
		// serialises the JS boolean as '1', so both values must be accepted.
		$save_card_raw = isset( $_POST['wc-payjp_card-new-payment-method'] ) && is_string( $_POST['wc-payjp_card-new-payment-method'] )
			? sanitize_text_field( wp_unslash( $_POST['wc-payjp_card-new-payment-method'] ) )
			: '';
		$save_card     = 'true' === $save_card_raw || '1' === $save_card_raw;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// A subscription order with nothing to pay now, such as a free trial. PAY.JP
		// cannot charge zero; only record the card for the renewals.
		if ( 0 === (int) round( $order->get_total() )
			&& function_exists( 'wcs_order_contains_subscription' )
			&& wcs_order_contains_subscription( $order )
		) {
			return $this->process_free_subscription_order( $order, $raw_token_id );
		}

		if ( $raw_token_id && 'new' !== $raw_token_id ) {
			return $this->process_payment_with_token( $order, absint( $raw_token_id ) );
		}

		// A subscription renews with this card, so it is saved whatever the checkbox
		// says. Without it the renewal has no PAY.JP Customer to charge (#42).
		if ( ( $save_card && is_user_logged_in() ) || Payjp_Subscriptions::order_requires_saved_card( $order ) ) {
			$order->update_meta_data( '_payjp_save_card', '1' );
		}

		$amount = (int) round( $order->get_total() );

		if ( $amount < 50 ) {
			wc_add_notice(
				__( 'The minimum order amount for PAY.JP card payments is ¥50.', 'payjp-for-wc' ),
				'error'
			);
			return array( 'result' => 'failure' );
		}

		try {
			$capture_method = $this->get_capture_method();
			$flow           = $this->get_api()->post(
				'/payment_flows',
				array(
					'amount'               => $amount,
					'currency'             => 'jpy',
					'payment_method_types' => array( 'card' ),
					'capture_method'       => $capture_method,
				)
			);

			$flow_id       = isset( $flow['id'] ) && is_string( $flow['id'] ) ? $flow['id'] : '';
			$client_secret = isset( $flow['client_secret'] ) && is_string( $flow['client_secret'] ) ? $flow['client_secret'] : '';

			if ( ! $flow_id || ! $client_secret ) {
				wc_add_notice( esc_html__( 'PAY.JP returned an incomplete payment session. Please try again.', 'payjp-for-wc' ), 'error' );
				return array( 'result' => 'failure' );
			}

			$replaced = Payjp_Replaced_Flow::record( $order, $flow_id );
			$order->update_meta_data( '_payjp_payment_flow_id', $flow_id );
			$order->update_meta_data( '_payjp_client_secret', $client_secret );
			$order->update_meta_data( '_payjp_payment_method', 'card' );
			$order->update_meta_data( '_payjp_capture_method', $capture_method );
			// Record the environment the flow was created in so the pending-payment
			// poller can pick the matching secret key later (Issue #25).
			$order->update_meta_data( '_payjp_flow_livemode', Payjp_Settings::is_test_mode() ? '0' : '1' );
			$order->save();
			// Only now that the order has its new flow: the customer can still finish the
			// earlier one, for example on a PayPay screen left open (#78).
			Payjp_Replaced_Flow::cancel( $order, $replaced );

			return array(
				'result'   => 'success',
				'redirect' => $order->get_checkout_payment_url( true ),
			);
		} catch ( RuntimeException $e ) {
			wc_add_notice( esc_html( $e->getMessage() ), 'error' );
			return array( 'result' => 'failure' );
		}
	}

	/**
	 * Charge a previously saved payment token.
	 *
	 * Creates a Payment Flow with the stored PaymentMethod ID and confirm:true.
	 * If the charge succeeds without 3DS, the order is read again and completed
	 * immediately; an order cancelled or paid in another way during the charge is
	 * not completed, and the charge is refunded (#56).
	 * If 3DS is required (requires_action), falls back to the order-pay widget flow.
	 *
	 * @param WC_Order $order    WooCommerce order.
	 * @param int      $token_id WooCommerce Payment Token ID.
	 * @return array{result: string, redirect?: string}
	 */
	private function process_payment_with_token( WC_Order $order, int $token_id ): array {
		$token = WC_Payment_Tokens::get( $token_id );

		if ( ! $token
			|| $token->get_user_id() !== get_current_user_id()
			|| 'payjp_card' !== $token->get_gateway_id()
		) {
			wc_add_notice( esc_html__( 'Invalid payment token. Please try again.', 'payjp-for-wc' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$pm_id       = $token->get_token();
		$amount      = (int) round( $order->get_total() );
		$customer_id = Payjp_Token_Manager::get_customer_id( (int) $order->get_customer_id() );

		$capture_method = $this->get_capture_method();
		$payload        = array(
			'amount'            => $amount,
			'currency'          => 'jpy',
			'payment_method_id' => $pm_id,
			'confirm'           => true,
			'return_url'        => $this->build_return_url( $order ),
			'capture_method'    => $capture_method,
		);

		if ( $customer_id ) {
			$payload['customer_id'] = $customer_id;
		}

		try {
			$flow = $this->get_api()->post( '/payment_flows', $payload );
		} catch ( RuntimeException $e ) {
			wc_add_notice( esc_html( $e->getMessage() ), 'error' );
			return array( 'result' => 'failure' );
		}

		$flow_id       = isset( $flow['id'] ) && is_string( $flow['id'] ) ? $flow['id'] : '';
		$status        = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';
		$client_secret = isset( $flow['client_secret'] ) && is_string( $flow['client_secret'] ) ? $flow['client_secret'] : '';

		if ( ! $flow_id ) {
			wc_add_notice( esc_html__( 'PAY.JP returned an incomplete payment session. Please try again.', 'payjp-for-wc' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$flow_meta = array(
			'_payjp_payment_flow_id' => $flow_id,
			'_payjp_payment_method'  => 'card',
			'_payjp_capture_method'  => $capture_method,
			// Record the environment the flow was created in so the pending-payment
			// poller can pick the matching secret key later (Issue #25).
			'_payjp_flow_livemode'   => Payjp_Settings::is_test_mode() ? '0' : '1',
		);

		if ( 'succeeded' === $status ) {
			// As for a renewal: the order can have been cancelled, or paid in another
			// way, while it was charged, and completing the copy loaded before the
			// charge would undo that (#56). Read it again and check it; a charge the
			// order can no longer take is refunded.
			$stored = Payjp_Settings::reload_order( $order );
			if ( null === $stored
				|| ! Payjp_Settings::is_payable_status( $stored )
				|| Payjp_Settings::is_already_paid( $stored )
			) {
				self::refund_unapplied_payment( $stored ?? $order, $flow_id, $this->get_api(), 'PAY.JP' );
				if ( null !== $stored && $stored->is_paid() ) {
					return array(
						'result'   => 'success',
						'redirect' => $stored->get_checkout_order_received_url(),
					);
				}
				wc_add_notice( esc_html__( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );
				return array( 'result' => 'failure' );
			}

			// The stored order lacks the changes made to the loaded copy.
			$stored->set_payment_method( $this->id );
			$stored->set_payment_method_title( $this->get_title() );
			$replaced = Payjp_Replaced_Flow::record( $stored, $flow_id );
			foreach ( $flow_meta as $key => $value ) {
				$stored->update_meta_data( $key, $value );
			}
			$stored->save();
			$stored->payment_complete( $flow_id );
			// An earlier PayPay attempt can have left the order under watch.
			Payjp_Pending_Payment_Monitor::clear( $stored );
			$this->after_payment_complete( $stored, $flow );
			// After the order is completed, so that this request does not delay that (#78).
			Payjp_Replaced_Flow::cancel( $stored, $replaced );
			return array(
				'result'   => 'success',
				'redirect' => $stored->get_checkout_order_received_url(),
			);
		}

		// Explicit failure — surface an error immediately without redirecting. The order
		// keeps the flow it had.
		if ( in_array( $status, array( 'payment_failed', 'requires_payment_method' ), true ) ) {
			wc_add_notice( esc_html__( 'Payment failed. Please try a different card.', 'payjp-for-wc' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$replaced = Payjp_Replaced_Flow::record( $order, $flow_id );
		foreach ( $flow_meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}

		// 3DS or other action required — redirect to order-pay page for widget handling.
		if ( $client_secret ) {
			$order->update_meta_data( '_payjp_client_secret', $client_secret );
		}
		$order->save();
		Payjp_Replaced_Flow::cancel( $order, $replaced );

		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		);
	}

	/**
	 * After a confirmed payment, save the card if the order is flagged for it and
	 * record it on the order's subscriptions.
	 *
	 * @param WC_Order             $order WooCommerce order.
	 * @param array<string, mixed> $flow  PAY.JP Payment Flow object.
	 */
	protected function after_payment_complete( WC_Order $order, array $flow ): void {
		Payjp_Token_Manager::after_card_payment( $order, $flow, $this->get_api() );
	}

	/**
	 * Whether the card entered on this checkout will be saved for subscription renewals.
	 *
	 * The order-pay page knows its order; the checkout page only has the cart.
	 *
	 * @return bool
	 */
	private function checkout_requires_saved_card(): bool {
		if ( is_checkout_pay_page() ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			return $order instanceof WC_Order && Payjp_Subscriptions::order_requires_saved_card( $order );
		}

		return Payjp_Subscriptions::cart_requires_saved_card();
	}

	/**
	 * Tell the customer that the card will be saved for subscription renewals.
	 */
	private function render_save_card_notice(): void {
		printf(
			'<p class="payjp-save-card-notice">%s</p>',
			esc_html( Payjp_Subscriptions::get_save_card_notice() )
		);
	}

	/**
	 * Handle "Add payment method" from My Account.
	 *
	 * The setup-card.js script intercepts the form submit and handles the full
	 * Setup Flow in the browser. This method is only reached when JavaScript is
	 * unavailable; show an explicit error rather than silently looping.
	 *
	 * @return array{result: string}
	 */
	public function add_payment_method(): array {
		wc_add_notice(
			__( 'JavaScript is required to add a payment method. Please enable JavaScript and try again.', 'payjp-for-wc' ),
			'error'
		);
		return array( 'result' => 'failure' );
	}

	/**
	 * Capture a previously authorized (manual-capture) payment when the order is Completed.
	 *
	 * Fires on woocommerce_order_status_completed. Skips silently for orders that were
	 * charged immediately (capture_method = automatic) or already captured.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function capture_payment( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		if ( 'payjp_card' !== $order->get_payment_method() ) {
			return;
		}

		if ( 'manual' !== (string) $order->get_meta( '_payjp_capture_method' ) ) {
			return;
		}

		$flow_id = (string) $order->get_meta( '_payjp_payment_flow_id' );
		if ( ! $flow_id ) {
			return;
		}

		$logger = $this->get_logger();

		try {
			$this->get_api()->post(
				'/payment_flows/' . rawurlencode( $flow_id ) . '/capture',
				array()
			);
			/* translators: PAY.JP capture success note shown in WooCommerce order admin. */
			$order->add_order_note( __( 'PAY.JP: Payment captured successfully.', 'payjp-for-wc' ) );
			$logger->log_event( 'captured', $order_id, array( 'flow_id' => $flow_id ) );
		} catch ( RuntimeException $e ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: PAY.JP error message */
					__( 'PAY.JP: Payment capture failed — %s', 'payjp-for-wc' ),
					esc_html( $e->getMessage() )
				)
			);
			$logger->log_error( 'Capture failed', $order_id, $e );
		}
	}

	/**
	 * Cancel the PAY.JP Payment Flow when the WooCommerce order is cancelled.
	 *
	 * Fires on woocommerce_order_status_cancelled. Skips orders that do not
	 * belong to this gateway. Delegates to cancel_payment_flow() in the base class.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function cancel_order( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order || $this->id !== $order->get_payment_method() ) {
			return;
		}
		$this->cancel_payment_flow( $order, 'PAY.JP' );
	}

	/**
	 * Process a refund for a card order via the PAY.JP v2 Refunds API.
	 *
	 * @param int        $order_id WooCommerce order ID.
	 * @param float|null $amount   Refund amount. Omit (null) for a full refund.
	 * @param string     $reason   Free-text reason from the WooCommerce admin (not forwarded to PAY.JP).
	 * @return bool|\WP_Error True on success; WP_Error describing the failure.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|\WP_Error {
		return $this->do_refund( (int) $order_id, null !== $amount ? (float) $amount : null, 'PAY.JP' );
	}

	/**
	 * Change the card a subscription renews with (My Account → "Change payment").
	 *
	 * WooCommerce Subscriptions passes the subscription itself, not an order. Nothing
	 * is charged and nothing is sent to PAY.JP: the selected saved card is recorded for
	 * the renewals. A subscription that gets here in any other way (WooCommerce's pay
	 * form or the Store API, which WooCommerce Subscriptions refuses itself only since
	 * 9.5.0) is not a payment for one of its orders, so it is refused.
	 *
	 * @param WC_Subscription $subscription Subscription to change.
	 * @param string          $raw_token_id Selected WC payment token ID, or empty/'new' if none chosen.
	 * @return array{result: string, redirect?: string}
	 */
	private function process_subscription_card_change( WC_Subscription $subscription, string $raw_token_id ): array {
		if ( ! WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment ) {
			wc_add_notice( esc_html__( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$user_id = (int) $subscription->get_customer_id();
		$token   = $this->get_selected_subscription_card( $raw_token_id, $user_id );
		if ( ! $token ) {
			return array( 'result' => 'failure' );
		}

		Payjp_Subscriptions::store_card_on_subscription( $subscription, $token->get_token(), $user_id );

		// WooCommerce Subscriptions now changes the customer's other subscriptions, if asked to.
		add_filter( 'woocommerce_subscription_payment_gateway_supports', array( Payjp_Subscriptions::class, 'leave_out_unsupported_currency' ), 20, 3 );

		return array(
			'result'   => 'success',
			// WooCommerce Subscriptions filters this to the subscription's page.
			'redirect' => $this->get_return_url( $subscription ),
		);
	}

	/**
	 * Complete a subscription order with nothing to pay now (a free trial or a 100% coupon).
	 *
	 * No API charge is made. The selected saved card is recorded on the order's
	 * subscriptions; without that they would renew with the customer's default card,
	 * which can be a different one (#75).
	 *
	 * @param WC_Order $order        Zero-value order that contains a subscription.
	 * @param string   $raw_token_id Selected WC payment token ID, or empty/'new' if none chosen.
	 * @return array{result: string, redirect?: string}
	 */
	private function process_free_subscription_order( WC_Order $order, string $raw_token_id ): array {
		// payment_complete() would also take a cancelled order (#22).
		if ( ! Payjp_Settings::is_payable_status( $order ) ) {
			wc_add_notice( esc_html__( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$token = $this->get_selected_subscription_card( $raw_token_id, (int) $order->get_customer_id() );
		if ( ! $token ) {
			return array( 'result' => 'failure' );
		}

		// Before the order is completed: that activates the subscriptions.
		Payjp_Subscriptions::store_payment_method_on_subscriptions( $order, array( 'payment_method_id' => $token->get_token() ) );

		$order->payment_complete();
		return array(
			'result'   => 'success',
			'redirect' => $order->get_checkout_order_received_url(),
		);
	}

	/**
	 * Get the saved card selected for a subscription, adding a customer-facing notice
	 * when there is none that can be used.
	 *
	 * @param string $raw_token_id Selected WC payment token ID, or empty/'new' if none chosen.
	 * @param int    $customer_id  WordPress user ID of the subscription's customer.
	 * @return WC_Payment_Token|null
	 */
	private function get_selected_subscription_card( string $raw_token_id, int $customer_id ): ?WC_Payment_Token {
		if ( '' === $raw_token_id || 'new' === $raw_token_id ) {
			wc_add_notice(
				esc_html__( 'Please select a saved card for your subscription. To use a new card, first add it under Payment methods in My Account.', 'payjp-for-wc' ),
				'error'
			);
			return null;
		}

		$token = Payjp_Subscriptions::find_customer_card( $raw_token_id, $customer_id );
		if ( ! $token ) {
			wc_add_notice( esc_html__( 'Invalid payment token. Please try again.', 'payjp-for-wc' ), 'error' );
		}

		return $token;
	}

	/**
	 * Render the payments.js widget mount point on the WooCommerce order-pay page.
	 * Fired by the woocommerce_receipt_payjp_card action.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	public function receipt_page( int $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		// An unsupported currency also lands here: payment_scripts() does not enqueue the
		// widget for such an order, which would leave a "Pay now" button that does nothing.
		if ( ! $order->get_meta( '_payjp_client_secret' ) || ! Payjp_Settings::is_supported_currency( $order->get_currency() ) ) {
			// Headers are already sent at this point (inside the order-pay template),
			// so wp_safe_redirect() would fail. Render an inline error with a link instead.
			printf(
				'<p class="woocommerce-error">%s <a href="%s">%s</a></p>',
				esc_html__( 'Payment session expired.', 'payjp-for-wc' ),
				esc_url( wc_get_checkout_url() ),
				esc_html__( 'Return to checkout', 'payjp-for-wc' )
			);
			return;
		}
		// The card is entered on this page (Block Checkout shows no card form), so
		// repeat that it will be saved for the subscription.
		if ( Payjp_Subscriptions::order_requires_saved_card( $order ) ) {
			$this->render_save_card_notice();
		}
		?>
		<div id="payjp-card-receipt-form"></div>
		<div id="payjp-card-errors" role="alert" aria-live="polite"></div>
		<button id="payjp-card-pay-button" type="button" class="button alt wp-element-button">
			<?php esc_html_e( 'Pay now', 'payjp-for-wc' ); ?>
		</button>
		<p class="payjp-back-to-checkout">
			<a href="<?php echo esc_url( wc_get_checkout_url() ); ?>">
				&larr; <?php esc_html_e( 'Change payment method', 'payjp-for-wc' ); ?>
			</a>
		</p>
		<?php
	}
}
