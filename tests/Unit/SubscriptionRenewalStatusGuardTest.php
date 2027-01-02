<?php
/**
 * Unit tests for issue #53: a renewal order that no longer needs payment is neither
 * charged nor completed.
 *
 * WooCommerce lets payment_complete() move a cancelled order to processing (#22).
 * WooCommerce Subscriptions fires the renewal hook only for an order that still needs
 * payment, but the hook is public, so Payjp_Subscriptions::handle_scheduled_payment()
 * checks the status itself before the $0 branch and before any PAY.JP request.
 * A status the store adds to both woocommerce_valid_order_statuses_for_payment and
 * woocommerce_valid_order_statuses_for_payment_complete is accepted too (#58).
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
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
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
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
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$order->shouldReceive( 'get_currency' )->andReturn( $currency );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		// WooCommerce Subscriptions does not copy the transaction ID to a renewal order.
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' )->byDefault();
		// Read again after the charge (#56): unchanged unless a test says otherwise.
		$order->shouldReceive( 'get_id' )->andReturn( 5 )->byDefault();
		$order->shouldReceive( 'read_meta_data' )->byDefault();
		// Payjp_Pending_Payment_Monitor::clear() after the renewal is completed.
		$order->shouldReceive( 'delete_meta_data' )->byDefault();
		// No charge has ended yet: the Idempotency-Key uses attempt 0 (#57).
		$order->shouldReceive( 'get_meta' )->with( '_payjp_renewal_attempt' )->andReturn( '' )->byDefault();
		Functions\when( 'wc_get_order' )->justReturn( $order );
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
			'amount' => 1000,
			'currency' => 'jpy',
			'status' => 'succeeded',
		];
	}

	/**
	 * Add a status to the WooCommerce status filters, as a quote plugin (or
	 * WooCommerce Blocks, for checkout-draft) does (#58).
	 *
	 * @param string $status      Order status without the wc- prefix.
	 * @param bool   $completable Whether it is also added to
	 *                            woocommerce_valid_order_statuses_for_payment_complete.
	 */
	private function add_payable_status( string $status, bool $completable = true ): void {
		Filters\expectApplied( 'woocommerce_valid_order_statuses_for_payment' )->andReturn( [ 'pending', 'failed', $status ] );
		Filters\expectApplied( 'woocommerce_valid_order_statuses_for_payment_complete' )->andReturn(
			$completable ? [ 'on-hold', 'pending', 'failed', 'cancelled', $status ] : [ 'on-hold', 'pending', 'failed', 'cancelled' ]
		);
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

	/**
	 * A renewal order in a status that the store adds to both WooCommerce status
	 * filters is charged and completed, as WooCommerce Subscriptions accepts it (#58).
	 */
	#[Test]
	public function renewal_in_a_status_the_store_makes_payable_is_charged_and_completed(): void {
		$this->add_payable_status( 'quote-accepted' );
		$this->arrange_successful_charge();
		$order = $this->renewal_order( 'quote-accepted' );
		$order->shouldReceive( 'update_meta_data' );
		$order->shouldReceive( 'save' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_r' );
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}

	/**
	 * payment_complete() can leave a paid renewal in a status the store adds to
	 * both filters, where needs_payment() is still true. Fired again for it, as
	 * "Retry Renewal Payment" does, the hook must not charge it a second time (#58).
	 *
	 * @param float $amount Amount of the renewal.
	 */
	#[Test]
	#[DataProvider( 'amount_provider' )]
	public function renewal_already_paid_in_a_status_the_store_makes_payable_is_not_charged_again( float $amount ): void {
		$this->add_payable_status( 'partial-payment' );
		$this->arrange_successful_charge();
		$order = $this->renewal_order( 'partial-payment' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( 'pflw_paid' );
		$order->shouldReceive( 'get_date_paid' )->andReturn( new \DateTimeImmutable() );
		$order->shouldReceive( 'add_order_note' )->once()->with(
			'PAY.JP: This renewal payment was not processed because the order has already been paid (transaction ID: pflw_paid).'
		);
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( $amount, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * A $0 and a charged renewal.
	 *
	 * @return array<string, array{float}>
	 */
	public static function amount_provider(): array {
		return [
			'0 yen'    => [ 0.0 ],
			'1000 yen' => [ 1000.0 ],
		];
	}

	/**
	 * A $0 renewal in such a status is completed without a charge (#58).
	 */
	#[Test]
	public function zero_amount_renewal_in_a_status_the_store_makes_payable_is_completed(): void {
		$this->add_payable_status( 'quote-accepted' );
		$order = $this->renewal_order( 'quote-accepted' );
		$order->shouldReceive( 'payment_complete' )->once()->withNoArgs();
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 0.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * A custom status that the store does not make payable is refused, and the
	 * note says which renewal orders are processed.
	 */
	#[Test]
	public function renewal_in_a_custom_status_without_the_filter_is_refused(): void {
		$this->arrange_successful_charge();
		$order = $this->renewal_order( 'quote-accepted' );
		$order->shouldReceive( 'add_order_note' )->once()->with(
			'PAY.JP: This renewal payment was not processed because the order status is Quote Accepted. Only renewal orders that are pending, failed or on hold are processed, and orders in another status only when that status is in both the woocommerce_valid_order_statuses_for_payment and woocommerce_valid_order_statuses_for_payment_complete filters.'
		);
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * A status in the payment filter only is refused before the charge:
	 * payment_complete() would leave the charged renewal order unpaid (#58).
	 */
	#[Test]
	public function renewal_in_a_status_only_the_payment_filter_lists_is_refused(): void {
		$this->add_payable_status( 'quote-accepted', false );
		$this->arrange_successful_charge();
		$order = $this->renewal_order( 'quote-accepted' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/order status is Quote Accepted\./' ) );
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * WooCommerce Blocks adds checkout-draft to both filters in every store. A
	 * renewal order in it is still refused (#58).
	 */
	#[Test]
	public function renewal_in_checkout_draft_is_refused_even_when_the_filter_lists_it(): void {
		$this->add_payable_status( 'checkout-draft' );
		$this->arrange_successful_charge();
		$order = $this->renewal_order( 'checkout-draft' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/order status is Checkout Draft\./' ) );
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	// ── The renewal changes while it is charged (#56) ─────────────────────────

	/**
	 * Build the renewal as read again after the charge, and give it to wc_get_order().
	 *
	 * @param string $status         Order status without the wc- prefix.
	 * @param string $transaction_id Transaction ID of the stored order.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function stored_renewal( string $status, string $transaction_id = '' ): WC_Order {
		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'get_id' )->andReturn( 5 );
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );
		$stored->shouldReceive( 'get_status' )->andReturn( $status );
		$stored->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$stored->shouldReceive( 'get_date_paid' )->andReturn( '' === $transaction_id ? null : new \DateTimeImmutable() );
		$stored->shouldNotReceive( 'payment_complete' );
		$stored->shouldNotReceive( 'update_status' );
		// The charge is refunded by its flow ID and not saved to the order. Only the
		// attempt moves on, so that a later charge gets a new Idempotency-Key (#57).
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_renewal_attempt' )->andReturn( '' );
		// The flow of an earlier attempt on the payment page, not of this charge (#112).
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_page' );
		$stored->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_renewal_attempt', '1' );
		$stored->shouldReceive( 'save' )->once();
		Functions\when( 'wc_get_order' )->justReturn( $stored );
		return $stored;
	}

	/**
	 * Arrange a charged renewal whose order is the given one when read again.
	 *
	 * @return WC_Order&\Mockery\MockInterface The order passed to the hook.
	 */
	private function charged_renewal(): WC_Order {
		$this->arrange_successful_charge();
		$order = $this->renewal_order( 'pending' );
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_meta_data' );
		return $order;
	}

	/**
	 * Statuses a renewal can be moved to during the charge, after which it must
	 * not take it: cancelled by an administrator, paid in another way.
	 *
	 * @return array<string, array{string}>
	 */
	public static function closed_during_charge_provider(): array {
		return [
			'cancelled'  => [ 'cancelled' ],
			'processing' => [ 'processing' ],
			'refunded'   => [ 'refunded' ],
		];
	}

	/**
	 * A renewal closed during the charge keeps its status, and the charge is
	 * refunded by its flow ID.
	 *
	 * @param string $status Status the renewal is moved to.
	 */
	#[Test]
	#[DataProvider( 'closed_during_charge_provider' )]
	public function renewal_closed_during_the_charge_is_left_as_it_is_and_the_charge_refunded( string $status ): void {
		$order = $this->charged_renewal();
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		$stored = $this->stored_renewal( $status );
		$stored->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/refunded automatically.*pflw_r.*pyre_1/' ) );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
		$this->assertSame( [ 'payment_flow_id' => 'pflw_r' ], Payjp_API::$post_calls[1]['body'] );
	}

	/**
	 * A renewal paid with another flow into a status the store adds to both
	 * filters is still payable, but must not take a second charge (#58).
	 */
	#[Test]
	public function renewal_paid_with_another_flow_during_the_charge_has_the_charge_refunded(): void {
		$this->add_payable_status( 'partial-payment' );
		$order = $this->charged_renewal();
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		$stored = $this->stored_renewal( 'partial-payment', 'pflw_other' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/refunded automatically/' ) );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}

	/**
	 * When the refund fails, the administrator is told by a note and an email.
	 */
	#[Test]
	public function failed_refund_of_a_charge_during_cancellation_alerts_the_administrator(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_secret_key' => 'sk_test_x',
				'enabled_methods' => [ 'card' ],
				'alert_email'     => 'alerts@example.com',
			]
		);
		Functions\when( 'is_email' )->returnArg( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Shop' );
		Functions\when( 'wp_specialchars_decode' )->returnArg( 1 );
		Functions\expect( 'wp_mail' )->once()->with(
			'alerts@example.com',
			Mockery::pattern( '/could not be refunded/' ),
			Mockery::pattern( '/pflw_r/' )
		)->andReturn( true );
		Payjp_Settings::flush_cache();

		$order = $this->charged_renewal();
		Payjp_API::$post_responses['/payment_refunds'] = new \RuntimeException( 'refund failed' );
		$stored = $this->stored_renewal( 'cancelled' );
		$stored->shouldReceive( 'get_order_number' )->andReturn( '5' );
		$stored->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/wp-admin/post.php?post=5' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/automatic refund failed — refund failed.*pflw_r/' ) );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );
	}

	/**
	 * A renewal deleted during the charge cannot be read again: the charge is
	 * refunded all the same.
	 */
	#[Test]
	public function renewal_deleted_during_the_charge_has_the_charge_refunded(): void {
		$order = $this->charged_renewal();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/refunded automatically/' ) );
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		Functions\when( 'wc_get_order' )->justReturn( false );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}

	/**
	 * A renewal still awaiting payment when read again is completed: the stored
	 * order, with the flow saved to it.
	 */
	#[Test]
	public function renewal_still_awaiting_payment_is_completed_as_stored(): void {
		$order = $this->charged_renewal();
		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( '' )->byDefault();
		$stored->shouldReceive( 'get_id' )->andReturn( 5 );
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );
		$stored->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( 'on-hold', (array) $statuses, true )
		);
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_renewal_attempt' )->andReturn( '' );
		$stored->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_payment_flow_id', 'pflw_r' );
		$stored->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_renewal_attempt', '1' );
		$stored->shouldReceive( 'update_meta_data' );
		// With the flow, with the next attempt (#57), and by Payjp_Pending_Payment_Monitor::clear() (CLAUDE.md decision 8).
		$stored->shouldReceive( 'save' )->times( 3 );
		$stored->shouldReceive( 'payment_complete' )->once()->with( 'pflw_r' );
		$stored->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_awaiting_webhook' );
		$stored->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_flow_poll_attempts' );
		$unscheduled = [];
		Functions\when( 'as_unschedule_action' )->alias(
			static function ( ...$args ) use ( &$unscheduled ) {
				$unscheduled[] = $args;
				return 0;
			}
		);
		Functions\when( 'wc_get_order' )->justReturn( $stored );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
		$this->assertSame( [ [ 'payjp_for_wc_poll_flow', [ 'order_id' => 5 ], 'payjp-for-wc' ] ], $unscheduled );
	}
}
