<?php
/**
 * Unit tests for issue #99: an authorization event moves the order only while the
 * payment is still authorized at PAY.JP.
 *
 * A payment_flow.amount_capturable_updated event delivered again still says
 * requires_capture, whatever has happened to the flow since. The handler reads the
 * flow from the API, then the order again, and answers 503 when it cannot, so that
 * PAY.JP delivers the event again.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_API;
use Payjp_Settings;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Order;
use WP_REST_Request;

/**
 * Tests for the payment_flow.amount_capturable_updated webhook on an unpaid order.
 */
class StaleAuthorizationTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const NOTE = 'PAY.JP authorised via webhook. Payment will be captured when the order is marked Completed.';

	private string $status      = 'pending';
	private string $transaction = '';

	/**
	 * Meta of the order.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = [ '_payjp_payment_flow_id' => 'pfw_1', '_payjp_client_secret' => 'cs_1' ];

	/**
	 * Notes added to the order.
	 *
	 * @var string[]
	 */
	private array $notes = [];

	/**
	 * Requests sent to PAY.JP.
	 *
	 * @var string[]
	 */
	private array $requests = [];

	/**
	 * Secret keys an API client was built with.
	 *
	 * @var string[]
	 */
	private array $keys = [];

	private int $mails = 0;

	/**
	 * Settings of the plugin.
	 *
	 * @var array<string, mixed>
	 */
	private array $settings = [
		'webhook_secret'  => 'secret',
		'alert_email'     => 'ops@example.com',
		'test_secret_key' => 'sk_test_xxx',
		'live_secret_key' => 'sk_live_xxx',
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();
		JP4WC_Logger::$errors = [];

		foreach ( [ '__', 'esc_html', 'wp_specialchars_decode' ] as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'get_option' )->alias( fn(): array => $this->settings );
		Functions\when( 'wp_mail' )->alias(
			function (): bool {
				++$this->mails;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Payjp_Webhook_Handler::set_api_factory( null );
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── The authorization is gone ────────────────────────────────────────────

	/**
	 * The order was processing, was refunded or cancelled, and was set back.
	 *
	 * @param string $flow_status Status PAY.JP answers now.
	 * @param string $status      Status the order was set back to.
	 */
	#[Test]
	#[DataProvider( 'finished_flows' )]
	public function a_stale_event_does_not_move_the_order( string $flow_status, string $status ): void {
		$this->order();
		$this->status      = $status;
		$this->transaction = 'pfw_1';
		$this->payjp( [ 'status' => $flow_status ] );

		$this->assertSame( 200, $this->deliver() );
		$this->assertSame( 200, $this->deliver() );

		$this->assertSame( $status, $this->status );
		$this->assertSame( [], $this->notes );
		$this->assertSame( 0, $this->mails );
	}

	public static function finished_flows(): array {
		return [
			'captured, then refunded'       => [ 'succeeded', 'pending' ],
			'voided'                        => [ 'canceled', 'pending' ],
			'captured, the order on hold'   => [ 'succeeded', 'on-hold' ],
			'voided, the order on hold'     => [ 'canceled', 'on-hold' ],
		];
	}

	// ── The authorization stands ─────────────────────────────────────────────

	/**
	 * @param string $status Status of the order.
	 */
	#[Test]
	#[DataProvider( 'waiting_statuses' )]
	public function a_standing_authorization_moves_the_order( string $status ): void {
		$this->order();
		$this->status                          = $status;
		$this->meta['_payjp_awaiting_webhook'] = '1767000000';
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->assertSame( 200, $this->deliver() );

		$this->assertSame( 'processing', $this->status );
		$this->assertSame( 'pfw_1', $this->transaction );
		$this->assertSame( [ self::NOTE ], $this->notes );
		$this->assertArrayNotHasKey( '_payjp_awaiting_webhook', $this->meta, 'The poller still watches the order.' );
		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
	}

	public static function waiting_statuses(): array {
		return [ [ 'pending' ], [ 'on-hold' ] ];
	}

	#[Test]
	public function a_new_flow_after_a_refund_moves_the_order(): void {
		$this->order();
		$this->transaction                    = 'pfw_1';
		$this->meta['_payjp_payment_flow_id'] = 'pfw_2';
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->assertSame( 200, $this->deliver( [ 'id' => 'pfw_2' ] ) );

		$this->assertSame( 'processing', $this->status );
		$this->assertSame( 'pfw_2', $this->transaction );
		$this->assertSame( [ 'GET /payment_flows/pfw_2' ], $this->requests );
	}

	/**
	 * @param bool   $livemode Mode in the event.
	 * @param string $key      Secret key the flow is read with.
	 */
	#[Test]
	#[DataProvider( 'modes' )]
	public function the_flow_is_read_with_the_key_of_its_mode( bool $livemode, string $key ): void {
		$this->order();
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->deliver( [ 'livemode' => $livemode ] );

		$this->assertSame( [ $key ], $this->keys );
	}

	public static function modes(): array {
		return [
			'test' => [ false, 'sk_test_xxx' ],
			'live' => [ true, 'sk_live_xxx' ],
		];
	}

	// ── The flow or the order cannot be read ─────────────────────────────────

	/**
	 * @param array<string, mixed>|null $answer What PAY.JP answers; null for an error.
	 */
	#[Test]
	#[DataProvider( 'unusable_answers' )]
	public function an_unreadable_flow_is_asked_for_again( ?array $answer ): void {
		$this->order();
		$this->payjp( $answer );

		$this->assertSame( 503, $this->deliver() );
		$this->assertSame( 'pending', $this->status );
		$this->assertSame( '', $this->transaction );
		$this->assertSame( [], $this->notes );
		$this->assert_one_error_logged();

		// The event delivered again finds PAY.JP working.
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );
		$this->assertSame( 200, $this->deliver() );
		$this->assertSame( 'processing', $this->status );
	}

	public static function unusable_answers(): array {
		return [
			'error'                 => [ null ],
			'no status'             => [ [] ],
			'status is not a string' => [ [ 'status' => true ] ],
			'unexpected status'     => [ [ 'status' => 'processing' ] ],
		];
	}

	/**
	 * @param array<string, mixed> $flow     Values changed in the event.
	 * @param array<string, mixed> $settings Settings changed.
	 */
	#[Test]
	#[DataProvider( 'missing_clients' )]
	public function without_a_key_for_the_flow_the_order_does_not_move( array $flow, array $settings ): void {
		$this->order();
		$this->settings = array_merge( $this->settings, $settings );
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->assertSame( 503, $this->deliver( $flow ) );
		$this->assertSame( 'pending', $this->status );
		$this->assert_one_error_logged();
		$this->assertSame( [], $this->requests );
	}

	public static function missing_clients(): array {
		return [
			'no secret key'             => [ [], [ 'test_secret_key' => '' ] ],
			'livemode is not a boolean' => [ [ 'livemode' => 'false' ], [] ],
		];
	}

	#[Test]
	public function an_order_that_cannot_be_read_again_is_not_moved(): void {
		$this->order();
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ], static fn() => Functions\when( 'wc_get_order' )->justReturn( false ) );

		$this->assertSame( 503, $this->deliver() );
		$this->assertSame( 'pending', $this->status );
		$this->assert_one_error_logged();
	}

	// ── The order changed while PAY.JP was asked ─────────────────────────────

	#[Test]
	public function an_order_cancelled_meanwhile_is_voided_not_moved(): void {
		$this->order();
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ], fn() => $this->store( 'cancelled', '' ) );

		$this->assertSame( 200, $this->deliver() );

		$this->assertSame( 'cancelled', $this->status );
		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'automatically voided', $this->notes[0] );
		$this->assertSame( 1, $this->mails );
	}

	#[Test]
	public function an_order_moved_by_the_return_url_meanwhile_is_left_alone(): void {
		$this->order();
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ], fn() => $this->store( 'processing', 'pfw_1' ) );

		$this->assertSame( 200, $this->deliver() );

		$this->assertSame( 'processing', $this->status );
		$this->assertSame( [], $this->notes );
		$this->assertSame( 0, $this->mails );
		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
	}

	/**
	 * The order no longer belongs to the flow, so the event moves nothing, as when it
	 * arrives after the change and no order is found.
	 *
	 * @param array<string, string> $meta   Meta of the order after the change.
	 * @param string                $status Status after the change.
	 */
	#[Test]
	#[DataProvider( 'replaced_flows' )]
	public function an_order_that_left_the_flow_meanwhile_is_not_moved( array $meta, string $status ): void {
		$this->order();
		$this->payjp(
			[ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ],
			function () use ( $meta, $status ): void {
				$this->meta   = $meta;
				$this->status = $status;
			}
		);

		$this->assertSame( 200, $this->deliver() );

		$this->assertSame( $status, $this->status );
		$this->assertSame( '', $this->transaction );
		$this->assertSame( [], $this->notes );
		$this->assertSame( 0, $this->mails );
	}

	public static function replaced_flows(): array {
		return [
			'new flow'               => [ [ '_payjp_payment_flow_id' => 'pfw_2' ], 'pending' ],
			'another payment method' => [ [], 'on-hold' ],
		];
	}

	/**
	 * The order was authorized with pfw_1 and set back to pending, and the customer
	 * started pfw_2. pfw_1 still stands and is still the transaction ID, but the order
	 * would be captured with pfw_2.
	 */
	#[Test]
	public function a_standing_authorization_of_a_replaced_flow_does_not_move_the_order(): void {
		$this->order();
		$this->transaction                    = 'pfw_1';
		$this->meta['_payjp_payment_flow_id'] = 'pfw_2';
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->assertSame( 200, $this->deliver() );

		$this->assertSame( 'pending', $this->status );
		$this->assertSame( [], $this->notes );
		$this->assertSame( 0, $this->mails );
	}

	#[Test]
	public function an_order_with_only_the_transaction_id_is_moved(): void {
		$this->order();
		$this->transaction = 'pfw_1';
		$this->meta        = [];
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->assertSame( 200, $this->deliver() );

		$this->assertSame( 'processing', $this->status );
	}

	// ── No request to PAY.JP ─────────────────────────────────────────────────

	/**
	 * @param array<string, mixed> $flow Values changed in the event.
	 */
	#[Test]
	#[DataProvider( 'events_for_no_order' )]
	public function an_event_that_moves_no_order_asks_nothing( array $flow ): void {
		$this->order();
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->assertSame( 200, $this->deliver( $flow ) );

		$this->assertSame( 'pending', $this->status );
		$this->assertSame( [], $this->requests );
	}

	public static function events_for_no_order(): array {
		return [
			'unknown flow'         => [ [ 'id' => 'pfw_other' ] ],
			'no flow ID'           => [ [ 'id' => '' ] ],
			'not an authorization' => [ [ 'status' => 'requires_action' ] ],
		];
	}

	#[Test]
	public function an_event_for_an_order_already_moved_asks_nothing(): void {
		$this->order();
		$this->store( 'processing', 'pfw_1' );
		$this->payjp( [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture' ] );

		$this->assertSame( 200, $this->deliver() );
		$this->assertSame( [], $this->requests );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Make the order lookups find a PayPay order.
	 *
	 * Each lookup gives a copy that keeps the status and transaction ID of that
	 * moment, as WooCommerce does, so a test sees which copy the handler used.
	 */
	private function order(): void {
		Functions\when( 'wc_get_order' )->alias( fn(): WC_Order => $this->copy() );
		Functions\when( 'wc_get_orders' )->alias(
			fn( array $args ): array => ( '' !== $this->transaction && ( $args['transaction_id'] ?? null ) === $this->transaction )
				|| ( isset( $args['meta_key'] ) && ( $this->meta[ $args['meta_key'] ] ?? null ) === $args['meta_value'] )
				? [ $this->copy() ]
				: []
		);
	}

	/**
	 * Change the stored order, as another request does.
	 *
	 * @param string $status      Status.
	 * @param string $transaction Transaction ID.
	 */
	private function store( string $status, string $transaction ): void {
		$this->status      = $status;
		$this->transaction = $transaction;
	}

	/**
	 * Build a copy of the stored order. Changing it changes the stored order.
	 *
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function copy(): WC_Order {
		$status      = $this->status;
		$transaction = $this->transaction;

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		// No flow is recorded as replaced; ReplacedFlowTest covers those (#78).
		$order->shouldReceive( 'get_meta_data' )->andReturn( [] );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_paypay' );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_status' )->andReturnUsing(
			static function () use ( &$status ): string {
				return $status;
			}
		);
		$order->shouldReceive( 'get_transaction_id' )->andReturnUsing(
			static function () use ( &$transaction ): string {
				return $transaction;
			}
		);
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static function ( string|array $statuses ) use ( &$status ): bool {
				return in_array( $status, (array) $statuses, true );
			}
		);
		$order->shouldReceive( 'save', 'read_meta_data' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( string $key ): mixed => $this->meta[ $key ] ?? '' );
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
		$order->shouldReceive( 'set_transaction_id' )->andReturnUsing(
			function ( string $flow_id ) use ( &$transaction ): void {
				$transaction       = $flow_id;
				$this->transaction = $flow_id;
			}
		);
		$order->shouldReceive( 'update_status' )->andReturnUsing(
			function ( string $new_status, string $note ) use ( &$status ): void {
				$status        = $new_status;
				$this->status  = $new_status;
				$this->notes[] = $note;
			}
		);

		return $order;
	}

	/**
	 * Make PAY.JP answer a request for a flow.
	 *
	 * @param array<string, mixed>|null $answer Flow without its ID; null for an error.
	 * @param callable|null             $on_get Runs while PAY.JP is asked.
	 */
	private function payjp( ?array $answer, ?callable $on_get = null ): void {
		$api = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->andReturnUsing(
			function ( string $endpoint ) use ( $answer, $on_get ): array {
				$this->requests[] = 'GET ' . $endpoint;
				if ( null !== $on_get ) {
					$on_get();
				}
				if ( null === $answer ) {
					throw new RuntimeException( 'PAY.JP API returned HTTP 500.', 500 );
				}
				return [ 'id' => basename( $endpoint ) ] + $answer;
			}
		);
		$api->shouldReceive( 'post' )->andReturnUsing(
			function ( string $endpoint ): array {
				$this->requests[] = 'POST ' . $endpoint;
				return [ 'id' => 'pfw_1', 'status' => 'canceled' ];
			}
		);
		Payjp_Webhook_Handler::set_api_factory(
			function ( string $key ) use ( $api ): Payjp_API {
				$this->keys[] = $key;
				return $api;
			}
		);
	}

	/**
	 * The log is the only trace the store has of an authorization that was not applied.
	 */
	private function assert_one_error_logged(): void {
		$this->assertCount( 1, JP4WC_Logger::$errors );
		$this->assertStringContainsString( 'pfw_1', JP4WC_Logger::$errors[0] );
	}

	/**
	 * Deliver the authorization event of pfw_1 and give the HTTP status answered.
	 *
	 * @param array<string, mixed> $flow Values changed in the event.
	 */
	private function deliver( array $flow = [] ): int {
		$event = [
			'type' => 'payment_flow.amount_capturable_updated',
			'data' => array_merge( [ 'id' => 'pfw_1', 'amount' => 1000, 'currency' => 'jpy', 'status' => 'requires_capture', 'livemode' => false ], $flow ),
		];

		return Payjp_Webhook_Handler::handle_request(
			new WP_REST_Request( [ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ], $event )
		)->get_status();
	}
}
