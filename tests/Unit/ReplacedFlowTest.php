<?php
/**
 * Unit tests for issue #78: a Payment Flow that the order no longer uses.
 *
 * Starting a new payment, or choosing another payment method, replaces the flow the
 * order was started with. The replaced flow is recorded on the order and cancelled at
 * PAY.JP; when it succeeds after all, it is refunded, and it never completes or fails
 * the order. The return URL and the poller do the same when the order changed to
 * another flow while PAY.JP was asked.
 *
 * Orders here are copies of one stored order, as separate requests read them: a copy
 * keeps what it read, and only save() changes the stored order. HPOS is on unless a
 * test turns it off: only posts storage shows an order in the middle of a save (#114).
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_API;
use Payjp_Loader;
use Payjp_Pending_Payment_Monitor;
use Payjp_Replaced_Flow;
use Payjp_Settings;
use Payjp_Subscriptions;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp_Card;
use WC_Gateway_Payjp_Paypay;
use WC_Order;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;
use WC_Subscription;
use WP_REST_Request;

/**
 * Tests for Payjp_Replaced_Flow and the paths that use it.
 */
class ReplacedFlowTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const RECEIVED_URL = 'https://example.com/order-received/1';
	private const CHECKOUT_URL = 'https://example.com/checkout';
	private const PAY_URL      = 'https://example.com/order-pay/1';

	private const DASHBOARD_MAIL = '[Test Store] PAY.JP payment must be managed on the dashboard — action required';
	private const UNCLEAR_MAIL   = '[Test Store] PAY.JP payment succeeded for an order already marked as paid — action required';
	private const VOIDED_MAIL    = '[Test Store] PAY.JP authorization was cancelled for an order in progress — action required';

	/**
	 * The stored order.
	 *
	 * @var array{status: string, method: string, transaction: string, paid: bool, meta: list<array{0: string, 1: mixed}>}
	 */
	private array $stored;

	/**
	 * Whether the stored order can be read.
	 */
	private bool $readable = true;

	/**
	 * What another order knows, by the argument of wc_get_orders() that finds it.
	 *
	 * @var array<string, string>
	 */
	private array $other_order = [];

	/**
	 * Notes added to the order.
	 *
	 * @var string[]
	 */
	private array $notes = [];

	/**
	 * Requests sent to PAY.JP, with the key of the client when it is not the active one.
	 *
	 * @var string[]
	 */
	private array $requests = [];

	/**
	 * Idempotency keys of the refunds.
	 *
	 * @var string[]
	 */
	private array $refund_keys = [];

	/**
	 * Seconds each request may take.
	 *
	 * @var int[]
	 */
	private array $timeouts = [];

	/**
	 * Subjects of the emails sent.
	 *
	 * @var string[]
	 */
	private array $mails = [];

	/**
	 * Flow IDs passed to payment_complete().
	 *
	 * @var string[]
	 */
	private array $completed = [];

	/**
	 * Secret keys an API client was built with.
	 *
	 * @var string[]
	 */
	private array $keys = [];

	/**
	 * Status PAY.JP has for each flow.
	 *
	 * @var array<string, string>
	 */
	private array $flows = [];

	/**
	 * Called with each request, before it is answered. May throw.
	 *
	 * @var callable(string): void|null
	 */
	private $on_request = null;

	/**
	 * Called before an authorization moves the order, once. Another request can change
	 * the stored order here.
	 *
	 * @var callable(): void|null
	 */
	private $before_status = null;

	/**
	 * Called during the wait for another request to finish saving the order.
	 *
	 * @var callable(): void|null
	 */
	private $on_wait = null;

	/**
	 * Seconds waited.
	 *
	 * @var int[]
	 */
	private array $waits = [];

	/**
	 * Settings of the plugin.
	 *
	 * @var array<string, mixed>
	 */
	private array $settings = [
		'test_mode'       => true,
		'webhook_secret'  => 'secret',
		'alert_email'     => 'ops@example.com',
		'test_secret_key' => 'sk_test_xxx',
		'live_secret_key' => 'sk_live_xxx',
		'enabled_methods' => [ 'card', 'paypay' ],
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
		JP4WC_Logger::$errors = [];
		OrderUtil::$hpos      = true;
		$this->stored         = [
			'status'      => 'pending',
			'method'      => 'payjp_paypay',
			'transaction' => '',
			'paid'        => false,
			'meta'        => [
				[ '_payjp_payment_flow_id', 'pfw_1' ],
				[ '_payjp_client_secret', 'cs_1' ],
				[ '_payjp_payment_method', 'paypay' ],
				[ '_payjp_capture_method', 'automatic' ],
				[ '_payjp_flow_livemode', '0' ],
			],
		];
		$this->flows          = [ 'pfw_1' => 'requires_payment_method' ];

		foreach ( [ '__', 'esc_html', 'esc_html__', 'wp_specialchars_decode', 'sanitize_text_field', 'wp_unslash' ] as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'absint' )->alias( static fn( mixed $value ): int => abs( (int) $value ) );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.com/?payjp-return=1' );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\when( 'as_schedule_single_action' )->justReturn( 1 );
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( false );
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( false );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'get_option' )->alias( fn(): array => $this->settings );
		Functions\when( 'wc_add_notice' )->justReturn();
		Functions\when( 'wc_get_checkout_url' )->justReturn( self::CHECKOUT_URL );
		Functions\when( 'wc_get_order_status_name' )->returnArg( 1 );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new ReplacedFlowRedirect( $url );
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( string $to, string $subject ): bool {
				$this->mails[] = $subject;
				return true;
			}
		);
		Functions\when( 'sleep' )->alias(
			function ( int $seconds ): int {
				$this->waits[] = $seconds;
				if ( null !== $this->on_wait ) {
					( $this->on_wait )();
				}
				return 0;
			}
		);
		Functions\when( 'wc_get_order' )->alias( fn(): WC_Order|false => $this->readable ? $this->copy() : false );
		Functions\when( 'wc_get_orders' )->alias(
			function ( array $args ): array {
				if ( [ 1 ] === ( $args['exclude'] ?? [] ) ) {
					return $this->other_order && $this->other_order === array_intersect_key( $args, $this->other_order ) ? [ 2 ] : [];
				}
				$found = isset( $args['transaction_id'] )
					? $args['transaction_id'] === $this->stored['transaction']
					: in_array( [ $args['meta_key'], $args['meta_value'] ], $this->stored['meta'], true );
				return $found ? [ $this->copy() ] : [];
			}
		);

		$factory = function ( string $key ): Payjp_API {
			$this->keys[] = $key;
			return $this->api();
		};
		Payjp_Webhook_Handler::set_api_factory( $factory );
		Payjp_Pending_Payment_Monitor::set_api_factory( $factory );
		Payjp_Replaced_Flow::set_api_factory( $factory );
	}

	protected function tearDown(): void {
		OrderUtil::reset();
		Payjp_Webhook_Handler::set_api_factory( null );
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Payjp_Replaced_Flow::set_api_factory( null );
		unset( $_GET['payjp-return'], $_GET['order_id'], $_GET['key'], $_POST['wc-payjp_card-payment-token'] );
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Starting a new payment ───────────────────────────────────────────────

	/**
	 * @return array<string, array{class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay>}>
	 */
	public static function gateways(): array {
		return [
			'card'   => [ WC_Gateway_Payjp_Card::class ],
			'paypay' => [ WC_Gateway_Payjp_Paypay::class ],
		];
	}

	#[Test]
	#[DataProvider( 'gateways' )]
	public function the_earlier_flow_is_recorded_and_then_cancelled( string $gateway ): void {
		$this->on_request = function ( string $request ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				// Saved first: an event for pfw_1 must find the order from here on.
				$this->assertSame( 'pfw_2', $this->meta( '_payjp_payment_flow_id' ) );
				$this->assertSame( [ 'pfw_1' ], $this->replaced() );
			}
		};

		$this->assertSame( self::PAY_URL, $this->pay( $gateway )['redirect'] );

		$this->assertSame( [ 'POST /payment_flows', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	#[Test]
	public function a_first_payment_replaces_nothing(): void {
		$this->stored['meta'] = [];

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( [ 'POST /payment_flows' ], $this->requests );
		$this->assertSame( [], $this->replaced() );
	}

	#[Test]
	public function every_restart_records_one_more_flow(): void {
		$this->pay( WC_Gateway_Payjp_Paypay::class );
		$this->pay( WC_Gateway_Payjp_Card::class );

		$this->assertSame( [ 'pfw_1', 'pfw_2' ], $this->replaced() );
		$this->assertSame( 'pfw_3', $this->meta( '_payjp_payment_flow_id' ) );
	}

	/**
	 * The new payment goes on whatever the cancellation answers.
	 */
	#[Test]
	public function a_failed_cancellation_does_not_stop_the_new_payment(): void {
		$this->on_request = static function ( string $request ): void {
			if ( str_contains( $request, 'pfw_1' ) ) {
				throw new RuntimeException( 'cURL error 28' );
			}
		};

		$this->assertSame( 'success', $this->pay( WC_Gateway_Payjp_Paypay::class )['result'] );

		$this->assertSame( [ 'pfw_1' ], $this->replaced() );
		$this->assertSame( [], $this->notes );
		$this->assertCount( 1, JP4WC_Logger::$errors );
		// Without an answer the customer does not wait for a second request.
		$this->assertSame( 'POST /payment_flows/pfw_1/cancel', end( $this->requests ) );
	}

	/**
	 * The customer can have left PAY.JP because it does not answer.
	 */
	#[Test]
	public function the_cancellation_is_given_little_time(): void {
		$this->flows['pfw_1'] = 'processing';

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( [ 30, 10, 10 ], $this->timeouts );
	}

	/**
	 * PAY.JP refuses to cancel a flow in these states, and nobody has to do anything.
	 *
	 * @param string $status Status of the earlier flow.
	 */
	#[Test]
	#[DataProvider( 'quiet_flows' )]
	public function an_earlier_flow_that_took_nothing_is_not_reported( string $status ): void {
		$this->flows['pfw_1'] = $status;

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( 'GET /payment_flows/pfw_1', end( $this->requests ) );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function quiet_flows(): array {
		return [
			'canceled'       => [ 'canceled' ],
			'payment_failed' => [ 'payment_failed' ],
			'processing'     => [ 'processing' ],
		];
	}

	/**
	 * The earlier payment succeeded, but neither the webhook nor the return URL has
	 * told the order yet.
	 */
	#[Test]
	public function an_earlier_flow_that_succeeded_already_is_refunded(): void {
		$this->flows['pfw_1'] = 'succeeded';

		$this->assertSame( self::PAY_URL, $this->pay( WC_Gateway_Payjp_Paypay::class )['redirect'] );

		$this->assertSame( 'POST /payment_refunds pfw_1', end( $this->requests ) );
		$this->assert_refund_reported();
		$this->assertSame( 'pending', $this->stored['status'] );
		$this->assertSame( 'pfw_2', $this->meta( '_payjp_payment_flow_id' ) );
	}

	/**
	 * @return array<string, array{class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay>, string}>
	 */
	public static function payments_finished_meanwhile(): array {
		return [
			'card, paid'         => [ WC_Gateway_Payjp_Card::class, 'succeeded' ],
			'card, authorized'   => [ WC_Gateway_Payjp_Card::class, 'requires_capture' ],
			'paypay, paid'       => [ WC_Gateway_Payjp_Paypay::class, 'succeeded' ],
			'paypay, authorized' => [ WC_Gateway_Payjp_Paypay::class, 'requires_capture' ],
		];
	}

	/**
	 * The customer finished the earlier payment while PAY.JP created the new flow. The
	 * order keeps that payment, and the flow to capture or refund it with.
	 *
	 * @param class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay> $gateway Gateway.
	 * @param string                                                       $status  Status of the earlier flow.
	 */
	#[Test]
	#[DataProvider( 'payments_finished_meanwhile' )]
	public function an_order_paid_while_the_new_flow_is_created_keeps_its_payment( string $gateway, string $status ): void {
		$this->finish_during( 'POST /payment_flows', $status );

		$this->assertSame( [ 'result' => 'success', 'redirect' => self::RECEIVED_URL ], $this->pay( $gateway ) );

		$this->assert_first_payment_kept( $status );
		$this->assertSame( [ 'POST /payment_flows', 'POST /payment_flows/pfw_2/cancel' ], $this->requests );
	}

	/**
	 * A store can have payment_complete() move the order to a status of its own that
	 * can still be paid.
	 */
	#[Test]
	public function an_order_paid_meanwhile_into_a_payable_status_keeps_its_payment(): void {
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, mixed $value ): mixed => str_starts_with( $hook, 'woocommerce_valid_order_statuses_for_payment' ) ? [ ...$value, 'quote-accepted' ] : $value
		);
		$this->on_request = function ( string $request ): void {
			if ( 'POST /payment_flows' === $request ) {
				$this->flows['pfw_1'] = 'succeeded';
				$this->complete_stored( 'pfw_1' );
				$this->stored['status'] = 'quote-accepted';
			}
		};

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( 'pfw_1', $this->meta( '_payjp_payment_flow_id' ) );
		$this->assertSame( 'canceled', $this->flows['pfw_2'] );
		$this->assertSame( [], $this->notes );
	}

	/**
	 * A saved card can be authorized at once, without 3D Secure. That is a second
	 * authorization for an order that has one.
	 */
	#[Test]
	public function a_saved_card_authorized_for_an_order_paid_meanwhile_is_released(): void {
		$this->finish_during( 'POST /payment_flows', 'requires_capture' );

		$this->assertSame( self::RECEIVED_URL, $this->pay_with_saved_card( 'requires_capture' )['redirect'] );

		$this->assert_first_payment_kept( 'requires_capture' );
		$this->assertSame( 'canceled', $this->flows['pfw_2'] );
	}

	/**
	 * The new flow took a payment before it could be cancelled.
	 */
	#[Test]
	public function a_flow_that_the_order_cannot_take_is_refunded_when_it_succeeded(): void {
		$this->on_request = function ( string $request ): void {
			if ( 'POST /payment_flows' === $request ) {
				$this->stored['status'] = 'cancelled';
			}
		};

		$this->assertSame( 'failure', $this->pay( WC_Gateway_Payjp_Paypay::class, 'succeeded' )['result'] );

		$this->assertSame( 'POST /payment_refunds pfw_2', end( $this->requests ) );
		$this->assertSame( 'cancelled', $this->stored['status'] );
		$this->assertSame( 'pfw_1', $this->meta( '_payjp_payment_flow_id' ) );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function paid_dates(): array {
		return [
			'goods'     => [ true ],
			'downloads' => [ false ],
		];
	}

	/**
	 * The customer chose another gateway while the webhook completed the order. The
	 * order lost the flow ID with that save, so the store must hear of the payment.
	 *
	 * @param bool $paid Whether the order has a paid date. WooCommerce sets none when an
	 *                   order for downloads only moves to processing.
	 */
	#[Test]
	#[DataProvider( 'paid_dates' )]
	public function an_authorization_that_completed_the_order_is_not_cancelled_after_the_save( bool $paid ): void {
		$order                = $this->switch_to( 'cod' );
		$this->flows['pfw_1'] = 'requires_capture';
		$this->complete_stored( 'pfw_1' );
		$this->stored['paid'] = $paid;
		$order->save();

		Payjp_Replaced_Flow::cancel_after_save( $order );

		$this->assertSame( [ 'cod', 'processing', 'pfw_1' ], [ $this->stored['method'], $this->stored['status'], $this->stored['transaction'] ] );
		$this->assertSame( '', $this->meta( '_payjp_payment_flow_id' ) );
		$this->assertSame( [], $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'pfw_1', $this->notes[0] );
		$this->assertSame( [ '[Test Store] PAY.JP payment must be managed on the dashboard — action required' ], $this->mails );

		// The event delivered again, and the capture on the dashboard, leave it alone too.
		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );
		$this->assertSame( 'requires_capture', $this->flows['pfw_1'] );
		$this->flows['pfw_1'] = 'succeeded';
		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );
		$this->assertNotContains( 'POST /payment_refunds pfw_1', $this->requests );
	}

	/**
	 * PAY.JP refuses to cancel the earlier flow because it succeeded, and a webhook that
	 * had read the order before the new flow was saved completes it at that moment.
	 *
	 * @param bool $paid Whether the order has a paid date.
	 */
	#[Test]
	#[DataProvider( 'paid_dates' )]
	public function a_payment_that_completes_the_order_during_the_cancellation_is_not_refunded( bool $paid ): void {
		$this->on_request = function ( string $request ) use ( $paid ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				$this->flows['pfw_1'] = 'succeeded';
				$this->complete_stored( 'pfw_1' );
				$this->stored['paid'] = $paid;
			}
		};

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( 'GET /payment_flows/pfw_1', end( $this->requests ) );
		$this->assertCount( 1, $this->notes );
		$this->assertSame( [ '[Test Store] PAY.JP payment must be managed on the dashboard — action required' ], $this->mails );
	}

	/**
	 * Two tabs submit the order at once, and the second one is served first. Its flow
	 * was on the order, so the customer can have it open.
	 */
	#[Test]
	public function a_flow_put_on_the_order_by_another_tab_is_replaced_too(): void {
		$this->on_request = function ( string $request ): void {
			if ( 'POST /payment_flows' === $request ) {
				$this->on_request = null;
				$this->pay( WC_Gateway_Payjp_Paypay::class );
			}
		};

		$this->pay( WC_Gateway_Payjp_Card::class );

		$current = $this->meta( '_payjp_payment_flow_id' );
		$this->assertCount( 3, $this->flows );
		$this->assertSame( array_diff( array_keys( $this->flows ), [ $current ] ), array_diff( $this->replaced(), [ $current ] ) );
		$this->assertCount( 2, $this->replaced() );
		$this->assertSame( [ 'canceled' => 2, 'requires_payment_method' => 1 ], array_count_values( $this->flows ) );
		$this->assertSame( 'requires_payment_method', $this->flows[ $current ] );
		$this->assertSame( 'cs_' . $current, $this->meta( '_payjp_client_secret' ) );
		$this->assertSame( 'payjp_card', $this->stored['method'] );
	}

	/**
	 * A flow that paid the order, or whose authorization moved it to processing, is
	 * the store's: an order set back to pending can be paid again without losing it.
	 */
	#[Test]
	public function a_flow_that_paid_the_order_before_is_left_alone(): void {
		$this->stored['transaction'] = 'pfw_1';
		$this->stored['paid']        = true;

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( [ 'POST /payment_flows' ], $this->requests );
		$this->assertSame( [], $this->replaced() );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function environments(): array {
		return [
			'test'               => [ '0', 'sk_test_xxx' ],
			'live'               => [ '1', 'sk_live_xxx' ],
			'before the setting' => [ '', 'sk_test_xxx' ],
		];
	}

	/**
	 * The store can have been switched between test and live mode since.
	 *
	 * @param string $livemode Environment recorded for the earlier flow.
	 * @param string $key      Secret key it is cancelled with.
	 */
	#[Test]
	#[DataProvider( 'environments' )]
	public function the_earlier_flow_is_cancelled_in_its_own_environment( string $livemode, string $key ): void {
		$this->set_meta( '_payjp_flow_livemode', $livemode );

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( [ $key ], $this->keys );
	}

	#[Test]
	public function nothing_is_cancelled_without_the_secret_key(): void {
		$this->set_meta( '_payjp_flow_livemode', '1' );
		$this->settings['live_secret_key'] = '';

		$this->assertSame( 'success', $this->pay( WC_Gateway_Payjp_Paypay::class )['result'] );

		$this->assertSame( [ 'POST /payment_flows' ], $this->requests );
		$this->assertSame( [ 'pfw_1' ], $this->replaced() );
		$this->assertCount( 1, JP4WC_Logger::$errors );
	}

	// ── Saved cards ──────────────────────────────────────────────────────────

	/**
	 * The order is completed before the earlier flow is cancelled: that request must
	 * not widen the time in which the order can change.
	 */
	#[Test]
	public function a_saved_card_payment_is_completed_before_the_earlier_flow_is_cancelled(): void {
		$this->on_request = function ( string $request ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				$this->assertSame( [ 'pfw_2' ], $this->completed );
			}
		};

		$this->assertSame( self::RECEIVED_URL, $this->pay_with_saved_card( 'succeeded' )['redirect'] );

		$this->assertSame( [ 'POST /payment_flows', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
		$this->assertSame( [ 'pfw_1' ], $this->replaced() );
	}

	#[Test]
	public function a_saved_card_that_needs_3ds_replaces_the_earlier_flow(): void {
		$this->assertSame( self::PAY_URL, $this->pay_with_saved_card( 'requires_action' )['redirect'] );

		$this->assertSame( 'pfw_2', $this->meta( '_payjp_payment_flow_id' ) );
		$this->assertSame( [ 'pfw_1' ], $this->replaced() );
		$this->assertContains( 'POST /payment_flows/pfw_1/cancel', $this->requests );
	}

	/**
	 * The order keeps the flow it had, so that flow stays usable.
	 */
	#[Test]
	public function a_declined_saved_card_replaces_nothing(): void {
		$this->assertSame( 'failure', $this->pay_with_saved_card( 'requires_payment_method' )['result'] );

		$this->assertSame( 'pfw_1', $this->meta( '_payjp_payment_flow_id' ) );
		$this->assertSame( [], $this->replaced() );
		$this->assertSame( [ 'POST /payment_flows' ], $this->requests );
	}

	// ── Renewals ─────────────────────────────────────────────────────────────

	/**
	 * The customer opened the payment page of an unpaid renewal, and the scheduled
	 * charge pays it.
	 */
	#[Test]
	public function a_renewal_charge_replaces_the_flow_of_the_payment_page(): void {
		$this->on_request = function ( string $request ): void {
			$this->assertSame( [ 'pfw_2' ], $this->completed, $request );
		};

		$this->renew();

		$this->assertSame( [ 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
		$this->assertSame( [ 'pfw_1' ], $this->replaced() );
	}

	/**
	 * @return array<string, array{array<string, string>}>
	 */
	public static function flows_of_another_order(): array {
		return [
			'paid the parent order'        => [ [ 'transaction_id' => 'pfw_1' ] ],
			'replaced on the parent order' => [ [ 'meta_key' => '_payjp_replaced_flow_id', 'meta_value' => 'pfw_1' ] ],
		];
	}

	/**
	 * Until 1.0.5, WooCommerce Subscriptions could copy the flow ID of the parent order
	 * to the renewal. That payment must never be refunded for the renewal.
	 *
	 * @param array<string, string> $parent What the parent order knows.
	 */
	#[Test]
	#[DataProvider( 'flows_of_another_order' )]
	public function a_flow_copied_from_the_parent_order_is_left_alone( array $parent ): void {
		$this->other_order    = $parent;
		$this->flows['pfw_1'] = 'succeeded';

		$this->renew();

		$this->assertSame( [ 'pfw_2' ], $this->completed );
		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->replaced() );
	}

	#[Test]
	public function the_flows_are_not_copied_to_subscriptions_and_renewals(): void {
		$kept = [ '_payjp_payment_method_id' => 'pm_1', '_billing_email' => 'a@example.com' ];

		$this->assertSame(
			$kept,
			Payjp_Replaced_Flow::leave_out_of_copies(
				$kept + [
					'_payjp_payment_flow_id'              => 'pfw_2',
					'_payjp_client_secret'                => 'cs_2',
					'_payjp_replaced_flow_id'             => 'pfw_1',
					'_payjp_replaced_flow_reported_pfw_1' => '1',
					'_payjp_replaced_flow_alerted_pfw_1'  => '1',
					'_payjp_replaced_flow_voided_pfw_1'   => '1',
				]
			)
		);
		$this->assertNull( Payjp_Replaced_Flow::leave_out_of_copies( null ) );
	}

	// ── Choosing another payment method ──────────────────────────────────────

	/**
	 * The hook runs in the middle of a save, so only the record is made there.
	 */
	#[Test]
	public function switching_to_another_gateway_cancels_the_flow_after_the_save(): void {
		$order = $this->switch_to( 'cod' );

		$this->assertSame( [], $this->requests );

		$order->save();
		Payjp_Replaced_Flow::cancel_after_save( $order );
		// Later saves of the same order do not send it again.
		Payjp_Replaced_Flow::cancel_after_save( $order );

		$this->assertSame( [ 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
		$this->assertSame( [ 'pfw_1' ], $this->replaced() );
		$this->assertSame( '', $this->meta( '_payjp_payment_flow_id' ) );
	}

	/**
	 * Saving another copy of the order does not mean that the switch was saved.
	 */
	#[Test]
	public function saving_another_copy_of_the_order_cancels_nothing(): void {
		$this->switch_to( 'cod' );

		Payjp_Replaced_Flow::cancel_after_save( $this->copy() );
		Payjp_Replaced_Flow::cancel_after_save( 'not an order' );

		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function switching_an_order_the_flow_paid_cancels_nothing(): void {
		$this->stored['transaction'] = 'pfw_1';
		$this->stored['paid']        = true;

		$order = $this->switch_to( 'cod' );
		$order->save();
		Payjp_Replaced_Flow::cancel_after_save( $order );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->replaced() );
	}

	// ── Webhook ──────────────────────────────────────────────────────────────

	/**
	 * What became of an order after pfw_1 was replaced.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public static function orders_that_moved_on(): array {
		return [
			'new flow, unpaid'  => [ 'pending', 'payjp_paypay', 'pfw_2', '' ],
			'new flow, paid'    => [ 'processing', 'payjp_paypay', 'pfw_2', 'pfw_2' ],
			'cash on delivery'  => [ 'processing', 'cod', '', '' ],
			'cancelled'         => [ 'cancelled', 'payjp_paypay', 'pfw_2', '' ],
			'failed, new flow'  => [ 'failed', 'payjp_card', 'pfw_2', '' ],
		];
	}

	#[Test]
	#[DataProvider( 'orders_that_moved_on' )]
	public function a_replaced_flow_that_succeeds_is_refunded_and_reported_once( string $status, string $method, string $flow_id, string $transaction ): void {
		$this->move_on( $status, $method, $flow_id, $transaction );
		$this->flows['pfw_1'] = 'succeeded';

		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );
		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assertSame( [ 'POST /payment_refunds pfw_1' ], $this->requests );
		$this->assertSame( [ 'payjp-for-wc-replaced-pfw_1' ], $this->refund_keys );
		$this->assert_refund_reported();
		$this->assertSame( $status, $this->stored['status'] );
		$this->assertSame( [], $this->completed );
	}

	/**
	 * The events of the automatic refund itself add no second note.
	 */
	#[Test]
	public function the_refund_events_of_the_automatic_refund_are_not_noted_again(): void {
		$this->move_on();
		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->refund_webhook( 'pyr_1', 1000 );

		$this->assertCount( 1, $this->notes );
	}

	/**
	 * A refund made on the PAY.JP dashboard counts, before the event for the payment
	 * is delivered (again).
	 */
	#[Test]
	public function a_replaced_flow_refunded_on_the_dashboard_is_not_refunded_again(): void {
		$this->move_on();
		$this->refund_webhook( 'pyr_x', 1000 );
		$this->assertSame( '1000', $this->meta( '_payjp_flow_refund_pfw_1_pyr_x' ) );

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * @return array<string, array{RuntimeException|null, string}>
	 */
	public static function refund_failures(): array {
		return [
			'refused'         => [ new RuntimeException( 'Declined', 400 ), 'Declined' ],
			'no answer'       => [ new RuntimeException( 'cURL error 28' ), 'cURL error 28' ],
			'no secret key'   => [ null, 'secret key' ],
		];
	}

	#[Test]
	#[DataProvider( 'refund_failures' )]
	public function a_refund_that_fails_asks_the_store_to_act_once( ?RuntimeException $error, string $reason ): void {
		$this->move_on();
		if ( null === $error ) {
			$this->settings['test_secret_key'] = '';
		} else {
			$this->on_request = static fn() => throw $error;
		}

		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );
		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'automatic refund failed', $this->notes[0] );
		$this->assertStringContainsString( $reason, $this->notes[0] );
		$this->assertSame( [ '[Test Store] PAY.JP earlier payment could not be refunded — action required' ], $this->mails );
		$this->assertCount( 1, JP4WC_Logger::$errors );
	}

	/**
	 * PAY.JP answers 409 while another request makes the same refund.
	 */
	#[Test]
	public function a_refund_in_progress_elsewhere_is_left_to_that_request(): void {
		$this->move_on();
		$this->on_request = static fn() => throw new RuntimeException( 'In progress', 409 );

		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assertSame( [], $this->notes );
		$this->assertSame( '', $this->meta( '_payjp_replaced_flow_reported_pfw_1' ) );
	}

	/**
	 * Two requests get the same refund for the same key; the first reports it.
	 */
	#[Test]
	public function a_refund_reported_by_another_request_meanwhile_is_not_reported_again(): void {
		$this->move_on();
		$this->on_request = fn() => $this->set_meta( '_payjp_replaced_flow_reported_pfw_1', '1' );

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	#[Test]
	public function an_order_that_cannot_be_read_has_the_event_delivered_again(): void {
		$this->move_on();
		$this->readable = false;

		$this->assertSame( 503, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assertSame( [], $this->requests );
	}

	/**
	 * The cancellation got no answer, and the earlier flow succeeded later.
	 *
	 * An order for downloads only that was authorized with that flow, and set back to
	 * awaiting payment, still has its ID as the transaction ID, and no paid date.
	 */
	#[Test]
	#[TestWith( [ '' ] )]
	#[TestWith( [ 'pfw_1' ] )]
	public function a_flow_that_succeeds_after_a_cancellation_without_an_answer_is_refunded( string $transaction ): void {
		$this->stored['transaction'] = $transaction;
		$this->on_request            = static function ( string $request ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				throw new RuntimeException( 'Timed out' );
			}
		};
		$this->pay( WC_Gateway_Payjp_Paypay::class );
		$this->assertSame( [ 'pfw_1' ], $this->replaced() );
		$this->assertSame( [], $this->notes );

		$this->flows['pfw_1'] = 'succeeded';
		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assertSame( 'pending', $this->stored['status'] );
		$this->assert_refund_reported();
	}

	#[Test]
	public function a_flow_no_order_knows_is_ignored(): void {
		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_x' ) );
		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_x', 'requires_capture' ) );

		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function a_replaced_flow_that_fails_does_not_fail_the_order(): void {
		$this->move_on();

		$this->assertSame( 200, $this->webhook( 'payment_flow.payment_failed', 'pfw_1', 'requires_payment_method' ) );

		$this->assertSame( 'pending', $this->stored['status'] );
		$this->assertSame( [], $this->notes );
	}

	#[Test]
	public function the_new_flow_still_completes_the_order(): void {
		$this->move_on();

		$this->webhook( 'payment_flow.succeeded', 'pfw_2' );

		$this->assertSame( [ 'pfw_2' ], $this->completed );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * A payment of the flow the order uses is never refunded, whatever is recorded.
	 */
	#[Test]
	public function a_recorded_flow_that_the_order_uses_is_not_refunded(): void {
		$this->stored['meta'][] = [ '_payjp_replaced_flow_id', 'pfw_1' ];

		$this->assertTrue( Payjp_Replaced_Flow::settle( $this->copy(), 'pfw_1', [ 'amount' => 1000, 'currency' => 'jpy', 'status' => 'succeeded' ], $this->api() ) );

		$this->assertSame( [], $this->requests );
	}

	// ── Authorizations of a replaced flow ────────────────────────────────────

	#[Test]
	public function an_authorization_of_a_replaced_flow_is_cancelled_and_noted_once(): void {
		$this->move_on();
		$this->flows['pfw_1'] = 'requires_capture';

		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );
		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		$this->assertSame( 'canceled', $this->flows['pfw_1'] );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'authorization was cancelled automatically', $this->notes[0] );
		$this->assertSame( [], $this->mails );
		$this->assertSame( 'pending', $this->stored['status'] );
	}

	/**
	 * @return array<string, array{string, int, string[]}>
	 */
	public static function refused_cancellations(): array {
		$subject = '[Test Store] PAY.JP earlier authorization could not be cancelled — action required';
		return [
			'still authorized' => [ 'requires_capture', 200, [ $subject ] ],
			'captured'         => [ 'succeeded', 200, [ '[Test Store] PAY.JP earlier payment refunded automatically' ] ],
			'in an odd state'  => [ 'processing', 503, [] ],
		];
	}

	/**
	 * @param string   $status Status PAY.JP has after it refused to cancel.
	 * @param int      $answer HTTP status answered to PAY.JP.
	 * @param string[] $mails  Emails after two deliveries.
	 */
	#[Test]
	#[DataProvider( 'refused_cancellations' )]
	public function an_authorization_that_cannot_be_cancelled_is_looked_at( string $status, int $answer, array $mails ): void {
		$this->move_on();
		$this->flows['pfw_1'] = $status;
		$this->on_request     = static function ( string $request ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				throw new RuntimeException( 'Refused', 400 );
			}
		};

		$this->assertSame( $answer, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );
		$this->assertSame( $answer, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		$this->assertSame( $mails, $this->mails );
		$this->assertCount( count( $mails ), $this->notes );
	}

	/**
	 * The store was asked to cancel the authorization, but it was captured. The order
	 * uses another payment, so the customer would pay twice.
	 */
	#[Test]
	public function an_authorization_captured_after_the_alert_is_refunded(): void {
		$this->move_on();
		$this->flows['pfw_1'] = 'requires_capture';
		$this->on_request     = static function ( string $request ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				throw new RuntimeException( 'Refused', 400 );
			}
		};
		$this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' );
		$this->assertCount( 1, $this->mails );
		$this->notes = [];
		$this->mails = [];

		$this->flows['pfw_1'] = 'succeeded';
		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assert_refund_reported();
	}

	/**
	 * Nobody waits here, and the poller and the return URL do not try again.
	 */
	#[Test]
	public function an_authorization_is_reported_when_the_cancellation_gets_no_answer(): void {
		$this->move_on();
		$this->flows['pfw_1'] = 'requires_capture';
		$this->on_request     = static function ( string $request ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				throw new RuntimeException( 'cURL error 28' );
			}
		};

		$this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' );

		$this->assertCount( 1, $this->notes );
		$this->assertSame( [ '[Test Store] PAY.JP earlier authorization could not be cancelled — action required' ], $this->mails );
	}

	#[Test]
	public function an_authorization_without_a_secret_key_is_reported_once_and_delivered_again(): void {
		$this->move_on();
		$this->flows['pfw_1']              = 'requires_capture';
		$this->settings['test_secret_key'] = '';

		$this->assertSame( 503, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );
		$this->assertSame( 503, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'secret key', $this->notes[0] );
		$this->assertSame( [ '[Test Store] PAY.JP earlier authorization could not be cancelled — action required' ], $this->mails );

		// The key is back: the next delivery cancels it.
		$this->settings['test_secret_key'] = 'sk_test_xxx';
		Payjp_Settings::flush_cache();
		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );
		$this->assertContains( 'POST /payment_flows/pfw_1/cancel', $this->requests );
	}

	/**
	 * The customer starts over while the webhook asks PAY.JP about the flow.
	 */
	#[Test]
	public function an_authorization_replaced_while_the_webhook_asks_is_cancelled(): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->replace_during( 'GET /payment_flows/pfw_1' );

		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		$this->assertSame( 'canceled', $this->flows['pfw_1'] );
		$this->assertSame( 'pending', $this->stored['status'] );
	}

	// ── The order changes while PAY.JP is asked ──────────────────────────

	/**
	 * @return array<string, array{string, string, string, string, string}>
	 */
	public static function changes_while_asked(): array {
		return [
			'new flow, unpaid' => [ 'pending', 'payjp_paypay', 'pfw_2', '', self::CHECKOUT_URL ],
			'new flow, paid'   => [ 'processing', 'payjp_paypay', 'pfw_2', 'pfw_2', self::RECEIVED_URL ],
			'cash on delivery' => [ 'processing', 'cod', '', '', self::RECEIVED_URL ],
			'cod, on hold'     => [ 'on-hold', 'cod', '', '', self::CHECKOUT_URL ],
		];
	}

	#[Test]
	#[DataProvider( 'changes_while_asked' )]
	public function the_return_url_does_not_complete_an_order_that_moved_on( string $status, string $method, string $flow_id, string $transaction, string $url ): void {
		$this->flows['pfw_1'] = 'succeeded';
		$this->replace_during( 'GET /payment_flows/pfw_1', $status, $method, $flow_id, $transaction );

		$this->assertSame( $url, $this->open_return_url() );

		$this->assertSame( [], $this->completed );
		$this->assertContains( 'POST /payment_refunds pfw_1', $this->requests );
		$this->assert_refund_reported();
		$this->assertSame( $status, $this->stored['status'] );
	}

	#[Test]
	#[DataProvider( 'changes_while_asked' )]
	public function the_poller_does_not_complete_an_order_that_moved_on( string $status, string $method, string $flow_id, string $transaction ): void {
		$this->flows['pfw_1'] = 'succeeded';
		$this->set_meta( '_payjp_awaiting_webhook', (string) time() );
		$this->replace_during( 'GET /payment_flows/pfw_1', $status, $method, $flow_id, $transaction );

		Payjp_Pending_Payment_Monitor::poll_flow( 1 );

		$this->assertSame( [], $this->completed );
		$this->assert_refund_reported();
		$this->assertSame( $status, $this->stored['status'] );
	}

	/**
	 * Starting over cancels the earlier flow. A poll of that flow then reads
	 * 'canceled', which must not fail the order that waits for the new flow.
	 *
	 * @param string $flow_status Status of the earlier flow.
	 */
	#[Test]
	#[DataProvider( 'flows_that_did_not_complete' )]
	public function the_poller_does_not_fail_an_order_that_started_over( string $flow_status ): void {
		$this->flows['pfw_1'] = $flow_status;
		$this->set_meta( '_payjp_awaiting_webhook', (string) time() );
		$this->replace_during( 'GET /payment_flows/pfw_1' );
		$scheduled = 0;
		Functions\when( 'as_schedule_single_action' )->alias(
			static function () use ( &$scheduled ): int {
				return ++$scheduled;
			}
		);

		Payjp_Pending_Payment_Monitor::poll_flow( 1 );

		$this->assertSame( 'pending', $this->stored['status'] );
		$this->assertSame( [], $this->notes );
		$this->assertSame( 1, $scheduled, 'The new flow is still polled.' );
	}

	/**
	 * @param string $flow_status Status of the order's flow.
	 */
	#[Test]
	#[DataProvider( 'flows_that_did_not_complete' )]
	public function the_poller_still_fails_an_order_whose_own_flow_did_not_complete( string $flow_status ): void {
		$this->flows['pfw_1'] = $flow_status;

		Payjp_Pending_Payment_Monitor::poll_flow( 1 );

		$this->assertSame( 'failed', $this->stored['status'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function flows_that_did_not_complete(): array {
		return [
			'canceled'       => [ 'canceled' ],
			'payment_failed' => [ 'payment_failed' ],
		];
	}

	/**
	 * A cancelled order must stay cancelled when its flow turns out canceled too.
	 */
	#[Test]
	public function the_poller_leaves_an_order_cancelled_meanwhile(): void {
		$this->flows['pfw_1'] = 'canceled';
		$this->replace_during( 'GET /payment_flows/pfw_1', 'cancelled', 'payjp_paypay', 'pfw_1' );

		Payjp_Pending_Payment_Monitor::poll_flow( 1 );

		$this->assertSame( 'cancelled', $this->stored['status'] );
	}

	/**
	 * A flow missing from the order without a record, as one replaced before the
	 * update: the order is not completed with it, and nothing is refunded on a guess.
	 */
	#[Test]
	public function a_flow_that_was_not_recorded_is_not_refunded(): void {
		$this->flows['pfw_1'] = 'succeeded';
		$this->on_request     = fn() => $this->set_meta( '_payjp_payment_flow_id', 'pfw_2' );

		$this->assertSame( self::CHECKOUT_URL, $this->open_return_url() );

		$this->assertSame( [], $this->completed );
		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
	}

	// ── Posts storage: the order is being completed right now (#114) ─────

	/**
	 * The requests that find out about the payment of pfw_1, and what the order refers
	 * to by then.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function overlapping_requests(): array {
		return [
			'the customer starts over'    => [ 'pay', 'payjp_paypay', 'pfw_2' ],
			'the customer comes back'     => [ 'return', 'payjp_paypay', 'pfw_2' ],
			'the poller'                  => [ 'poller', 'payjp_paypay', 'pfw_2' ],
			'the webhook'                 => [ 'webhook', 'payjp_paypay', 'pfw_2' ],
			'webhook, no flow on the order' => [ 'webhook', 'cod', '' ],
			'return, no flow on the order'  => [ 'return', 'cod', '' ],
		];
	}

	/**
	 * Posts storage shows the new status before the transaction ID. The payment is on
	 * the order once the save is done.
	 */
	#[Test]
	#[DataProvider( 'overlapping_requests' )]
	public function a_payment_that_is_completing_the_order_is_not_refunded( string $request, string $method, string $flow_id ): void {
		$this->on_wait = fn() => $this->complete_stored( 'pfw_1' );

		$this->find_payment_during_save( $request, $method, $flow_id );

		$this->assertSame( [ 2 ], $this->waits );
		$this->assertNotContains( 'POST /payment_refunds pfw_1', $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'The payment was kept', $this->notes[0] );
		$this->assertSame( [ self::DASHBOARD_MAIL ], $this->mails );
	}

	/**
	 * An order that was paid, reopened and is paid again shows the earlier transaction.
	 */
	#[Test]
	public function a_payment_that_is_completing_a_reopened_order_is_not_refunded(): void {
		$this->on_wait = fn() => $this->complete_stored( 'pfw_1' );

		$this->find_payment_during_save( 'webhook', 'payjp_paypay', 'pfw_2', 'pfw_0' );

		$this->assertSame( [ 2 ], $this->waits );
		$this->assertSame( [], $this->requests );
		$this->assertSame( [ self::DASHBOARD_MAIL ], $this->mails );
	}

	/**
	 * The save takes longer than the wait, or the order was paid in a way that sets no
	 * transaction ID. The store decides, and is asked once.
	 */
	#[Test]
	#[DataProvider( 'overlapping_requests' )]
	public function a_payment_that_stays_unclear_is_reported_and_kept( string $request, string $method, string $flow_id ): void {
		$this->find_payment_during_save( $request, $method, $flow_id );
		$this->assertSame( 200, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assertSame( [ 2 ], $this->waits, 'The second request does not wait.' );
		$this->assertNotContains( 'POST /payment_refunds pfw_1', $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'was not refunded automatically', $this->notes[0] );
		$this->assertStringContainsString( 'pfw_1', $this->notes[0] );
		$this->assertSame( [ self::UNCLEAR_MAIL ], $this->mails );
		$this->assertSame( 'processing', $this->stored['status'] );
	}

	/**
	 * A status that the store added says no more than a paid one.
	 */
	#[Test]
	public function a_payment_for_an_order_in_a_store_status_is_kept_too(): void {
		OrderUtil::$hpos = false;
		$this->move_on( 'shipped', 'payjp_paypay', 'pfw_2' );

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [ 2 ], $this->waits );
		$this->assertSame( [], $this->requests );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * @return array<string, array{string, string[], string}>
	 */
	public static function orders_with_another_transaction(): array {
		$refund = [ 'POST /payment_refunds pfw_1' ];
		return [
			// Possibly the earlier payment of a reopened order that pfw_1 completes.
			'PayPay' => [ 'payjp_paypay', [], self::UNCLEAR_MAIL ],
			'card'   => [ 'payjp_card', [], self::UNCLEAR_MAIL ],
			'Stripe' => [ 'stripe', $refund, '[Test Store] PAY.JP earlier payment refunded automatically' ],
		];
	}

	/**
	 * @param string   $method   Payment method of the order.
	 * @param string[] $requests Requests expected.
	 * @param string   $mail     Email expected.
	 */
	#[Test]
	#[DataProvider( 'orders_with_another_transaction' )]
	public function another_transaction_pays_the_order_only_with_another_gateway( string $method, array $requests, string $mail ): void {
		OrderUtil::$hpos = false;
		$this->move_on( 'processing', $method, 'stripe' === $method ? '' : 'pfw_2', 'txn_other' );

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [ 2 ], $this->waits );
		$this->assertSame( $requests, $this->requests );
		$this->assertSame( [ $mail ], $this->mails );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function clear_orders(): array {
		return [
			'paid twice'      => [ 'processing', 'pfw_2', 'pfw_2' ],
			'awaits payment'  => [ 'pending', 'pfw_2', '' ],
			'cancelled'       => [ 'cancelled', 'pfw_2', '' ],
		];
	}

	/**
	 * The customer can be waiting in the checkout.
	 */
	#[Test]
	#[DataProvider( 'clear_orders' )]
	public function an_order_that_pfw_1_did_not_pay_is_refunded_without_a_wait( string $status, string $flow_id, string $transaction ): void {
		OrderUtil::$hpos = false;
		$this->move_on( $status, 'payjp_paypay', $flow_id, $transaction );

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [], $this->waits );
		$this->assert_refund_reported();
	}

	#[Test]
	public function with_hpos_nothing_is_waited_for(): void {
		$this->move_on( 'processing', 'cod', '' );

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [], $this->waits );
		$this->assert_refund_reported();
	}

	#[Test]
	public function an_order_that_cannot_be_read_after_the_wait_is_left_alone(): void {
		OrderUtil::$hpos = false;
		$this->move_on( 'processing' );
		$this->on_wait = function (): void {
			$this->readable = false;
		};

		$this->assertSame( 503, $this->webhook( 'payment_flow.succeeded', 'pfw_1' ) );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->notes );
	}

	// ── An authorization is cancelled while it moves the order (#114) ───

	/**
	 * The webhook saves the order before PAY.JP answers the cancellation.
	 *
	 * @param bool $paid Whether the order has a paid date.
	 */
	#[Test]
	#[DataProvider( 'paid_dates' )]
	public function an_order_moved_on_during_the_cancellation_is_reported_once( bool $paid ): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->on_request     = function ( string $request ) use ( $paid ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				$this->complete_stored( 'pfw_1' );
				$this->stored['paid'] = $paid;
			}
		};

		$this->pay( WC_Gateway_Payjp_Paypay::class );
		$this->assertSame( [ self::VOIDED_MAIL ], $this->mails );
		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		$this->assertSame( 'canceled', $this->flows['pfw_1'] );
		$this->assert_voided_reported();
	}

	/**
	 * As above, when the webhook or the poller cancels the authorization.
	 */
	#[Test]
	public function an_order_moved_on_while_its_authorization_is_settled_is_reported(): void {
		$this->move_on();
		$this->flows['pfw_1'] = 'requires_capture';
		$this->on_request     = fn() => $this->complete_stored( 'pfw_1' );

		$this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' );

		$this->assert_voided_reported();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function authorizing_requests(): array {
		return [
			'the webhook'    => [ 'webhook' ],
			'the return URL' => [ 'return' ],
			'the poller'     => [ 'poller' ],
		];
	}

	/**
	 * The customer starts over after the last look at the order, and the order is saved
	 * only after the flow was cancelled.
	 */
	#[Test]
	#[DataProvider( 'authorizing_requests' )]
	public function an_order_moved_on_after_the_cancellation_is_reported_once( string $request ): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->before_status  = fn() => $this->pay( WC_Gateway_Payjp_Card::class );

		$this->find_payment( $request, 'requires_capture' );
		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		$this->assertSame( 'canceled', $this->flows['pfw_1'] );
		$this->assertSame( 'pfw_2', $this->meta( '_payjp_payment_flow_id' ) );
		$this->assertStringContainsString( 'authorised', array_shift( $this->notes ) );
		$this->assert_voided_reported();
	}

	/**
	 * Another flow on the order does not mean that the authorization is gone.
	 */
	#[Test]
	#[DataProvider( 'authorizing_requests' )]
	public function a_standing_authorization_is_not_reported_as_cancelled( string $request ): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->before_status  = function (): void {
			$this->stored['meta'][] = [ '_payjp_replaced_flow_id', 'pfw_1' ];
			$this->set_meta( '_payjp_payment_flow_id', 'pfw_2' );
		};

		$this->find_payment( $request, 'requires_capture' );

		$this->assertSame( 'processing', $this->stored['status'] );
		$this->assertCount( 1, $this->notes );
		$this->assertSame( [], $this->mails );
	}

	#[Test]
	#[DataProvider( 'authorizing_requests' )]
	public function an_authorized_order_that_kept_its_flow_asks_nothing_more( string $request ): void {
		$this->flows['pfw_1'] = 'requires_capture';

		$this->find_payment( $request, 'requires_capture' );

		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertSame( 'processing', $this->stored['status'] );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * The webhook could not ask PAY.JP whether the authorization was cancelled.
	 */
	#[Test]
	public function an_authorization_that_could_not_be_checked_is_checked_on_the_next_delivery(): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->before_status  = function (): void {
			$this->pay( WC_Gateway_Payjp_Card::class );
			$this->on_request = static fn() => throw new RuntimeException( 'cURL error 28' );
		};

		$this->assertSame( 503, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );
		$this->assertSame( [], $this->mails );

		$this->on_request = null;
		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		array_shift( $this->notes );
		$this->assert_voided_reported();
	}

	#[Test]
	public function an_authorization_without_a_secret_key_is_checked_on_a_later_delivery(): void {
		$this->move_on( 'processing', 'payjp_paypay', 'pfw_2', 'pfw_1' );
		$this->flows['pfw_1']              = 'canceled';
		$this->settings['test_secret_key'] = '';

		$this->assertSame( 503, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );
		$this->assertSame( [], $this->notes );
	}

	/**
	 * The store closed the order while PAY.JP was asked, so nothing will be shipped.
	 */
	#[Test]
	public function a_closed_order_is_not_reported(): void {
		$this->move_on( 'processing', 'payjp_paypay', 'pfw_2', 'pfw_1' );
		$this->flows['pfw_1'] = 'canceled';
		$this->on_request     = function (): void {
			$this->stored['status'] = 'cancelled';
		};

		$this->assertSame( 200, $this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' ) );

		$this->assertSame( [], $this->notes );
	}

	/**
	 * Choosing another method clears the transaction ID. Saved between the two saves of
	 * the request that moves the order, it leaves the order without any.
	 */
	#[Test]
	#[DataProvider( 'authorizing_requests' )]
	public function an_order_moved_on_after_a_switch_to_another_gateway_is_reported( string $request ): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->before_status  = function (): void {
			$order = $this->switch_to( 'cod' );
			$order->save();
			Payjp_Replaced_Flow::cancel_after_save( $order );
		};

		$this->find_payment( $request, 'requires_capture' );

		$this->assertSame( [ 'cod', '' ], [ $this->stored['method'], $this->stored['transaction'] ] );
		$this->assertSame( 'canceled', $this->flows['pfw_1'] );
		array_shift( $this->notes );
		$this->assert_voided_reported();
	}

	/**
	 * The other payment is on the order: nothing has to be done about the authorization.
	 */
	#[Test]
	public function an_order_paid_in_another_way_meanwhile_is_not_reported_as_cancelled(): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->before_status  = function (): void {
			$this->move_on( 'processing', 'stripe', '', 'ch_1' );
			$this->flows['pfw_1'] = 'canceled';
		};

		$this->find_payment( 'webhook', 'requires_capture' );

		$this->assertSame( 'ch_1', $this->stored['transaction'] );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * @return array<string, array{int, string, string, string}>
	 */
	public static function failed_cancellations(): array {
		return [
			'cancelled, error answered' => [ 502, 'canceled', self::VOIDED_MAIL, 'can no longer be captured' ],
			'cancelled, no answer'      => [ 0, 'canceled', self::VOIDED_MAIL, 'can no longer be captured' ],
			'not cancelled, error'      => [ 502, 'requires_capture', self::DASHBOARD_MAIL, 'The payment was kept' ],
			'not cancelled, no answer'  => [ 0, 'requires_capture', self::DASHBOARD_MAIL, 'The payment was kept' ],
		];
	}

	/**
	 * The cancellation fails, and the order moved on with the authorization meanwhile.
	 *
	 * @param int    $code   HTTP status of the answer; 0 for none.
	 * @param string $status Status the flow has after it.
	 * @param string $mail   Email expected.
	 * @param string $note   Part of the note expected.
	 */
	#[Test]
	#[DataProvider( 'failed_cancellations' )]
	public function an_order_moved_on_during_a_failed_cancellation_is_reported( int $code, string $status, string $mail, string $note ): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->on_request     = function ( string $request ) use ( $code, $status ): void {
			if ( str_ends_with( $request, '/cancel' ) ) {
				$this->flows['pfw_1'] = $status;
				$this->complete_stored( 'pfw_1' );
				throw new RuntimeException( 'No usable answer', $code );
			}
		};

		$this->pay( WC_Gateway_Payjp_Paypay::class );

		$this->assertSame( [ $mail ], $this->mails );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( $note, $this->notes[0] );
	}

	#[Test]
	public function the_webhook_asks_for_another_delivery_when_the_moved_order_cannot_be_read(): void {
		$this->move_on( 'processing', 'payjp_paypay', 'pfw_2', 'pfw_1' );
		$order          = $this->copy();
		$this->readable = false;

		$this->assertFalse( Payjp_Replaced_Flow::check_applied_authorization( $order, 'pfw_1', $this->api() ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * PAY.JP answered without a status: that does not mean that the authorization stands.
	 */
	#[Test]
	public function the_webhook_asks_for_another_delivery_when_the_answer_has_no_status(): void {
		$this->move_on( 'processing', 'payjp_paypay', 'pfw_2', 'pfw_1' );

		foreach ( [ [], [ 'status' => '' ], [ 'status' => [ 'canceled' ] ] ] as $answer ) {
			$api = Mockery::mock( Payjp_API::class );
			$api->shouldReceive( 'get' )->once()->andReturn( $answer );
			$this->assertFalse( Payjp_Replaced_Flow::check_applied_authorization( $this->copy(), 'pfw_1', $api ) );
		}
		$this->assertSame( [], $this->mails );
	}

	/**
	 * The store was asked to look after the authorization first. That it is gone by now
	 * is another message: the goods must not be shipped.
	 */
	#[Test]
	public function an_authorization_cancelled_after_another_alert_is_reported_too(): void {
		$this->move_on( 'processing', 'payjp_paypay', 'pfw_2', 'pfw_1' );
		$this->stored['meta'][] = [ '_payjp_replaced_flow_alerted_pfw_1', '1' ];
		$this->flows['pfw_1']   = 'canceled';

		$this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' );
		$this->webhook( 'payment_flow.amount_capturable_updated', 'pfw_1', 'requires_capture' );

		$this->assert_voided_reported();
	}

	/**
	 * The customer waits for it on the return URL.
	 */
	#[Test]
	public function the_check_of_an_authorization_does_not_take_long(): void {
		$this->move_on( 'processing', 'payjp_paypay', 'pfw_2', 'pfw_1' );
		$this->flows['pfw_1'] = 'requires_capture';

		$this->assertTrue( Payjp_Replaced_Flow::check_applied_authorization( $this->copy(), 'pfw_1', $this->api() ) );

		$this->assertSame( [ 10 ], $this->timeouts );
	}

	// ── A payment that is kept (#114) ────────────────────────────────────

	/**
	 * The payment was not refunded, so the customer must not be asked to pay again.
	 */
	#[Test]
	public function the_customer_sees_the_order_when_the_payment_is_kept_in_a_store_status(): void {
		OrderUtil::$hpos      = false;
		$this->flows['pfw_1'] = 'succeeded';
		$this->replace_during( 'GET /payment_flows/pfw_1', 'shipped' );

		$this->assertSame( self::RECEIVED_URL, $this->open_return_url() );

		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertSame( [ '[Test Store] PAY.JP payment confirmed for a closed order — action required' ], $this->mails );
	}

	/**
	 * An authorization sets no paid date on an order for downloads only, and the store
	 * can move that order to a status of its own before the capture.
	 */
	#[Test]
	public function a_payment_on_an_order_in_a_store_status_without_a_paid_date_is_kept(): void {
		$this->move_on( 'shipped', 'payjp_paypay', 'pfw_2', 'pfw_1' );
		$this->stored['paid'] = false;

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [ self::DASHBOARD_MAIL ], $this->mails );
	}

	#[Test]
	public function a_refund_that_was_reported_is_not_waited_for_again(): void {
		OrderUtil::$hpos = false;
		$this->move_on( 'processing', 'stripe', '', 'txn_other' );

		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );
		$this->webhook( 'payment_flow.succeeded', 'pfw_1' );

		$this->assertSame( [ 2 ], $this->waits );
		$this->assert_refund_reported();
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Have a request find the payment of pfw_1 while another one saves the order as
	 * completed in posts storage: the status is new, the transaction ID is not.
	 *
	 * @param string $request     See find_payment(); or 'pay' for starting over.
	 * @param string $method      Payment method of the order by then.
	 * @param string $flow_id     Its current flow.
	 * @param string $transaction Transaction ID it still has.
	 */
	private function find_payment_during_save( string $request, string $method, string $flow_id, string $transaction = '' ): void {
		OrderUtil::$hpos = false;
		if ( 'pay' === $request ) {
			$this->on_request = function ( string $sent ): void {
				if ( str_ends_with( $sent, '/cancel' ) ) {
					$this->flows['pfw_1']   = 'succeeded';
					$this->stored['status'] = 'processing';
				}
			};
			$this->pay( WC_Gateway_Payjp_Paypay::class );
			return;
		}

		$this->flows['pfw_1'] = 'succeeded';
		if ( 'webhook' === $request ) {
			$this->move_on( 'processing', $method, $flow_id, $transaction );
		} else {
			$this->replace_during( 'GET /payment_flows/pfw_1', 'processing', $method, $flow_id, $transaction );
		}
		$this->find_payment( $request );
	}

	/**
	 * Have a request look at pfw_1.
	 *
	 * @param string $request 'webhook', 'return' or 'poller'.
	 * @param string $status  Status in the event of the webhook.
	 */
	private function find_payment( string $request, string $status = 'succeeded' ): void {
		if ( 'webhook' === $request ) {
			$type = 'succeeded' === $status ? 'payment_flow.succeeded' : 'payment_flow.amount_capturable_updated';
			$this->assertSame( 200, $this->webhook( $type, 'pfw_1', $status ) );
		} elseif ( 'return' === $request ) {
			$this->assertSame( self::RECEIVED_URL, $this->open_return_url() );
		} else {
			Payjp_Pending_Payment_Monitor::poll_flow( 1 );
		}
	}

	private function assert_voided_reported(): void {
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'can no longer be captured', $this->notes[0] );
		$this->assertStringContainsString( 'pfw_1', $this->notes[0] );
		$this->assertSame( [ self::VOIDED_MAIL ], $this->mails );
		$this->assertSame( 'processing', $this->stored['status'] );
	}

	/**
	 * Replace pfw_1 on the stored order, as another request does.
	 *
	 * @param string $status      Status of the order.
	 * @param string $method      Payment method of the order.
	 * @param string $flow_id     Its current flow; empty when it left PAY.JP.
	 * @param string $transaction Transaction ID, for a paid order.
	 */
	private function move_on( string $status = 'pending', string $method = 'payjp_paypay', string $flow_id = 'pfw_2', string $transaction = '' ): void {
		$this->stored['status']      = $status;
		$this->stored['method']      = $method;
		$this->stored['transaction'] = $transaction;
		$this->stored['paid']        = '' !== $transaction;
		if ( 'pfw_1' !== $flow_id ) {
			$this->stored['meta'][] = [ '_payjp_replaced_flow_id', 'pfw_1' ];
		}
		$this->set_meta( '_payjp_payment_flow_id', $flow_id );
	}

	/**
	 * Run move_on() once, while a request is under way.
	 *
	 * @param string $request     Request.
	 * @param string $status      See move_on().
	 * @param string $method      See move_on().
	 * @param string $flow_id     See move_on().
	 * @param string $transaction See move_on().
	 */
	private function replace_during( string $request, string $status = 'pending', string $method = 'payjp_paypay', string $flow_id = 'pfw_2', string $transaction = '' ): void {
		$this->on_request = function ( string $sent ) use ( $request, $status, $method, $flow_id, $transaction ): void {
			if ( $sent === $request ) {
				$this->on_request = null;
				$this->move_on( $status, $method, $flow_id, $transaction );
			}
		};
	}

	/**
	 * Complete the stored order with a flow, as another request does.
	 *
	 * @param string $flow_id Flow ID.
	 */
	private function complete_stored( string $flow_id ): void {
		$this->stored['status']      = 'processing';
		$this->stored['transaction'] = $flow_id;
		$this->stored['paid']        = true;
	}

	/**
	 * Have the customer finish pfw_1, and the webhook complete the order with it,
	 * while a request is under way.
	 *
	 * @param string $request Request.
	 * @param string $status  Status pfw_1 gets.
	 */
	private function finish_during( string $request, string $status ): void {
		$this->on_request = function ( string $sent ) use ( $request, $status ): void {
			if ( $sent === $request ) {
				$this->on_request     = null;
				$this->flows['pfw_1'] = $status;
				$this->complete_stored( 'pfw_1' );
			}
		};
	}

	/**
	 * @param string $status Status pfw_1 must still have.
	 */
	private function assert_first_payment_kept( string $status ): void {
		$this->assertSame( $status, $this->flows['pfw_1'] );
		$this->assertSame( 'processing', $this->stored['status'] );
		$this->assertSame( 'pfw_1', $this->meta( '_payjp_payment_flow_id' ) );
		$this->assertSame( [ 'pfw_2' ], $this->replaced() );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	private function assert_refund_reported(): void {
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'refunded in full automatically', $this->notes[0] );
		$this->assertStringContainsString( 'pfw_1, Refund ID: pyr_1', $this->notes[0] );
		$this->assertSame( [ '[Test Store] PAY.JP earlier payment refunded automatically' ], $this->mails );
		$this->assertSame( '1', $this->meta( '_payjp_refund_processed_pyr_1' ) );
		$this->assertSame( '1000', $this->meta( '_payjp_flow_refund_pfw_1_pyr_1' ) );
	}

	/**
	 * Value of a meta of the stored order; empty when it is not set.
	 *
	 * @param string $key Meta key.
	 */
	private function meta( string $key ): string {
		foreach ( $this->stored['meta'] as $row ) {
			if ( $key === $row[0] ) {
				return (string) $row[1];
			}
		}
		return '';
	}

	/**
	 * Change a meta of the stored order; an empty value deletes it.
	 *
	 * @param string $key   Meta key.
	 * @param string $value Value.
	 */
	private function set_meta( string $key, string $value ): void {
		$this->stored['meta'] = self::with_meta( $this->stored['meta'], $key, $value );
	}

	/**
	 * @param list<array{0: string, 1: mixed}> $meta  Rows.
	 * @param string                           $key   Meta key.
	 * @param mixed                            $value Value; empty to delete.
	 * @return list<array{0: string, 1: mixed}>
	 */
	private static function with_meta( array $meta, string $key, mixed $value ): array {
		$meta = array_values( array_filter( $meta, static fn( array $row ): bool => $key !== $row[0] ) );
		return '' === $value ? $meta : [ ...$meta, [ $key, $value ] ];
	}

	/**
	 * Flow IDs recorded as replaced on the stored order.
	 *
	 * @return string[]
	 */
	private function replaced(): array {
		return array_column( array_filter( $this->stored['meta'], static fn( array $row ): bool => '_payjp_replaced_flow_id' === $row[0] ), 1 );
	}

	/**
	 * Read a copy of the stored order.
	 *
	 * save() writes only what this copy changed, as WooCommerce does.
	 *
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function copy(): WC_Order {
		$data    = $this->stored;
		$changes = [];
		$edits   = [];
		$set     = static function ( string $key, mixed $value ) use ( &$data, &$changes ): void {
			// As WC_Data::set_prop(): the value an unchanged copy has is not a change.
			if ( ! array_key_exists( $key, $changes ) && $data[ $key ] === $value ) {
				return;
			}
			$data[ $key ]    = $value;
			$changes[ $key ] = $value;
		};
		$save    = function () use ( &$changes, &$edits ): void {
			$this->stored = array_merge( $this->stored, $changes );
			foreach ( $edits as $edit ) {
				$this->stored['meta'] = $edit( $this->stored['meta'] );
			}
			$changes = [];
			$edits   = [];
		};
		$edit    = static function ( callable $change ) use ( &$data, &$edits ): void {
			$data['meta'] = $change( $data['meta'] );
			$edits[]      = $change;
		};

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_data_store' )->andReturn(
			new class() {
				public function get_current_class_name(): string {
					return \stdClass::class;
				}
			}
		);
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
		$order->shouldReceive( 'get_order_number' )->andReturn( '100' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( 7 );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
		$order->shouldReceive( 'get_checkout_payment_url' )->andReturn( self::PAY_URL );
		$order->shouldReceive( 'read_meta_data', 'set_payment_method_title' );
		$order->shouldReceive( 'get_payment_method' )->andReturnUsing( static function () use ( &$data ): string { return $data['method']; } );
		$order->shouldReceive( 'get_status' )->andReturnUsing( static function () use ( &$data ): string { return $data['status']; } );
		$order->shouldReceive( 'get_transaction_id' )->andReturnUsing( static function () use ( &$data ): string { return $data['transaction']; } );
		$order->shouldReceive( 'get_date_paid' )->andReturnUsing( static function () use ( &$data ): ?\DateTimeImmutable { return $data['paid'] ? new \DateTimeImmutable() : null; } );
		$order->shouldReceive( 'is_paid' )->andReturnUsing( static function () use ( &$data ): bool { return in_array( $data['status'], [ 'processing', 'completed' ], true ); } );
		$order->shouldReceive( 'has_status' )->andReturnUsing( static function ( string|array $statuses ) use ( &$data ): bool { return in_array( $data['status'], (array) $statuses, true ); } );
		$order->shouldReceive( 'get_changes' )->andReturnUsing( static function () use ( &$changes ): array { return isset( $changes['method'] ) ? [ 'payment_method' => $changes['method'] ] : []; } );
		$order->shouldReceive( 'set_payment_method' )->andReturnUsing( static fn( string $method ) => $set( 'method', $method ) );
		$order->shouldReceive( 'set_transaction_id' )->andReturnUsing( static fn( string $id ) => $set( 'transaction', $id ) );
		$order->shouldReceive( 'get_meta' )->andReturnUsing(
			static function ( string $key ) use ( &$data ): mixed {
				return array_column( $data['meta'], 1, 0 )[ $key ] ?? '';
			}
		);
		$order->shouldReceive( 'get_meta_data' )->andReturnUsing(
			static function () use ( &$data ): array {
				return array_map( static fn( array $row ): object => (object) [ 'key' => $row[0], 'value' => $row[1] ], $data['meta'] );
			}
		);
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing( static fn( string $key, mixed $value ) => $edit( static fn( array $meta ): array => self::with_meta( $meta, $key, $value ) ) );
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing( static fn( string $key ) => $edit( static fn( array $meta ): array => self::with_meta( $meta, $key, '' ) ) );
		$order->shouldReceive( 'add_meta_data' )->andReturnUsing( static fn( string $key, mixed $value ) => $edit( static fn( array $meta ): array => [ ...$meta, [ $key, $value ] ] ) );
		$order->shouldReceive( 'save' )->andReturnUsing( $save );
		$order->shouldReceive( 'add_order_note' )->andReturnUsing(
			function ( string $note ): void {
				$this->notes[] = $note;
			}
		);
		$order->shouldReceive( 'update_status' )->andReturnUsing(
			function ( string $status, string $note = '' ) use ( $set, $save ): void {
				if ( null !== $this->before_status ) {
					$before              = $this->before_status;
					$this->before_status = null;
					$before();
				}
				$set( 'status', $status );
				$save();
				$this->notes[] = $note;
			}
		);
		$order->shouldReceive( 'payment_complete' )->andReturnUsing(
			function ( string $flow_id ) use ( $set, $save ): void {
				$this->completed[] = $flow_id;
				$set( 'status', 'processing' );
				$set( 'transaction', $flow_id );
				$set( 'paid', true );
				$save();
			}
		);

		return $order;
	}

	/**
	 * Build a PAY.JP mock that answers from $this->flows.
	 *
	 * @param string $new_status Status of a flow it creates.
	 * @return Payjp_API&\Mockery\MockInterface
	 */
	private function api( string $new_status = 'requires_payment_method' ): Payjp_API {
		$send = function ( string $request ): void {
			$this->requests[] = $request;
			if ( null !== $this->on_request ) {
				( $this->on_request )( $request );
			}
		};
		$flow = fn( string $id ): array => [
			'id'            => $id,
			'status'        => $this->flows[ $id ],
			'amount'        => 1000,
			'currency'      => 'jpy',
			'client_secret' => 'cs_' . $id,
		];

		$api = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->andReturnUsing(
			function ( string $endpoint, ?int $order_id = null, int $timeout = 30 ) use ( $send, $flow ): array {
				$this->timeouts[] = $timeout;
				$send( 'GET ' . $endpoint );
				return $flow( basename( $endpoint ) );
			}
		);
		$api->shouldReceive( 'post' )->andReturnUsing(
			function ( string $endpoint, array $body, ?int $order_id = null, string $key = '', int $timeout = 30 ) use ( $send, $flow, $new_status ): array {
				$this->timeouts[] = $timeout;
				if ( '/payment_refunds' === $endpoint ) {
					$this->refund_keys[] = $key;
					$this->assertSame( [ 'payment_flow_id' ], array_keys( $body ) );
					$send( 'POST /payment_refunds ' . $body['payment_flow_id'] );
					return [ 'id' => 'pyr_1', 'amount' => 1000 ];
				}

				$send( 'POST ' . $endpoint );
				if ( '/payment_flows' === $endpoint ) {
					$id                 = 'pfw_' . ( count( $this->flows ) + 1 );
					$this->flows[ $id ] = $new_status;
					return $flow( $id );
				}

				$id = basename( dirname( $endpoint ) );
				if ( ! in_array( $this->flows[ $id ], [ 'requires_payment_method', 'requires_confirmation', 'requires_capture', 'requires_action' ], true ) ) {
					throw new RuntimeException( 'The current status is ' . $this->flows[ $id ], 400 );
				}
				$this->flows[ $id ] = 'canceled';
				return $flow( $id );
			}
		);

		return $api;
	}

	/**
	 * Build a gateway that uses api().
	 *
	 * @param class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay> $class_name Gateway.
	 * @param string                                                       $new_status Status of a flow it creates.
	 * @return WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay
	 */
	private function gateway( string $class_name, string $new_status = 'requires_payment_method' ): object {
		$gateway = Mockery::mock( $class_name )->makePartial()->shouldAllowMockingProtectedMethods();
		$gateway->shouldReceive( 'get_api' )->andReturn( $this->api( $new_status ) );
		$gateway->shouldReceive( 'after_payment_complete' );
		$gateway->id = WC_Gateway_Payjp_Card::class === $class_name ? 'payjp_card' : 'payjp_paypay';
		return $gateway;
	}

	/**
	 * Submit the checkout.
	 *
	 * @param class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay> $class_name Gateway.
	 * @param string                                                       $new_status Status of the new flow.
	 * @return array{result: string, redirect?: string}
	 */
	private function pay( string $class_name, string $new_status = 'requires_payment_method' ): array {
		return $this->gateway( $class_name, $new_status )->process_payment( 1 );
	}

	/**
	 * Submit the checkout with a saved card.
	 *
	 * @param string $new_status Status of the charge.
	 * @return array{result: string, redirect?: string}
	 */
	private function pay_with_saved_card( string $new_status ): array {
		$token = new WC_Payment_Token_CC();
		$token->set_token( 'pm_1' );
		$token->set_gateway_id( 'payjp_card' );
		$token->set_user_id( 7 );
		WC_Payment_Tokens::$customer_tokens[3] = $token;
		$_POST['wc-payjp_card-payment-token']  = '3';

		return $this->pay( WC_Gateway_Payjp_Card::class, $new_status );
	}

	/**
	 * Run the scheduled charge of a renewal, which PAY.JP answers with pfw_2.
	 */
	private function renew(): void {
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( 'pm_1' );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_customer_id' )->andReturn( 'cus_1' );
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn( [ $subscription ] );
		Functions\when( 'get_user_meta' )->justReturn( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = [ 'id' => 'pm_1', 'customer_id' => 'cus_1', 'detached_at' => null ];
		Payjp_API::$post_responses['/payment_flows']       = [ 'id' => 'pfw_2', 'amount' => 1000, 'currency' => 'jpy', 'status' => 'succeeded' ];

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->copy() );
	}

	/**
	 * Have the customer choose another gateway, up to the save of the order.
	 *
	 * @param string $method Payment method ID.
	 */
	private function switch_to( string $method ): WC_Order {
		$wc          = Mockery::mock();
		$wc->session = Mockery::mock();
		$wc->session->shouldReceive( 'get' )->with( 'chosen_payment_method' )->andReturn( $method );
		Functions\when( 'WC' )->justReturn( $wc );

		$order = $this->copy();
		$order->set_payment_method( $method );
		Payjp_Loader::correct_payment_method_before_save( $order );
		return $order;
	}

	/**
	 * Open the return URL of the PayPay gateway and give the address it redirects to.
	 */
	private function open_return_url(): string {
		$_GET['payjp-return'] = '1';
		$_GET['order_id']     = '1';
		$_GET['key']          = 'wc_order_key';
		try {
			$this->gateway( WC_Gateway_Payjp_Paypay::class )->handle_return();
		} catch ( ReplacedFlowRedirect $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'handle_return() did not redirect.' );
	}

	/**
	 * Deliver a flow event and give the HTTP status answered.
	 *
	 * @param string $type    Event type.
	 * @param string $flow_id Flow ID.
	 * @param string $status  Flow status in the event.
	 */
	private function webhook( string $type, string $flow_id, string $status = 'succeeded' ): int {
		return $this->deliver( $type, [ 'id' => $flow_id, 'status' => $status, 'amount' => 1000, 'currency' => 'jpy', 'livemode' => false ] );
	}

	/**
	 * Deliver the event of a refund of pfw_1.
	 *
	 * @param string $refund_id Refund ID.
	 * @param int    $amount    Amount.
	 */
	private function refund_webhook( string $refund_id, int $amount ): void {
		$this->deliver( 'payment_refund.completed', [ 'id' => $refund_id, 'payment_flow_id' => 'pfw_1', 'status' => 'succeeded', 'amount' => $amount ] );
	}

	/**
	 * @param string               $type Event type.
	 * @param array<string, mixed> $data Object of the event.
	 */
	private function deliver( string $type, array $data ): int {
		return Payjp_Webhook_Handler::handle_request(
			new WP_REST_Request(
				[ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ],
				[ 'type' => $type, 'data' => $data ]
			)
		)->get_status();
	}
}

/**
 * Ends the request where wp_safe_redirect() is called. Not a RuntimeException, which
 * the code under test catches.
 */
class ReplacedFlowRedirect extends \Exception {}
