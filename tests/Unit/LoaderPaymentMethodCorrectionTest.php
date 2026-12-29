<?php
/**
 * Unit tests for Payjp_Loader::correct_payment_method_before_save() and
 * Payjp_Loader::fix_payment_method_after_complete().
 *
 * Covers the woocommerce_before_order_object_save guard that restores
 * payment_method (and, per Copilot review feedback on PR #20, the matching
 * payment_method_title) when WooCommerce Blocks' Hydration service overwrites
 * the gateway selection during an internal cart-sync request. Also covers the
 * is_admin() scoping added in response to further Copilot feedback, so that
 * legitimate wp-admin changes to payment_method are never reverted.
 *
 * Also covers the session-based legitimate-selection check: a customer who
 * switches away from PAY.JP to a different gateway on a reused pending order
 * (e.g. PayPay -> Cash on Delivery via "Change payment method") must not have
 * that change reverted. Both the stale PAY.JP meta and the order's
 * transaction_id field (a separate order property that
 * Payjp_Webhook_Handler::find_order_by_flow_id() checks before falling back
 * to the meta) must be cleared so neither can be picked up later by a
 * delayed webhook.
 *
 * Also covers requests without a WooCommerce session, i.e. the REST API and cron
 * (#92): the change is kept, and so are the PAY.JP meta and the transaction ID.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Payjp_Loader;
use WC_Order;

/**
 * Tests for the payment method guards of Payjp_Loader.
 */
class LoaderPaymentMethodCorrectionTest extends TestCase {

