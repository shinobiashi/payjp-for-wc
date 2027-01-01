<?php
/**
 * Unit tests for issues #94 and #110: a webhook for an order that is past awaiting
 * payment, because it is paid or in a status the store added ("shipped" here).
 *
 * The order is found by the flow ID it still has, for example after the store changed
 * its payment method and marked it as paid. The store is told once per flow; nothing
 * is refunded, and the order is not changed.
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
use Payjp_Settings;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WP_REST_Request;

/**
 * Tests for the alert about a payment of an order that was paid without it.
 */
class PaidOrderAlertTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const FLOW = 'pfw_1';

	/**
	 * Status and transaction ID that each read of the order returns, in turn. The
	 * last one is returned from then on; null means that the order cannot be read.
	 *
	 * @var list<array{0: string, 1: string}|null>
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
	 * Subject and body of the emails sent.
	 *
	 * @var list<array{0: string, 1: string}>
	 */
	private array $mails = [];

	/**
	 * Statuses the order was moved to.
	 *
	 * @var string[]
	 */
	private array $moved = [];

	/**
	 * Seconds of each wait. The tests do not wait.
	 *
	 * @var int[]
	 */
	private array $waits = [];

	/**
	 * Statuses that is_paid() counts.
	 *
	 * @var string[]
	 */
	private array $paid_statuses = [ 'processing', 'completed' ];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();
		OrderUtil::$hpos = true;

		$this->meta = [ '_payjp_payment_flow_id' => self::FLOW ];

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'wp_specialchars_decode' )->returnArg( 1 );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'clean_post_cache' )->justReturn( null );
		Functions\when( 'sleep' )->alias(
			function ( int $seconds ): int {
				$this->waits[] = $seconds;
				return 0;
			}
		);
		Functions\when( 'get_option' )->justReturn(
			[
				'webhook_secret'  => 'secret',
				'alert_email'     => 'ops@example.com',
				'test_secret_key' => 'sk_test_x',
			]
		);
		Functions\when( 'wc_get_orders' )->alias( fn(): array => [ $this->read() ] );
		Functions\when( 'wc_get_order' )->alias( fn(): WC_Order|false => $this->read() ?? false );
		Functions\when( 'wp_mail' )->alias(
			function ( string $to, string $subject, string $body ): bool {
				$this->mails[] = [ $subject, $body ];
				return true;
			}
		);

		// Nothing is asked of PAY.JP, and nothing is refunded.
		Payjp_Webhook_Handler::set_api_factory(
			function (): Payjp_API {
				$this->fail( 'No request to PAY.JP is expected.' );
			}
		);
	}

	protected function tearDown(): void {
		Payjp_Webhook_Handler::set_api_factory( null );
		OrderUtil::reset();
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	#[TestWith( [ 'processing', '' ] )]
	#[TestWith( [ 'completed', '' ] )]
	#[TestWith( [ 'processing', 'other_1' ] )]
	#[TestWith( [ 'completed', 'other_1' ] )]
	public function payment_of_an_order_paid_without_it_is_reported( string $status, string $transaction_id ): void {
		$this->reads = [ [ $status, $transaction_id ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'already marked as paid without it (' . $status . ')', $this->notes[0] );
		$this->assertStringContainsString( self::FLOW, $this->notes[0] );
		$this->assertCount( 1, $this->mails );
		$this->assertStringContainsString( 'already marked as paid', $this->mails[0][0] );
		$this->assertStringNotContainsString( 'closed order', $this->mails[0][0] );
		$this->assertStringContainsString( 'Order: #100', $this->mails[0][1] );
		$this->assertStringContainsString( 'Amount: ¥1,000', $this->mails[0][1] );
		$this->assertStringContainsString( 'was not refunded automatically', $this->mails[0][1] );
	}

	/**
	 * The report shows the order as it is stored now.
	 */
	#[Test]
	public function report_has_the_status_read_last(): void {
		$this->reads = [ [ 'processing', '' ], [ 'completed', '' ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assertStringContainsString( '(completed)', $this->notes[0] );
		$this->assertStringContainsString( 'Current order status: completed', $this->mails[0][1] );
	}

	/**
	 * PAY.JP can deliver the event again.
	 */
	#[Test]
	public function payment_is_reported_once_per_flow(): void {
		$this->reads = [ [ 'processing', '' ] ];

		$this->assertSame( 200, $this->deliver() );
		$this->assertSame( 200, $this->deliver() );

		$this->assertCount( 1, $this->notes );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * The flow completed the order, or authorized it and was captured later. An
	 * authorized order for downloads only has no paid date, so the date is not read
	 * (the order mock would fail).
	 */
	#[Test]
	#[TestWith( [ 'processing' ] )]
	#[TestWith( [ 'completed' ] )]
	#[TestWith( [ 'shipped' ] )]
	public function payment_that_the_order_was_paid_with_is_not_reported( string $status ): void {
		$this->reads = [ [ $status, self::FLOW ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assert_silent();
	}

	#[Test]
	public function refunded_payment_is_not_reported(): void {
		$this->reads = [ [ 'processing', '' ] ];
		$this->meta[ Payjp_Settings::FLOW_REFUND_META_PREFIX . self::FLOW . '_re_1' ] = '1000';

		$this->assertSame( 200, $this->deliver() );

		$this->assert_silent();
	}

	#[Test]
	public function partly_refunded_payment_is_reported(): void {
		$this->reads = [ [ 'processing', '' ] ];
		$this->meta[ Payjp_Settings::FLOW_REFUND_META_PREFIX . self::FLOW . '_re_1' ] = '400';

		$this->assertSame( 200, $this->deliver() );

		$this->assertCount( 1, $this->mails );
	}

	/**
	 * The return URL completes the order while the webhook looks at it. With posts
	 * storage the status is stored before the transaction ID.
	 *
	 * @param bool                                $hpos  Whether HPOS is in use.
	 * @param list<array{0: string, 1: string}> $reads What each read returns.
	 */
	#[Test]
	#[DataProvider( 'saves_in_progress' )]
	public function order_being_completed_with_the_payment_is_not_reported( bool $hpos, array $reads ): void {
		OrderUtil::$hpos = $hpos;
		$this->reads     = $reads;

		$this->assertSame( 200, $this->deliver() );

		$this->assert_silent();
	}

	/**
	 * @return array<string, array{0: bool, 1: list<array{0: string, 1: string}>}>
	 */
	public static function saves_in_progress(): array {
		return [
			'stored by the second read'                 => [ true, [ [ 'processing', '' ], [ 'processing', self::FLOW ] ] ],
			'posts storage, stored only after the wait' => [ false, [ [ 'processing', '' ], [ 'processing', '' ], [ 'processing', self::FLOW ] ] ],
			'posts storage, reopened order'             => [ false, [ [ 'processing', 'pfw_0' ], [ 'processing', 'pfw_0' ], [ 'processing', self::FLOW ] ] ],
			'store status, stored by the second read'   => [ true, [ [ 'shipped', '' ], [ 'shipped', self::FLOW ] ] ],
			'store status, posts storage'               => [ false, [ [ 'shipped', '' ], [ 'shipped', '' ], [ 'shipped', self::FLOW ] ] ],
			'moved to the store status meanwhile'       => [ true, [ [ 'processing', '' ], [ 'shipped', self::FLOW ] ] ],
		];
	}

	/**
	 * Only posts storage needs the wait. An order that was paid before and reopened
	 * keeps its earlier transaction ID until the save is finished.
	 *
	 * @param bool   $hpos           Whether HPOS is in use.
	 * @param string $transaction_id Transaction ID of the order.
	 * @param bool   $waits          Whether the handler waits.
	 */
	#[Test]
	#[TestWith( [ false, '', true ] )]
	#[TestWith( [ false, 'other_1', true ] )]
	#[TestWith( [ true, '', false ] )]
	public function handler_waits_only_for_a_save_that_can_be_in_progress( bool $hpos, string $transaction_id, bool $waits ): void {
		OrderUtil::$hpos = $hpos;
		$this->reads     = [ [ 'processing', $transaction_id ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( $waits ? [ Payjp_Settings::ORDER_SAVE_WAIT ] : [], $this->waits );
	}

	/**
	 * The text for a closed order stays as it was (#23).
	 */
	#[Test]
	public function payment_of_a_cancelled_order_keeps_its_own_text(): void {
		$this->reads = [ [ 'cancelled', '' ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'after it was already cancelled', $this->notes[0] );
		$this->assertStringContainsString( 'closed order', $this->mails[0][0] );
		$this->assertStringNotContainsString( 'marked as paid', $this->mails[0][1] );
	}

	/**
	 * PAY.JP delivers the event again after a 503, and it is handled by what the
	 * order is then.
	 *
	 * @param array{0: string, 1: string}|null $second What the second read returns.
	 */
	#[Test]
	#[DataProvider( 'changed_orders' )]
	public function event_is_asked_for_again_when_the_order_changed_meanwhile( ?array $second ): void {
		$this->reads = [ [ 'processing', '' ], $second ];

		$this->assertSame( 503, $this->deliver() );

		$this->assert_silent();
	}

	/**
	 * @return array<string, array{0: array{0: string, 1: string}|null}>
	 */
	public static function changed_orders(): array {
		return [
			'cannot be read'      => [ null ],
			'set back to pending' => [ [ 'pending', '' ] ],
			'cancelled'           => [ [ 'cancelled', '' ] ],
			'trashed'             => [ [ 'trash', '' ] ],
			// Paid with this flow and then cancelled: the next delivery reports it.
			'paid and cancelled'  => [ [ 'cancelled', self::FLOW ] ],
		];
	}

	#[Test]
	#[DataProvider( 'changed_orders' )]
	public function event_is_asked_for_again_when_an_order_in_a_store_status_changed_meanwhile( ?array $second ): void {
		$this->reads = [ [ 'shipped', '' ], $second ];

		$this->assertSame( 503, $this->deliver() );

		$this->assert_silent();
	}

	/**
	 * The store lists its status as a paid one.
	 */
	#[Test]
	public function store_status_counted_as_paid_is_not_reported(): void {
		$this->paid_statuses[] = 'shipped';
		$this->reads           = [ [ 'shipped', self::FLOW ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assert_silent();
	}

	/**
	 * Nothing shows that the flow paid the order, so it is reported as before #110.
	 */
	#[Test]
	#[TestWith( [ '' ] )]
	#[TestWith( [ 'other_1' ] )]
	public function payment_of_an_order_in_a_store_status_without_it_is_reported( string $transaction_id ): void {
		$this->reads = [ [ 'shipped', $transaction_id ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'after it was already shipped', $this->notes[0] );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * An order that was paid with the flow and closed later is still reported (#22, #23).
	 */
	#[Test]
	#[TestWith( [ 'cancelled' ] )]
	#[TestWith( [ 'refunded' ] )]
	#[TestWith( [ 'checkout-draft' ] )]
	public function payment_of_a_closed_order_paid_with_it_is_reported( string $status ): void {
		$this->reads = [ [ $status, self::FLOW ] ];

		$this->assertSame( 200, $this->deliver() );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'after it was already ' . $status, $this->notes[0] );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * The authorization that moved the order is delivered again (#110).
	 */
	#[Test]
	#[TestWith( [ 'processing' ] )]
	#[TestWith( [ 'shipped' ] )]
	public function authorization_that_the_order_has_is_not_reported( string $status ): void {
		$this->reads = [ [ $status, self::FLOW ] ];

		$this->assertSame( 200, $this->deliver( 'payment_flow.amount_capturable_updated', 'requires_capture' ) );

		$this->assert_silent();
	}

	#[Test]
	#[TestWith( [ 'shipped', '' ] )]
	#[TestWith( [ 'shipped', 'other_1' ] )]
	#[TestWith( [ 'refunded', self::FLOW ] )]
	public function other_authorization_is_reported( string $status, string $transaction_id ): void {
		$this->reads = [ [ $status, $transaction_id ] ];

		$this->assertSame( 200, $this->deliver( 'payment_flow.amount_capturable_updated', 'requires_capture' ) );

		$this->assertCount( 1, $this->notes );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * The first attempt failed, a retry on the same flow paid the order, and the
	 * failure is delivered last (#30, #110).
	 */
	#[Test]
	#[TestWith( [ 'processing' ] )]
	#[TestWith( [ 'shipped' ] )]
	public function late_failure_does_not_move_an_order_paid_with_the_flow( string $status ): void {
		$this->reads = [ [ $status, self::FLOW ] ];

		$this->assertSame( 200, $this->deliver( 'payment_flow.payment_failed', 'requires_payment_method' ) );

		$this->assert_silent();
	}

	/**
	 * payment_complete() can move the order to a status in both payment filters (#58).
	 * It is payable by the filters, but this flow has moved the order already.
	 *
	 * @param string $type   Event type.
	 * @param string $status Flow status in the event.
	 */
	#[Test]
	#[TestWith( [ 'payment_flow.payment_failed', 'requires_payment_method' ] )]
	#[TestWith( [ 'payment_flow.amount_capturable_updated', 'requires_capture' ] )]
	public function earlier_event_leaves_an_order_the_flow_moved_to_a_payable_store_status( string $type, string $status ): void {
		$this->make_payable( 'partial-payment' );
		$this->reads = [ [ 'partial-payment', self::FLOW ] ];

		$this->assertSame( 200, $this->deliver( $type, $status ) );

		$this->assert_silent();
	}

	/**
	 * An order that awaits payment. On hold, it can still have the flow of an earlier
	 * authorization as its transaction ID.
	 */
	#[Test]
	#[TestWith( [ 'pending', '' ] )]
	#[TestWith( [ 'on-hold', self::FLOW ] )]
	#[TestWith( [ 'quote-accepted', '' ] )]
	public function failure_moves_an_order_awaiting_payment( string $status, string $transaction_id ): void {
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		$this->make_payable( 'quote-accepted' );
		$this->reads = [ [ $status, $transaction_id ] ];

		$this->assertSame( 200, $this->deliver( 'payment_flow.payment_failed', 'requires_payment_method' ) );

		$this->assertSame( [ 'failed' ], $this->moved );
	}

	/**
	 * Add a status to both WooCommerce payment filters.
	 *
	 * @param string $status Order status without the wc- prefix.
	 */
	private function make_payable( string $status ): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, mixed $value ): mixed => str_starts_with( $hook, 'woocommerce_valid_order_statuses_for_payment' )
				? array_merge( $value, [ $status ] )
				: $value
		);
	}

	/**
	 * Assert that nothing was reported or marked as reported.
	 */
	private function assert_silent(): void {
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
		$this->assertSame( [], $this->moved );
		$this->assertArrayNotHasKey( '_payjp_alerted_late_succeeded_' . self::FLOW, $this->meta );
		$this->assertArrayNotHasKey( '_payjp_alerted_late_capturable_' . self::FLOW, $this->meta );
	}

	/**
	 * Deliver an event for the flow.
	 *
	 * @param string $type   Event type.
	 * @param string $status Flow status in the event.
	 * @return int HTTP status of the answer.
	 */
	private function deliver( string $type = 'payment_flow.succeeded', string $status = 'succeeded' ): int {
		$payload = [
			'type' => $type,
			'data' => [
				'id'       => self::FLOW,
				'status'   => $status,
				'amount'   => 1000,
				'livemode' => false,
			],
		];

		return Payjp_Webhook_Handler::handle_request(
			new WP_REST_Request(
				[
					'x-payjp-webhook-token' => 'secret',
					'content-type'          => 'application/json',
				],
				$payload
			)
		)->get_status();
	}

	/**
	 * Read the order. It must keep its payment method and transaction ID, so the mock
	 * has none of their setters. Status changes are recorded.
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
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_data_store' )->andReturn(
			new class() {
				public function get_current_class_name(): string {
					return static::class;
				}
			}
		);
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$order->shouldReceive( 'has_status' )->andReturnUsing( static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true ) );
		$order->shouldReceive( 'is_paid' )->andReturn( in_array( $status, $this->paid_statuses, true ) );
		$order->shouldReceive( 'update_status' )->andReturnUsing(
			function ( string $new_status ): bool {
				$this->moved[] = $new_status;
				return true;
			}
		);
		$order->shouldReceive( 'read_meta_data', 'save', 'delete_meta_data' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( string $key ): string => $this->meta[ $key ] ?? '' );
		$order->shouldReceive( 'get_meta_data' )->andReturnUsing(
			fn(): array => array_map(
				static fn( string $key, string $value ): object => (object) [
					'key'   => $key,
					'value' => $value,
				],
				array_keys( $this->meta ),
				$this->meta
			)
		);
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
