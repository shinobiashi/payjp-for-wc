<?php
/**
 * Unit tests for the status checks of WC_Gateway_Payjp::handle_return() (#22, #58).
 *
 * handle_return() ends every branch with wp_safe_redirect() and exit. The tests
 * make wp_safe_redirect() throw, so that the method stops before exit and the
 * redirect target can be checked.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_API;
use Payjp_Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp_Card;
use WC_Order;

/**
 * Thrown by the wp_safe_redirect() stub in place of the redirect and exit.
 */
class Return_Redirect extends RuntimeException {}

/**
 * Tests for the order status checks in handle_return().
 */
class GatewayReturnStatusTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const CHECKOUT_URL = 'https://example.com/checkout/';
	private const RECEIVED_URL = 'https://example.com/checkout/order-received/10/';
	private const ORDER_KEY    = 'wc_order_key';

	/**
	 * Card gateway partial mock.
	 *
	 * @var WC_Gateway_Payjp_Card&\Mockery\MockInterface
	 */
	private WC_Gateway_Payjp_Card $gateway;

	/**
	 * PAY.JP API mock.
	 *
	 * @var Payjp_API&\Mockery\MockInterface
	 */
	private Payjp_API $api;

	/**
	 * Stub the WordPress functions handle_return() uses and build the gateway.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'sleep' )->justReturn( 0 );
		Functions\when( 'wc_get_checkout_url' )->justReturn( self::CHECKOUT_URL );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new Return_Redirect( $url );
			}
		);
		Payjp_Settings::flush_cache();

		$this->api     = Mockery::mock( Payjp_API::class );
		$this->gateway = Mockery::mock( WC_Gateway_Payjp_Card::class )
			->makePartial()
			->shouldAllowMockingProtectedMethods();
		$this->gateway->shouldReceive( 'get_api' )->andReturn( $this->api );
		$this->gateway->id = 'payjp_card';

		$_GET = [
			'payjp-return' => '1',
			'order_id'     => '10',
			'key'          => self::ORDER_KEY,
		];
	}

	/**
	 * Clear the request and the settings cache.
	 */
	protected function tearDown(): void {
		$_GET = [];
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Add a status to the WooCommerce payment status filters, as a quote plugin does.
	 *
	 * @param string $status      Order status without the wc- prefix.
	 * @param bool   $completable Whether it is also added to
	 *                            woocommerce_valid_order_statuses_for_payment_complete.
	 */
	private function add_payable_status( string $status, bool $completable = true ): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, mixed $value ): mixed => match ( $hook ) {
				'woocommerce_valid_order_statuses_for_payment' => [ 'pending', 'failed', $status ],
				'woocommerce_valid_order_statuses_for_payment_complete' => $completable
					? [ 'on-hold', 'pending', 'failed', 'cancelled', $status ]
					: [ 'on-hold', 'pending', 'failed', 'cancelled' ],
				default => $value,
			}
		);
	}

	/**
	 * Mock an unpaid card order in the given status with the Payment Flow pflw_r.
	 *
	 * @param string $status Order status without the wc- prefix.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function order_in( string $status ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		payjp_tests_without_refunds( $order );
		$order->shouldReceive( 'get_id' )->andReturn( 10 );
		$order->shouldReceive( 'get_order_key' )->andReturn( self::ORDER_KEY );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_r' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
		// Read again after PAY.JP is asked (#56): unchanged unless a test says otherwise.
		$order->shouldReceive( 'read_meta_data' )->byDefault();
		Functions\when( 'wc_get_order' )->justReturn( $order );
		return $order;
	}

	/**
	 * Run handle_return() and give the URL it redirected to.
	 */
	private function redirect_target(): string {
		try {
			$this->gateway->handle_return();
		} catch ( Return_Redirect $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'handle_return() did not redirect.' );
	}

	/**
	 * A status the store adds to both payment filters is completed with the flow (#58).
	 */
	#[Test]
	public function order_in_a_status_the_store_makes_payable_is_completed(): void {
		$this->add_payable_status( 'quote-accepted' );
		$order = $this->order_in( 'quote-accepted' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_r' );
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save' );
		$this->api->shouldReceive( 'get' )->once()->with( '/payment_flows/pflw_r', 10 )->andReturn(
			[
				'id'     => 'pflw_r',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => 'succeeded',
			]
		);
		$this->gateway->shouldReceive( 'after_payment_complete' )->once();

		$this->assertSame( self::RECEIVED_URL, $this->redirect_target() );
	}

	/**
	 * A status in the payment filter only is refused before PAY.JP is asked,
	 * as before #58: payment_complete() would leave the order unpaid.
	 */
	#[Test]
	public function order_in_a_status_only_the_payment_filter_lists_is_refused(): void {
		$this->add_payable_status( 'quote-accepted', false );
		$order = $this->order_in( 'quote-accepted' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldNotReceive( 'payment_complete' );
		$this->api->shouldNotReceive( 'get' );
		Functions\expect( 'wc_add_notice' )->once()->with( 'This order can no longer be paid.', 'error' );

		$this->assertSame( self::CHECKOUT_URL, $this->redirect_target() );
	}

	/**
	 * A cancelled order is refused, whatever the filters return (#22).
	 */
	#[Test]
	public function cancelled_order_is_refused(): void {
		$this->add_payable_status( 'cancelled' );
		$order = $this->order_in( 'cancelled' );
		$order->shouldNotReceive( 'payment_complete' );
		$this->api->shouldNotReceive( 'get' );
		Functions\expect( 'wc_add_notice' )->once()->with( 'This order can no longer be paid.', 'error' );

		$this->assertSame( self::CHECKOUT_URL, $this->redirect_target() );
	}

	/**
	 * An order that payment_complete() already completed with this flow, in a
	 * status is_paid() does not count, goes to the order-received page without
	 * being completed again (#58).
	 */
	#[Test]
	public function order_already_completed_by_this_flow_is_not_completed_again(): void {
		$this->add_payable_status( 'partial-payment' );
		$order = $this->order_in( 'partial-payment' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( 'pflw_r' );
		$order->shouldReceive( 'get_date_paid' )->andReturn( new \DateTimeImmutable() );
		$order->shouldNotReceive( 'payment_complete' );
		$this->api->shouldNotReceive( 'get' );

		$this->assertSame( self::RECEIVED_URL, $this->redirect_target() );
	}

	// ── The order changes while PAY.JP is asked (#56) ─────────────────────────

	/**
	 * Mock the order as read again after the flow is fetched: another request
	 * changed it meanwhile. It must never be completed.
	 *
	 * @param string $status Order status without the wc- prefix.
	 * @param bool   $paid   Whether it counts as paid.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function stored_as( string $status, bool $paid = false ): WC_Order {
		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_r' )->byDefault();
		payjp_tests_without_refunds( $stored );
		$stored->shouldReceive( 'get_id' )->andReturn( 10 );
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );
		$stored->shouldReceive( 'is_paid' )->andReturn( $paid );
		$stored->shouldReceive( 'get_status' )->andReturn( $status );
		$stored->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$stored->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( '' )->byDefault();
		$stored->shouldNotReceive( 'payment_complete' );
		$stored->shouldNotReceive( 'update_status' );
		$stored->shouldNotReceive( 'set_transaction_id' );
		return $stored;
	}

	/**
	 * Load the pending order first, and the stored one when it is read again.
	 *
	 * @param WC_Order       $order  Order the return URL names.
	 * @param WC_Order|false $stored Order as read again.
	 */
	private function changes_to( WC_Order $order, WC_Order|false $stored ): void {
		$calls = 0;
		Functions\when( 'wc_get_order' )->alias(
			static function () use ( &$calls, $order, $stored ) {
				return 0 === $calls++ ? $order : $stored;
			}
		);
	}

	/**
	 * Flow statuses that complete the order: payment_complete() and the move to processing.
	 *
	 * @return array<string, array{string}>
	 */
	public static function confirmed_flow_provider(): array {
		return [
			'succeeded'        => [ 'succeeded' ],
			'requires_capture' => [ 'requires_capture' ],
		];
	}

	/**
	 * An order cancelled while its flow is fetched stays cancelled. The
	 * cancellation already cancels or refunds the flow, so it is not asked again.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function order_cancelled_while_the_flow_is_fetched_is_not_completed( string $flow_status ): void {
		$order = $this->order_in( 'pending' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );
		$stored = $this->stored_as( 'cancelled' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/after the order was cancelled.*pflw_r/' ) );
		$this->changes_to( $order, $stored );
		$this->api->shouldReceive( 'get' )->once()->andReturn(
			[
				'id'     => 'pflw_r',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => $flow_status,
			]
		);
		$this->gateway->shouldNotReceive( 'cancel_order' );
		$this->gateway->shouldNotReceive( 'after_payment_complete' );
		Functions\expect( 'wc_add_notice' )->once()->with( 'This order can no longer be paid.', 'error' );

		$this->assertSame( self::CHECKOUT_URL, $this->redirect_target() );
	}

	/**
	 * An order refunded or trashed by hand while its flow is fetched has no
	 * cancellation hook, so the flow is cancelled or refunded here.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function order_closed_another_way_while_the_flow_is_fetched_has_its_flow_released( string $flow_status ): void {
		Functions\when( 'wc_get_order_status_name' )->alias( static fn( string $status ): string => ucfirst( $status ) );
		$order = $this->order_in( 'pending' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldNotReceive( 'payment_complete' );
		$stored = $this->stored_as( 'trash' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/changed to Trash.*pflw_r/' ) );
		$this->changes_to( $order, $stored );
		$this->api->shouldReceive( 'get' )->once()->andReturn(
			[
				'id'     => 'pflw_r',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => $flow_status,
			]
		);
		$this->gateway->shouldReceive( 'cancel_order' )->once()->with( 10 );
		Functions\expect( 'wc_add_notice' )->once()->with( 'This order can no longer be paid.', 'error' );

		$this->assertSame( self::CHECKOUT_URL, $this->redirect_target() );
	}

	/**
	 * The webhook completes the order while the return URL fetches the flow: the
	 * customer sees the order-received page, and nothing is completed or refunded.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function order_completed_by_the_webhook_meanwhile_goes_to_the_received_page( string $flow_status ): void {
		$order = $this->order_in( 'pending' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldNotReceive( 'payment_complete' );
		$stored = $this->stored_as( 'processing', true );
		$stored->shouldNotReceive( 'add_order_note' );
		$this->changes_to( $order, $stored );
		$this->api->shouldReceive( 'get' )->once()->andReturn(
			[
				'id'     => 'pflw_r',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => $flow_status,
			]
		);
		$this->gateway->shouldNotReceive( 'cancel_order' );
		$this->gateway->shouldNotReceive( 'after_payment_complete' );

		$this->assertSame( self::RECEIVED_URL, $this->redirect_target() );
	}

	/**
	 * An order still awaiting payment when read again is completed: the stored
	 * order, not the copy loaded before PAY.JP was asked.
	 */
	#[Test]
	public function order_still_awaiting_payment_is_completed_as_stored(): void {
		$order = $this->order_in( 'pending' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldNotReceive( 'payment_complete' );
		$stored = $this->stored_as( 'on-hold' );
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$stored->shouldReceive( 'payment_complete' )->once()->with( 'pflw_r' );
		$stored->shouldReceive( 'delete_meta_data' );
		$stored->shouldReceive( 'save' );
		$this->changes_to( $order, $stored );
		$this->api->shouldReceive( 'get' )->once()->andReturn(
			[
				'id'     => 'pflw_r',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => 'succeeded',
			]
		);
		$this->gateway->shouldReceive( 'after_payment_complete' )->once()->with( $stored, Mockery::type( 'array' ) );

		$this->assertSame( self::RECEIVED_URL, $this->redirect_target() );
	}

	/**
	 * An order deleted while its flow is fetched is not completed.
	 */
	#[Test]
	public function order_deleted_while_the_flow_is_fetched_is_not_completed(): void {
		$order = $this->order_in( 'pending' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldNotReceive( 'payment_complete' );
		$this->changes_to( $order, false );
		$this->api->shouldReceive( 'get' )->once()->andReturn(
			[
				'id'     => 'pflw_r',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => 'succeeded',
			]
		);
		Functions\expect( 'wc_add_notice' )->once()->with( 'This order can no longer be paid.', 'error' );

		$this->assertSame( self::CHECKOUT_URL, $this->redirect_target() );
	}

	/**
	 * The webhook completed the order with this flow while the return URL
	 * fetched it, and payment_complete() moved it to a status the store adds that
	 * is neither paid nor payable. The payment belongs to the order: the customer
	 * sees the order-received page, and the flow is not released (refunded).
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function order_completed_by_this_flow_into_a_store_status_is_not_released( string $flow_status ): void {
		$order = $this->order_in( 'pending' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldNotReceive( 'payment_complete' );
		$stored = $this->stored_as( 'awaiting-shipment' );
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( 'pflw_r' );
		$stored->shouldReceive( 'get_date_paid' )->andReturn( new \DateTimeImmutable() );
		$stored->shouldNotReceive( 'add_order_note' );
		$this->changes_to( $order, $stored );
		$this->api->shouldReceive( 'get' )->once()->andReturn(
			[
				'id'     => 'pflw_r',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => $flow_status,
			]
		);
		$this->gateway->shouldNotReceive( 'cancel_order' );
		$this->gateway->shouldNotReceive( 'after_payment_complete' );
		Functions\expect( 'wc_add_notice' )->never();

		$this->assertSame( self::RECEIVED_URL, $this->redirect_target() );
	}
}