	/**
	 * Bootstrap Brain\Monkey.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'is_admin' )->justReturn( false );
	}

	/**
	 * Tear down Brain\Monkey and verify all Mockery expectations.
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * Does nothing in wp-admin, even when payment_method would otherwise be
	 * corrected — the Hydration bug this guards against is frontend-only, so
	 * a deliberate admin-side payment_method change must not be reverted.
	 */
	#[Test]
	public function does_nothing_in_wp_admin(): void {
		$this->expectNotToPerformAssertions();

		Functions\when( 'is_admin' )->justReturn( true );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldNotReceive( 'get_changes' );
		$order->shouldNotReceive( 'set_payment_method' );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Does nothing when payment_method is not among the pending changes.
	 */
	#[Test]
	public function does_nothing_when_payment_method_is_not_changing(): void {
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_changes' )->andReturn( array() );
		$order->shouldNotReceive( 'get_meta' );
		$order->shouldNotReceive( 'set_payment_method' );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Does nothing when the order has no _payjp_payment_method meta (not a PAY.JP order).
	 */
	#[Test]
	public function does_nothing_when_order_is_not_a_payjp_order(): void {
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_changes' )->andReturn( array( 'payment_method' => 'bacs' ) );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( '' );
		$order->shouldNotReceive( 'set_payment_method' );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Does nothing when the pending payment_method already matches the PAY.JP gateway.
	 */
	#[Test]
	public function does_nothing_when_payment_method_is_already_correct(): void {
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_changes' )->andReturn( array( 'payment_method' => 'payjp_paypay' ) );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'paypay' );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Restores both payment_method and payment_method_title when Blocks Hydration
	 * has overwritten the gateway selection with a different one (no matching
	 * session selection — this is not a legitimate customer-driven change).
	 */
	#[Test]
	public function restores_payment_method_and_title_when_overwritten(): void {
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_changes' )->andReturn( array( 'payment_method' => 'payjp_card' ) );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'paypay' );
		$order->shouldReceive( 'set_payment_method' )->once()->with( 'payjp_paypay' );
		$order->shouldReceive( 'set_payment_method_title' )->once()->with( 'PayPay' );
		$order->shouldNotReceive( 'delete_meta_data' );
		$order->shouldNotReceive( 'set_transaction_id' );

		$paypay_gateway        = Mockery::mock( 'WC_Payment_Gateway' );
		$paypay_gateway->title = 'PayPay';
		$paypay_gateway->shouldReceive( 'get_title' )->andReturn( 'PayPay' );

		$payment_gateways = Mockery::mock();
		$payment_gateways->shouldReceive( 'payment_gateways' )->andReturn( array( 'payjp_paypay' => $paypay_gateway ) );

		$wc          = Mockery::mock();
		$wc->session = Mockery::mock();
		$wc->session->shouldReceive( 'get' )->with( 'chosen_payment_method' )->andReturn( null );
		$wc->shouldReceive( 'payment_gateways' )->andReturn( $payment_gateways );

		Functions\when( 'WC' )->justReturn( $wc );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Restores payment_method but leaves the title untouched when the gateway
	 * instance cannot be found in the registered gateways list.
	 */
	#[Test]
	public function restores_payment_method_only_when_gateway_instance_missing(): void {
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_changes' )->andReturn( array( 'payment_method' => 'payjp_card' ) );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'paypay' );
		$order->shouldReceive( 'set_payment_method' )->once()->with( 'payjp_paypay' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldNotReceive( 'delete_meta_data' );
		$order->shouldNotReceive( 'set_transaction_id' );

		$payment_gateways = Mockery::mock();
		$payment_gateways->shouldReceive( 'payment_gateways' )->andReturn( array() );

		$wc          = Mockery::mock();
		$wc->session = Mockery::mock();
		$wc->session->shouldReceive( 'get' )->with( 'chosen_payment_method' )->andReturn( null );
		$wc->shouldReceive( 'payment_gateways' )->andReturn( $payment_gateways );

		Functions\when( 'WC' )->justReturn( $wc );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Does not revert, and clears the stale PAY.JP meta, when the customer
	 * legitimately switched away from PAY.JP to a different gateway (e.g.
	 * selected PayPay, clicked "Change payment method", then paid with Cash
	 * on Delivery on a reused pending order).
	 */
	#[Test]
	public function clears_stale_meta_and_skips_revert_when_customer_switched_gateway(): void {
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_changes' )->andReturn( array( 'payment_method' => 'cod' ) );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'paypay' );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_payment_flow_id' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_client_secret' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_payment_method' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_capture_method' );
		$order->shouldReceive( 'set_transaction_id' )->once()->with( '' );

		$wc          = Mockery::mock();
		$wc->session = Mockery::mock();
		$wc->session->shouldReceive( 'get' )->with( 'chosen_payment_method' )->andReturn( 'cod' );

		Functions\when( 'WC' )->justReturn( $wc );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * A switch between card and PayPay that the customer chose, on an order in a
	 * status the store adds to both WooCommerce payment status filters.
	 *
	 * @param string $transaction_id Transaction ID; an order that has one also has a paid date.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function switched_to_paypay( string $transaction_id ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_changes' )->andReturn( array( 'payment_method' => 'payjp_paypay' ) );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'card' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_cancel_refund_processed_pflw_0' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_cancel_refund_processed_pflw_refunded' )->andReturn( '1' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_cancel_refund_processed' )->andReturn( '' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$order->shouldReceive( 'get_date_paid' )->andReturn( '' === $transaction_id ? null : new \DateTimeImmutable() );
		$order->shouldReceive( 'has_status' )->with( array( 'pending', 'failed', 'on-hold' ) )->andReturn( false );

		$payment_gateways = Mockery::mock();
		$payment_gateways->shouldReceive( 'payment_gateways' )->andReturn( array() );

		$wc          = Mockery::mock();
		$wc->session = Mockery::mock();
		$wc->session->shouldReceive( 'get' )->with( 'chosen_payment_method' )->andReturn( 'payjp_paypay' );
		$wc->shouldReceive( 'payment_gateways' )->andReturn( $payment_gateways );
		Functions\when( 'WC' )->justReturn( $wc );

		return $order;
	}

	/**
	 * An order PAY.JP already completed keeps its transaction ID, by which
	 * process_payment() refuses the second payment (#79), and the method that was paid.
	 */
	#[Test]
	public function paid_order_keeps_its_payment_when_the_customer_switches_between_payjp_methods(): void {
		$this->expectNotToPerformAssertions();

		$order = $this->switched_to_paypay( 'pflw_0' );
		$order->shouldReceive( 'set_payment_method' )->once()->with( 'payjp_card' );
		$order->shouldNotReceive( 'delete_meta_data' );
		$order->shouldNotReceive( 'set_transaction_id' );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Transaction IDs of orders that hold no payment.
	 *
	 * @return array<string, array{string}>
	 */
	public static function transactions_without_a_payment(): array {
		return array(
			'never paid'               => array( '' ),
			'refunded on cancellation' => array( 'pflw_refunded' ),
		);
	}

	/**
	 * An order that holds no payment is switched as before.
	 *
	 * @param string $transaction_id Transaction ID of the order.
	 */
	#[Test]
	#[DataProvider( 'transactions_without_a_payment' )]
	public function order_without_a_payment_is_switched_between_payjp_methods( string $transaction_id ): void {
		$this->expectNotToPerformAssertions();

		$order = $this->switched_to_paypay( $transaction_id );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldReceive( 'delete_meta_data' )->times( 4 );
		$order->shouldReceive( 'set_transaction_id' )->once()->with( '' );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * Changes an integration can make to an order started with a PAY.JP card payment.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function changes_without_a_session(): array {
		return array(
			'unpaid order, other gateway' => array( 'cod', '' ),
			'paid order, other gateway'   => array( 'cod', 'pflw_0' ),
			'unpaid order, PayPay'        => array( 'payjp_paypay', '' ),
			'paid order, PayPay'          => array( 'payjp_paypay', 'pflw_0' ),
		);
	}

	/**
	 * WooCommerce has no session in REST API requests and cron. The change is kept
	 * there and nothing else on the order is touched (#92).
	 *
	 * @param string $new_method     Payment method the order is changed to.
	 * @param string $transaction_id Transaction ID; an order that has one also has a paid date.
	 */
	#[Test]
	#[DataProvider( 'changes_without_a_session' )]
	public function keeps_the_change_and_the_payjp_data_without_a_session( string $new_method, string $transaction_id ): void {
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_changes' )->andReturn( array( 'payment_method' => $new_method ) );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'card' );
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$order->shouldReceive( 'get_date_paid' )->andReturn( '' === $transaction_id ? null : new \DateTimeImmutable() );
		$order->shouldReceive( 'has_status' )->andReturn( false );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldNotReceive( 'delete_meta_data' );
		$order->shouldNotReceive( 'set_transaction_id' );

		$payment_gateways = Mockery::mock();
		$payment_gateways->shouldReceive( 'payment_gateways' )->andReturn( array() );

		$wc          = Mockery::mock();
		$wc->session = null;
		$wc->shouldReceive( 'payment_gateways' )->andReturn( $payment_gateways );
		Functions\when( 'WC' )->justReturn( $wc );

		Payjp_Loader::correct_payment_method_before_save( $order );
	}

	/**
	 * A completed order that was started with a PAY.JP card payment and now has
	 * another payment method.
	 *
	 * @param string $flow_id        Payment Flow ID on the order.
	 * @param string $transaction_id Transaction ID the order was completed with.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function completed_with_cod( string $flow_id, string $transaction_id ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'card' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( $flow_id );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'cod' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		$card_gateway = Mockery::mock( 'WC_Payment_Gateway' );
		$card_gateway->shouldReceive( 'get_title' )->andReturn( 'Credit Card' );

		$payment_gateways = Mockery::mock();
		$payment_gateways->shouldReceive( 'payment_gateways' )->andReturn( array( 'payjp_card' => $card_gateway ) );

		$wc = Mockery::mock();
		$wc->shouldReceive( 'payment_gateways' )->andReturn( $payment_gateways );
		Functions\when( 'WC' )->justReturn( $wc );

		return $order;
	}

	/**
	 * The order's PAY.JP flow completed it: the payment method is PAY.JP, whatever
	 * overwrote it before.
	 */
	#[Test]
	public function restores_payjp_when_its_flow_completed_the_order(): void {
		$this->expectNotToPerformAssertions();

		$order = $this->completed_with_cod( 'pflw_0', 'pflw_0' );
		$order->shouldReceive( 'set_payment_method' )->once()->with( 'payjp_card' );
		$order->shouldReceive( 'set_payment_method_title' )->once()->with( 'Credit Card' );
		$order->shouldReceive( 'save' )->once();

		Payjp_Loader::fix_payment_method_after_complete( 1 );
	}

	/**
	 * Orders that were completed without their PAY.JP flow.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function completions_without_the_flow(): array {
		return array(
			'no transaction ID'           => array( 'pflw_0', '' ),
			'transaction of another kind' => array( 'pflw_0', 'ext_1' ),
			'no flow and no transaction'  => array( '', '' ),
		);
	}

	/**
	 * Something else completed the order, e.g. set_paid in the REST API: the payment
	 * method it was given stays (#92).
	 *
	 * @param string $flow_id        Payment Flow ID on the order.
	 * @param string $transaction_id Transaction ID the order was completed with.
	 */
	#[Test]
	#[DataProvider( 'completions_without_the_flow' )]
	public function keeps_the_method_when_payjp_did_not_complete_the_order( string $flow_id, string $transaction_id ): void {
		$this->expectNotToPerformAssertions();

		$order = $this->completed_with_cod( $flow_id, $transaction_id );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'set_payment_method_title' );
		$order->shouldNotReceive( 'save' );

		Payjp_Loader::fix_payment_method_after_complete( 1 );
	}
}
