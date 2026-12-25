<?php
/**
 * Unit tests for issue #77: the automatic refund of a cancelled order, and the
 * late-webhook alerts (#23), are recorded per Payment Flow, not per order.
 *
 * An order can be cancelled and refunded, set back to pending, and paid again
 * with a new flow. Up to 1.0.3 the flags held '1', so the second payment was
 * neither refunded nor reported. The order mock here keeps its meta, so that a
 * test can run through both payments.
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
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp_Card;
use WC_Order;
use WP_REST_Request;

/**
 * Tests for the flags `_payjp_cancel_refund_processed`,
 * `_payjp_alerted_late_succeeded` and `_payjp_alerted_late_capturable`.
 */
class CancelRefundPerFlowTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const REFUND_FLAG     = '_payjp_cancel_refund_processed';
	private const SUCCEEDED_FLAG  = '_payjp_alerted_late_succeeded';
	private const CAPTURABLE_FLAG = '_payjp_alerted_late_capturable';

	/**
	 * Meta of the order mock.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = [];

	/**
	 * Notes added to the order mock.
	 *
	 * @var string[]
	 */
	private array $notes = [];

	/**
	 * Requests sent to the PAY.JP mock with POST, as [ endpoint, body ].
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private array $posts = [];

	/**
	 * Number of alert emails sent.
	 */
	private int $mails = 0;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'add_action' )->justReturn( null );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'wp_specialchars_decode' )->returnArg( 1 );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn(
			[ 'webhook_secret' => 'secret', 'alert_email' => 'ops@example.com', 'test_secret_key' => 'sk_test_xxx' ]
		);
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

	// ── Cancelling the order ─────────────────────────────────────────────────

	#[Test]
	public function cancelling_twice_with_one_flow_refunds_it_once(): void {
		$order = $this->order( 'pfw_1' );
		$card  = $this->card( $order, $this->api( [ 'succeeded', 'succeeded' ] ) );

		$card->cancel_order( 1 );
		$notes = $this->notes;
		$card->cancel_order( 1 );

		$this->assertSame( [ 'pfw_1' ], $this->refunded_flows() );
		$this->assertSame( 'pfw_1', $this->meta[ self::REFUND_FLAG ] );
		$this->assertSame( $notes, $this->notes, 'The second cancellation adds nothing.' );
	}

	#[Test]
	public function cancelling_after_a_second_payment_refunds_that_payment_too(): void {
		$order = $this->order( 'pfw_1' );
		$card  = $this->card( $order, $this->api( [ 'succeeded', 'succeeded', 'succeeded' ] ) );

		$card->cancel_order( 1 );
		$this->meta['_payjp_payment_flow_id'] = 'pfw_2';
		$card->cancel_order( 1 );
		$card->cancel_order( 1 );

		$this->assertSame( [ 'pfw_1', 'pfw_2' ], $this->refunded_flows() );
		$this->assertSame( 'pfw_2', $this->meta[ self::REFUND_FLAG ] );
	}

	/**
	 * A failed refund is not recorded, so the next cancellation tries again, and
	 * the refund recorded for the first flow stays.
	 */
	#[Test]
	public function a_failed_refund_of_the_second_flow_is_not_recorded(): void {
		$order = $this->order( 'pfw_2', [ self::REFUND_FLAG => 'pfw_1' ] );
		$api   = $this->api( [ 'succeeded' ], new RuntimeException( 'refund declined' ) );

		$this->card( $order, $api )->cancel_order( 1 );

		$this->assertSame( [ 'pfw_2' ], $this->refunded_flows() );
		$this->assertSame( 'pfw_1', $this->meta[ self::REFUND_FLAG ] );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'refund declined', $this->notes[0] );
	}

	/**
	 * The '1' saved up to 1.0.3 does not say which flow was refunded: nothing is
	 * refunded, and a note asks the merchant to check.
	 */
	#[Test]
	public function an_old_flag_leaves_a_note_and_refunds_nothing(): void {
		$order = $this->order( 'pfw_2', [ self::REFUND_FLAG => '1' ] );

		$this->card( $order, $this->api( [ 'succeeded' ] ) )->cancel_order( 1 );

		$this->assertSame( [], $this->posts );
		$this->assertSame( '1', $this->meta[ self::REFUND_FLAG ] );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'No automatic refund was issued', $this->notes[0] );
		$this->assertStringContainsString( 'pfw_2', $this->notes[0] );
	}

	/**
	 * The payment completes while the order is being cancelled (#24). The note says
	 * what is done with this flow, not with an earlier one.
	 *
	 * @param string   $flag     Value of the refund flag before the cancellation.
	 * @param string[] $refunded Flows refunded by the cancellation.
	 * @param string   $expected Text of the first note.
	 * @param int      $count    Number of notes.
	 */
	#[Test]
	#[DataProvider( 'race_cases' )]
	public function the_race_fallback_follows_the_flow( string $flag, array $refunded, string $expected, int $count ): void {
		$order = $this->order( 'pfw_2', [ self::REFUND_FLAG => $flag ] );
		$api   = $this->api( [ 'processing', 'succeeded' ], null, true );

		$this->card( $order, $api )->cancel_order( 1 );

		$this->assertSame( $refunded, $this->refunded_flows() );
		$this->assertCount( $count, $this->notes );
		$this->assertStringContainsString( $expected, $this->notes[0] );
	}

	/**
	 * @return array<string, array{0: string, 1: string[], 2: string, 3: int}>
	 */
	public static function race_cases(): array {
		return [
			'no refund recorded'         => [ '', [ 'pfw_2' ], 'issuing an automatic refund instead', 2 ],
			'an earlier flow refunded'   => [ 'pfw_1', [ 'pfw_2' ], 'issuing an automatic refund instead', 2 ],
			'this flow already refunded' => [ 'pfw_2', [], 'already issued previously', 1 ],
			'old flag, flow unknown'     => [ '1', [], 'No automatic refund was issued', 1 ],
		];
	}

	// ── Late webhooks ────────────────────────────────────────────────────────

	/**
	 * A payment confirmed for a cancelled order is reported unless this very flow
	 * was refunded by the cancellation, or was reported before.
	 *
	 * @param string $refund_flag Value of the refund flag.
	 * @param string $alert_flag  Value of the alert flag.
	 * @param bool   $alerts      Whether the webhook is reported.
	 */
	#[Test]
	#[DataProvider( 'late_succeeded_cases' )]
	public function a_late_succeeded_webhook_is_reported_per_flow( string $refund_flag, string $alert_flag, bool $alerts ): void {
		$this->order(
			'pfw_2',
			[
				self::REFUND_FLAG    => $refund_flag,
				self::SUCCEEDED_FLAG => $alert_flag,
			]
		);

		$this->webhook( 'payment_flow.succeeded', [ 'id' => 'pfw_2', 'status' => 'succeeded', 'amount' => 1000 ] );
		$this->webhook( 'payment_flow.succeeded', [ 'id' => 'pfw_2', 'status' => 'succeeded', 'amount' => 1000 ] );

		$this->assertSame( $alerts ? 1 : 0, $this->mails, 'A redelivery is not reported again.' );
		$this->assertCount( $alerts ? 1 : 0, $this->notes );
		$this->assertSame( $alerts ? 'pfw_2' : $alert_flag, $this->meta[ self::SUCCEEDED_FLAG ] );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: bool}>
	 */
	public static function late_succeeded_cases(): array {
		return [
			'nothing recorded'         => [ '', '', true ],
			'this flow refunded'       => [ 'pfw_2', '', false ],
			'an earlier flow refunded' => [ 'pfw_1', '', true ],
			'old refund flag'          => [ '1', '', true ],
			'this flow reported'       => [ '', 'pfw_2', false ],
			'an earlier flow reported' => [ '', 'pfw_1', true ],
			'old alert flag'           => [ '', '1', true ],
		];
	}

	/**
	 * The flag also stops the automatic void, so an authorization of a later flow
	 * must not be stopped by the flag of an earlier one.
	 *
	 * @param string $flag  Value of the alert flag.
	 * @param bool   $voids Whether the authorization is voided and reported.
	 */
	#[Test]
	#[DataProvider( 'late_capturable_cases' )]
	public function a_late_authorization_is_voided_per_flow( string $flag, bool $voids ): void {
		$this->order( 'pfw_2', [ self::CAPTURABLE_FLAG => $flag ] );
		$api = $this->api( [] );
		Payjp_Webhook_Handler::set_api_factory( static fn( string $key ) => $api );

		$flow = [ 'id' => 'pfw_2', 'status' => 'requires_capture', 'livemode' => false ];
		$this->webhook( 'payment_flow.amount_capturable_updated', $flow );
		$this->webhook( 'payment_flow.amount_capturable_updated', $flow );

		$this->assertSame( $voids ? [ '/payment_flows/pfw_2/cancel' ] : [], array_column( $this->posts, 0 ) );
		$this->assertSame( $voids ? 1 : 0, $this->mails );
		$this->assertSame( 'pfw_2', $this->meta[ self::CAPTURABLE_FLAG ] );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function late_capturable_cases(): array {
		return [
			'nothing recorded'         => [ '', true ],
			'this flow reported'       => [ 'pfw_2', false ],
			'an earlier flow reported' => [ 'pfw_1', true ],
			'old flag'                 => [ '1', true ],
		];
	}

	// ── The state itself ─────────────────────────────────────────────────────

	#[Test]
	public function an_empty_flow_id_never_counts_as_refunded(): void {
		$order = $this->order( '' );

		$this->assertSame( Payjp_Settings::CANCEL_REFUND_NONE, Payjp_Settings::get_cancel_refund_state( $order, '' ) );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Build a cancelled card order that keeps its meta and notes in this test, and
	 * make the order lookups return it.
	 *
	 * @param string                $flow_id Current Payment Flow ID.
	 * @param array<string, string> $meta    Other meta.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function order( string $flow_id, array $meta = [] ): WC_Order {
		$this->meta = array_merge(
			[
				'_payjp_payment_flow_id' => $flow_id,
				'_payjp_capture_method'  => 'automatic',
			],
			$meta
		);

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'get_status' )->andReturn( 'cancelled' );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( 'cancelled', (array) $statuses, true )
		);
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $flow_id );
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'save' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( string $key ): mixed => $this->meta[ $key ] ?? '' );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( string $key, mixed $value ): void {
				$this->meta[ $key ] = $value;
			}
		);
		$order->shouldReceive( 'add_order_note' )->andReturnUsing(
			function ( string $note ): void {
				$this->notes[] = $note;
			}
		);

		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_get_orders' )->justReturn( [ $order ] );

		return $order;
	}

	/**
	 * Build a PAY.JP mock that records what is posted.
	 *
	 * @param string[]              $statuses     Flow statuses returned by the GET requests, in order.
	 * @param RuntimeException|null $refund_error Error thrown by the refund, if any.
	 * @param bool                  $cancel_fails Whether cancelling the flow throws.
	 * @return Payjp_API&\Mockery\MockInterface
	 */
	private function api( array $statuses, ?RuntimeException $refund_error = null, bool $cancel_fails = false ): Payjp_API {
		$api = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->times( count( $statuses ) )->andReturnUsing(
			static function () use ( &$statuses ): array {
				return [ 'status' => array_shift( $statuses ) ];
			}
		);
		$api->shouldReceive( 'post' )->andReturnUsing(
			function ( string $endpoint, array $body ) use ( $refund_error, $cancel_fails ): array {
				$this->posts[] = [ $endpoint, $body ];
				if ( '/payment_refunds' !== $endpoint ) {
					if ( $cancel_fails ) {
						throw new RuntimeException( 'invalid_status' );
					}
					return [];
				}
				if ( null !== $refund_error ) {
					throw $refund_error;
				}
				return [ 'id' => 'pyr_' . count( $this->posts ) ];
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
		$card->id = $order->get_payment_method();
		return $card;
	}

	/**
	 * Flows a refund was requested for, in order.
	 *
	 * @return string[]
	 */
	private function refunded_flows(): array {
		$refunds = array_filter( $this->posts, static fn( array $post ): bool => '/payment_refunds' === $post[0] );
		return array_column( array_column( $refunds, 1 ), 'payment_flow_id' );
	}

	/**
	 * Deliver a webhook.
	 *
	 * @param string               $type Event type.
	 * @param array<string, mixed> $flow Payment Flow of the event.
	 */
	private function webhook( string $type, array $flow ): void {
		$request  = new WP_REST_Request(
			[ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ],
			[ 'type' => $type, 'data' => $flow ]
		);
		$response = Payjp_Webhook_Handler::handle_request( $request );
		$this->assertSame( 200, $response->get_status() );
	}
}
