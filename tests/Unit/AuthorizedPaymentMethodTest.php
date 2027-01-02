<?php
/**
 * Unit tests for issue #95: an authorization on an order that the store changed to
 * another payment method is captured or voided.
 *
 * The webhook, the poller and the return URL put the payment method back to PAY.JP
 * when the authorization moves the order on. An authorization left on an order with
 * another payment method is reported on completion and voided on cancellation.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Payjp_API;
use Payjp_Pending_Payment_Monitor;
use Payjp_Settings;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp;
use WC_Gateway_Payjp_Card;
use WC_Gateway_Payjp_Paypay;
use WC_Order;
use WP_REST_Request;

/**
 * Thrown by the wp_safe_redirect() stub in place of the redirect and exit.
 */
class Authorized_Method_Redirect extends RuntimeException {}

/**
 * Tests for authorizations of orders with a changed payment method.
 */
class AuthorizedPaymentMethodTest extends TestCase {

	private const FLOW = 'pfw_1';

	/**
	 * The order as stored. Each lookup gives a copy, and save() writes that copy back.
	 *
	 * @var array{status: string, method: string, title: string, transaction: string}
	 */
	private array $stored = [
		'status'      => 'on-hold',
		'method'      => 'bacs',
		'title'       => 'Bank transfer',
		'transaction' => '',
	];

	/**
	 * Meta of the stored order.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = [
		'_payjp_payment_flow_id' => self::FLOW,
		'_payjp_payment_method'  => 'card',
		'_payjp_capture_method'  => 'manual',
		'_payjp_flow_livemode'   => '0',
	];

	/**
	 * What each save stored, in turn.
	 *
	 * @var list<array{status: string, method: string, title: string, transaction: string}>
	 */
	private array $saves = [];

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
	 * Requests sent to PAY.JP.
	 *
	 * @var string[]
	 */
	private array $requests = [];

	/**
	 * Status of the flow at PAY.JP; null when it cannot be read.
	 *
	 * @var string|null
	 */
	private ?string $flow_status = 'requires_capture';

	/**
	 * Whether PAY.JP refuses to cancel the flow.
	 *
	 * @var bool
	 */
	private bool $refuses_cancel = false;

	/**
	 * Runs while the flow is read from PAY.JP.
	 *
	 * @var callable|null
	 */
	private $on_get = null;

	/**
	 * Both gateways, by ID, as WooCommerce has them.
	 *
	 * @var array<string, WC_Gateway_Payjp>
	 */
	private array $gateways = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();
		JP4WC_Logger::$errors = [];

		foreach ( [ '__', 'esc_html', 'wp_specialchars_decode', 'wp_unslash', 'sanitize_text_field' ] as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'is_wp_error' )->alias( static fn( $value ): bool => $value instanceof \WP_Error );
		Functions\when( 'get_option' )->justReturn(
			[
				'webhook_secret'  => 'secret',
				'alert_email'     => 'ops@example.com',
				'test_secret_key' => 'sk_test_xxx',
			]
		);
		Functions\when( 'wp_mail' )->alias(
			function ( $to, string $subject ): bool {
				$this->mails[] = $subject;
				return true;
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new Authorized_Method_Redirect( $url );
			}
		);
		Functions\when( 'wc_get_order' )->alias( fn(): WC_Order => $this->copy() );
		Functions\when( 'wc_get_orders' )->alias(
			function ( array $args ): array {
				if ( isset( $args['exclude'] ) ) {
					return isset( $this->meta['_subscription_renewal'] ) && self::FLOW === ( $args['transaction_id'] ?? null ) ? [ 0 ] : [];
				}
				$found = ( $args['transaction_id'] ?? null ) === $this->stored['transaction'] && '' !== $this->stored['transaction'];
				$found = $found || ( isset( $args['meta_key'] ) && ( $this->meta[ $args['meta_key'] ] ?? null ) === $args['meta_value'] );
				return $found ? [ $this->copy() ] : [];
			}
		);

