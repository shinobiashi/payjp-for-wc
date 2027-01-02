<?php
/**
 * Unit tests for issue #89: a Payment Flow that was refunded in full does not
 * complete the order.
 *
 * PAY.JP leaves a refunded flow at 'succeeded'. An order set back to pending after
 * the refund was completed again by a redelivered webhook, or by the return URL
 * opened again. The order mock here keeps its status, transaction ID and meta, so
 * that a test can run from the payment through the refund to the second attempt.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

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
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp_Card;
use WC_Order;
use WP_REST_Request;

/**
 * Tests for the refund records of the order and the checks that read them.
 */
class RefundedFlowTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const CHECKOUT_URL = 'https://example.com/checkout/';
	private const RECEIVED_URL = 'https://example.com/received/';
	private const NOTE         = 'already refunded in full';

	private string $status      = 'pending';
	private string $transaction = '';

	/**
	 * Meta of the order.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = [];

	/**
	 * Notes added to the order.
	 *
	 * @var string[]
	 */
	private array $notes = [];

	/**
	 * Endpoints posted to PAY.JP.
	 *
	 * @var string[]
	 */
	private array $posts = [];

	/**
	 * Flows the order was completed with.
	 *
	 * @var string[]
	 */
	private array $completed = [];

	/**
	 * Customer notices.
	 *
	 * @var string[]
	 */
	private array $notices = [];

	private int $mails = 0;

	/**
	 * What PAY.JP answers when asked for a flow, without its ID.
	 *
	 * @var array<string, mixed>
	 */
	private array $flow = [
		'status'          => 'succeeded',
		'amount'          => 1000,
		'currency'        => 'jpy',
		'amount_received' => 1000,
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();

		foreach ( [ '__', 'esc_html', 'wp_unslash', 'sanitize_text_field', 'wp_specialchars_decode' ] as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'is_email' )->justReturn( true );
		// Other tests define this one; true keeps the card-saving step out of here.
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( true );
		Functions\when( 'wc_get_checkout_url' )->justReturn( self::CHECKOUT_URL );
		Functions\when( 'get_option' )->justReturn(
			[ 'webhook_secret' => 'secret', 'alert_email' => 'ops@example.com', 'test_secret_key' => 'sk_test_xxx' ]
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new RuntimeException( 'redirect:' . $url );
			}
		);
		Functions\when( 'wc_add_notice' )->alias(
			function ( string $message ): void {
				$this->notices[] = $message;
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function (): bool {
				++$this->mails;
				return true;
			}
		);

		$_GET = [
			'payjp-return' => '1',
			'order_id'     => '1',
			'key'          => 'wc_order_key',
		];
	}

	protected function tearDown(): void {
		$_GET = [];
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Paid, refunded and set back to pending ───────────────────────────────

	/**
	 * Every way to refund the whole payment, reported to the plugin again.
	 *
	 * @param string $refund   How the payment is refunded; see refund().
	 * @param bool   $new_flow Whether the customer started a new, unpaid flow.
	 */
	#[Test]
	#[DataProvider( 'full_refunds' )]
	public function a_redelivered_webhook_does_not_complete_the_order( string $refund, bool $new_flow ): void {
		$this->paid_order();
		$this->refund( $refund );
		$this->reopen( $new_flow );

		$this->webhook( 'payment_flow.succeeded', [ 'id' => 'pfw_1' ] + $this->flow );
		$this->webhook( 'payment_flow.succeeded', [ 'id' => 'pfw_1' ] + $this->flow );

		$this->assertSame( [], $this->completed );
		$this->assertSame( 'pending', $this->status );
		$this->assertSame( 1, $this->refusals(), 'A redelivery adds no second note.' );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function full_refunds(): array {
		$cases = [];
		foreach ( [ 'order screen', 'order screen, in two parts', 'cancellation', 'dashboard', 'dashboard, in two parts', 'both' ] as $refund ) {
			$cases[ $refund ]               = [ $refund, false ];
			$cases[ $refund . ', new flow' ] = [ $refund, true ];
		}
		return $cases;
	}

	/**
	 * With a new flow the return URL asks PAY.JP about that one, so only the case
	 * without it can bring the refunded flow back.
	 *
	 * @param string $refund How the payment is refunded; see refund().
	 */
	#[Test]
	#[DataProvider( 'full_refunds_without_a_new_flow' )]
	public function the_return_url_does_not_complete_the_order( string $refund ): void {
		$order = $this->paid_order();
		$this->refund( $refund );
		$this->reopen( false );

		$this->assertSame( self::CHECKOUT_URL, $this->open_return_url( $order ) );
		$this->assertSame( self::CHECKOUT_URL, $this->open_return_url( $order ) );

		$this->assertSame( [], $this->completed );
		$this->assertSame( 'pending', $this->status );
		$this->assertSame( 1, $this->refusals(), 'Opening it again adds no second note.' );
		$this->assertSame( array_fill( 0, 2, 'Payment was not completed. Please try again.' ), $this->notices );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function full_refunds_without_a_new_flow(): array {
		return array_map(
			static fn( array $refund ): array => [ $refund[0] ],
			array_filter( self::full_refunds(), static fn( array $refund ): bool => ! $refund[1] )
		);
	}

	/**
	 * The poller stops watching the order. It does not release the flow, which
	 * would ask PAY.JP for another refund.
	 */
	#[Test]
	public function the_poller_does_not_complete_the_order(): void {
		$this->paid_order();
		$this->refund( 'dashboard' );
		$this->reopen( false );
		$this->meta['_payjp_awaiting_webhook'] = (string) time();
		$api                                   = $this->api();
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => $api );

		Payjp_Pending_Payment_Monitor::poll_flow( 1 );

		$this->assertSame( [], $this->completed );
		$this->assertSame( 'pending', $this->status );
		$this->assertSame( 1, $this->refusals() );
		$this->assertSame( [], $this->posts );
		$this->assertArrayNotHasKey( '_payjp_awaiting_webhook', $this->meta );
	}

	/**
	 * The new payment completes the order, by the webhook and by the return URL.
	 */
	#[Test]
	#[DataProvider( 'full_refunds' )]
	public function a_new_flow_still_completes_the_order( string $refund ): void {
		$order = $this->paid_order();
		$this->refund( $refund );

		$this->reopen( true );
		$this->webhook( 'payment_flow.succeeded', [ 'id' => 'pfw_2' ] + $this->flow );
		$this->assertSame( [ 'pfw_2' ], $this->completed );

		$this->reopen( true );
		$this->assertSame( self::RECEIVED_URL, $this->open_return_url( $order ) );
		$this->assertSame( [ 'pfw_2', 'pfw_2' ], $this->completed );
		$this->assertSame( 0, $this->refusals() );
	}

	/**
	 * Part of the money is still there, so the payment counts.
	 *
	 * @param string $refund How the payment is refunded; see refund().
	 */
	#[Test]
	#[DataProvider( 'partial_refunds' )]
	public function a_partial_refund_does_not_count( string $refund ): void {
		$order = $this->paid_order();
		$this->refund( $refund );

		$this->reopen( false );
		$this->webhook( 'payment_flow.succeeded', [ 'id' => 'pfw_1' ] + $this->flow );
		$this->reopen( false );
		$this->assertSame( self::RECEIVED_URL, $this->open_return_url( $order ) );

		$this->assertSame( [ 'pfw_1', 'pfw_1' ], $this->completed );
		$this->assertSame( 0, $this->refusals() );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function partial_refunds(): array {
		return [
			'order screen'                       => [ 'order screen, partial' ],
			'dashboard'                          => [ 'dashboard, partial' ],
			'the same event delivered two times' => [ 'dashboard, partial, delivered again' ],
		];
	}

	// ── Refund events ────────────────────────────────────────────────────────

	/**
	 * The events of one refund are recorded and noted once, in either order.
	 *
	 * @param array<int, array{0: string, 1: string}> $events Event types and refund statuses.
	 */
	#[Test]
	#[DataProvider( 'refund_events' )]
	public function the_events_of_a_refund_are_recorded_once( array $events ): void {
		$this->paid_order();

		foreach ( $events as [ $type, $status ] ) {
			$this->webhook( $type, $this->refund_object( 'pyr_a', 400, $status ) );
		}

		$this->assertSame( [ '_payjp_flow_refund_pfw_1_pyr_a' => '400' ], $this->records() );
		$this->assertSame( [ 'PAY.JP refund created (webhook). Refund ID: pyr_a. Amount: ¥400.' ], $this->notes );
	}

	/**
	 * As seen in test mode, for a card and for PayPay.
	 *
	 * @return array<string, array{0: array<int, array{0: string, 1: string}>}>
	 */
	public static function refund_events(): array {
		return [
			'card'                  => [ [ [ 'payment_refund.created', 'succeeded' ], [ 'payment_refund.completed', 'succeeded' ] ] ],
			'card, only created'    => [ [ [ 'payment_refund.created', 'succeeded' ] ] ],
			'card, completed first' => [ [ [ 'payment_refund.completed', 'succeeded' ], [ 'payment_refund.created', 'succeeded' ] ] ],
			'PayPay'                => [ [ [ 'payment_refund.created', 'pending' ], [ 'payment_refund.completed', 'succeeded' ] ] ],
			'names of the guide'    => [ [ [ 'refund.created', 'pending' ], [ 'refund.updated', 'succeeded' ] ] ],
		];
	}

	/**
	 * A refund that is not (yet) made is neither recorded nor noted.
	 *
	 * @param mixed $status Refund status.
	 */
	#[Test]
	#[DataProvider( 'unfinished_statuses' )]
	public function an_unfinished_refund_is_not_recorded( mixed $status ): void {
		$this->paid_order();
		$refund = $this->refund_object( 'pyr_a', 1000 );
		unset( $refund['status'] );

		$this->webhook( 'payment_refund.created', null === $status ? $refund : $refund + [ 'status' => $status ] );

		$this->assertSame( [], $this->records() );
		$this->assertSame( [], $this->notes );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function unfinished_statuses(): array {
		return [
			'pending'         => [ 'pending' ],
			'requires_action' => [ 'requires_action' ],
			'failed'          => [ 'failed' ],
			'canceled'        => [ 'canceled' ],
			'missing'         => [ null ],
			'not a string'    => [ true ],
		];
	}

	/**
	 * An event without a usable amount is left alone, so that the next one is not
	 * skipped as already processed.
	 *
	 * @param mixed $amount Amount of the first event; null leaves it out.
	 */
	#[Test]
	#[DataProvider( 'unusable_amounts' )]
	public function a_refund_event_without_an_amount_does_not_block_the_next_one( mixed $amount ): void {
		$this->paid_order();
		$refund = $this->refund_object( 'pyr_a', 1000 );
		$broken = [ 'amount' => $amount ] + $refund;
		if ( null === $amount ) {
			unset( $broken['amount'] );
		}

		$this->webhook( 'payment_refund.created', $broken );
		$this->assertSame( [], $this->records() );
		$this->assertSame( [], $this->notes );

		$this->webhook( 'payment_refund.completed', $refund );
		$this->assertSame( [ '_payjp_flow_refund_pfw_1_pyr_a' => '1000' ], $this->records() );
		$this->assertCount( 1, $this->notes );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function unusable_amounts(): array {
		return [
			'missing'      => [ null ],
			'zero'         => [ 0 ],
			'not a number' => [ 'x' ],
		];
	}

	/**
	 * The event of a refund made here adds nothing: do_refund() recorded it.
	 */
	#[Test]
	public function the_event_of_a_refund_from_the_order_screen_adds_nothing(): void {
		$this->paid_order();
		$this->refund( 'order screen' );
		$records = $this->records();
		$notes   = $this->notes;

		$this->webhook( 'payment_refund.completed', $this->refund_object( 'pyr_1', 1000 ) );

		$this->assertSame( [ '_payjp_flow_refund_pfw_1_pyr_1' => '1000' ], $records );
		$this->assertSame( $records, $this->records() );
		$this->assertSame( $notes, $this->notes );
	}

	/**
	 * Without an amount in the answer, the amount asked for is recorded. A full
	 * refund asks for none and covers the flow, whatever the order total is now.
	 */
	#[Test]
	public function a_refund_answered_without_an_amount_is_recorded(): void {
		$order = $this->paid_order();
		$card  = $this->card( $order, $this->api( false ) );

		$card->process_refund( 1, 300.0 );
		$this->assertSame( [ '_payjp_flow_refund_pfw_1_pyr_1' => '300' ], $this->records() );
		$this->assertFalse( Payjp_Settings::is_flow_fully_refunded( $order, 'pfw_1', $this->flow ) );

		$this->flow['amount_received'] = 5000;
		$card->process_refund( 1 );
		$this->assertTrue( Payjp_Settings::is_flow_fully_refunded( $order, 'pfw_1', $this->flow ) );
	}

	// ── The alert on a closed order (#23) ────────────────────────────────────

	/**
	 * A refunded order needs no action when its payment is reported again. With part
	 * of the money still at PAY.JP it does.
	 *
	 * @param string $refund How the payment is refunded; see refund().
	 * @param int    $mails  Number of alert emails.
	 */
	#[Test]
	#[DataProvider( 'closed_orders' )]
	public function a_late_webhook_of_a_refunded_flow_is_not_reported( string $refund, int $mails ): void {
		$this->paid_order();
		$this->refund( $refund );
		$this->status = 'refunded';
		$notes        = count( $this->notes );

		$this->webhook( 'payment_flow.succeeded', [ 'id' => 'pfw_1' ] + $this->flow );

		$this->assertSame( $mails, $this->mails );
		$this->assertCount( $notes + $mails, $this->notes );
		$this->assertSame( [], $this->completed );
	}

	/**
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function closed_orders(): array {
		return [
			'refunded in the order screen' => [ 'order screen', 0 ],
			'refunded in the dashboard'    => [ 'dashboard', 0 ],
			'refunded in part'             => [ 'dashboard, partial', 1 ],
		];
	}

	// ── The check itself ─────────────────────────────────────────────────────

	/**
	 * @param array<string, mixed> $meta     Order meta.
	 * @param array<string, mixed> $flow     Payment Flow object.
	 * @param bool                 $refunded Expected answer.
	 */
	#[Test]
	#[DataProvider( 'checks' )]
	public function the_recorded_refunds_are_compared_with_the_flow( array $meta, array $flow, bool $refunded ): void {
		$order      = $this->paid_order();
		$this->meta = $meta;

		$this->assertSame( $refunded, Payjp_Settings::is_flow_fully_refunded( $order, 'pfw_1', $flow ) );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}>
	 */
	public static function checks(): array {
		$flow = [ 'amount' => 1000, 'amount_received' => 1000 ];
		$key  = '_payjp_flow_refund_pfw_1_pyr_';
		return [
			'nothing recorded'               => [ [], $flow, false ],
			'one yen short'                  => [ [ $key . 'a' => '999' ], $flow, false ],
			'the whole amount'               => [ [ $key . 'a' => '1000' ], $flow, true ],
			'two refunds'                    => [ [ $key . 'a' => '400', $key . 'b' => '600' ], $flow, true ],
			'refunds of another flow'        => [ [ '_payjp_flow_refund_pfw_10_pyr_a' => '1000' ], $flow, false ],
			'cancellation refund up to 1.0.4' => [ [ '_payjp_cancel_refund_processed_pfw_1' => '1' ], $flow, true ],
			'the flag of 1.0.3, flow unknown' => [ [ '_payjp_cancel_refund_processed' => '1' ], $flow, false ],
			'captured in part'               => [ [ $key . 'a' => '600' ], [ 'amount' => 1000, 'amount_received' => 600 ], true ],
			'no received amount'             => [ [ $key . 'a' => '600' ], [ 'amount' => 1000 ], false ],
			'no amount, nothing recorded'    => [ [], [], false ],
			'no amount, a refund recorded'   => [ [ $key . 'a' => '1' ], [ 'amount' => null ], true ],
			'record that is not a number'    => [ [ $key . 'a' => 'x' ], $flow, false ],
		];
	}

	/**
	 * Two requests that record one refund at the same time each add a row.
	 */
	#[Test]
	public function a_refund_recorded_in_two_rows_counts_once(): void {
		$row   = (object) [ 'key' => '_payjp_flow_refund_pfw_1_pyr_a', 'value' => '500' ];
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->andReturn( '' );
		$order->shouldReceive( 'get_meta_data' )->andReturn( [ $row, clone $row ] );

		$this->assertFalse( Payjp_Settings::is_flow_fully_refunded( $order, 'pfw_1', [ 'amount' => 1000 ] ) );
	}

	#[Test]
	public function an_empty_flow_id_never_counts_as_refunded(): void {
		$order      = $this->paid_order();
		$this->meta = [ '_payjp_cancel_refund_processed_' => '1' ];

		$this->assertFalse( Payjp_Settings::is_flow_fully_refunded( $order, '', [ 'amount' => 1000 ] ) );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Build a card order paid with pfw_1 (¥1,000) and make the order lookups find it.
	 *
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function paid_order(): WC_Order {
		$this->status      = 'processing';
		$this->transaction = 'pfw_1';
		$this->meta        = [
			'_payjp_payment_flow_id' => 'pfw_1',
			'_payjp_capture_method'  => 'automatic',
			'_payjp_flow_livemode'   => '0',
		];

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
		$order->shouldReceive( 'get_date_paid' )->andReturn( new \DateTimeImmutable() );
		$order->shouldReceive( 'get_status' )->andReturnUsing( fn(): string => $this->status );
		$order->shouldReceive( 'get_transaction_id' )->andReturnUsing( fn(): string => $this->transaction );
		$order->shouldReceive( 'is_paid' )->andReturnUsing( fn(): bool => in_array( $this->status, [ 'processing', 'completed' ], true ) );
		$order->shouldReceive( 'has_status' )->andReturnUsing( fn( string|array $statuses ): bool => in_array( $this->status, (array) $statuses, true ) );
		$order->shouldReceive( 'save', 'read_meta_data' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( string $key ): mixed => $this->meta[ $key ] ?? '' );
		$order->shouldReceive( 'get_meta_data' )->andReturnUsing(
			fn(): array => array_map(
				static fn( string $key, mixed $value ): object => (object) [ 'key' => $key, 'value' => $value ],
				array_keys( $this->meta ),
				$this->meta
			)
		);
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( string $key, mixed $value ): void {
				$this->meta[ $key ] = $value;
			}
		);
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing(
			function ( string $key ): void {
				unset( $this->meta[ $key ] );
			}
		);
		$order->shouldReceive( 'add_order_note' )->andReturnUsing(
			function ( string $note ): void {
				$this->notes[] = $note;
			}
		);
		$order->shouldReceive( 'payment_complete' )->andReturnUsing(
			function ( string $flow_id ): void {
				$this->completed[] = $flow_id;
				$this->transaction = $flow_id;
				$this->status      = 'processing';
			}
		);

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_get_orders' )->alias(
			fn( array $args ): array => ( $args['transaction_id'] ?? null ) === $this->transaction
				|| ( isset( $args['meta_key'] ) && $this->meta[ $args['meta_key'] ] === $args['meta_value'] )
				? [ $order ]
				: []
		);

		return $order;
	}

	/**
	 * Refund pfw_1.
	 *
	 * @param string $how One of the names in the data providers.
	 */
	private function refund( string $how ): void {
		$order = wc_get_order( 1 );
		$card  = $this->card( $order, $this->api() );
		$event = fn( string $id, int $amount ) => $this->webhook( 'payment_refund.completed', $this->refund_object( $id, $amount ) );

		switch ( $how ) {
			case 'order screen':
				$this->assertTrue( $card->process_refund( 1, 1000.0 ) );
				break;
			case 'order screen, in two parts':
				$this->assertTrue( $card->process_refund( 1, 400.0 ) );
				$this->assertTrue( $card->process_refund( 1, 600.0 ) );
				break;
			case 'order screen, partial':
				$this->assertTrue( $card->process_refund( 1, 400.0 ) );
				break;
			case 'cancellation':
				$card->cancel_order( 1 );
				break;
			case 'dashboard':
				$event( 'pyr_x', 1000 );
				break;
			case 'dashboard, in two parts':
				$event( 'pyr_x', 400 );
				$event( 'pyr_y', 600 );
				break;
			case 'dashboard, partial':
				$event( 'pyr_x', 500 );
				break;
			case 'dashboard, partial, delivered again':
				$event( 'pyr_x', 500 );
				$event( 'pyr_x', 500 );
				break;
			case 'both':
				$this->assertTrue( $card->process_refund( 1, 400.0 ) );
				$event( 'pyr_x', 600 );
				break;
			default:
				$this->fail( 'Unknown refund: ' . $how );
		}
		$this->posts = [];
	}

	/**
	 * Set the order back to pending.
	 *
	 * @param bool $new_flow Whether the customer started a new flow, pfw_2.
	 */
	private function reopen( bool $new_flow ): void {
		$this->status = 'pending';
		if ( $new_flow ) {
			$this->meta['_payjp_payment_flow_id'] = 'pfw_2';
		}
	}

	/**
	 * Open the return URL and give the address it redirects to.
	 *
	 * @param WC_Order $order Order.
	 */
	private function open_return_url( WC_Order $order ): string {
		try {
			$this->card( $order, $this->api() )->handle_return();
		} catch ( RuntimeException $redirect ) {
			return substr( $redirect->getMessage(), strlen( 'redirect:' ) );
		}
		$this->fail( 'handle_return() did not redirect.' );
	}

	/**
	 * Build a PAY.JP mock. A refund gets the ID pyr_1, pyr_2, …
	 *
	 * @param bool $with_amount Whether a refund is answered with its amount.
	 * @return Payjp_API&\Mockery\MockInterface
	 */
	private function api( bool $with_amount = true ): Payjp_API {
		$refunds = 0;
		$api     = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->andReturnUsing(
			fn( string $endpoint ): array => [ 'id' => basename( $endpoint ) ] + $this->flow
		);
		$api->shouldReceive( 'post' )->andReturnUsing(
			function ( string $endpoint, array $body ) use ( &$refunds, $with_amount ): array {
				$this->posts[] = $endpoint;
				$this->assertSame( '/payment_refunds', $endpoint );
				return [ 'id' => 'pyr_' . ( ++$refunds ) ] + ( $with_amount ? [ 'amount' => $body['amount'] ?? 1000 ] : [] );
			}
		);
		return $api;
	}

	/**
	 * Build the card gateway with the given PAY.JP mock.
	 *
	 * @param WC_Order  $order Order the gateway finds.
	 * @param Payjp_API $api   PAY.JP mock.
	 * @return WC_Gateway_Payjp_Card&\Mockery\MockInterface
	 */
	private function card( WC_Order $order, Payjp_API $api ): WC_Gateway_Payjp_Card {
		$card = Mockery::mock( WC_Gateway_Payjp_Card::class )->makePartial()->shouldAllowMockingProtectedMethods();
		$card->shouldReceive( 'get_api' )->andReturn( $api );
		$card->shouldReceive( 'after_payment_complete' );
		$card->id = $order->get_payment_method();
		return $card;
	}

	/**
	 * A refund object of pfw_1, as PAY.JP sent it in test mode on 2026-12-25.
	 *
	 * @param string $id     Refund ID.
	 * @param int    $amount Refunded amount.
	 * @param string $status Refund status.
	 * @return array<string, mixed>
	 */
	private function refund_object( string $id, int $amount, string $status = 'succeeded' ): array {
		return [
			'id'              => $id,
			'amount'          => $amount,
			'object'          => 'payment_refund',
			'reason'          => null,
			'status'          => $status,
			'livemode'        => false,
			'metadata'        => [],
			'payment_flow_id' => 'pfw_1',
		];
	}

	/**
	 * Refund records of the order.
	 *
	 * @return array<string, mixed>
	 */
	private function records(): array {
		return array_filter( $this->meta, static fn( string $key ): bool => str_starts_with( $key, '_payjp_flow_refund_' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Number of notes that say a refunded payment was not applied.
	 */
	private function refusals(): int {
		return count( array_filter( $this->notes, static fn( string $note ): bool => str_contains( $note, self::NOTE ) && str_contains( $note, 'pfw_1' ) ) );
	}

	/**
	 * Deliver a webhook.
	 *
	 * @param string               $type   Event type.
	 * @param array<string, mixed> $object Object of the event.
	 */
	private function webhook( string $type, array $object ): void {
		$response = Payjp_Webhook_Handler::handle_request(
			new WP_REST_Request(
				[ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ],
				[ 'type' => $type, 'data' => $object ]
			)
		);
		$this->assertSame( 200, $response->get_status() );
	}
}
