<?php
/**
 * Abstract base class shared by all PAY.JP payment gateways.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;

if ( class_exists( 'WC_Gateway_Payjp' ) ) {
	return;
}

/**
 * Abstract PAY.JP gateway.
 * Provides shared constructor setup, availability check, API helper,
 * and template-method implementations of payment_scripts() and handle_return().
 *
 * Subclasses must implement:
 *   - get_checkout_script_handle()
 *   - get_script_localize_var()
 *   - get_script_i18n()
 *   - receipt_page()
 *   - process_payment()
 *   - cancel_order()
 *
 * Extends WC_Payment_Gateway (not _CC): tokenization helpers live on
 * WC_Payment_Gateway since WC 2.6; WC_Payment_Gateway_CC only adds the
 * classic-checkout card form renderer, which both gateways override.
 */
abstract class WC_Gateway_Payjp extends WC_Payment_Gateway {

	/**
	 * PAY.JP payment method slug: 'card' or 'paypay'.
	 * Subclasses must set this before calling setup().
	 *
	 * @var string
	 */
	protected string $payjp_method = '';

	/**
	 * Initialize shared gateway properties and register shared frontend hooks.
	 * Must be called from each subclass constructor after setting id and payjp_method.
	 */
	protected function setup(): void {
		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		// Wrap in a void closure: process_admin_options() returns bool but
		// action callbacks must not return values (PHPStan rule).
		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			function () {
				$this->process_admin_options();
				// Keep payjp_settings['enabled_methods'] in sync when the individual
				// gateway settings page is saved, so neither source of truth diverges.
				$this->sync_enabled_to_shared_settings();
			}
		);

