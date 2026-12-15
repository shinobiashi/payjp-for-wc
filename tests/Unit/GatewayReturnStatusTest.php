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
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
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
		$order->shouldReceive( 'get_id' )->andReturn( 10 );
		$order->shouldReceive( 'get_order_key' )->andReturn( self::ORDER_KEY );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_r' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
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
}
