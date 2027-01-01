<?php
/**
 * Unit tests for issue #112: the return URL and the poller for an order in a status
 * the store added that is neither paid nor payable ("shipped" here).
 *
 * With posts storage the status is stored before the transaction ID, so an order that
 * the webhook is completing right now looks as if this payment were not on it. A good
 * payment must not be refunded for that.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_API;
use Payjp_Pending_Payment_Monitor;
use Payjp_Settings;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp_Card;
use WC_Order;
use WC_Subscription;
use WP_REST_Request;

/**
 * Thrown by the wp_safe_redirect() stub in place of the redirect and exit.
 */
class Store_Status_Redirect extends RuntimeException {}

/**
 * Tests for the payment of an order in a status the store added.
 */
class StoreStatusOrderTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const FLOW         = 'pfw_1';
	private const CHECKOUT_URL = 'https://example.com/checkout/';
	private const RECEIVED_URL = 'https://example.com/checkout/order-received/1/';

	/**
	 * What each read of the order returns, in turn: status, transaction ID, and the flow
	 * in the order meta when it is not FLOW. The last one is returned from then on; null
	 * means that the order cannot be read.
	 *
	 * @var list<array{0: string, 1: string, 2?: string}|null>
	 */
	private array $reads = [];

	/**
	 * Meta of the stored order.
	 *
	 * @var array<string, string>
	 */
	private array $meta = [];

	/**
	 * Notes added to the order.
	 *
	 * @var string[]
	 */
	private array $notes = [];

	/**
	 * Subjects of the emails sent.
	 *
	 * @var string[]
	 */
	private array $mails = [];

	/**
	 * Error notices shown to the customer.
	 *
	 * @var string[]
	 */
	private array $errors = [];

	/**
	 * Seconds of each wait. The tests do not wait.
	 *
	 * @var int[]
	 */
	private array $waits = [];

	/**
	 * How often cancel_order() was called, which refunds or voids the flow.
	 *
	 * @var int
	 */
	private int $released = 0;

	/**
	 * How often the polls of the order were unscheduled.
	 *
	 * @var int
	 */
	private int $unscheduled = 0;

	/**
	 * How often the flow was read from PAY.JP.
	 *
	 * @var int
	 */
	private int $asked = 0;

	/**
	 * Status of the flow that PAY.JP answers.
	 *
	 * @var string
	 */
	private string $flow_status = 'succeeded';

	/**
	 * Card gateway partial mock.
	 *
	 * @var WC_Gateway_Payjp_Card&\Mockery\MockInterface
	 */
	private WC_Gateway_Payjp_Card $gateway;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();
		OrderUtil::$hpos = false;

		$this->meta = [ '_payjp_payment_flow_id' => self::FLOW ];

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'wp_specialchars_decode' )->returnArg( 1 );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'as_unschedule_action' )->alias(
			function (): int {
				++$this->unscheduled;
				return 0;
			}
		);
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\when( 'as_schedule_single_action' )->justReturn( 1 );
		Functions\when( 'wc_get_order_status_name' )->returnArg( 1 );
		Functions\when( 'wc_get_checkout_url' )->justReturn( self::CHECKOUT_URL );
		Functions\when( 'get_option' )->justReturn(
			[
				'webhook_secret'  => 'secret',
				'alert_email'     => 'ops@example.com',
				'test_secret_key' => 'sk_test_x',
			]
		);
		Functions\when( 'wc_get_orders' )->alias( fn(): array => [ $this->read() ] );
		Functions\when( 'wc_get_order' )->alias( fn(): WC_Order|false => $this->read() ?? false );
		Functions\when( 'sleep' )->alias(
			function ( int $seconds ): int {
				$this->waits[] = $seconds;
				return 0;
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( string $to, string $subject ): bool {
				$this->mails[] = $subject;
				return true;
			}
		);
		Functions\when( 'wc_add_notice' )->alias(
			function ( string $message ): void {
				$this->errors[] = $message;
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new Store_Status_Redirect( $url );
			}
		);

		// Reads of the flow only: any other request, such as a refund, fails the test.
		$api = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->andReturnUsing(
			function (): array {
				++$this->asked;
				return [
					'id'     => self::FLOW,
					'status' => $this->flow_status,
					'amount' => 1000,
				];
			}
		);
		$api->shouldNotReceive( 'post' );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn(): Payjp_API => $api );
		Payjp_Webhook_Handler::set_api_factory( static fn(): Payjp_API => $api );

		$this->gateway = Mockery::mock( WC_Gateway_Payjp_Card::class )
			->makePartial()
			->shouldAllowMockingProtectedMethods();
		$this->gateway->shouldReceive( 'get_api' )->andReturn( $api );
		$this->gateway->shouldNotReceive( 'after_payment_complete' );
		$this->gateway->shouldReceive( 'cancel_order' )->andReturnUsing(
			function (): void {
				++$this->released;
			}
		);
		$this->gateway->id = 'payjp_card';

		$registry = Mockery::mock();
		$registry->shouldReceive( 'payment_gateways' )->andReturn( [ 'payjp_card' => $this->gateway ] );
		$woocommerce = Mockery::mock();
		$woocommerce->shouldReceive( 'payment_gateways' )->andReturn( $registry );
		Functions\when( 'WC' )->justReturn( $woocommerce );

		$_GET = [
			'payjp-return' => '1',
			'order_id'     => '1',
			'key'          => 'wc_order_key',
		];
	}

	protected function tearDown(): void {
		$_GET = [];
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Payjp_Webhook_Handler::set_api_factory( null );
		OrderUtil::reset();
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The two paths that ask PAY.JP and read the order again, with both flow statuses.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function paths(): array {
		return [
			'return URL, succeeded'        => [ 'return', 'succeeded' ],
			'return URL, requires_capture' => [ 'return', 'requires_capture' ],
			'poller, succeeded'            => [ 'poll', 'succeeded' ],
			'poller, requires_capture'     => [ 'poll', 'requires_capture' ],
		];
	}

	// ── The order is completed while PAY.JP is asked ─────────────────────────

	/**
	 * The transaction ID is there after the wait, so the payment is on the order. No
	 * paid date is read (the order mock has none): an authorized order for downloads
	 * only has none.
	 *
	 * @param string $path        Path under test.
	 * @param string $flow_status Status PAY.JP answers.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function order_being_completed_with_the_payment_keeps_it( string $path, string $flow_status ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ], [ 'shipped', self::FLOW ] ];

		$this->assert_customer_sees_the_order( $this->run_path( $path, $flow_status ) );

		$this->assertSame( [ Payjp_Settings::ORDER_SAVE_WAIT ], $this->waits );
		$this->assert_nothing_done();
	}

	/**
	 * A reopened order keeps its earlier transaction ID until the save is finished.
	 */
	#[Test]
	#[TestWith( [ 'return' ] )]
	#[TestWith( [ 'poll' ] )]
	public function reopened_order_being_completed_keeps_the_payment( string $path ): void {
		$this->reads = [ [ 'pending', 'pfw_0' ], [ 'shipped', 'pfw_0' ], [ 'shipped', self::FLOW ] ];

		$this->assert_customer_sees_the_order( $this->run_path( $path ) );

		$this->assert_nothing_done();
	}

	/**
	 * The save is finished when the order is read again: nothing to wait for.
	 *
	 * @param string $path        Path under test.
	 * @param string $flow_status Status PAY.JP answers.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function completed_order_is_not_waited_for( string $path, string $flow_status ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', self::FLOW ] ];

		$this->assert_customer_sees_the_order( $this->run_path( $path, $flow_status ) );

		$this->assertSame( [], $this->waits );
		$this->assert_nothing_done();
	}

	/**
	 * Moved on to a paid status during the wait.
	 */
	#[Test]
	#[TestWith( [ 'return' ] )]
	#[TestWith( [ 'poll' ] )]
	public function order_paid_during_the_wait_keeps_the_payment( string $path ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ], [ 'completed', self::FLOW ] ];

		$this->assert_customer_sees_the_order( $this->run_path( $path ) );

		$this->assert_nothing_done();
	}

	// ── The payment is not on the order ──────────────────────────────────────

	/**
	 * The store moved the order by hand, or saving it takes longer than the wait. The
	 * store is told, and nothing is refunded or voided.
	 *
	 * @param string $path        Path under test.
	 * @param string $flow_status Status PAY.JP answers.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function payment_that_is_not_on_the_order_is_reported_and_kept( string $path, string $flow_status ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ] ];

		$this->assert_customer_sees_the_order( $this->run_path( $path, $flow_status ) );

		$this->assertSame( [ Payjp_Settings::ORDER_SAVE_WAIT ], $this->waits );
		$this->assertSame( 0, $this->released );
		$this->assert_reported_once();
		// The poller stops watching the order (CLAUDE.md decision 8).
		$this->assertSame( 'poll' === $path ? 1 : 0, $this->unscheduled );
	}

	/**
	 * A flow that took nothing is no payment to report, and nothing to wait for.
	 */
	#[Test]
	#[TestWith( [ 'canceled' ] )]
	#[TestWith( [ 'payment_failed' ] )]
	public function flow_that_took_nothing_is_not_reported( string $flow_status ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ] ];

		$this->run_path( 'poll', $flow_status );

		$this->assertSame( [], $this->waits );
		$this->assertSame( 1, $this->unscheduled );
		$this->assert_nothing_done();
	}

	/**
	 * HPOS stores the status and the transaction ID at once, so there is no wait.
	 *
	 * @param string $path        Path under test.
	 * @param string $flow_status Status PAY.JP answers.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function hpos_order_is_reported_without_a_wait( string $path, string $flow_status ): void {
		OrderUtil::$hpos = true;
		$this->reads     = [ [ 'pending', '' ], [ 'shipped', 'other_1' ] ];

		$this->assert_customer_sees_the_order( $this->run_path( $path, $flow_status ) );

		$this->assertSame( [], $this->waits );
		$this->assertSame( 0, $this->released );
		$this->assert_reported_once();
	}

	/**
	 * The webhook brings the same payment: the store is told once, whichever is first.
	 *
	 * @param string $path        Path under test.
	 * @param string $flow_status Status PAY.JP answers.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function webhook_does_not_report_the_payment_again( string $path, string $flow_status ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ] ];

		$this->run_path( $path, $flow_status );
		$this->deliver();

		$this->assert_reported_once();
	}

	#[Test]
	#[DataProvider( 'paths' )]
	public function payment_the_webhook_reported_is_not_reported_again( string $path, string $flow_status ): void {
		$this->flow_status = $flow_status;
		$this->reads       = [ [ 'shipped', '' ] ];
		$this->deliver();
		$this->assert_reported_once();

		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ] ];
		$this->run_path( $path, $flow_status );

		$this->assert_reported_once();
	}

	// ── The order changes during the wait ────────────────────────────────────

	/**
	 * An order closed by the store still has its payment returned (#56). Its cancellation
	 * does that for a cancelled order, so it is not done twice.
	 *
	 * @param string $path     Path under test.
	 * @param string $status   Status of the order after the wait.
	 * @param int    $released How often the flow is released here.
	 */
	#[Test]
	#[TestWith( [ 'return', 'refunded', 1 ] )]
	#[TestWith( [ 'return', 'trash', 1 ] )]
	#[TestWith( [ 'return', 'cancelled', 0 ] )]
	#[TestWith( [ 'poll', 'refunded', 1 ] )]
	#[TestWith( [ 'poll', 'cancelled', 0 ] )]
	public function order_closed_during_the_wait_is_released( string $path, string $status, int $released ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ], [ $status, '' ] ];

		$url = $this->run_path( $path );

		if ( null !== $url ) {
			$this->assertSame( self::CHECKOUT_URL, $url );
			$this->assertSame( [ 'This order can no longer be paid.' ], $this->errors );
		}
		$this->assertSame( $released, $this->released );
		$this->assertCount( 1, $this->notes );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * The same without the wait: only a status the store added is treated differently.
	 */
	#[Test]
	#[TestWith( [ 'return', 'refunded', 1 ] )]
	#[TestWith( [ 'return', 'checkout-draft', 1 ] )]
	#[TestWith( [ 'return', 'cancelled', 0 ] )]
	#[TestWith( [ 'poll', 'refunded', 1 ] )]
	#[TestWith( [ 'poll', 'cancelled', 0 ] )]
	public function closed_order_is_released_without_a_wait( string $path, string $status, int $released ): void {
		$this->reads = [ [ 'pending', '' ], [ $status, '' ] ];

		$this->run_path( $path );

		$this->assertSame( [], $this->waits );
		$this->assertSame( $released, $this->released );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * The customer started a new payment in another tab: this flow is not the one of the
	 * order any more, so it is left to Payjp_Replaced_Flow (#78).
	 */
	#[Test]
	#[TestWith( [ 'return' ] )]
	#[TestWith( [ 'poll' ] )]
	public function flow_replaced_during_the_wait_is_not_reported( string $path ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ], [ 'pending', '', 'pfw_2' ] ];

		$url = $this->run_path( $path );

		if ( null !== $url ) {
			$this->assertSame( self::CHECKOUT_URL, $url );
			$this->assertSame( [ 'Payment was not completed. Please try again.' ], $this->errors );
		}
		$this->assert_nothing_done();
	}

	#[Test]
	#[TestWith( [ 'return' ] )]
	#[TestWith( [ 'poll' ] )]
	public function order_that_cannot_be_read_after_the_wait_is_left_alone( string $path ): void {
		$this->reads = [ [ 'pending', '' ], [ 'shipped', '' ], null ];

		$url = $this->run_path( $path );

		if ( null !== $url ) {
			$this->assertSame( self::CHECKOUT_URL, $url );
		}
		$this->assert_nothing_done();
	}

	// ── The customer comes back after the order was completed ───────────────

	/**
	 * No request goes to PAY.JP. HPOS or not, and without a paid date.
	 */
	#[Test]
	#[TestWith( [ true ] )]
	#[TestWith( [ false ] )]
	public function customer_who_comes_back_later_sees_the_order( bool $hpos ): void {
		OrderUtil::$hpos = $hpos;
		$this->reads     = [ [ 'shipped', self::FLOW ] ];

		$this->assert_customer_sees_the_order( $this->run_path( 'return' ) );

		$this->assertSame( 0, $this->asked );
		$this->assertSame( [], $this->waits );
		$this->assert_nothing_done();
	}

	/**
	 * The webhook is completing the order when the customer comes back.
	 */
	#[Test]
	#[TestWith( [ 'shipped' ] )]
	#[TestWith( [ 'completed' ] )]
	public function customer_who_comes_back_during_the_save_sees_the_order( string $status ): void {
		$this->reads = [ [ 'shipped', '' ], [ $status, self::FLOW ] ];

		$this->assert_customer_sees_the_order( $this->run_path( 'return' ) );

		$this->assertSame( 0, $this->asked );
		$this->assertSame( [ Payjp_Settings::ORDER_SAVE_WAIT ], $this->waits );
		$this->assert_nothing_done();
	}

	/**
	 * Closed orders are refused before PAY.JP is asked, also when this flow paid them
	 * (#22), and so is an order in a store status that this flow did not pay.
	 *
	 * @param list<array{0: string, 1: string}|null> $reads What each read returns.
	 */
	#[Test]
	#[DataProvider( 'refused_orders' )]
	public function order_that_this_flow_did_not_move_on_is_refused( array $reads ): void {
		$this->reads = $reads;

		$this->assertSame( self::CHECKOUT_URL, $this->run_path( 'return' ) );

		$this->assertSame( [ 'This order can no longer be paid.' ], $this->errors );
		$this->assertSame( 0, $this->asked );
		$this->assert_nothing_done();
	}

	/**
	 * @return array<string, array{0: list<array{0: string, 1: string}|null>}>
	 */
	public static function refused_orders(): array {
		return [
			'cancelled'                 => [ [ [ 'cancelled', self::FLOW ] ] ],
			'refunded'                  => [ [ [ 'refunded', self::FLOW ] ] ],
			'store status, not paid'    => [ [ [ 'shipped', '' ] ] ],
			'store status, other one'   => [ [ [ 'shipped', 'other_1' ] ] ],
			'cancelled during the wait' => [ [ [ 'shipped', '' ], [ 'cancelled', self::FLOW ] ] ],
			'not readable any more'     => [ [ [ 'shipped', '' ], null ] ],
		];
	}

	/**
	 * A renewal can have a copy of the parent order's flow and nothing of its own (#104).
	 * That flow does not tell how the renewal was paid.
	 */
	#[Test]
	public function renewal_with_a_copied_flow_is_refused_without_a_wait(): void {
		$this->meta['_subscription_renewal'] = '7';
		$subscription                        = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( self::FLOW );
		Functions\when( 'wcs_get_subscriptions_for_order' )->justReturn( [ $subscription ] );
		Functions\when( 'wc_get_orders' )->justReturn( [] );
		$this->reads = [ [ 'shipped', '' ] ];

		$this->assertSame( self::CHECKOUT_URL, $this->run_path( 'return' ) );

		$this->assertSame( [], $this->waits );
		$this->assertSame( 0, $this->asked );
	}

	#[Test]
	#[TestWith( [ '' ] )]
	#[TestWith( [ 'other_1' ] )]
	public function order_without_a_flow_is_refused_without_a_wait( string $transaction_id ): void {
		$this->meta  = [];
		$this->reads = [ [ 'shipped', $transaction_id ] ];

		$this->assertSame( self::CHECKOUT_URL, $this->run_path( 'return' ) );

		$this->assertSame( [], $this->waits );
		$this->assertSame( 0, $this->asked );
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/**
	 * Run the return URL or the poller.
	 *
	 * @param string $path        'return' or 'poll'.
	 * @param string $flow_status Status PAY.JP answers.
	 * @return string|null URL the customer is sent to; null for the poller.
	 */
	private function run_path( string $path, string $flow_status = 'succeeded' ): ?string {
		$this->flow_status = $flow_status;
		if ( 'poll' === $path ) {
			Payjp_Pending_Payment_Monitor::poll_flow( 1 );
			return null;
		}

		try {
			$this->gateway->handle_return();
		} catch ( Store_Status_Redirect $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'handle_return() did not redirect.' );
	}

	/**
	 * Deliver the webhook event of the flow.
	 */
	private function deliver(): void {
		$response = Payjp_Webhook_Handler::handle_request(
			new WP_REST_Request(
				[
					'x-payjp-webhook-token' => 'secret',
					'content-type'          => 'application/json',
				],
				[
					'type' => 'succeeded' === $this->flow_status ? 'payment_flow.succeeded' : 'payment_flow.amount_capturable_updated',
					'data' => [
						'id'       => self::FLOW,
						'status'   => $this->flow_status,
						'amount'   => 1000,
						'livemode' => false,
					],
				]
			)
		);
		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Assert that the customer, when there is one, is sent to the order received page.
	 *
	 * @param string|null $url Result of run_path().
	 */
	private function assert_customer_sees_the_order( ?string $url ): void {
		if ( null !== $url ) {
			$this->assertSame( self::RECEIVED_URL, $url );
		}
		$this->assertSame( [], $this->errors );
	}

	/**
	 * Assert that nothing was refunded, voided or reported.
	 */
	private function assert_nothing_done(): void {
		$this->assertSame( 0, $this->released );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * Assert that the store was told once that the payment is not on the order.
	 */
	private function assert_reported_once(): void {
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'after it was already shipped', $this->notes[0] );
		$this->assertStringContainsString( self::FLOW, $this->notes[0] );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * Read the order. It must never be completed or moved, so the mock has none of the
	 * methods that do so.
	 *
	 * @return (WC_Order&\Mockery\MockInterface)|null
	 */
	private function read(): ?WC_Order {
		$read = 1 < count( $this->reads ) ? array_shift( $this->reads ) : $this->reads[0];
		if ( null === $read ) {
			return null;
		}
		[ $status, $transaction_id ] = $read;

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
		$order->shouldReceive( 'get_data_store' )->andReturn(
			new class() {
				public function get_current_class_name(): string {
					return static::class;
				}
			}
		);
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$order->shouldReceive( 'get_date_paid' )->andReturn( null );
		$order->shouldReceive( 'has_status' )->andReturnUsing( static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true ) );
		$order->shouldReceive( 'is_paid' )->andReturn( in_array( $status, [ 'processing', 'completed' ], true ) );
		$order->shouldReceive( 'read_meta_data', 'save', 'delete_meta_data' );
		$flow = $read[2] ?? null;
		$order->shouldReceive( 'get_meta' )->andReturnUsing(
			fn( string $key ): string => null !== $flow && '_payjp_payment_flow_id' === $key ? $flow : ( $this->meta[ $key ] ?? '' )
		);
		$order->shouldReceive( 'get_meta_data' )->andReturn( [] );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( string $key, string $value ): void {
				$this->meta[ $key ] = $value;
			}
		);
		$order->shouldReceive( 'add_order_note' )->andReturnUsing(
			function ( string $note ): void {
				$this->notes[] = $note;
			}
		);

		return $order;
	}
}
