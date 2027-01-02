<?php
/**
 * Unit tests for Payjp_Pending_Payment_Monitor.
 *
 * Covers: the woocommerce_cancel_unpaid_order hold filter, flag/poll scheduling
 * via start(), the poll_flow() settlement paths, retry/exhaustion behaviour,
 * and secret-key selection from the _payjp_flow_livemode meta.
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
use Payjp_Pending_Payment_Monitor;
use WC_Order;

/**
 * Tests for Payjp_Pending_Payment_Monitor.
 */
class PendingPaymentMonitorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Reset the Payjp_Settings static cache so each test gets a fresh get_option() call.
		\Payjp_Settings::flush_cache();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'clean_post_cache' )->justReturn();
	}

	protected function tearDown(): void {
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * Build a WC_Order mock representing a pending order with an in-flight flow.
	 *
	 * @param string   $livemode   Value of _payjp_flow_livemode meta.
	 * @param string   $attempts   Value of _payjp_flow_poll_attempts meta.
	 * @param int|null $flagged_at Unix timestamp stored in _payjp_awaiting_webhook.
	 *                             Defaults to 5 minutes ago (the first poll running on time).
	 * @return WC_Order&Mockery\MockInterface
	 */
	private function pending_order_mock( string $livemode = '0', string $attempts = '', ?int $flagged_at = null ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		payjp_tests_without_refunds( $order );
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		// A pending order: answers as WC_Order does for a single status or a list.
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( 'pending', (array) $statuses, true )
		);
		// Read again after PAY.JP is asked (#56): unchanged unless a test says otherwise.
		$order->shouldReceive( 'read_meta_data' )->byDefault();
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_poll' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_client_secret' )->andReturn( 'cs_1' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_flow_livemode' )->andReturn( $livemode );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_flow_poll_attempts' )->andReturn( $attempts );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_awaiting_webhook' )->andReturn( (string) ( $flagged_at ?? time() - 5 * MINUTE_IN_SECONDS ) );
		// Not a card order, so a settled flow skips the card-saving step (covered in SubscriptionCardSaveTest).
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_paypay' )->byDefault();
		return $order;
	}

	/**
	 * Add the expectations produced by Payjp_Pending_Payment_Monitor::clear().
	 *
	 * @param WC_Order&Mockery\MockInterface $order Order mock.
	 */
	private function expect_clear( WC_Order $order ): void {
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_awaiting_webhook' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_flow_poll_attempts' );
		$order->shouldReceive( 'save' )->atLeast()->once();
		Functions\expect( 'as_unschedule_action' )
			->once()
			->with( 'payjp_for_wc_poll_flow', [ 'order_id' => 42 ], 'payjp-for-wc' );
	}

	// ── hold_auto_cancel ──────────────────────────────────────────────────────

	#[Test]
	public function hold_auto_cancel_suppresses_cancel_within_hold_window(): void {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->once()->andReturn( 'payjp_paypay' );
		$order->shouldReceive( 'get_meta' )->once()->with( '_payjp_awaiting_webhook' )->andReturn( (string) ( time() - 5 * MINUTE_IN_SECONDS ) );

		$this->assertFalse( Payjp_Pending_Payment_Monitor::hold_auto_cancel( true, $order ) );
	}

	#[Test]
	public function hold_auto_cancel_passes_through_when_flag_expired(): void {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->once()->andReturn( 'payjp_paypay' );
		$order->shouldReceive( 'get_meta' )->once()->with( '_payjp_awaiting_webhook' )->andReturn( (string) ( time() - 31 * MINUTE_IN_SECONDS ) );

		$this->assertTrue( Payjp_Pending_Payment_Monitor::hold_auto_cancel( true, $order ) );
	}

	#[Test]
	public function hold_auto_cancel_passes_through_without_flag(): void {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->once()->andReturn( 'payjp_card' );
		$order->shouldReceive( 'get_meta' )->once()->with( '_payjp_awaiting_webhook' )->andReturn( '' );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save' );

		$this->assertTrue( Payjp_Pending_Payment_Monitor::hold_auto_cancel( true, $order ) );
	}

	#[Test]
	public function hold_auto_cancel_ignores_other_gateways(): void {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->twice()->andReturn( 'cod' );
		$order->shouldNotReceive( 'get_meta' );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save' );

		$this->assertTrue( Payjp_Pending_Payment_Monitor::hold_auto_cancel( true, $order ) );
		$this->assertFalse( Payjp_Pending_Payment_Monitor::hold_auto_cancel( false, $order ) );
	}

	// ── start() ───────────────────────────────────────────────────────────────

	#[Test]
	public function start_saves_flag_and_schedules_first_poll(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'get_meta' )->once()->with( '_payjp_awaiting_webhook' )->andReturn( '' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_flow_poll_attempts' );
		$order->shouldReceive( 'update_meta_data' )
			->once()
			->with( '_payjp_awaiting_webhook', Mockery::on( static fn( $value ) => is_string( $value ) && is_numeric( $value ) ) );
		$order->shouldReceive( 'save' )->once();

		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\expect( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::on( static fn( $timestamp ) => is_int( $timestamp ) && abs( $timestamp - ( time() + 300 ) ) <= 5 ),
				'payjp_for_wc_poll_flow',
				[ 'order_id' => 42 ],
				'payjp-for-wc'
			);

		Payjp_Pending_Payment_Monitor::start( $order );
	}

	#[Test]
	public function start_is_noop_while_previous_cycle_is_still_active(): void {
		// A return-URL revisit (refresh/back) during an active cycle must not
		// re-anchor the flag (extending the hold window) nor reschedule polls.
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->once()->with( '_payjp_awaiting_webhook' )->andReturn( (string) ( time() - 5 * MINUTE_IN_SECONDS ) );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'delete_meta_data' );
		$order->shouldNotReceive( 'save' );

		Functions\expect( 'as_schedule_single_action' )->never();

		Payjp_Pending_Payment_Monitor::start( $order );
	}

	#[Test]
	public function start_resets_attempts_and_rearms_after_previous_cycle_expired(): void {
		// A revisit after the previous cycle expired starts a fresh cycle: the
		// stale attempt counter must be reset so the new cycle gets all polls.
		$this->expectNotToPerformAssertions();

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'get_meta' )->once()->with( '_payjp_awaiting_webhook' )->andReturn( (string) ( time() - 45 * MINUTE_IN_SECONDS ) );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_flow_poll_attempts' );
		$order->shouldReceive( 'update_meta_data' )
			->once()
			->with( '_payjp_awaiting_webhook', Mockery::on( static fn( $value ) => is_string( $value ) && is_numeric( $value ) && abs( (int) $value - time() ) <= 5 ) );
		$order->shouldReceive( 'save' )->once();

		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\expect( 'as_schedule_single_action' )->once();

		Payjp_Pending_Payment_Monitor::start( $order );
	}

	// ── poll_flow(): settlement paths ─────────────────────────────────────────

	#[Test]
	public function poll_flow_completes_payment_when_flow_succeeded(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Functions\when( 'get_option' )->justReturn( [ 'test_secret_key' => 'sk_test_xxx' ] );

		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )
			->once()
			->with( '/payment_flows/pflw_poll', 42 )
			->andReturn( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'succeeded' ] );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		$order = $this->pending_order_mock();
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_poll' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/status polling/' ) );
		$this->expect_clear( $order );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	#[Test]
	public function poll_flow_moves_order_to_processing_when_flow_requires_capture(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Functions\when( 'get_option' )->justReturn( [ 'test_secret_key' => 'sk_test_xxx' ] );

		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )->once()->andReturn( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		$order = $this->pending_order_mock();
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'paypay' );
		$order->shouldReceive( 'set_transaction_id' )->once()->with( 'pflw_poll' );
		$order->shouldReceive( 'update_status' )->once()->with( 'processing', Mockery::type( 'string' ) );
		$order->shouldNotReceive( 'payment_complete' );
		$this->expect_clear( $order );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	#[Test]
	public function poll_flow_fails_order_when_flow_payment_failed(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Functions\when( 'get_option' )->justReturn( [ 'test_secret_key' => 'sk_test_xxx' ] );

		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )->once()->andReturn( [ 'status' => 'payment_failed' ] );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		$order = $this->pending_order_mock();
		$order->shouldReceive( 'update_status' )->once()->with( 'failed', Mockery::type( 'string' ) );
		$order->shouldNotReceive( 'payment_complete' );
		$this->expect_clear( $order );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	// ── poll_flow(): retry and exhaustion ─────────────────────────────────────

	#[Test]
	public function poll_flow_reschedules_when_flow_still_in_flight(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Functions\when( 'get_option' )->justReturn( [ 'test_secret_key' => 'sk_test_xxx' ] );

		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )->once()->andReturn( [ 'status' => 'processing' ] );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		// Flag set 5 minutes ago (this first poll is running on schedule): the
		// second attempt must be anchored to the flag timestamp, i.e. run at
		// flag + POLL_DELAYS[1] (+10m from start = +5m from now) — not time() + 600.
		$order = $this->pending_order_mock( '0', '', time() - 5 * MINUTE_IN_SECONDS );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_flow_poll_attempts', '1' );
		$order->shouldReceive( 'save' )->once();
		$order->shouldNotReceive( 'delete_meta_data' );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\expect( 'as_schedule_single_action' )
			->once()
			->with(
				Mockery::on( static fn( $timestamp ) => is_int( $timestamp ) && abs( $timestamp - ( time() + 5 * MINUTE_IN_SECONDS ) ) <= 5 ),
				'payjp_for_wc_poll_flow',
				[ 'order_id' => 42 ],
				'payjp-for-wc'
			);

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	#[Test]
	public function poll_flow_gives_up_after_final_attempt(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Functions\when( 'get_option' )->justReturn( [ 'test_secret_key' => 'sk_test_xxx' ] );

		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )->once()->andReturn( [ 'status' => 'processing' ] );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		$order = $this->pending_order_mock( '0', '2' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/automatic cancellation/' ) );
		$order->shouldNotReceive( 'update_meta_data' );
		$this->expect_clear( $order );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Functions\expect( 'as_schedule_single_action' )->never();

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	#[Test]
	public function poll_flow_clears_without_api_call_when_order_already_paid(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Payjp_Pending_Payment_Monitor::set_api_factory( static function () {
			throw new \LogicException( 'API must not be constructed for a settled order.' );
		} );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'is_paid' )->once()->andReturn( true );
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );
		$this->expect_clear( $order );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	#[Test]
	public function poll_flow_clears_without_api_call_when_order_cancelled(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Payjp_Pending_Payment_Monitor::set_api_factory( static function () {
			throw new \LogicException( 'API must not be constructed for a settled order.' );
		} );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'is_paid' )->once()->andReturn( false );
		$order->shouldReceive( 'has_status' )->once()->with( [ 'pending', 'on-hold' ] )->andReturn( false );
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );
		$this->expect_clear( $order );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	#[Test]
	public function poll_flow_counts_api_error_as_attempt_and_reschedules(): void {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Functions\when( 'get_option' )->justReturn( [ 'test_secret_key' => 'sk_test_xxx' ] );

		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )->once()->andThrow( new \RuntimeException( 'timeout' ) );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		$order = $this->pending_order_mock( '0', '' );
		$order->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_flow_poll_attempts', '1' );
		$order->shouldReceive( 'save' )->once();
		$order->shouldNotReceive( 'delete_meta_data' );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\expect( 'as_schedule_single_action' )->once();

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	// ── poll_flow(): secret key selection (D-6) ───────────────────────────────

	#[Test]
	public function poll_flow_selects_live_key_when_flow_livemode_is_1(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_secret_key' => 'sk_test_B',
				'live_secret_key' => 'sk_live_A',
			]
		);

		$captured_key = $this->capture_api_key_for_livemode( '1' );

		$this->assertSame( 'sk_live_A', $captured_key );
	}

	#[Test]
	public function poll_flow_selects_test_key_when_flow_livemode_is_0(): void {
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => false,
				'test_secret_key' => 'sk_test_B',
				'live_secret_key' => 'sk_live_A',
			]
		);

		$captured_key = $this->capture_api_key_for_livemode( '0' );

		$this->assertSame( 'sk_test_B', $captured_key );
	}

	#[Test]
	public function poll_flow_falls_back_to_active_key_without_livemode_meta(): void {
		// Active mode is live (test_mode false): a legacy order without the
		// _payjp_flow_livemode meta must use the currently active key.
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => false,
				'test_secret_key' => 'sk_test_B',
				'live_secret_key' => 'sk_live_A',
			]
		);

		$captured_key = $this->capture_api_key_for_livemode( '' );

		$this->assertSame( 'sk_live_A', $captured_key );
	}

	/**
	 * Run poll_flow() with a succeeded flow and return the secret key handed
	 * to the API factory.
	 *
	 * @param string $livemode Value of the _payjp_flow_livemode meta.
	 * @return string|null
	 */
	private function capture_api_key_for_livemode( string $livemode ): ?string {
		$captured_key = null;

		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )->once()->andReturn( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'succeeded' ] );
		Payjp_Pending_Payment_Monitor::set_api_factory(
			static function ( string $key ) use ( &$captured_key, $api ) {
				$captured_key = $key;
				return $api;
			}
		);

		$order = $this->pending_order_mock( $livemode );
		$order->shouldReceive( 'payment_complete' )->once();
		$order->shouldReceive( 'add_order_note' )->once();
		$this->expect_clear( $order );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );

		return $captured_key;
	}

	// ── The order changes while the flow is fetched (#56) ─────────────────────

	/**
	 * Fetch the flow pflw_poll with the given status, for a pending order that is
	 * the given one when read again.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 * @param string $status      Status of the order as read again.
	 * @param bool   $paid        Whether the order as read again counts as paid.
	 * @return WC_Order&Mockery\MockInterface The order as read again.
	 */
	private function order_changed_while_polled( string $flow_status, string $status, bool $paid = false ): WC_Order {
		// Behaviour is verified through Mockery expectations (checked in tearDown).
		$this->expectNotToPerformAssertions();

		Functions\when( 'get_option' )->justReturn( [ 'test_secret_key' => 'sk_test_xxx' ] );
		$api = Mockery::mock( \Payjp_API::class );
		$api->shouldReceive( 'get' )->once()->andReturn(
			[
				'id'     => 'pflw_poll',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => $flow_status,
			]
		);
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		$order = $this->pending_order_mock();
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldNotReceive( 'update_status' );

		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_poll' )->byDefault();
		$stored->shouldReceive( 'get_id' )->andReturn( 42 );
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );
		$stored->shouldReceive( 'is_paid' )->andReturn( $paid );
		$stored->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_paypay' );
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( '' )->byDefault();
		$stored->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$stored->shouldNotReceive( 'payment_complete' );
		$stored->shouldNotReceive( 'update_status' );
		$stored->shouldNotReceive( 'set_transaction_id' );
		$this->expect_clear( $stored );

		$calls = 0;
		Functions\when( 'wc_get_order' )->alias(
			static function () use ( &$calls, $order, $stored ) {
				return 0 === $calls++ ? $order : $stored;
			}
		);
		return $stored;
	}

	/**
	 * Make WC()->payment_gateways() answer the given PayPay gateway.
	 *
	 * @param object $gateway Gateway mock.
	 */
	private function gateways_answer( object $gateway ): void {
		$registry = Mockery::mock();
		$registry->shouldReceive( 'payment_gateways' )->andReturn( [ 'payjp_paypay' => $gateway ] );
		$woocommerce = Mockery::mock();
		$woocommerce->shouldReceive( 'payment_gateways' )->andReturn( $registry );
		Functions\when( 'WC' )->justReturn( $woocommerce );
	}

	/**
	 * Flow statuses the poller settles an order with.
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
	 * An order closed while its flow is fetched is not settled; its gateway
	 * decides what happens to the flow.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function poll_flow_leaves_an_order_closed_meanwhile_to_its_gateway( string $flow_status ): void {
		$stored  = $this->order_changed_while_polled( $flow_status, 'cancelled' );
		$gateway = Mockery::mock( \WC_Gateway_Payjp_Paypay::class );
		$gateway->shouldReceive( 'release_flow_of_closed_order' )->once()->with( $stored, 'pflw_poll' );
		$this->gateways_answer( $gateway );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	/**
	 * An order the webhook completed while its flow is fetched is only cleared.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function poll_flow_only_clears_an_order_completed_meanwhile( string $flow_status ): void {
		$this->order_changed_while_polled( $flow_status, 'processing', true );
		$gateway = Mockery::mock( \WC_Gateway_Payjp_Paypay::class );
		$gateway->shouldNotReceive( 'release_flow_of_closed_order' );
		$this->gateways_answer( $gateway );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	/**
	 * An order that failed while its flow is fetched can still be paid: it is
	 * left to the webhook, as a failed order is at the start, and not refunded.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function poll_flow_leaves_an_order_failed_meanwhile_to_the_webhook( string $flow_status ): void {
		$this->order_changed_while_polled( $flow_status, 'failed' );
		$gateway = Mockery::mock( \WC_Gateway_Payjp_Paypay::class );
		$gateway->shouldNotReceive( 'release_flow_of_closed_order' );
		$this->gateways_answer( $gateway );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}

	/**
	 * The webhook completed the order with this flow while it was polled, into
	 * a status the store adds that is neither paid nor payable: the poller only
	 * clears it, and does not release (refund) the payment.
	 *
	 * @param string $flow_status Status PAY.JP reports.
	 */
	#[Test]
	#[DataProvider( 'confirmed_flow_provider' )]
	public function poll_flow_only_clears_an_order_completed_by_this_flow_into_a_store_status( string $flow_status ): void {
		$stored = $this->order_changed_while_polled( $flow_status, 'awaiting-shipment' );
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( 'pflw_poll' );
		$stored->shouldReceive( 'get_date_paid' )->andReturn( new \DateTimeImmutable() );
		$gateway = Mockery::mock( \WC_Gateway_Payjp_Paypay::class );
		$gateway->shouldNotReceive( 'release_flow_of_closed_order' );
		$this->gateways_answer( $gateway );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );
	}
}