		// Shared frontend hooks — subclasses only need to register receipt_page.
		add_action( 'wp_enqueue_scripts', array( $this, 'payment_scripts' ) );
		add_action( 'template_redirect', array( $this, 'handle_return' ) );
	}

	/**
	 * After saving individual gateway options, propagate the 'enabled' state
	 * back to payjp_settings['enabled_methods'] so the unified PAY.JP settings
	 * page always reflects the current state.
	 */
	private function sync_enabled_to_shared_settings(): void {
		$is_enabled = 'yes' === $this->get_option( 'enabled' );
		$settings   = Payjp_Settings::get_all();
		// Seed from get_enabled_methods() so the full, correctly-derived list is
		// used (handles upgrade from pre-Phase-2, fresh install, and saved state)
		// rather than silently discarding other gateways when the key is absent.
		$methods = Payjp_Settings::get_enabled_methods();

		if ( $is_enabled ) {
			if ( ! in_array( $this->payjp_method, $methods, true ) ) {
				$methods[] = $this->payjp_method;
			}
		} else {
			$methods = array_values( array_diff( $methods, array( $this->payjp_method ) ) );
		}

		$settings['enabled_methods'] = $methods;
		update_option( Payjp_Settings::OPTION_KEY, $settings );
		Payjp_Settings::flush_cache();
	}

	/**
	 * Common form fields for all PAY.JP gateways.
	 * Subclasses may override and call parent to merge additional fields.
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Enable/Disable', 'payjp-for-wc' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable this payment method', 'payjp-for-wc' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Title', 'payjp-for-wc' ),
				'type'        => 'text',
				'description' => __( 'Payment method title shown to the customer at checkout.', 'payjp-for-wc' ),
				'default'     => $this->method_title,
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Description', 'payjp-for-wc' ),
				'type'        => 'textarea',
				/* translators: Admin tooltip for payment method description field. */
				'description' => __( 'Payment method description shown to the customer at checkout. Basic HTML tags are supported (e.g. &lt;strong&gt;, &lt;a&gt;, &lt;br&gt;).', 'payjp-for-wc' ),
				'default'     => '',
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Available when the parent check passes, the currency is one PAY.JP can charge,
	 * the method is enabled in shared settings, and API keys are configured.
	 *
	 * Block Checkout follows this too: Payjp_Blocks_Integration::is_active() delegates here.
	 */
	public function is_available(): bool {
		if ( ! parent::is_available() ) {
			return false;
		}

		if ( ! Payjp_Settings::is_supported_currency( $this->get_checkout_currency() ) ) {
			return false;
		}

		if ( ! Payjp_Settings::is_method_enabled( $this->payjp_method ) ) {
			return false;
		}

		if ( ! Payjp_Settings::get_public_key() || ! Payjp_Settings::get_secret_key() ) {
			return false;
		}

		return true;
	}

	/**
	 * Get the currency the customer is paying in right now.
	 *
	 * With the order-pay query var this is the order's currency, which can differ from
	 * the store's under a multi-currency plugin or after the store currency was changed.
	 * Otherwise get_woocommerce_currency() applies, so a multi-currency plugin's filter
	 * is honored. The order lookup mirrors WC_Payment_Gateway::get_order_total().
	 */
	private function get_checkout_currency(): string {
		$order_id = absint( get_query_var( 'order-pay' ) );
		$order    = 0 < $order_id ? wc_get_order( $order_id ) : false;

		return $order ? $order->get_currency() : get_woocommerce_currency();
	}

	/**
	 * Reject an order whose currency PAY.JP cannot charge, adding a customer-facing notice.
	 *
	 * Passing is_available() does not prove the order's currency. A Store API payment for
	 * an existing order has no order-pay query var, so the store currency is judged instead,
	 * and an order-pay query var on a new checkout names a different order. Call this before
	 * anything is sent to PAY.JP: the order total would otherwise be charged as yen, unconverted.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool True when the order can be paid through PAY.JP.
	 */
	protected function ensure_supported_currency( WC_Order $order ): bool {
		if ( Payjp_Settings::is_supported_currency( $order->get_currency() ) ) {
			return true;
		}

		wc_add_notice(
			esc_html__( 'PAY.JP supports only Japanese yen (JPY). Please choose another payment method.', 'payjp-for-wc' ),
			'error'
		);

		return false;
	}

	/**
	 * Reject an order that a PAY.JP payment could not complete, or that already holds
	 * a payment (see Payjp_Settings::is_already_paid()), adding a customer-facing notice.
	 *
	 * WooCommerce lets the customer pay while WC_Order::needs_payment() is true, which
	 * reads only woocommerce_valid_order_statuses_for_payment. An order in a status the
	 * store adds to that filter alone would be charged first and refused afterwards. A
	 * store can also make payment_complete() move the order to a status it adds to both
	 * payment filters; needs_payment() stays true for that order, and it would be charged
	 * a second time. Call this before anything is sent to PAY.JP (#79).
	 *
	 * Do not pass a subscription, as for a payment method change: its own status is not
	 * one a payment can complete.
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return bool True when a PAY.JP payment may be started for the order.
	 */
	protected function ensure_payable_order( WC_Order $order ): bool {
		$already_paid = false;

		if ( Payjp_Settings::is_payable_status( $order ) ) {
			// Also an order on hold for a payment of another amount: it waits for the
			// store, not for a second payment (#74).
			$already_paid = Payjp_Settings::is_already_paid( $order ) || Payjp_Flow_Amount::is_held( $order );
			if ( ! $already_paid ) {
				return true;
			}
		}

		// The notice does not tell the store which status was refused, or why.
		$this->get_logger()->log_event(
			'payment_refused',
			$order->get_id(),
			array(
				'order_status' => $order->get_status(),
				'already_paid' => $already_paid ? 'yes' : 'no',
			)
		);
		wc_add_notice( esc_html__( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );

		return false;
	}

	/**
	 * Put a new Payment Flow on the order, and cancel the flow it replaces (#78).
	 *
	 * The order is read again first: while PAY.JP created the flow, the customer can
	 * have finished the earlier one, or started over in another tab. An order that is
	 * paid by now keeps its payment, and the new flow is cancelled instead. A flow that
	 * another tab put on the order is replaced like any other.
	 *
	 * @param WC_Order              $order   Order as loaded before the flow was created.
	 * @param string                $flow_id ID of the new flow.
	 * @param array<string, string> $meta    Order meta to save with the flow ID.
	 * @return array{result: string, redirect?: string} Result for process_payment().
	 */
	protected function start_flow( WC_Order $order, string $flow_id, array $meta ): array {
		$stored = Payjp_Settings::reload_order( $order );
		if ( null === $stored
			|| ! Payjp_Settings::is_payable_status( $stored )
			|| Payjp_Settings::is_already_paid( $stored )
			|| Payjp_Flow_Amount::is_held( $stored )
		) {
			Payjp_Replaced_Flow::discard( $order, $flow_id );
			return $this->get_unpayable_order_result( $stored );
		}

		// Always overwrite payment_method and payment_method_title to guarantee the
		// correct values are persisted. Block Checkout's update_order_from_request()
		// may fix the gateway ID (string call) without updating payment_method_title,
		// leaving the title of the other gateway even though the ID is already correct.
		$stored->set_payment_method( $this->id );
		$stored->set_payment_method_title( $this->get_title() );
		$replaced = Payjp_Replaced_Flow::record( $stored, $flow_id );
		$stored->update_meta_data( '_payjp_payment_flow_id', $flow_id );
		foreach ( $meta as $key => $value ) {
			$stored->update_meta_data( $key, $value );
		}
		// Record the environment the flow was created in so the pending-payment
		// poller can pick the matching secret key later (Issue #25).
		$stored->update_meta_data( '_payjp_flow_livemode', Payjp_Settings::is_test_mode() ? '0' : '1' );
		$stored->save();
		// Only now that the order has its new flow: the customer can still finish the
		// earlier one, for example on a PayPay screen left open.
		Payjp_Replaced_Flow::cancel( $stored, $replaced );

		return array(
			'result'   => 'success',
			'redirect' => $stored->get_checkout_payment_url( true ),
		);
	}

	/**
	 * Result of process_payment() for an order that could not take the new payment,
	 * because it changed while PAY.JP was asked.
	 *
	 * @param WC_Order|null $stored The order as stored now, or null when it could not be read.
	 * @return array{result: string, redirect?: string}
	 */
	protected function get_unpayable_order_result( ?WC_Order $stored ): array {
		// On hold for a payment of another amount: the customer has paid here as well (#74).
		if ( null !== $stored && ( $stored->is_paid() || Payjp_Flow_Amount::is_held( $stored ) ) ) {
			return array(
				'result'   => 'success',
				'redirect' => $stored->get_checkout_order_received_url(),
			);
		}

		wc_add_notice( esc_html__( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );
		return array( 'result' => 'failure' );
	}

	/**
	 * Get a Payjp_API instance initialized with the currently active secret key and logger.
	 */
	protected function get_api(): Payjp_API {
		return new Payjp_API( Payjp_Settings::get_secret_key(), $this->get_logger() );
	}

	/**
	 * Get the shared JP4WC_Logger instance for this plugin.
	 */
	protected function get_logger(): JP4WC_Logger {
		return JP4WC_Logger::get_instance(
			'payjp-for-wc',
			static fn() => (bool) Payjp_Settings::get( 'debug_log' )
		);
	}

	// ── Template-method hooks for payment_scripts() ───────────────────────────

	/**
	 * WordPress script handle passed to wp_enqueue_script / wp_localize_script.
	 * Example: 'payjp-checkout-card'.
	 *
	 * @return string
	 */
	abstract protected function get_checkout_script_handle(): string;

	/**
	 * Basename of the compiled JS file under build/frontend/ (without .js).
	 * Example: 'checkout-card'.
	 *
	 * @return string
	 */
	abstract protected function get_checkout_script_filename(): string;

	/**
	 * JavaScript variable name used by wp_localize_script.
	 * Example: 'payjpCardData'.
	 *
	 * @return string
	 */
	abstract protected function get_script_localize_var(): string;

	/**
	 * I18n strings passed to the payment widget JS.
	 *
	 * @return array{payNow: string, processing: string}
	 */
	abstract protected function get_script_i18n(): array;

	// ── Shared frontend methods ───────────────────────────────────────────────

	/**
	 * Enqueue payments.js (CDN) and the gateway-specific widget script.
	 * On the order-pay page, validates order ownership before enqueuing so only
	 * the gateway that owns the order enqueues its scripts (prevents duplicate
	 * CDN requests when multiple PAY.JP gateways are active).
	 * Localises Payment Flow data for the widget on the order-pay page.
	 * Registered on wp_enqueue_scripts by setup().
	 */
	public function payment_scripts(): void {
		if ( ! is_checkout() && ! is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}
		if ( ! $this->is_available() ) {
			return;
		}

		$script_handle = $this->get_checkout_script_handle();

		if ( is_wc_endpoint_url( 'order-pay' ) ) {
			// Resolve order before enqueuing: skip if this gateway does not own the order.
			$order_id = absint( get_query_var( 'order-pay' ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- order key validated against DB below.
			$order_key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
			$order     = wc_get_order( $order_id );

			if ( ! $order || $order->get_order_key() !== $order_key || $this->id !== $order->get_payment_method() ) {
				return;
			}

			$client_secret = self::get_client_secret( $order );

			if ( '' === $client_secret ) {
				return;
			}

			wp_enqueue_style(
				'payjp-receipt',
				PAYJP_FOR_WC_URL . 'assets/css/payjp-receipt.css',
				array(),
				PAYJP_FOR_WC_VERSION
			);
			// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external CDN; versioned by PAY.JP.
			wp_enqueue_script( 'payjp-payments-js', 'https://js.pay.jp/payments.js', array(), null, true );
			wp_enqueue_script(
				$script_handle,
				PAYJP_FOR_WC_URL . 'build/frontend/' . $this->get_checkout_script_filename() . '.js',
				array( 'payjp-payments-js' ),
				PAYJP_FOR_WC_VERSION,
				true
			);
			wp_localize_script(
				$script_handle,
				$this->get_script_localize_var(),
				array(
					'publicKey'      => Payjp_Settings::get_public_key(),
					'clientSecret'   => $client_secret,
					'returnUrl'      => $this->build_return_url( $order ),
					'billingDetails' => array(
						'email' => $order->get_billing_email(),
						'phone' => $order->get_billing_phone(),
					),
					'i18n'           => $this->get_script_i18n(),
				)
			);
			return;
		}

		// Checkout page: enqueue scripts for the payment option display.
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external CDN; versioned by PAY.JP.
		wp_enqueue_script( 'payjp-payments-js', 'https://js.pay.jp/payments.js', array(), null, true );
		wp_enqueue_script(
			$script_handle,
			PAYJP_FOR_WC_URL . 'build/frontend/' . $this->get_checkout_script_filename() . '.js',
			array( 'payjp-payments-js' ),
			PAYJP_FOR_WC_VERSION,
			true
		);
	}

	/**
	 * Get the client secret that the payment widget needs on the order-pay page.
	 *
	 * @param WC_Order $order Order being paid.
	 * @return string Empty when the order has no flow of its own (#104).
	 */
	protected static function get_client_secret( WC_Order $order ): string {
		return '' === Payjp_Replaced_Flow::get_own_flow_id( $order )
			? ''
			: (string) $order->get_meta( '_payjp_client_secret' );
	}

	/**
	 * Handle the PAY.JP return redirect after confirmPayment().
	 * Verifies the Payment Flow server-side, then marks the order complete.
	 * Only processes returns for orders belonging to this gateway ($this->id).
	 * Registered on template_redirect by setup().
	 */
	public function handle_return(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- return URL set by PAY.JP; validated via order key + server-side API call.
		if ( empty( $_GET['payjp-return'] ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$url_order_id = absint( $_GET['order_id'] ?? 0 );
		$order_key    = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$order = $url_order_id ? wc_get_order( $url_order_id ) : false;

		if ( ! $order || $order->get_order_key() !== $order_key ) {
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Order belongs to another PAY.JP gateway — let its handle_return() run.
		if ( $this->id !== $order->get_payment_method() ) {
			return;
		}

		// The webhook can have completed the order with this flow, into a status the
		// store added that is neither paid nor payable, or be doing so right now (#112).
		$own_flow_id = Payjp_Replaced_Flow::get_own_flow_id( $order );
		if ( '' !== $own_flow_id && Payjp_Settings::is_in_store_status( $order ) ) {
			$order = Payjp_Settings::wait_for_transaction( $order, $own_flow_id ) ?? $order;
			if ( Payjp_Settings::is_in_store_status( $order ) && Payjp_Settings::is_advanced_by_flow( $order, $own_flow_id ) ) {
				wp_safe_redirect( $order->get_checkout_order_received_url() );
				exit;
			}
		}

		if ( $order->is_paid() ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		// Only orders still awaiting payment may be advanced by this handler.
		// Without this allow-list, revisiting this URL for an order that was since
		// cancelled (and possibly refunded via do_refund()/cancel_payment_flow(),
		// which cannot change the PAY.JP Payment Flow status away from 'succeeded')
		// would fall through to payment_complete() below — reviving a cancelled
		// order to 'processing', since WooCommerce's default payment-complete
		// status list includes 'cancelled'. A status the store adds to both
		// WooCommerce payment status filters is accepted too (#58).
		if ( ! Payjp_Settings::is_payable_status( $order ) ) {
			wc_add_notice( __( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// Authoritative flow ID comes from order meta, not the URL. The succeeded flow of
		// the parent order must not complete a renewal that has a copy of its ID (#104).
		$flow_id = Payjp_Replaced_Flow::get_own_flow_id( $order );
		if ( ! $flow_id ) {
			wc_add_notice( __( 'Payment verification failed. Please contact support.', 'payjp-for-wc' ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		// The webhook or an earlier visit may already have completed the order
		// with this flow while leaving it in a status is_paid() does not count (#58).
		if ( Payjp_Settings::is_completed_by_flow( $order, $flow_id ) ) {
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		$order_id = $order->get_id();  // verified against $url_order_id; use typed int from WC_Order.
		$logger   = $this->get_logger();

		try {
			$flow = $this->get_api()->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id );
		} catch ( RuntimeException $e ) {
			// Payjp_API already logged this exception before rethrowing; no duplicate log here.
			wc_add_notice( esc_html( $e->getMessage() ), 'error' );
			wp_safe_redirect( wc_get_checkout_url() );
			exit;
		}

		$status = (string) ( $flow['status'] ?? '' );

		if ( in_array( $status, array( 'succeeded', 'requires_capture' ), true ) ) {
			// The checks above ran before PAY.JP was asked. Meanwhile the order can
			// have been cancelled, and completing the copy loaded above would undo
			// that (#56): read it again and check it the same way.
			$stored = Payjp_Settings::reload_order( $order );

			// The webhook may be completing it right now (#112). What follows looks at
			// the order as it is after the wait.
			if ( null !== $stored && Payjp_Settings::is_in_store_status( $stored ) ) {
				$stored = Payjp_Settings::wait_for_transaction( $stored, $flow_id );
			}
			if ( null === $stored ) {
				$logger->log_error( 'handle_return: the order could not be read again (flow_id=' . $flow_id . ')', $order_id, null );
				wc_add_notice( __( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );
				wp_safe_redirect( wc_get_checkout_url() );
				exit;
			}
			$order = $stored;

			// The webhook completed the order while PAY.JP was asked. Unlike the
			// checks above, completion by this flow is looked at before the
			// payable statuses: payment_complete() can move the order to a status
			// the store adds that is neither paid nor payable. In such a status the
			// transaction ID is enough: an authorized order for downloads only has no
			// paid date.
			$in_store_status   = Payjp_Settings::is_in_store_status( $order );
			$completed_by_flow = Payjp_Settings::is_completed_by_flow( $order, $flow_id )
				|| ( $in_store_status && Payjp_Settings::is_advanced_by_flow( $order, $flow_id ) );

			// The customer started over or chose another payment method meanwhile, in
			// another tab. The order must not be completed with this flow, and when it
			// is paid by now, this is a second payment (#78).
			if ( ! $completed_by_flow && $flow_id !== (string) $order->get_meta( '_payjp_payment_flow_id' ) ) {
				Payjp_Replaced_Flow::settle( $order, $flow_id, $flow, $this->get_api() );

				// The payment can have been kept, also for an order in a status the store
				// adds (#114). Do not ask for another one.
				if ( Payjp_Settings::is_past_payment( Payjp_Settings::reload_order( $order ) ?? $order ) ) {
					wp_safe_redirect( $order->get_checkout_order_received_url() );
					exit;
				}
				wc_add_notice( __( 'Payment was not completed. Please try again.', 'payjp-for-wc' ), 'error' );
				wp_safe_redirect( wc_get_checkout_url() );
				exit;
			}

			if ( $completed_by_flow || $order->is_paid() ) {
				wp_safe_redirect( $order->get_checkout_order_received_url() );
				exit;
			}

			// The store moved the order on, and this payment is not on it. That is not a
			// reason to refund (#112): the store is told and decides. The customer has
			// paid, so do not ask for another payment.
			if ( $in_store_status ) {
				Payjp_Webhook_Handler::alert_payment_not_applied( $order, $flow_id, $flow );
				wp_safe_redirect( $order->get_checkout_order_received_url() );
				exit;
			}

			if ( ! Payjp_Settings::is_payable_status( $order ) ) {
				$this->release_flow_of_closed_order( $order, $flow_id );
				wc_add_notice( __( 'This order can no longer be paid.', 'payjp-for-wc' ), 'error' );
				wp_safe_redirect( wc_get_checkout_url() );
				exit;
			}
		}

		if ( 'succeeded' === $status ) {
			// The order was paid with this flow, refunded and set back to awaiting
			// payment; this URL was opened again (#89).
			if ( Payjp_Settings::is_flow_fully_refunded( $order, $flow_id, $flow ) ) {
				self::note_refunded_flow( $order, $flow_id );
				wc_add_notice( __( 'Payment was not completed. Please try again.', 'payjp-for-wc' ), 'error' );
				wp_safe_redirect( wc_get_checkout_url() );
				exit;
			}

			// Paid with another amount than the order total: on hold, and the store decides (#74).
			if ( Payjp_Flow_Amount::hold_if_different( $order, $flow_id, $flow, fn() => $this->after_payment_complete( $order, $flow ) ) ) {
				wp_safe_redirect( $order->get_checkout_order_received_url() );
				exit;
			}

			$order->payment_complete( $flow_id );
			Payjp_Pending_Payment_Monitor::clear( $order );
			$logger->log_event( 'succeeded', $order_id, array( 'flow_id' => $flow_id ) );
			$this->after_payment_complete( $order, $flow );
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		if ( 'requires_capture' === $status ) {
			// Authorized by the webhook meanwhile: keep what the store changed since (#95).
			if ( Payjp_Settings::is_changed_after_authorization( $order, $flow_id ) ) {
				wp_safe_redirect( $order->get_checkout_order_received_url() );
				exit;
			}

			// As for a payment that succeeded (#74).
			if ( Payjp_Flow_Amount::hold_if_different( $order, $flow_id, $flow, fn() => $this->after_payment_complete( $order, $flow ) ) ) {
				Payjp_Replaced_Flow::check_applied_authorization( $order, $flow_id, $this->get_api() );
				wp_safe_redirect( $order->get_checkout_order_received_url() );
				exit;
			}

			// The store can have changed the payment method while PAY.JP was asked (#95).
			Payjp_Loader::restore_payment_method( $order );
			// Persist the flow ID as the transaction ID so the order retains
			// a reference to the PAY.JP Payment Flow for later capture or refund.
			$order->set_transaction_id( $flow_id );
			$order->save();
			// Set to "processing" so the merchant can fulfil and then Complete the order,
			// which triggers capture_payment(). "on-hold" implies a problem to customers.
			/* translators: PAY.JP order note shown in WooCommerce admin for manual-capture orders */
			$order->update_status( 'processing', __( 'PAY.JP authorised. Payment will be captured when the order is marked Completed.', 'payjp-for-wc' ) );
			Payjp_Pending_Payment_Monitor::clear( $order );
			$logger->log_event( 'authorized', $order_id, array( 'flow_id' => $flow_id ) );
			$this->after_payment_complete( $order, $flow );
			Payjp_Replaced_Flow::check_applied_authorization( $order, $flow_id, $this->get_api() );
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		// Payment methods such as PayPay confirm asynchronously: the user is redirected
		// back while PAY.JP's backend is still processing. Both 'requires_action' and
		// 'processing' mean the payment is still in flight on the PAY.JP side —
		// redirect to the thank-you page and let the payment_flow.succeeded webhook
		// call payment_complete() a few seconds later.
		// NOTE: 'processing' must be handled here explicitly; without it, a flow that
		// transitions requires_action → processing before the customer returns would
		// fall through to the error path below, showing a false "payment failed" UX
		// and risking duplicate orders while PAY.JP still settles the payment.
		if ( in_array( $status, array( 'requires_action', 'processing' ), true ) ) {
			$logger->log_event(
				'payment_pending_confirmation',
				$order_id,
				array(
					'flow_id'     => $flow_id,
					'flow_status' => $status,
				)
			);
			$order->add_order_note(
				__( 'PAY.JP payment is awaiting confirmation. Order will be updated automatically via webhook.', 'payjp-for-wc' )
			);
			// Hold WooCommerce's unpaid-order auto-cancellation and start status
			// polling as a fallback for undelivered webhooks (Issue #25).
			Payjp_Pending_Payment_Monitor::start( $order );
			wp_safe_redirect( $order->get_checkout_order_received_url() );
			exit;
		}

		$logger->log_event( 'payment_incomplete', $order_id, array( 'flow_status' => $status ) );
		wc_add_notice( __( 'Payment was not completed. Please try again.', 'payjp-for-wc' ), 'error' );
		// A cancelled flow cannot be paid any more, for example because the store changed
		// the total (#74). The cart can be empty or differ from the order by then.
		wp_safe_redirect( 'canceled' === $status ? self::get_pay_again_url( $order ) : wc_get_checkout_url() );
		exit;
	}

	/**
	 * Where the customer can start a new payment for the order: its payment page, or the
	 * checkout when the order cannot be paid there.
	 *
	 * @param WC_Order $order Order.
	 */
	protected static function get_pay_again_url( WC_Order $order ): string {
		return $order->needs_payment() ? $order->get_checkout_payment_url() : wc_get_checkout_url();
	}

	/**
	 * Called once the Payment Flow is confirmed: after $order->payment_complete() for
	 * 'succeeded', and after the order moves to processing for 'requires_capture'
	 * (manual capture). Subclasses may override to perform post-payment actions such
	 * as saving a card token. The webhook and the poller confirm payments without this
	 * method and call Payjp_Token_Manager::after_card_payment() themselves.
	 *
	 * @param WC_Order             $order WooCommerce order.
	 * @param array<string, mixed> $flow  PAY.JP Payment Flow object.
	 */
	protected function after_payment_complete( WC_Order $order, array $flow ): void {}

	/**
	 * Cancel or refund the PAY.JP payment of a cancelled order.
	 * Registered on woocommerce_order_status_cancelled by each subclass.
	 *
	 * @param int $order_id WooCommerce order ID.
	 */
	abstract public function cancel_order( int $order_id ): void;

	/**
	 * Tell the store, when it completes an order, that an authorization of this gateway
	 * is left uncaptured on it because the order has another payment method now (#95).
	 *
	 * Nothing is captured: the store can have received the money in the other way. Up to
	 * 1.0.5 an authorization could also move an order on without putting the payment
	 * method back, and nothing on the order tells the two cases apart.
	 *
	 * The store is told again each time it completes the order: the authorization is
	 * still there.
	 *
	 * @param WC_Order $order      Completed order with a payment method other than this gateway.
	 * @param string   $note_label Gateway-specific label for the order note, e.g. "PAY.JP".
	 */
	protected function report_left_over_authorization( WC_Order $order, string $note_label ): void {
		$flow_id = $this->get_left_over_authorization( $order, $note_label );
		if ( '' === $flow_id ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: Gateway label (e.g. "PAY.JP"), 2: PAY.JP Payment Flow ID. */
				__( '%1$s: This order has an authorization that was NOT captured, because the payment method of the order is no longer PAY.JP. If the order was not paid in another way, capture the payment on the PAY.JP dashboard before the authorization expires. If it was, cancel the authorization there. (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
				esc_html( $note_label ),
				esc_html( $flow_id )
			)
		);
		Payjp_Admin_Notifier::send_alert(
			$order,
			__( 'PAY.JP authorization was not captured for a completed order — action required', 'payjp-for-wc' ),
			array(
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
				__( 'This order has an authorization that was not captured, because the payment method of the order is no longer PAY.JP. If the order was not paid in another way, capture the payment on the PAY.JP dashboard before the authorization expires. If it was, cancel the authorization there.', 'payjp-for-wc' ),
			)
		);
		$this->get_logger()->log_error( 'Order completed with an authorization that was not captured (flow_id=' . $flow_id . ')', $order->get_id(), null );
	}

	/**
	 * Void an authorization of this gateway that is left on a cancelled order with
	 * another payment method (#95). That only releases the customer's funds. A payment
	 * that was captured is not refunded: the order was moved to another payment method.
	 *
	 * @param WC_Order $order      Cancelled order with a payment method other than this gateway.
	 * @param string   $note_label Gateway-specific label for order notes, e.g. "PAY.JP".
	 */
	protected function void_left_over_authorization( WC_Order $order, string $note_label ): void {
		$flow_id = $this->get_left_over_authorization( $order, $note_label );
		if ( '' === $flow_id ) {
			return;
		}

		$result = $this->cancel_flow( $order, $flow_id, $note_label );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Gateway label (e.g. "PAY.JP"), 2: API error message. */
					__( '%1$s: Payment cancellation failed — %2$s', 'payjp-for-wc' ),
					esc_html( $note_label ),
					esc_html( $result->get_error_message() )
				)
			);
			$this->get_logger()->log_error( 'Left-over authorization could not be voided (flow_id=' . $flow_id . ')', $order->get_id(), new RuntimeException( $result->get_error_message() ) );
		}
	}

	/**
	 * Get the flow of an authorization of the order, when it was started with this
	 * gateway, the order has a payment method other than PAY.JP now, and PAY.JP says
	 * that it is still uncaptured.
	 *
	 * The gateway is told by _payjp_payment_method, so only one of the two acts. An order
	 * with the transaction ID of another payment is left alone. An empty one is not: the
	 * edit screen saves the values it was opened with, so a screen opened before the
	 * authorization removes the transaction ID and puts the other payment method back.
	 *
	 * @param WC_Order $order      Order with a payment method other than this gateway.
	 * @param string   $note_label Gateway-specific label for the order note, e.g. "PAY.JP".
	 * @return string PAY.JP Payment Flow ID, or empty when there is no such authorization.
	 */
	private function get_left_over_authorization( WC_Order $order, string $note_label ): string {
		if ( in_array( $order->get_payment_method(), array( 'payjp_card', 'payjp_paypay' ), true )
			|| $this->payjp_method !== (string) $order->get_meta( '_payjp_payment_method' )
			|| 'manual' !== (string) $order->get_meta( '_payjp_capture_method' )
		) {
			return '';
		}

		$flow_id = Payjp_Replaced_Flow::get_own_flow_id( $order );
		if ( '' === $flow_id || ! in_array( (string) $order->get_transaction_id(), array( '', $flow_id ), true ) ) {
			return '';
		}

		$error  = null;
		$status = '';
		try {
			$flow   = $this->get_api()->get( '/payment_flows/' . rawurlencode( $flow_id ), $order->get_id() );
			$status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';
		} catch ( RuntimeException $e ) {
			$error = $e;
		}

		if ( '' === $status ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Gateway label (e.g. "PAY.JP"), 2: PAY.JP Payment Flow ID. */
					__( '%1$s: An authorization of this order may still be uncaptured, but its status could not be retrieved. Check the payment on the PAY.JP dashboard. (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
					esc_html( $note_label ),
					esc_html( $flow_id )
				)
			);
			$this->get_logger()->log_error( 'Left-over authorization not checked (flow_id=' . $flow_id . ')', $order->get_id(), $error );
			return '';
		}

		return 'requires_capture' === $status ? $flow_id : '';
	}

	/**
	 * Leave an order that stopped awaiting payment while PAY.JP was asked about
	 * its payment, and keep that payment from staying taken (#56). Not for an order in a
	 * status the store added: see Payjp_Webhook_Handler::alert_payment_not_applied() (#112).
	 *
	 * Called by the return URL and the poller when PAY.JP reports the order's
	 * flow as succeeded or authorised but the order, read again, is closed (see
	 * Payjp_Settings::CLOSED_STATUSES). The order is not completed. A cancelled
	 * order is left to its cancellation: cancel_order() ran on
	 * woocommerce_order_status_cancelled and tried to cancel or refund this flow
	 * (#24), and running it again here could send a second refund while that one is
	 * in progress. Any other status (refunded or trashed by hand) has no such hook,
	 * so the same cancellation or refund runs here. The note does not state the
	 * result: the cancellation can end without cancelling or refunding (CLAUDE.md
	 * decision 7).
	 *
	 * @param WC_Order $order   The order as stored now.
	 * @param string   $flow_id PAY.JP Payment Flow ID of the order.
	 */
	public function release_flow_of_closed_order( WC_Order $order, string $flow_id ): void {
		$cancelled = $order->has_status( 'cancelled' );

		$order->add_order_note(
			$cancelled
				? sprintf(
					/* translators: %s: PAY.JP Payment Flow ID. */
					__( 'PAY.JP: The payment was confirmed after the order was cancelled, so the order was not completed. The cancellation of the order tries to cancel or refund the payment: check the notes for the result, and if it was neither cancelled nor refunded, refund it on the PAY.JP dashboard. (Payment Flow ID: %s)', 'payjp-for-wc' ),
					esc_html( $flow_id )
				)
				: sprintf(
					/* translators: 1: Current status of the order, e.g. Refunded. 2: PAY.JP Payment Flow ID. */
					__( 'PAY.JP: The payment was confirmed after the order status changed to %1$s, so the order was not completed. Cancelling or refunding the payment is tried next: check the notes that follow for the result, and if it was neither cancelled nor refunded, refund it on the PAY.JP dashboard. (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
					esc_html( wc_get_order_status_name( $order->get_status() ) ),
					esc_html( $flow_id )
				)
		);
		$this->get_logger()->log_event(
			'payment_after_final',
			$order->get_id(),
			array(
				'flow_id'      => $flow_id,
				'order_status' => $order->get_status(),
			)
		);

		if ( ! $cancelled ) {
			$this->cancel_order( $order->get_id() );
		}
	}

	/**
	 * Note that a payment was not applied to the order because it was refunded (#89).
	 *
	 * Called by the return URL, the webhook and the poller. The order keeps its
	 * status, and it can still be paid with a new flow. One note for each flow: the
	 * event can be redelivered and the URL opened any number of times.
	 *
	 * @param WC_Order $order   Order awaiting payment.
	 * @param string   $flow_id PAY.JP Payment Flow ID that was refunded.
	 */
	public static function note_refunded_flow( WC_Order $order, string $flow_id ): void {
		$meta_key = '_payjp_refunded_flow_noted_' . $flow_id;
		if ( $order->get_meta( $meta_key ) ) {
			return;
		}

		$order->update_meta_data( $meta_key, '1' );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: %s: PAY.JP Payment Flow ID. */
				__( 'PAY.JP: This payment was already refunded in full, so the order was not completed with it. A new payment is needed to complete the order. (Payment Flow ID: %s)', 'payjp-for-wc' ),
				esc_html( $flow_id )
			)
		);

		JP4WC_Logger::get_instance(
			'payjp-for-wc',
			static fn() => (bool) Payjp_Settings::get( 'debug_log' )
		)->log_event( 'refunded_flow_ignored', $order->get_id(), array( 'flow_id' => $flow_id ) );
	}

	/**
	 * Refund a payment that PAY.JP took but that was not applied to its order (#56).
	 *
	 * A renewal or a saved card is charged with confirm:true, and the order is
	 * read again before it is completed. When it is no longer payable by then
	 * (cancelled during the charge, or paid in another way), the charge is
	 * refunded here by its flow ID. The flow is not saved to the order: no other
	 * request knows it, so the cancellation hook and the webhook leave it alone,
	 * and an order paid in another way keeps the flow of that payment. The order
	 * keeps its status. When the refund fails, the administrator is alerted.
	 *
	 * @param WC_Order  $order      The order as stored now.
	 * @param string    $flow_id    PAY.JP Payment Flow ID of the charge.
	 * @param Payjp_API $api        API client the charge was made with.
	 * @param string    $note_label Gateway label for the order note, e.g. "PAY.JP".
	 */
	public static function refund_unapplied_payment( WC_Order $order, string $flow_id, Payjp_API $api, string $note_label ): void {
		$order_id = $order->get_id();
		$status   = wc_get_order_status_name( $order->get_status() );
		$logger   = JP4WC_Logger::get_instance(
			'payjp-for-wc',
			static fn() => (bool) Payjp_Settings::get( 'debug_log' )
		);

		$refund_id = '';
		$failure   = null;
		try {
			$refund    = $api->post( '/payment_refunds', array( 'payment_flow_id' => $flow_id ), $order_id );
			$refund_id = isset( $refund['id'] ) && is_string( $refund['id'] ) ? $refund['id'] : '';
			if ( '' === $refund_id ) {
				$failure = new RuntimeException( __( 'PAY.JP returned an incomplete refund response.', 'payjp-for-wc' ) );
			}
		} catch ( RuntimeException $e ) {
			$failure = $e;
		}

		if ( null !== $failure ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Gateway label, e.g. "PAY.JP". 2: Current status of the order, e.g. Cancelled. 3: Error message. 4: PAY.JP Payment Flow ID. */
					__( '%1$s: The order was changed while this payment was being made (order status: %2$s), so the payment was not applied to the order. The automatic refund failed — %3$s. Refund the payment on the PAY.JP dashboard. (Payment Flow ID: %4$s)', 'payjp-for-wc' ),
					esc_html( $note_label ),
					esc_html( $status ),
					esc_html( $failure->getMessage() ),
					esc_html( $flow_id )
				)
			);
			Payjp_Admin_Notifier::send_alert(
				$order,
				__( 'PAY.JP payment for a closed order could not be refunded — action required', 'payjp-for-wc' ),
				array(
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
					__( 'The order was changed while this payment was being made, so the payment was not applied to the order, and the automatic refund failed. Refund the payment on the PAY.JP dashboard.', 'payjp-for-wc' ),
				)
			);
			$logger->log_error( 'refund_unapplied_payment: refund failed (flow_id=' . $flow_id . ')', $order_id, $failure );
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: Gateway label, e.g. "PAY.JP". 2: Current status of the order, e.g. Cancelled. 3: PAY.JP Payment Flow ID. 4: PAY.JP refund ID. */
				__( '%1$s: The order was changed while this payment was being made (order status: %2$s), so the payment was not applied to the order and was refunded automatically. (Payment Flow ID: %3$s, Refund ID: %4$s)', 'payjp-for-wc' ),
				esc_html( $note_label ),
				esc_html( $status ),
				esc_html( $flow_id ),
				esc_html( $refund_id )
			)
		);
		$logger->log_event(
			'unapplied_payment_refunded',
			$order_id,
			array(
				'flow_id'      => $flow_id,
				'refund_id'    => $refund_id,
				'order_status' => $order->get_status(),
			)
		);
	}

	/**
	 * Execute a PAY.JP refund via POST /payment_refunds and record an order note.
	 *
	 * Shared implementation used by card and PayPay subclasses.
	 * Callers are responsible for ensuring the order belongs to their gateway.
	 *
	 * For manual-capture card orders whose PaymentFlow is still in requires_capture state
	 * (i.e. the authorization has not yet been captured), POST /payment_refunds is not
	 * available. In that case this method calls cancel_flow() to void the authorization
	 * via POST /payment_flows/{id}/cancel instead.
	 *
	 * @param int        $order_id   WooCommerce order ID.
	 * @param float|null $amount     Refund amount. Only null means a full refund; an amount that is not at
	 *                               least 1 yen after rounding is refused (#98).
	 * @param string     $note_label Gateway-specific label for the order note (e.g. "PAY.JP" or "PAY.JP PayPay").
	 * @param string     $flow_id    PAY.JP Payment Flow ID to refund; empty for the order's current flow.
	 * @return bool|\WP_Error True on success; WP_Error on failure.
	 */
	protected function do_refund( int $order_id, ?float $amount, string $note_label, string $flow_id = '' ): bool|\WP_Error {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new \WP_Error( 'invalid_order', __( 'Order not found.', 'payjp-for-wc' ) );
		}

		if ( '' === $flow_id ) {
			$flow_id = Payjp_Replaced_Flow::get_own_flow_id( $order );
		}
		if ( ! $flow_id ) {
			return new \WP_Error(
				'no_flow_id',
				__( 'No PAY.JP Payment Flow ID found for this order.', 'payjp-for-wc' )
			);
		}

		// WooCommerce accepts a refund of 0, for example to restock items only. PAY.JP
		// takes a request without an amount as a full refund, so never send one for it (#98).
		$yen = null === $amount ? null : (int) round( $amount );
		if ( null !== $yen && $yen <= 0 ) {
			return new \WP_Error(
				'payjp_invalid_refund_amount',
				__( 'A refund through PAY.JP must be at least ¥1. Nothing was sent to PAY.JP. To restock items without returning money, use the manual refund button instead.', 'payjp-for-wc' )
			);
		}

		// Manual-capture orders may still be in requires_capture state (authorized but not yet
		// captured). POST /payment_refunds requires status succeeded; for uncaptured flows we
		// must cancel the authorization via POST /payment_flows/{id}/cancel instead.
		if ( 'manual' === (string) $order->get_meta( '_payjp_capture_method' ) ) {
			try {
				$flow        = $this->get_api()->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id );
				$flow_status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';
			} catch ( RuntimeException $e ) {
				return new \WP_Error( 'payjp_api_error', $e->getMessage() );
			}

			if ( 'requires_capture' === $flow_status ) {
				// Partial void is impossible; only a full authorization cancellation is supported.
				if ( null !== $amount && $amount < (float) $order->get_total() - 0.01 ) {
					return new \WP_Error(
						'payjp_partial_void_not_supported',
						__( 'Partial refunds are not available for uncaptured payments. Complete the order first to capture the payment, then issue a partial refund.', 'payjp-for-wc' )
					);
				}
				return $this->cancel_flow( $order, $flow_id, $note_label );
			}
		}

		$body = array( 'payment_flow_id' => $flow_id );

		// Without an amount, PAY.JP refunds the whole payment.
		if ( null !== $yen ) {
			$body['amount'] = $yen;
		}

		try {
			$refund = $this->get_api()->post( '/payment_refunds', $body );
		} catch ( RuntimeException $e ) {
			return new \WP_Error( 'payjp_refund_error', $e->getMessage() );
		}

		$refund_id = isset( $refund['id'] ) && is_string( $refund['id'] ) ? $refund['id'] : '';
		if ( ! $refund_id ) {
			return new \WP_Error(
				'payjp_refund_error',
				__( 'PAY.JP returned an incomplete refund response.', 'payjp-for-wc' )
			);
		}

		// PAY.JP answers with the amount it refunds. Without it, use the amount asked
		// for. A full refund asks for none: record one that covers any flow, not the
		// order total, which may have changed since the payment. A PayPay refund is
		// still pending here and is counted already, as the cancellation refund is (#77).
		$refunded = isset( $refund['amount'] ) && is_numeric( $refund['amount'] ) ? (int) $refund['amount'] : 0;
		if ( $refunded <= 0 ) {
			$refunded = $body['amount'] ?? PHP_INT_MAX;
		}
		Payjp_Settings::record_flow_refund( $order, $flow_id, $refund_id, $refunded );

		// Seed the idempotency marker so the refund webhook skips adding a duplicate note.
		$order->update_meta_data( '_payjp_refund_processed_' . $refund_id, '1' );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: 1: Gateway label (e.g. "PAY.JP" or "PAY.JP PayPay"), 2: PAY.JP refund ID. */
				__( '%1$s refund processed. Refund ID: %2$s.', 'payjp-for-wc' ),
				esc_html( $note_label ),
				esc_html( $refund_id )
			)
		);

		return true;
	}

	/**
	 * Cancel (void) a PaymentFlow that is in requires_capture state.
	 *
	 * Called when a refund is requested for a manual-capture order whose payment has not
	 * yet been captured. POST /payment_refunds is only valid for captured (succeeded) flows;
	 * for authorized-but-uncaptured flows, POST /payment_flows/{id}/cancel voids the
	 * authorization and releases the reserved funds back to the customer.
	 *
	 * @param WC_Order $order      WooCommerce order object.
	 * @param string   $flow_id    PAY.JP Payment Flow ID.
	 * @param string   $note_label Gateway-specific label for the order note.
	 * @return bool|\WP_Error True on success; WP_Error on failure.
	 */
	private function cancel_flow( WC_Order $order, string $flow_id, string $note_label ): bool|\WP_Error {
		try {
			$this->get_api()->post(
				'/payment_flows/' . rawurlencode( $flow_id ) . '/cancel',
				array()
			);
		} catch ( RuntimeException $e ) {
			return new \WP_Error( 'payjp_cancel_error', $e->getMessage() );
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: Gateway label (e.g. "PAY.JP"). */
				__( '%s payment authorization voided (payment was not yet captured).', 'payjp-for-wc' ),
				esc_html( $note_label )
			)
		);

		return true;
	}

	/**
	 * Cancel the PAY.JP Payment Flow when the WooCommerce order is cancelled.
	 *
	 * Fetches the current flow status from the API and either calls the cancel
	 * endpoint (for flows not yet captured) or automatically issues a full refund
	 * via do_refund() → PAY.JP /payment_refunds (for already-captured flows).
	 *
	 * Status handling:
	 *   - requires_payment_method / requires_confirmation / requires_action
	 *     / processing / requires_capture → POST /payment_flows/{id}/cancel
	 *   - succeeded → automatic full refund via do_refund() / PAY.JP /payment_refunds
	 *   - canceled / payment_failed → skip (already terminal)
	 *   - cancel failure → re-fetch once; if the flow raced to 'succeeded',
	 *     fall back to the automatic full refund
	 *
	 * @param WC_Order $order      WooCommerce order object.
	 * @param string   $note_label Gateway-specific label for order notes, e.g. "PAY.JP".
	 */
	protected function cancel_payment_flow( WC_Order $order, string $note_label ): void {
		$flow_id = Payjp_Replaced_Flow::get_own_flow_id( $order );
		if ( ! $flow_id ) {
			// Payment Flow was never created (order cancelled before process_payment ran),
			// or the ID is a copy of the parent order's (#104).
			return;
		}

		$order_id = $order->get_id();
		$logger   = $this->get_logger();

		try {
			$flow   = $this->get_api()->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id );
			$status = isset( $flow['status'] ) && is_string( $flow['status'] ) ? $flow['status'] : '';
		} catch ( RuntimeException $e ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Gateway label (e.g. "PAY.JP"), 2: API error message. */
					__( '%1$s: Could not retrieve payment status during order cancellation — %2$s', 'payjp-for-wc' ),
					esc_html( $note_label ),
					esc_html( $e->getMessage() )
				)
			);
			$logger->log_error( 'cancel_payment_flow: API fetch failed', $order_id, $e );
			return;
		}

		// Treat a missing status field as an unrecoverable API error: bail out rather
		// than letting an empty string fall through to the cancel endpoint.
		if ( '' === $status ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: Gateway label (e.g. "PAY.JP"). */
					__( '%s: Could not determine payment status during order cancellation. Please check the PAY.JP dashboard.', 'payjp-for-wc' ),
					esc_html( $note_label )
				)
			);
			$logger->log_error( 'cancel_payment_flow: empty flow status', $order_id, new \RuntimeException( 'PAY.JP returned a flow without a status field.' ) );
			return;
		}

		// Already in a terminal state — nothing to do.
		if ( in_array( $status, array( 'canceled', 'payment_failed' ), true ) ) {
			return;
		}

		// Payment already captured: the cancel endpoint is unavailable for succeeded flows.
		// Call do_refund() directly to issue a full refund via PAY.JP /payment_refunds.
		// Using wc_create_refund() is intentionally avoided here because it creates a WC
		// refund record that triggers an automatic order status transition to 'refunded',
		// overriding the 'cancelled' status the merchant just set.
		if ( 'succeeded' === $status ) {
			$this->refund_succeeded_flow_on_cancel( $order, $flow_id, $note_label );
			return;
		}

		// Cancelable states: requires_payment_method, requires_confirmation,
		// requires_action, processing, requires_capture.
		try {
			$this->get_api()->post(
				'/payment_flows/' . rawurlencode( $flow_id ) . '/cancel',
				array( 'cancellation_reason' => 'requested_by_customer' ),
				$order_id
			);
			$order->add_order_note(
				sprintf(
					/* translators: %s: Gateway label (e.g. "PAY.JP"). */
					__( '%s payment cancelled successfully.', 'payjp-for-wc' ),
					esc_html( $note_label )
				)
			);
			$logger->log_event(
				'cancelled',
				$order_id,
				array(
					'flow_id'     => $flow_id,
					'flow_status' => $status,
				)
			);
		} catch ( RuntimeException $e ) {
			// The flow may have transitioned to 'succeeded' between the status fetch and
			// the cancel call (PayPay confirms asynchronously). Re-fetch once and fall
			// back to the automatic refund so PAY.JP and WooCommerce stay consistent.
			$refetched_status = '';
			try {
				$refetched        = $this->get_api()->get( '/payment_flows/' . rawurlencode( $flow_id ), $order_id );
				$refetched_status = isset( $refetched['status'] ) && is_string( $refetched['status'] ) ? $refetched['status'] : '';
			} catch ( RuntimeException ) {
				// Distinguish "re-fetch itself failed" from "re-fetch succeeded but
				// returned no status" in the log message below.
				$refetched_status = 'refetch_failed';
			}

			if ( 'succeeded' === $refetched_status ) {
				// Match the order note wording to what refund_succeeded_flow_on_cancel()
				// will actually do: if it already refunded this flow, no refund is
				// attempted here (it was issued by an earlier cancellation), so the note
				// must not claim one is being issued now. When it cannot tell, it adds a
				// note of its own that says so, and nothing is added here (#77).
				$refund_state = Payjp_Settings::get_cancel_refund_state( $order, $flow_id );
				if ( Payjp_Settings::CANCEL_REFUND_DONE === $refund_state ) {
					$order->add_order_note(
						sprintf(
							/* translators: %s: Gateway label (e.g. "PAY.JP"). */
							__( '%s: Payment completed while the order was being cancelled; an automatic refund was already issued previously.', 'payjp-for-wc' ),
							esc_html( $note_label )
						)
					);
				} elseif ( Payjp_Settings::CANCEL_REFUND_NONE === $refund_state ) {
					$order->add_order_note(
						sprintf(
							/* translators: %s: Gateway label (e.g. "PAY.JP"). */
							__( '%s: Payment completed while the order was being cancelled; issuing an automatic refund instead.', 'payjp-for-wc' ),
							esc_html( $note_label )
						)
					);
				}
				$logger->log_event(
					'cancel_race_refund_fallback',
					$order_id,
					array( 'flow_id' => $flow_id )
				);
				$this->refund_succeeded_flow_on_cancel( $order, $flow_id, $note_label );
				return;
			}

			$order->add_order_note(
				sprintf(
					/* translators: 1: Gateway label (e.g. "PAY.JP"), 2: API error message. */
					__( '%1$s: Payment cancellation failed — %2$s', 'payjp-for-wc' ),
					esc_html( $note_label ),
					esc_html( $e->getMessage() )
				)
			);
			$logger->log_error(
				'cancel_payment_flow: cancel API failed (refetched_status=' . $refetched_status . ')',
				$order_id,
				$e
			);
		}
	}

	/**
	 * Issue the cancellation-time automatic full refund for a captured (succeeded) flow.
	 *
	 * Guarded by the `_payjp_cancel_refund_processed_{flow ID}` order meta, so repeated
	 * cancellations (or the race fallback) never refund one flow twice, and a later
	 * payment of the order is still refunded (#77).
	 *
	 * @param WC_Order $order      WooCommerce order object.
	 * @param string   $flow_id    PAY.JP Payment Flow ID of the order.
	 * @param string   $note_label Gateway-specific label for order notes, e.g. "PAY.JP".
	 */
	private function refund_succeeded_flow_on_cancel( WC_Order $order, string $flow_id, string $note_label ): void {
		$order_id = $order->get_id();
		$logger   = $this->get_logger();

		// Idempotency guard: a succeeded flow stays 'succeeded' even after a refund,
		// so if the order is cancelled more than once (e.g. status toggled away and
		// back) we must not issue a duplicate refund.
		$refund_state = Payjp_Settings::get_cancel_refund_state( $order, $flow_id );
		if ( Payjp_Settings::CANCEL_REFUND_DONE === $refund_state ) {
			return;
		}

		// The refund was recorded up to 1.0.3, without its flow. It may have been for
		// an earlier payment, so leave the decision to the merchant (#77).
		if ( Payjp_Settings::CANCEL_REFUND_UNKNOWN === $refund_state ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Gateway label (e.g. "PAY.JP"), 2: PAY.JP Payment Flow ID. */
					__( '%1$s: No automatic refund was issued. An earlier cancellation of this order was refunded automatically, but it is not recorded which payment that was. Check this payment on the PAY.JP dashboard, and refund it there if it has not been refunded. (Payment Flow ID: %2$s)', 'payjp-for-wc' ),
					esc_html( $note_label ),
					esc_html( $flow_id )
				)
			);
			$logger->log_event( 'cancel_refund_unknown', $order_id, array( 'flow_id' => $flow_id ) );
			return;
		}

		// Refund the flow that was checked: do_refund() reads the order again, and its
		// flow may have been replaced since.
		$result = $this->do_refund( $order_id, null, $note_label, $flow_id );
		if ( is_wp_error( $result ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Gateway label (e.g. "PAY.JP"), 2: error message. */
					__( '%1$s: Automatic refund on cancellation failed — %2$s', 'payjp-for-wc' ),
					esc_html( $note_label ),
					esc_html( $result->get_error_message() )
				)
			);
			$logger->log_error( 'cancel_payment_flow: auto-refund failed', $order_id, new \RuntimeException( $result->get_error_message() ) );
		} else {
			// Persist the guard so a future cancellation of the same order does not
			// trigger a second automatic refund of this flow.
			$order->update_meta_data( '_payjp_cancel_refund_processed_' . $flow_id, '1' );
			$order->save();
		}
		// On success: do_refund() already adds "PAY.JP refund processed. Refund ID: xxx." order note.
	}

	/**
	 * Build the return URL to which PAY.JP redirects after confirmPayment().
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return string Absolute URL with order_id and key query args.
	 */
	protected function build_return_url( WC_Order $order ): string {
		return add_query_arg(
			array(
				'payjp-return' => '1',
				'order_id'     => $order->get_id(),
				'key'          => $order->get_order_key(),
			),
			home_url( '/' )
		);
	}
}
