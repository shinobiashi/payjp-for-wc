<?php
/**
 * Unit tests for issue #53: a renewal order that no longer needs payment is neither
 * charged nor completed.
 *
 * WooCommerce lets payment_complete() move a cancelled order to processing (#22).
 * WooCommerce Subscriptions fires the renewal hook only for an order that still needs
 * payment, but the hook is public, so Payjp_Subscriptions::handle_scheduled_payment()
 * checks the status itself before the $0 branch and before any PAY.JP request.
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
use Payjp_Subscriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Payment_Tokens;
use WC_Subscription;

/**
 * Tests for the status check of subscription renewals.
 */
class SubscriptionRenewalStatusGuardTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	/**
	 * WordPress user ID of the customer in these tests.
	 */
	private const USER_ID = 7;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_public_key' => 'pk_test_x',
				'test_secret_key' => 'sk_test_x',
				'enabled_methods' => [ 'card', 'paypay' ],
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( 'cus_1' );
		Functions\when( 'wc_get_order_status_name' )->alias(
			static fn( string $status ): string => ucwords( str_replace( '-', ' ', $status ) )
		);

		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
	}

	protected function tearDown(): void {
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build a renewal order in the given status. has_status() answers as the real
	 * WC_Order does, for a single status or a list.
	 *
	 * @param string $status   Order status without the wc- prefix.
	 * @param string $currency Order currency.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function renewal_order( string $status, string $currency = 'JPY' ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$order->shouldReceive( 'get_currency' )->andReturn( $currency );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		return $order;
	}

	/**
	 * Arrange a subscription with a saved card that PAY.JP charges successfully.
	 */
	private function arrange_successful_charge(): void {
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( 'pm_1' );
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn( [ $subscription ] );

		Payjp_API::$get_responses['/payment_methods/pm_1'] = [
			'id'          => 'pm_1',
			'customer_id' => 'cus_1',
			'detached_at' => null,
		];
		Payjp_API::$post_responses['/payment_flows'] = [
			'id'     => 'pflw_r',
			'status' => 'succeeded',
		];
	}

	/**
	 * Statuses that must not be charged or completed, for a $0 and a charged renewal.
	 *
	 * @return array<string, array{string, float, string}>
	 */
	public static function refused_provider(): array {
		$cases = [];
		foreach ( [ 'cancelled', 'processing', 'completed', 'refunded' ] as $status ) {
			$name = ucwords( $status );
			foreach ( [ 0.0, 1000.0 ] as $amount ) {
				$cases[ sprintf( '%s, %d yen', $status, $amount ) ] = [ $status, $amount, $name ];
			}
		}
		return $cases;
	}

	/**
	 * The renewal order keeps its status, gets a note that names it, and PAY.JP is
	 * never called.
	 *
	 * @param string $status Order status.
	 * @param float  $amount Renewal amount.
	 * @param string $name   Status name the note must contain.
	 */
	#[Test]
	#[DataProvider( 'refused_provider' )]
	public function renewal_order_that_no_longer_needs_payment_is_left_as_it_is( string $status, float $amount, string $name ): void {
		$this->arrange_successful_charge();
		$order = $this->renewal_order( $status );
		$order->shouldReceive( 'add_order_note' )->once()->with(
			Mockery::pattern( '/^PAY\.JP: This renewal payment was not processed because the order status is ' . $name . '\./' )
		);
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );
		$order->shouldNotReceive( 'update_meta_data' );

		Payjp_Subscriptions::handle_scheduled_payment( $amount, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
		$this->assertSame( [], Payjp_API::$get_calls );
	}

	/**
	 * The check comes before the currency check: a cancelled renewal in USD is not
	 * moved to failed. For the latest renewal order, WooCommerce Subscriptions would
	 * record that change as a failed renewal and put the subscription on hold.
	 */
	#[Test]
	public function cancelled_renewal_in_another_currency_is_not_failed(): void {
		$order = $this->renewal_order( 'cancelled', 'USD' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/order status is Cancelled\./' ) );
		$order->shouldNotReceive( 'update_status' );
		$order->shouldNotReceive( 'payment_complete' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * Statuses of a renewal order that still needs payment.
	 *
	 * @return array<string, array{string}>
	 */
	public static function allowed_provider(): array {
		return [
			'pending' => [ 'pending' ],
			'failed'  => [ 'failed' ],
			'on-hold' => [ 'on-hold' ],
		];
	}

	/**
	 * A $0 renewal is completed without a charge, as before.
	 *
	 * @param string $status Order status.
	 */
	#[Test]
	#[DataProvider( 'allowed_provider' )]
	public function zero_amount_renewal_awaiting_payment_is_completed( string $status ): void {
		$order = $this->renewal_order( $status );
		$order->shouldReceive( 'payment_complete' )->once()->withNoArgs();
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 0.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * A renewal is charged and completed with the Payment Flow ID, as before.
	 *
	 * @param string $status Order status.
	 */
	#[Test]
	#[DataProvider( 'allowed_provider' )]
	public function renewal_awaiting_payment_is_charged_and_completed( string $status ): void {
		$this->arrange_successful_charge();
		$order = $this->renewal_order( $status );
		$order->shouldReceive( 'update_meta_data' );
		$order->shouldReceive( 'save' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_r' );
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}
}
