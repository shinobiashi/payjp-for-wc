<?php
/**
 * Unit tests for reading an order again after a PAY.JP request (#56):
 * Payjp_Settings::reload_order() and the saved-card charge in
 * WC_Gateway_Payjp_Card::process_payment().
 *
 * The return URL, the poller and renewals are covered next to their other
 * tests (GatewayReturnStatusTest, PendingPaymentMonitorTest and
 * SubscriptionRenewalStatusGuardTest).
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_API;
use Payjp_Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Gateway_Payjp_Card;
use WC_Order;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;

/**
 * Tests for reading an order again after a PAY.JP request.
 */
class ReloadOrderTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const USER_ID      = 7;
	private const TOKEN_ID     = 3;
	private const RECEIVED_URL = 'https://example.com/checkout/order-received/1/';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.com/?payjp-return=1' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'get_current_user_id' )->justReturn( self::USER_ID );
		Functions\when( 'get_user_meta' )->justReturn( 'cus_1' );
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( false );
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( false );
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'wc_get_order_status_name' )->alias( static fn( string $status ): string => ucfirst( $status ) );
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_secret_key' => 'sk_test_x',
				'enabled_methods' => [ 'card' ],
			]
		);

		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
	}

	protected function tearDown(): void {
		unset( $_POST['wc-payjp_card-payment-token'] );
		OrderUtil::reset();
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Payjp_Settings::reload_order() ────────────────────────────────────────

	/**
	 * The order is read again after the cached copies are dropped, with its
	 * meta read from the database.
	 */
	#[Test]
	public function reload_order_drops_the_cached_copies_and_reads_the_stored_order(): void {
		$loaded = Mockery::mock( WC_Order::class );
		$loaded->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$loaded->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$loaded->shouldReceive( 'get_id' )->andReturn( 12 );
		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );

		Functions\expect( 'clean_post_cache' )->once()->with( 12 );
		Functions\expect( 'wc_get_order' )->once()->with( 12 )->andReturn( $stored );

		$this->assertSame( $stored, Payjp_Settings::reload_order( $loaded ) );
	}

	/**
	 * With HPOS, the copies in WooCommerce's order cache and in the HPOS data
	 * store's cache are dropped before the order is read: wc_get_order() alone
	 * returns them, with the status the order had earlier in the request.
	 */
	#[Test]
	public function reload_order_drops_the_order_from_the_hpos_caches_before_reading_it(): void {
		OrderUtil::$orders_cache = true;
		OrderUtil::$hpos         = true;
		$cache                   = new OrderCache();
		$container               = Mockery::mock();
		$container->shouldReceive( 'get' )->with( OrderCache::class )->andReturn( $cache );
		Functions\when( 'wc_get_container' )->justReturn( $container );
		$data_store = new class() {
			/**
			 * Order IDs passed to clear_cached_data().
			 *
			 * @var array<int, array<int, int>>
			 */
			public array $cleared = [];

			public function get_current_class_name(): string {
				return static::class;
			}

			/**
			 * @param array<int, int> $order_ids Order IDs.
			 * @return array<int, bool>
			 */
			public function clear_cached_data( array $order_ids ): array {
				$this->cleared[] = $order_ids;
				return [];
			}
		};

		$loaded = Mockery::mock( WC_Order::class );
		$loaded->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$loaded->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$loaded->shouldReceive( 'get_id' )->andReturn( 12 );
		$loaded->shouldReceive( 'get_data_store' )->andReturn( $data_store );
		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );
		Functions\expect( 'clean_post_cache' )->once()->with( 12 );
		$seen_at_read = null;
		Functions\when( 'wc_get_order' )->alias(
			static function () use ( &$seen_at_read, $cache, $data_store, $stored ) {
				$seen_at_read = [ $cache->removed, $data_store->cleared ];
				return $stored;
			}
		);

		$this->assertSame( $stored, Payjp_Settings::reload_order( $loaded ) );
		$this->assertSame( [ [ 12 ], [ [ 12 ] ] ], $seen_at_read );
	}

	/**
	 * An order that can no longer be read (deleted) gives null.
	 */
	#[Test]
	public function reload_order_gives_null_for_an_order_that_cannot_be_read(): void {
		$loaded = Mockery::mock( WC_Order::class );
		$loaded->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$loaded->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$loaded->shouldReceive( 'get_id' )->andReturn( 12 );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'wc_get_order' )->justReturn( false );

		$this->assertNull( Payjp_Settings::reload_order( $loaded ) );
	}

	// ── Saved-card charge ─────────────────────────────────────────────────────

	/**
	 * Build the card gateway with after_payment_complete() mocked.
	 *
	 * @return WC_Gateway_Payjp_Card&\Mockery\MockInterface
	 */
	private function gateway(): WC_Gateway_Payjp_Card {
		$gateway = Mockery::mock( WC_Gateway_Payjp_Card::class )
			->makePartial()
			->shouldAllowMockingProtectedMethods();
		$gateway->id    = 'payjp_card';
		$gateway->title = 'Credit card';
		return $gateway;
	}

	/**
	 * Arrange a pending order paid with the customer's saved card, which PAY.JP
	 * charges successfully, and the order as read again after the charge.
	 *
	 * @param WC_Order|false $stored Order as read again.
	 * @return WC_Order&\Mockery\MockInterface The order loaded before the charge.
	 */
	private function charged_with_saved_card( WC_Order|false $stored ): WC_Order {
		$token = new WC_Payment_Token_CC();
		$token->set_token( 'pm_1' );
		$token->set_gateway_id( 'payjp_card' );
		$token->set_user_id( self::USER_ID );
		WC_Payment_Tokens::$customer_tokens[ self::TOKEN_ID ] = $token;
		$_POST['wc-payjp_card-payment-token']                 = (string) self::TOKEN_ID;

		Payjp_API::$post_responses['/payment_flows'] = [
			'id'     => 'pflw_t',
			'amount' => 1000,
			'currency' => 'jpy',
			'status' => 'succeeded',
		];

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		// Payable before the charge (#79); each test sets what the charge finds after it.
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( 'pending', (array) $statuses, true )
		);
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'set_payment_method' );
		$order->shouldReceive( 'set_payment_method_title' );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save' );
		$order->shouldNotReceive( 'payment_complete' );

		Functions\when( 'clean_post_cache' )->justReturn();
		$calls = 0;
		Functions\when( 'wc_get_order' )->alias(
			static function () use ( &$calls, $order, $stored ) {
				return 0 === $calls++ ? $order : $stored;
			}
		);

		return $order;
	}

	/**
	 * Mock the order as read again after the charge.
	 *
	 * @param string $status Order status without the wc- prefix.
	 * @param bool   $paid   Whether it counts as paid.
	 * @param string $transaction_id Transaction ID; an order that has one also has a paid date.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function stored_as( string $status, bool $paid = false, string $transaction_id = '' ): WC_Order {
		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( '' )->byDefault();
		$stored->shouldReceive( 'get_id' )->andReturn( 1 );
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );
		$stored->shouldReceive( 'get_status' )->andReturn( $status );
		$stored->shouldReceive( 'is_paid' )->andReturn( $paid );
		$stored->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$stored->shouldReceive( 'get_date_paid' )->andReturn( '' === $transaction_id ? null : new \DateTimeImmutable() );
		$stored->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
		return $stored;
	}

	/**
	 * Expect the order not to be completed or given the flow.
	 *
	 * @param WC_Order&\Mockery\MockInterface $stored Order as read again.
	 */
	private function expect_not_completed( WC_Order $stored ): void {
		$stored->shouldNotReceive( 'payment_complete' );
		$stored->shouldNotReceive( 'update_meta_data' );
		$stored->shouldNotReceive( 'save' );
	}

	/**
	 * An order cancelled while its saved card is charged stays cancelled, the
	 * charge is refunded, and the checkout reports that the order cannot be paid.
	 */
	#[Test]
	public function saved_card_charge_of_an_order_cancelled_meanwhile_is_refunded(): void {
		$stored = $this->stored_as( 'cancelled' );
		$this->expect_not_completed( $stored );
		$stored->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/refunded automatically.*pflw_t.*pyre_1/' ) );
		$this->charged_with_saved_card( $stored );
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		Functions\expect( 'wc_add_notice' )->once()->with( 'This order can no longer be paid.', 'error' );

		$result = $this->gateway()->process_payment( 1 );

		$this->assertSame( [ 'result' => 'failure' ], $result );
		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
		$this->assertSame( [ 'payment_flow_id' => 'pflw_t' ], Payjp_API::$post_calls[1]['body'] );
	}

	/**
	 * An order paid by another request while its saved card is charged (a
	 * second submit, for example) has the second charge refunded, and the
	 * customer goes to the order-received page.
	 */
	#[Test]
	public function saved_card_charge_of_an_order_paid_meanwhile_is_refunded(): void {
		$stored = $this->stored_as( 'processing', true );
		$this->expect_not_completed( $stored );
		$stored->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/refunded automatically/' ) );
		$this->charged_with_saved_card( $stored );
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		Functions\expect( 'wc_add_notice' )->never();

		$result = $this->gateway()->process_payment( 1 );

		$this->assertSame(
			[
				'result'   => 'success',
				'redirect' => self::RECEIVED_URL,
			],
			$result
		);
		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}

	/**
	 * An order still awaiting payment is completed as stored, with the payment
	 * method and the flow put on it.
	 */
	#[Test]
	public function saved_card_charge_completes_the_stored_order(): void {
		$stored = $this->stored_as( 'pending' );
		$stored->shouldReceive( 'set_payment_method' )->once()->with( 'payjp_card' );
		$stored->shouldReceive( 'set_payment_method_title' )->once()->with( 'Credit card' );
		$stored->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_payment_flow_id', 'pflw_t' );
		$stored->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_payment_method', 'card' );
		$stored->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_capture_method', 'automatic' );
		$stored->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_flow_livemode', '0' );
		// Once with the flow, and once more by Payjp_Pending_Payment_Monitor::clear() (CLAUDE.md decision 8).
		$stored->shouldReceive( 'save' )->twice();
		$stored->shouldReceive( 'payment_complete' )->once()->with( 'pflw_t' );
		$stored->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_awaiting_webhook' );
		$stored->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_flow_poll_attempts' );
		$stored->shouldNotReceive( 'add_order_note' );
		$this->charged_with_saved_card( $stored );
		$gateway = $this->gateway();
		$gateway->shouldReceive( 'after_payment_complete' )->once()->with( $stored, Mockery::type( 'array' ) );

		$result = $gateway->process_payment( 1 );

		$this->assertSame(
			[
				'result'   => 'success',
				'redirect' => self::RECEIVED_URL,
			],
			$result
		);
		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}

	/**
	 * Whether cancelling the order refunded the transaction the stored order has.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function earlier_transactions(): array {
		return [
			'still held' => [ false ],
			'refunded'   => [ true ],
		];
	}

	/**
	 * An order found in a status the store adds to both payment filters, with a
	 * paid transaction: the charge is refunded while that payment is held, and
	 * kept when it was refunded and the store reopened the order (#79).
	 *
	 * @param bool $refunded Whether the earlier transaction was refunded.
	 */
	#[Test]
	#[DataProvider( 'earlier_transactions' )]
	public function saved_card_charge_is_kept_only_if_the_earlier_payment_was_refunded( bool $refunded ): void {
		$add = static fn( array $statuses ): array => array_merge( $statuses, [ 'quote-accepted' ] );
		Filters\expectApplied( 'woocommerce_valid_order_statuses_for_payment' )->andReturnUsing( $add );
		Filters\expectApplied( 'woocommerce_valid_order_statuses_for_payment_complete' )->andReturnUsing( $add );
		$stored = $this->stored_as( 'quote-accepted', false, 'pflw_0' );
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_cancel_refund_processed_pflw_0' )->andReturn( $refunded ? '1' : '' );
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_cancel_refund_processed' )->andReturn( '' );
		$stored->shouldReceive( 'set_payment_method' );
		$stored->shouldReceive( 'set_payment_method_title' );
		$stored->shouldReceive( 'update_meta_data' );
		$stored->shouldReceive( 'delete_meta_data' );
		$stored->shouldReceive( 'add_order_note' );
		$stored->shouldReceive( 'save' );
		$stored->shouldReceive( 'payment_complete' )->times( $refunded ? 1 : 0 )->with( 'pflw_t' );
		$this->charged_with_saved_card( $stored );
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		Functions\when( 'wc_add_notice' )->justReturn();
		$gateway = $this->gateway();
		$gateway->shouldReceive( 'after_payment_complete' );

		$result = $gateway->process_payment( 1 );

		$this->assertSame( $refunded ? 'success' : 'failure', $result['result'] );
		$this->assertSame(
			$refunded ? [ '/payment_flows' ] : [ '/payment_flows', '/payment_refunds' ],
			array_column( Payjp_API::$post_calls, 'endpoint' )
		);
	}
}