		$api            = $this->api();
		$this->gateways = [
			'payjp_card'   => new class( $api ) extends WC_Gateway_Payjp_Card {
				public function __construct( private Payjp_API $api ) {
					$this->id           = 'payjp_card';
					$this->title        = 'Credit card';
					$this->payjp_method = 'card';
				}
				protected function get_api(): Payjp_API {
					return $this->api;
				}
			},
			'payjp_paypay' => new class( $api ) extends WC_Gateway_Payjp_Paypay {
				public function __construct( private Payjp_API $api ) {
					$this->id           = 'payjp_paypay';
					$this->title        = 'PayPay';
					$this->payjp_method = 'paypay';
				}
				protected function get_api(): Payjp_API {
					return $this->api;
				}
			},
		];
		$registry       = Mockery::mock();
		$registry->shouldReceive( 'payment_gateways' )->andReturn( $this->gateways );
		$woocommerce = Mockery::mock();
		$woocommerce->shouldReceive( 'payment_gateways' )->andReturn( $registry );
		Functions\when( 'WC' )->justReturn( $woocommerce );

		Payjp_Webhook_Handler::set_api_factory( static fn(): Payjp_API => $api );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn(): Payjp_API => $api );
	}

	protected function tearDown(): void {
		$_GET = [];
		Payjp_Webhook_Handler::set_api_factory( null );
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── The authorization moves the order on ─────────────────────────────────

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function authorizations(): array {
		$cases = [];
		foreach ( [ 'webhook', 'poller', 'return' ] as $path ) {
			$cases[ "card, $path" ]   = [ $path, 'card', 'Credit card' ];
			$cases[ "paypay, $path" ] = [ $path, 'paypay', 'PayPay' ];
		}
		return $cases;
	}

	/**
	 * The payment method is stored with the transaction ID, before the status changes:
	 * the emails are sent when it does.
	 *
	 * @param string $path   Path that finds the authorization.
	 * @param string $method PAY.JP payment method of the flow.
	 * @param string $title  Title of its gateway.
	 */
	#[Test]
	#[DataProvider( 'authorizations' )]
	public function the_payment_method_is_put_back_before_the_order_moves( string $path, string $method, string $title ): void {
		$this->meta['_payjp_payment_method'] = $method;

		$this->authorize( $path );

		$expected = [
			'method'      => "payjp_$method",
			'title'       => $title,
			'transaction' => self::FLOW,
		];
		$this->assertSame( [ 'status' => 'on-hold' ] + $expected, $this->saves[0] );
		$this->assertSame( [ 'status' => 'processing' ] + $expected, $this->stored );
	}

	/**
	 * @param string $path   Path that finds the authorization.
	 * @param string $method PAY.JP payment method of the flow.
	 */
	#[Test]
	#[DataProvider( 'authorizations' )]
	public function completing_the_order_captures_once( string $path, string $method ): void {
		$this->meta['_payjp_payment_method'] = $method;
		$this->authorize( $path );
		$this->requests = [];

		$this->move_to( 'completed' );

		$this->assertSame( [ 'POST /payment_flows/pfw_1/capture' ], $this->requests );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * @param string $path   Path that finds the authorization.
	 * @param string $method PAY.JP payment method of the flow.
	 */
	#[Test]
	#[DataProvider( 'authorizations' )]
	public function cancelling_the_order_voids_once( string $path, string $method ): void {
		$this->meta['_payjp_payment_method'] = $method;
		$this->authorize( $path );
		$this->requests = [];

		$this->move_to( 'cancelled' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
	}

	/**
	 * The card is saved only for an order with the card gateway, so the payment method
	 * must be back by then.
	 */
	#[Test]
	public function the_card_steps_run_for_a_changed_order(): void {
		$this->meta['_payjp_save_card'] = '1';
		Functions\expect( 'wc_get_logger' )->once()->andReturn( Mockery::spy() );

		// The flow has no payment_method_id, which the card steps log.
		$this->authorize( 'poller' );

		$this->assertSame( 'payjp_card', $this->stored['method'] );
	}

	/**
	 * @param string $path Path that finds the authorization.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function an_order_without_the_recorded_method_keeps_its_own( string $path ): void {
		unset( $this->meta['_payjp_payment_method'] );

		$this->authorize( $path );

		$this->assertSame( 'processing', $this->stored['status'] );
		$this->assertSame( 'bacs', $this->stored['method'] );
	}

	public static function paths(): array {
		return [ [ 'webhook' ], [ 'poller' ], [ 'return' ] ];
	}

	// ── An authorization left on an order with another payment method ────────

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function gateways_of_the_flow(): array {
		return [
			'card'   => [ 'card', 'PAY.JP:' ],
			'paypay' => [ 'paypay', 'PAY.JP PayPay:' ],
		];
	}

	/**
	 * @param string $method PAY.JP payment method of the flow.
	 * @param string $label  Start of the note.
	 */
	#[Test]
	#[DataProvider( 'gateways_of_the_flow' )]
	public function completing_reports_a_left_over_authorization_once( string $method, string $label ): void {
		$this->leave_over( $method );

		$this->move_to( 'completed' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests, 'Nothing may be captured.' );
		$this->assertCount( 1, $this->notes );
		$this->assertStringStartsWith( $label . ' This order has an authorization that was NOT captured', $this->notes[0] );
		$this->assertCount( 1, $this->mails );
		$this->assertCount( 1, JP4WC_Logger::$errors );
		$this->assertSame( 'bacs', $this->stored['method'] );
	}

	/**
	 * @param string $method PAY.JP payment method of the flow.
	 */
	#[Test]
	#[DataProvider( 'gateways_of_the_flow' )]
	public function cancelling_voids_a_left_over_authorization_once( string $method ): void {
		$this->leave_over( $method );

		$this->move_to( 'cancelled' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'authorization voided', $this->notes[0] );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function finished_flows(): array {
		$cases = [];
		foreach ( [ 'completed', 'cancelled' ] as $status ) {
			foreach ( [ 'succeeded', 'canceled' ] as $flow_status ) {
				$cases[ "$status, flow $flow_status" ] = [ $status, $flow_status ];
			}
		}
		return $cases;
	}

	/**
	 * A captured payment is not refunded: the store moved the order to another method.
	 *
	 * @param string $status      Status the order moves to.
	 * @param string $flow_status Status of the flow.
	 */
	#[Test]
	#[DataProvider( 'finished_flows' )]
	public function a_finished_flow_is_left_alone( string $status, string $flow_status ): void {
		$this->leave_over( 'card' );
		$this->flow_status = $flow_status;

		$this->move_to( $status );

		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * @return array<string, array{0: string, 1: ?string}>
	 */
	public static function unreadable_flows(): array {
		return [
			'completed, error'     => [ 'completed', null ],
			'completed, no status' => [ 'completed', '' ],
			'cancelled, error'     => [ 'cancelled', null ],
			'cancelled, no status' => [ 'cancelled', '' ],
		];
	}

	/**
	 * @param string      $status      Status the order moves to.
	 * @param string|null $flow_status What PAY.JP answers.
	 */
	#[Test]
	#[DataProvider( 'unreadable_flows' )]
	public function a_flow_that_cannot_be_read_is_noted( string $status, ?string $flow_status ): void {
		$this->leave_over( 'card' );
		$this->flow_status = $flow_status;

		$this->move_to( $status );

		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'its status could not be retrieved', $this->notes[0] );
		$this->assertCount( 1, JP4WC_Logger::$errors );
	}

	#[Test]
	public function a_refused_void_is_noted(): void {
		$this->leave_over( 'card' );
		$this->refuses_cancel = true;

		$this->move_to( 'cancelled' );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'Payment cancellation failed', $this->notes[0] );
		$this->assertCount( 1, JP4WC_Logger::$errors );
	}

	/**
	 * @return array<string, array{0: array<string, string>, 1: array<string, string>}>
	 */
	public static function orders_without_an_authorization(): array {
		return [
			'paid in another way'        => [ [ 'transaction' => 'ch_other' ], [] ],
			'captured at once'           => [ [], [ '_payjp_capture_method' => 'automatic' ] ],
			'not started with PAY.JP'    => [ [], [ '_payjp_payment_method' => '' ] ],
			// An older order was paid with the flow (see wc_get_orders() in setUp()).
			'renewal with a copied flow' => [ [], [ '_subscription_renewal' => '5' ] ],
		];
	}

	/**
	 * @param array<string, string> $stored Differences of the order.
	 * @param array<string, string> $meta   Differences of its meta.
	 */
	#[Test]
	#[DataProvider( 'orders_without_an_authorization' )]
	public function other_orders_send_nothing( array $stored, array $meta ): void {
		$this->leave_over( 'card' );
		$this->stored = array_merge( $this->stored, $stored );
		$this->meta   = array_merge( $this->meta, $meta );

		$this->move_to( 'completed' );
		$this->move_to( 'cancelled' );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * An edit screen opened before the authorization saves the values it was opened with:
	 * the other payment method and no transaction ID.
	 */
	#[Test]
	public function an_authorization_is_found_without_the_transaction_id(): void {
		$this->leave_over( 'card' );
		$this->stored['transaction'] = '';

		$this->move_to( 'completed' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertCount( 1, $this->mails );

		$this->requests = [];
		$this->move_to( 'cancelled' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
	}

	#[Test]
	public function an_order_never_authorized_is_left_alone(): void {
		$this->leave_over( 'card' );
		$this->stored['transaction'] = '';
		$this->flow_status           = 'requires_payment_method';

		$this->move_to( 'completed' );
		$this->move_to( 'cancelled' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * The store changed the order from one PAY.JP gateway to the other. That gateway
	 * captures or voids, and nothing is reported as left over.
	 *
	 * @param string $method PAY.JP payment method of the flow.
	 */
	#[Test]
	#[DataProvider( 'gateways_of_the_flow' )]
	public function the_other_payjp_gateway_acts_alone( string $method ): void {
		$this->leave_over( $method );
		$this->stored['method'] = 'card' === $method ? 'payjp_paypay' : 'payjp_card';

		$this->move_to( 'completed' );

		$this->assertSame( [ 'POST /payment_flows/pfw_1/capture' ], $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertSame( [], $this->mails );

		$this->requests = [];
		$this->move_to( 'cancelled' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
	}

	/**
	 * The store changed the order after the authorization moved it on, and the event
	 * arrives late or again, or another path still asks about the flow.
	 *
	 * @param string $path Path that finds the authorization.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function a_late_report_does_not_take_the_change_of_the_store_back( string $path ): void {
		$this->stored['transaction'] = self::FLOW;
		$before                      = $this->stored;

		$this->authorize( $path );

		$this->assertSame( $before, $this->stored );
		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertSame( [], $this->notes );
	}

	/**
	 * Set back to on-hold with its PAY.JP payment method, the order is moved on again.
	 *
	 * @param string $path Path that finds the authorization.
	 */
	#[Test]
	#[DataProvider( 'paths' )]
	public function a_repeated_report_moves_an_order_with_a_payjp_method( string $path ): void {
		$this->stored['transaction'] = self::FLOW;
		$this->stored['method']      = 'payjp_card';

		$this->authorize( $path );

		$this->assertSame( 'processing', $this->stored['status'] );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Let a path find the authorization of the order.
	 *
	 * The return URL only handles an order with its gateway's payment method, so there
	 * the store changes it while PAY.JP is asked.
	 *
	 * @param string $path 'webhook', 'poller' or 'return'.
	 */
	private function authorize( string $path ): void {
		if ( 'poller' === $path ) {
			Payjp_Pending_Payment_Monitor::poll_flow( 1 );
			return;
		}

		if ( 'webhook' === $path ) {
			$payload = [
				'type' => 'payment_flow.amount_capturable_updated',
				'data' => [
					'id'       => self::FLOW,
					'amount'   => 1000,
					'currency' => 'jpy',
					'status'   => 'requires_capture',
					'livemode' => false,
				],
			];
			$request = new WP_REST_Request( [ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ], $payload );
			$this->assertSame( 200, Payjp_Webhook_Handler::handle_request( $request )->get_status() );
			return;
		}

		$gateway = 'paypay' === ( $this->meta['_payjp_payment_method'] ?? '' ) ? 'payjp_paypay' : 'payjp_card';
		$changed = $this->stored;

		$this->stored['method'] = $gateway;
		$this->on_get           = function () use ( $changed ): void {
			$this->stored = $changed;
			$this->on_get = null;
		};
		$_GET                   = [
			'payjp-return' => '1',
			'order_id'     => '1',
			'key'          => 'wc_order_key',
		];
		try {
			$this->gateways[ $gateway ]->handle_return();
			$this->fail( 'handle_return() did not redirect.' );
		} catch ( Authorized_Method_Redirect $redirect ) {
			$this->assertSame( 'https://example.com/received/', $redirect->getMessage() );
		}
	}

	/**
	 * Store the order as an authorization left it up to 1.0.5: moved on, with another
	 * payment method.
	 *
	 * @param string $method PAY.JP payment method of the flow.
	 */
	private function leave_over( string $method ): void {
		$this->meta['_payjp_payment_method'] = $method;
		$this->stored['status']              = 'processing';
		$this->stored['transaction']         = self::FLOW;
	}

	/**
	 * Change the status as the store does, and run the hooks of both gateways.
	 *
	 * @param string $status 'completed' or 'cancelled'.
	 */
	private function move_to( string $status ): void {
		$this->stored['status'] = $status;
		foreach ( $this->gateways as $gateway ) {
			if ( 'completed' === $status ) {
				$gateway->capture_payment( 1 );
			} else {
				$gateway->cancel_order( 1 );
			}
		}
	}

	/**
	 * Build a copy of the stored order.
	 *
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function copy(): WC_Order {
		$copy = $this->stored;
		$save = function () use ( &$copy ): void {
			$this->stored  = $copy;
			$this->saves[] = $copy;
		};

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( 'https://example.com/received/' );
		$order->shouldReceive( 'get_meta_data' )->andReturn( [] );
		$order->shouldReceive( 'get_date_paid' )->andReturn( null );
		$order->shouldReceive( 'read_meta_data' );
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
		foreach ( [ 'status' => 'get_status', 'method' => 'get_payment_method', 'transaction' => 'get_transaction_id' ] as $key => $getter ) {
			$order->shouldReceive( $getter )->andReturnUsing(
				static function () use ( &$copy, $key ): string {
					return $copy[ $key ];
				}
			);
		}
		foreach ( [ 'method' => 'set_payment_method', 'title' => 'set_payment_method_title', 'transaction' => 'set_transaction_id' ] as $key => $setter ) {
			$order->shouldReceive( $setter )->andReturnUsing(
				static function ( string $value ) use ( &$copy, $key ): void {
					$copy[ $key ] = $value;
				}
			);
		}
		$order->shouldReceive( 'is_paid' )->andReturnUsing(
			static function () use ( &$copy ): bool {
				return in_array( $copy['status'], [ 'processing', 'completed' ], true );
			}
		);
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static function ( string|array $statuses ) use ( &$copy ): bool {
				return in_array( $copy['status'], (array) $statuses, true );
			}
		);
		$order->shouldReceive( 'save' )->andReturnUsing( $save );
		$order->shouldReceive( 'update_status' )->andReturnUsing(
			static function ( string $status ) use ( &$copy, $save ): void {
				$copy['status'] = $status;
				$save();
			}
		);

		return $order;
	}

	/**
	 * Build the API client that records the requests.
	 *
	 * @return Payjp_API&\Mockery\MockInterface
	 */
	private function api(): Payjp_API {
		$api = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->andReturnUsing(
			function ( string $endpoint ): array {
				$this->requests[] = 'GET ' . $endpoint;
				if ( null !== $this->on_get ) {
					( $this->on_get )();
				}
				if ( null === $this->flow_status ) {
					throw new RuntimeException( 'PAY.JP API returned HTTP 500.', 500 );
				}
				return [ 'id' => self::FLOW, 'amount' => 1000, 'currency' => 'jpy', 'status' => $this->flow_status ];
			}
		);
		$api->shouldReceive( 'post' )->andReturnUsing(
			function ( string $endpoint ): array {
				$this->requests[] = 'POST ' . $endpoint;
				if ( $this->refuses_cancel ) {
					throw new RuntimeException( 'PAY.JP API returned HTTP 400.', 400 );
				}
				return [ 'id' => self::FLOW ];
			}
		);
		return $api;
	}
}
