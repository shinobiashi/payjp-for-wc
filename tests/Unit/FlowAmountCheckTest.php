<?php
/**
 * Unit tests for issue #74: the amount and currency of a Payment Flow are compared with
 * the order before the flow completes it.
 *
 * The store can change the total while the customer is on the payment screen of PAY.JP.
 * The flow is cancelled then. When the customer pays it after all, the order is put on
 * hold and the store is told. Nothing is refunded.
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
use Payjp_Flow_Amount;
use Payjp_Loader;
use Payjp_Pending_Payment_Monitor;
use Payjp_Replaced_Flow;
use Payjp_Settings;
use Payjp_Subscriptions;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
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
 * Tests for Payjp_Flow_Amount and for every path that completes an order.
 */
class FlowAmountCheckTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const RECEIVED_URL = 'https://example.com/order-received';
	private const PAY_URL      = 'https://example.com/order-pay';
	private const CHECKOUT_URL = 'https://example.com/checkout';
	private const MAIL         = '[Test Store] PAY.JP payment differs from the order total — action required';
	private const VOIDED_MAIL  = '[Test Store] PAY.JP authorization was cancelled for an order in progress — action required';
	private const HELD_META    = '_payjp_amount_mismatch_pfw_1';

	/**
	 * The stored order.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = [
		'status'      => 'pending',
		'method'      => 'payjp_paypay',
		'transaction' => '',
		'total'       => '1000',
		'currency'    => 'JPY',
		'meta'        => [
			'_payjp_payment_flow_id'  => 'pfw_1',
			'_payjp_client_secret'    => 'cs_1',
			'_payjp_payment_method'   => 'paypay',
			'_payjp_flow_livemode'    => '0',
			'_payjp_awaiting_webhook' => '1',
		],
	];

	/**
	 * The flow at PAY.JP.
	 *
	 * @var array<string, mixed>
	 */
	private array $flow = [
		'id'       => 'pfw_1',
		'status'   => 'succeeded',
		'amount'   => 1000,
		'currency' => 'jpy',
		'livemode' => false,
	];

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
	 * Times the card steps of the gateway ran.
	 */
	private int $card_steps = 0;

	/**
	 * Part of a request that PAY.JP answers with an error.
	 */
	private string $fails = '';

	/**
	 * Code of that error: the HTTP status, or 0 for no answer.
	 */
	private int $fails_code = 500;

	/**
	 * Whether PAY.JP answers every request with the error.
	 */
	private bool $fails_all = false;

	/**
	 * Called before update_status() saves, once.
	 *
	 * @var callable(): void|null
	 */
	private $before_status = null;

	/**
	 * Called when a flow is created.
	 *
	 * @var callable(): void|null
	 */
	private $on_post = null;

	/**
	 * Called when PAY.JP is asked to cancel a flow, before it does.
	 *
	 * @var callable(): void|null
	 */
	private $on_cancel = null;

	/**
	 * Called when a flow is read, before PAY.JP answers.
	 *
	 * @var callable(): void|null
	 */
	private $on_get = null;

	/**
	 * Flow that PAY.JP answers a new payment with; $flow when empty.
	 *
	 * @var array<string, mixed>
	 */
	private array $new_flow = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
		JP4WC_Logger::$errors = [];
		OrderUtil::$hpos      = true;

		foreach ( [ '__', 'esc_html', 'esc_html__', 'esc_url', 'wp_specialchars_decode', 'sanitize_text_field', 'wp_unslash', 'wc_get_order_status_name' ] as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}
		foreach ( [ 'clean_post_cache', 'wc_add_notice' ] as $function ) {
			Functions\when( $function )->justReturn();
		}
		foreach ( [ 'is_admin', 'is_user_logged_in', 'as_has_scheduled_action', 'wcs_order_contains_subscription', 'wcs_is_manual_renewal_required' ] as $function ) {
			Functions\when( $function )->justReturn( false );
		}
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'absint' )->alias( static fn( mixed $value ): int => abs( (int) $value ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.com/?payjp-return=1' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'as_schedule_single_action' )->justReturn( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'wc_get_checkout_url' )->justReturn( self::CHECKOUT_URL );
		$gateways = Mockery::mock();
		$gateways->shouldReceive( 'payment_gateways' )->andReturn( [] );
		$woocommerce = Mockery::mock();
		$woocommerce->shouldReceive( 'payment_gateways' )->andReturn( $gateways );
		Functions\when( 'WC' )->justReturn( $woocommerce );
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'webhook_secret'  => 'secret',
				'alert_email'     => 'ops@example.com',
				'test_secret_key' => 'sk_test_xxx',
				'live_secret_key' => 'sk_live_xxx',
				'enabled_methods' => [ 'card', 'paypay' ],
			]
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new FlowAmountRedirect( $url );
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( string $to, string $subject ): bool {
				$this->mails[] = $subject;
				return true;
			}
		);
		Functions\when( 'wc_get_order' )->alias( fn(): WC_Order => $this->copy() );
		Functions\when( 'wc_get_orders' )->alias(
			function ( array $args ): array {
				if ( isset( $args['exclude'] ) ) {
					return [];
				}
				$found = isset( $args['transaction_id'] )
					? $args['transaction_id'] === $this->stored['transaction']
					: ( $this->stored['meta'][ $args['meta_key'] ] ?? null ) === $args['meta_value'];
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
		Payjp_Flow_Amount::set_api_factory( $factory );
	}

	protected function tearDown(): void {
		OrderUtil::reset();
		Payjp_Webhook_Handler::set_api_factory( null );
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Payjp_Replaced_Flow::set_api_factory( null );
		Payjp_Flow_Amount::set_api_factory( null );
		unset( $_GET['payjp-return'], $_GET['order_id'], $_GET['key'], $_POST['wc-payjp_card-payment-token'] );
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Comparing ────────────────────────────────────────────────────────────

	/**
	 * @return array<string, array{array<string, mixed>, array<string, mixed>, bool}>
	 */
	public static function amounts(): array {
		return [
			'same'                       => [ [], [], true ],
			'currency in upper case'     => [ [], [ 'currency' => 'JPY' ], true ],
			'total with decimals'        => [ [ 'total' => '999.6' ], [], true ],
			'too little'                 => [ [ 'total' => '5000' ], [], false ],
			'too much'                   => [ [ 'total' => '999' ], [], false ],
			'order in another currency'  => [ [ 'currency' => 'USD' ], [], false ],
			'flow in another currency'   => [ [], [ 'currency' => 'usd' ], false ],
			'no amount'                  => [ [], [ 'amount' => null ], false ],
			'amount is not an integer'   => [ [], [ 'amount' => '1000' ], false ],
			'no currency'                => [ [], [ 'currency' => null ], false ],
			'currency is not a string'   => [ [], [ 'currency' => true ], false ],
		];
	}

	/**
	 * @param array<string, mixed> $order   Differences of the order.
	 * @param array<string, mixed> $flow    Differences of the flow.
	 * @param bool                 $matches Expected result.
	 */
	#[Test]
	#[DataProvider( 'amounts' )]
	public function the_flow_is_compared_with_the_order( array $order, array $flow, bool $matches ): void {
		$this->stored = $order + $this->stored;

		$this->assertSame( $matches, Payjp_Flow_Amount::matches( $this->copy(), $flow + $this->flow ) );
	}

	// ── The paths that complete an order ─────────────────────────────────────

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function paths(): array {
		return [
			'webhook, paid'          => [ 'webhook', 'succeeded' ],
			'return URL, paid'       => [ 'return', 'succeeded' ],
			'poller, paid'           => [ 'poller', 'succeeded' ],
			'webhook, authorized'    => [ 'webhook', 'requires_capture' ],
			'return URL, authorized' => [ 'return', 'requires_capture' ],
			'poller, authorized'     => [ 'poller', 'requires_capture' ],
		];
	}

	#[Test]
	#[DataProvider( 'paths' )]
	public function a_payment_of_the_order_total_completes_the_order( string $path, string $status ): void {
		$this->report( $path, $status );

		$this->assertSame( 'processing', $this->stored['status'] );
		$this->assertSame( 'pfw_1', $this->stored['transaction'] );
		$this->assertSame( [], $this->mails );
	}

	#[Test]
	#[DataProvider( 'paths' )]
	public function a_payment_of_another_amount_puts_the_order_on_hold( string $path, string $status ): void {
		$this->stored['total'] = '5000';

		$this->report( $path, $status );

		$this->assertHeld( 1 );
		$this->assertArrayNotHasKey( '_payjp_awaiting_webhook', $this->stored['meta'] );
		$this->assertSame( [ 'Order put on hold: the flow has 1,000 JPY, the order 5,000 JPY (flow_id=pfw_1)' ], JP4WC_Logger::$errors );
		$this->assertNotContains( 'POST /payment_refunds', $this->requests );
	}

	#[Test]
	#[DataProvider( 'paths' )]
	public function the_same_payment_is_reported_once( string $path, string $status ): void {
		$this->stored['total'] = '5000';
		$this->report( $path, $status );
		$steps = $this->card_steps;

		$this->stored['meta']['_payjp_awaiting_webhook'] = '1';
		foreach ( [ 'webhook', 'return', 'poller' ] as $again ) {
			$this->report( $again, $status );
		}

		$this->assertArrayNotHasKey( '_payjp_awaiting_webhook', $this->stored['meta'] );

		$this->assertHeld( 1 );
		$this->assertSame( $steps, $this->card_steps, 'The customer can have changed the card since.' );
	}

	/**
	 * The store knows about the payment, and may have set the order back on purpose.
	 */
	#[Test]
	public function an_order_the_store_reopened_is_not_put_on_hold_again(): void {
		$this->stored['total'] = '5000';
		$this->report( 'webhook', 'succeeded' );
		$this->stored['status'] = 'pending';

		$this->report( 'webhook', 'succeeded' );

		$this->assertSame( 'pending', $this->stored['status'] );
		$this->assertSame( [], $this->completed );
		$this->assertCount( 1, $this->mails );
	}

	#[Test]
	public function the_card_steps_run_for_an_order_on_hold(): void {
		$this->stored['total'] = '5000';

		$this->report( 'return', 'succeeded' );

		$this->assertSame( 1, $this->card_steps );
	}

	/**
	 * WooCommerce drops the note of update_status() when the status stays the same.
	 */
	#[Test]
	public function an_order_on_hold_already_gets_the_note_too(): void {
		$this->stored = [ 'status' => 'on-hold', 'total' => '5000' ] + $this->stored;

		$this->report( 'webhook', 'succeeded' );

		$this->assertHeld( 1 );
	}

	/**
	 * Capture, void and refund run only for an order with a PAY.JP payment method (#95).
	 */
	#[Test]
	public function the_payment_method_is_put_back(): void {
		$this->stored = [ 'method' => 'bacs', 'total' => '5000' ] + $this->stored;

		$this->report( 'webhook', 'succeeded' );

		$this->assertSame( 'payjp_paypay', $this->stored['method'] );
	}

	/**
	 * The customer starts over at the moment the order is put on hold: the authorization
	 * is cancelled, and the store must not accept it (#114).
	 */
	#[Test]
	#[DataProvider( 'reporters' )]
	public function an_authorization_cancelled_meanwhile_is_reported( string $path ): void {
		$this->stored['total'] = '5000';
		$this->before_status   = function (): void {
			$this->stored['meta']['_payjp_replaced_flow_id'] = 'pfw_1';
			$this->stored['meta']['_payjp_payment_flow_id']  = 'pfw_2';
			$this->flow['status']                            = 'canceled';
		};

		$this->report( $path, 'requires_capture' );

		$this->assertContains( self::VOIDED_MAIL, $this->mails );
	}

	/**
	 * The store changes the total at that moment: the flow is cancelled, but stays the
	 * flow of the order.
	 */
	#[Test]
	#[DataProvider( 'reporters' )]
	public function an_authorization_cancelled_for_a_new_total_meanwhile_is_reported( string $path ): void {
		$this->stored['total'] = '5000';
		$this->before_status   = function (): void {
			unset( $this->stored['meta']['_payjp_client_secret'] );
			$this->flow['status'] = 'canceled';
		};

		$this->report( $path, 'requires_capture' );

		$this->assertContains( self::VOIDED_MAIL, $this->mails );
	}

	#[Test]
	public function an_authorization_on_hold_that_still_stands_is_not_reported_as_cancelled(): void {
		$this->stored['total'] = '5000';
		unset( $this->stored['meta']['_payjp_client_secret'] );

		$this->report( 'webhook', 'requires_capture' );

		$this->assertHeld( 1 );
	}

	#[Test]
	public function the_note_tells_an_authorization_from_a_payment(): void {
		$this->stored['total'] = '5000';
		$this->report( 'webhook', 'requires_capture' );

		$this->assertStringContainsString( 'The customer authorized 1,000 JPY', implode( '', $this->notes ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function reporters(): array {
		return [
			'webhook'    => [ 'webhook' ],
			'return URL' => [ 'return' ],
			'poller'     => [ 'poller' ],
		];
	}

	#[Test]
	public function a_saved_card_charge_of_another_amount_puts_the_order_on_hold(): void {
		$this->use_saved_card();
		$this->stored['meta'] = [];

		// The store changes the total while PAY.JP charges the card.
		$this->on_post = function (): void {
			$this->stored['total'] = '5000';
		};
		$result        = $this->gateway( WC_Gateway_Payjp_Card::class )->process_payment( 1 );

		$this->assertSame( [ 'result' => 'success', 'redirect' => self::RECEIVED_URL ], $result );
		$this->assertHeld( 1 );
		$this->assertSame( 1, $this->card_steps );
	}

	#[Test]
	public function a_renewal_charge_of_another_amount_puts_the_order_on_hold_and_is_not_repeated(): void {
		$this->use_subscription();
		$this->stored                                = [ 'total' => '5000', 'meta' => [] ] + $this->stored;
		Payjp_API::$post_responses['/payment_flows'] = $this->flow;

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->copy() );

		$this->assertHeld( 1 );
		$this->assertSame( '1', $this->stored['meta']['_payjp_renewal_attempt'], 'The charge is done, so its key is not used again.' );

		$this->notes = [];
		Payjp_Subscriptions::handle_scheduled_payment( 5000.0, $this->copy() );

		$this->assertCount( 1, Payjp_API::$post_calls );
		$this->assertSame( 'on-hold', $this->stored['status'] );
		$this->assertStringContainsString( 'This renewal payment was not processed because the order is on hold', $this->notes[0] );
	}

	// ── Put on hold while PAY.JP is asked for something else ─────────────────

	/**
	 * The customer starts over, and the earlier payment arrives while the new flow is
	 * created. The new flow is cancelled; the payment on hold is left to the store.
	 */
	#[Test]
	#[DataProvider( 'confirmed' )]
	public function a_new_flow_does_not_replace_a_payment_on_hold( string $status ): void {
		$this->stored['total'] = '5000';
		$this->new_flow        = [ 'id' => 'pfw_2', 'client_secret' => 'cs_2', 'status' => 'requires_payment_method', 'amount' => 5000 ] + $this->flow;
		$this->on_post         = function () use ( $status ): void {
			$this->report( 'webhook', $status );
			$this->requests = [];
		};

		$result = $this->gateway( WC_Gateway_Payjp_Paypay::class )->process_payment( 1 );

		$this->assertSame( [ 'result' => 'success', 'redirect' => self::RECEIVED_URL ], $result );
		$this->assertHeld( 1 );
		$this->assertSame( 'pfw_1', $this->stored['meta']['_payjp_payment_flow_id'] );
		$this->assertSame( [ 'POST /payment_flows/pfw_2/cancel' ], $this->requests );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function confirmed(): array {
		return [
			'paid'       => [ 'succeeded' ],
			'authorized' => [ 'requires_capture' ],
		];
	}

	#[Test]
	public function a_saved_card_charge_is_refunded_when_the_order_was_put_on_hold_meanwhile(): void {
		$this->use_saved_card();
		$this->stored['total'] = '5000';
		$this->new_flow        = [ 'id' => 'pfw_2', 'amount' => 5000 ] + $this->flow;
		$this->on_post         = function (): void {
			$this->report( 'webhook', 'succeeded' );
			$this->requests = [];
		};

		$result = $this->gateway( WC_Gateway_Payjp_Card::class )->process_payment( 1 );

		$this->assertSame( self::RECEIVED_URL, $result['redirect'] );
		$this->assertHeld( 1 );
		$this->assertSame( [ 'POST /payment_refunds' ], $this->requests );
	}

	/**
	 * The order gets its new flow in the same moment as it is put on hold.
	 */
	#[Test]
	#[DataProvider( 'confirmed' )]
	public function a_replaced_flow_the_order_is_on_hold_for_is_kept( string $status ): void {
		$this->hold( $status );
		$this->replace_flow();

		Payjp_Replaced_Flow::cancel( $this->copy(), [ 'flow_id' => 'pfw_1', 'livemode' => '0' ] );
		$this->report( 'webhook', $status );

		$this->assertNotContains( 'POST /payment_flows/pfw_1/cancel', $this->requests );
		$this->assertNotContains( 'POST /payment_refunds', $this->requests );
		$this->assertSame( 'on-hold', $this->stored['status'] );
	}

	#[Test]
	public function a_replaced_authorization_cancelled_while_the_order_is_put_on_hold_is_reported(): void {
		$this->stored['total'] = '5000';
		$this->on_cancel       = function (): void {
			$flow_ids = $this->stored['meta'];
			unset( $this->stored['meta']['_payjp_replaced_flow_id'] );
			$this->stored['meta']['_payjp_payment_flow_id'] = 'pfw_1';
			$this->report( 'webhook', 'requires_capture' );
			$this->stored['meta'] = $flow_ids + $this->stored['meta'];
		};
		$this->replace_flow();

		Payjp_Replaced_Flow::cancel( $this->copy(), [ 'flow_id' => 'pfw_1', 'livemode' => '0' ] );

		$this->assertSame( [ self::MAIL, self::VOIDED_MAIL ], $this->mails );
	}

	/**
	 * Once the store has set the order back to pending, a new payment replaces it (#78).
	 */
	#[Test]
	public function a_payment_on_hold_is_refunded_after_the_store_reopened_the_order(): void {
		$this->hold();
		$this->stored['status'] = 'pending';
		$this->replace_flow();

		$this->report( 'webhook', 'succeeded' );

		$this->assertContains( 'POST /payment_refunds', $this->requests );
	}

	/**
	 * The webhook of that payment has come before, so nothing else would give it back.
	 */
	#[Test]
	public function a_payment_that_was_on_hold_is_refunded_when_the_cancellation_gets_no_answer(): void {
		$this->hold();
		$this->stored['status'] = 'pending';
		$this->replace_flow();
		$this->fails      = 'POST /payment_flows/pfw_1/cancel';
		$this->fails_code = 0;

		Payjp_Replaced_Flow::cancel( $this->copy(), [ 'flow_id' => 'pfw_1', 'livemode' => '0' ] );

		$this->assertSame( [ 'POST /payment_flows/pfw_1/cancel', 'GET /payment_flows/pfw_1', 'POST /payment_refunds' ], $this->requests );
		$this->assertContains( '[Test Store] PAY.JP earlier payment refunded automatically', $this->mails );
	}

	#[Test]
	public function the_store_is_told_once_when_a_payment_that_was_on_hold_cannot_be_read(): void {
		$this->hold();
		$this->stored['status'] = 'pending';
		$this->replace_flow();
		$this->mails      = [];
		$this->notes      = [];
		$this->fails_code = 0;
		$this->fails_all  = true;

		Payjp_Replaced_Flow::cancel( $this->copy(), [ 'flow_id' => 'pfw_1', 'livemode' => '0' ] );
		Payjp_Replaced_Flow::cancel( $this->copy(), [ 'flow_id' => 'pfw_1', 'livemode' => '0' ] );

		$this->assertSame( [ '[Test Store] PAY.JP earlier payment could not be refunded — action required' ], $this->mails );
		$this->assertCount( 1, $this->notes );
	}

	/**
	 * Two calls for one renewal with different amounts send different keys. The failure
	 * of the second must not fail the order that holds the first charge.
	 */
	#[Test]
	public function a_failed_renewal_charge_keeps_the_order_on_hold(): void {
		$this->use_subscription();
		$loaded = $this->copy();
		$this->hold();
		$this->notes                                 = [];
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', 402 );

		Payjp_Subscriptions::handle_scheduled_payment( 5000.0, $loaded );

		$this->assertSame( 'on-hold', $this->stored['status'] );
		$this->assertSame( [ 'Card declined.' ], $this->notes );
	}

	#[Test]
	public function a_renewal_charge_is_refunded_when_the_order_was_put_on_hold_meanwhile(): void {
		$this->use_subscription();
		$loaded = $this->copy();
		$this->hold();
		Payjp_API::$post_responses['/payment_flows']   = [ 'id' => 'pfw_2', 'amount' => 5000 ] + $this->flow;
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 're_1' ];

		Payjp_Subscriptions::handle_scheduled_payment( 5000.0, $loaded );

		$this->assertHeld( 1 );
		$this->assertSame( [ 'payment_flow_id' => 'pfw_2' ], array_intersect_key( Payjp_API::$post_calls[1]['body'], [ 'payment_flow_id' => 1 ] ) );
	}

	/**
	 * Two calls for one renewal with the same amount get the same flow.
	 */
	#[Test]
	public function a_renewal_charge_shared_by_two_calls_is_not_refunded(): void {
		$this->use_subscription();
		$loaded = $this->copy();
		$this->hold();
		Payjp_API::$post_responses['/payment_flows'] = $this->flow;

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $loaded );

		$this->assertHeld( 1 );
		$this->assertCount( 1, Payjp_API::$post_calls );
	}

	/**
	 * The order is put on hold while the poller reads the flow, which is cancelled then.
	 */
	#[Test]
	public function a_poll_does_not_fail_an_order_put_on_hold_meanwhile(): void {
		$this->on_get = function (): void {
			$this->hold();
			$this->flow['status'] = 'canceled';
		};

		$this->report( 'poller', 'requires_capture' );

		$this->assertSame( 'on-hold', $this->stored['status'] );
	}

	// ── While the order is on hold ───────────────────────────────────────────

	#[Test]
	public function a_late_failure_does_not_fail_an_order_on_hold_for_its_payment(): void {
		$this->hold();

		$this->deliver( 'payment_flow.payment_failed', [ 'status' => 'requires_payment_method' ] + $this->flow );

		$this->assertSame( 'on-hold', $this->stored['status'] );
	}

	/**
	 * On hold for another reason, such as a bank transfer: as before.
	 */
	#[Test]
	public function a_failure_still_fails_an_order_on_hold_for_another_reason(): void {
		$this->stored['status'] = 'on-hold';

		$this->deliver( 'payment_flow.payment_failed', [ 'status' => 'requires_payment_method' ] + $this->flow );

		$this->assertSame( 'failed', $this->stored['status'] );
	}

	#[Test]
	public function an_order_on_hold_for_its_payment_cannot_be_paid_again(): void {
		$this->hold();

		$result = $this->gateway( WC_Gateway_Payjp_Paypay::class )->process_payment( 1 );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function the_marker_is_not_copied_to_renewals(): void {
		$this->assertSame( [ '_other' => '1' ], Payjp_Replaced_Flow::leave_out_of_copies( [ self::HELD_META => '1', '_other' => '1' ] ) );
	}

	// ── When the total changes ───────────────────────────────────────────────

	/**
	 * After Payjp_Loader::correct_payment_method_before_save(), at the default priority:
	 * it takes the flow off an order that is paid in another way.
	 */
	#[Test]
	public function the_plugin_watches_the_saves_of_orders(): void {
		( new \ReflectionMethod( Payjp_Loader::class, 'register_hooks' ) )->invoke( null );

		$this->assertSame( 20, has_action( 'woocommerce_before_order_object_save', [ Payjp_Flow_Amount::class, 'prepare_cancellation' ] ) );
		$this->assertSame( 10, has_action( 'woocommerce_before_order_object_save', [ Payjp_Loader::class, 'correct_payment_method_before_save' ] ) );
		$this->assertSame( 10, has_action( 'woocommerce_after_order_object_save', [ Payjp_Flow_Amount::class, 'cancel_after_save' ] ) );
	}

	/**
	 * The flow can be the payment of the parent order (#104).
	 */
	#[Test]
	public function a_flow_copied_from_another_order_is_not_cancelled(): void {
		$this->flow['status']                          = 'requires_action';
		$this->stored['meta']['_subscription_renewal'] = '9';
		Functions\when( 'wcs_get_subscriptions_for_order' )->justReturn( [] );
		Functions\when( 'wc_get_orders' )->justReturn( [ 0 ] );

		$this->save_with( [ 'total' => '5000' ] );

		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function a_flow_without_a_secret_key_is_noted(): void {
		$this->stored['meta']['_payjp_flow_livemode'] = '1';
		Functions\when( 'get_option' )->justReturn( [ 'test_mode' => true, 'test_secret_key' => 'sk_test_xxx' ] );
		Payjp_Settings::flush_cache();

		$this->save_with( [ 'total' => '5000' ] );

		$this->assertSame( [], $this->requests );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'could not be cancelled', $this->notes[0] );
	}

	/**
	 * The customer authorizes between the last look at the flow and the cancellation.
	 * The store must neither ship nor expect a new payment.
	 *
	 * @param string $total  Total when the authorization is reported.
	 * @param string $status Status of the order after that.
	 */
	#[Test]
	#[DataProvider( 'authorized_orders' )]
	public function an_authorization_cancelled_for_a_new_total_is_reported( string $total, string $status ): void {
		$this->flow['status'] = 'requires_action';
		$this->on_cancel      = function () use ( $total ): void {
			$this->stored['total'] = $total;
			$this->report( 'webhook', 'requires_capture' );
			$this->stored['total'] = '5000';
			$this->notes           = [];
			$this->mails           = [];
		};

		$this->save_with( [ 'total' => '5000' ] );

		$this->assertSame( $status, $this->stored['status'] );
		$this->assertSame( [ self::VOIDED_MAIL ], $this->mails );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'can no longer be captured', $this->notes[0] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function authorized_orders(): array {
		return [
			'put on hold'                   => [ '5000', 'on-hold' ],
			'moved on with the old total'   => [ '1000', 'processing' ],
		];
	}

	/**
	 * @param class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay> $class_name Gateway.
	 */
	#[Test]
	#[DataProvider( 'gateways' )]
	public function the_closed_payment_page_links_to_the_payment_page_of_the_order( string $class_name ): void {
		unset( $this->stored['meta']['_payjp_client_secret'] );

		ob_start();
		$this->gateway( $class_name )->receipt_page( 1 );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'href="' . self::PAY_URL . '"', $html );
	}

	/**
	 * @return array<string, array{class-string}>
	 */
	public static function gateways(): array {
		return [
			'card'   => [ WC_Gateway_Payjp_Card::class ],
			'PayPay' => [ WC_Gateway_Payjp_Paypay::class ],
		];
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function unfinished_flows(): array {
		return [
			'not started'    => [ 'requires_payment_method' ],
			'to confirm'     => [ 'requires_confirmation' ],
			'on the screen'  => [ 'requires_action' ],
			'in progress'    => [ 'processing' ],
		];
	}

	#[Test]
	#[DataProvider( 'unfinished_flows' )]
	public function a_new_total_cancels_the_flow_after_the_save( string $status ): void {
		$this->flow['status'] = $status;

		$order = $this->copy();
		$order->set_total( '5000' );
		Payjp_Flow_Amount::prepare_cancellation( $order );
		$this->assertSame( [], $this->requests, 'PAY.JP is asked after the save only.' );
		$order->save();
		Payjp_Flow_Amount::cancel_after_save( $order );
		Payjp_Flow_Amount::cancel_after_save( $order );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_flows/pfw_1/cancel' ], $this->requests );
		$this->assertSame( [ 'sk_test_xxx' ], $this->keys );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'was cancelled', $this->notes[0] );
		$this->assertSame( 'pending', $this->stored['status'] );
		$this->assertSame( 'pfw_1', $this->stored['meta']['_payjp_payment_flow_id'], 'A late payment must still find the order.' );
		$this->assertArrayNotHasKey( '_payjp_client_secret', $this->stored['meta'] );
		$this->assertArrayNotHasKey( '_payjp_awaiting_webhook', $this->stored['meta'] );
		$this->assertArrayNotHasKey( '_payjp_replaced_flow_id', $this->stored['meta'], 'A replaced flow would be refunded when it succeeds.' );
	}

	#[Test]
	public function the_flow_is_cancelled_with_the_key_of_its_mode(): void {
		$this->flow['status']                         = 'requires_action';
		$this->stored['meta']['_payjp_flow_livemode'] = '1';

		$this->save_with( [ 'total' => '5000' ] );

		$this->assertSame( [ 'sk_live_xxx' ], $this->keys );
	}

	#[Test]
	public function a_second_change_asks_nothing(): void {
		$this->flow['status'] = 'requires_action';
		$this->save_with( [ 'total' => '5000' ] );
		$this->requests = [];

		$this->save_with( [ 'total' => '6000' ] );

		$this->assertSame( [], $this->requests );
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>}>
	 */
	public static function changes_that_keep_the_flow(): array {
		return [
			'nothing'                       => [ [], [], [] ],
			'same total in yen'             => [ [], [], [ 'total' => '1000.4' ] ],
			'no flow'                       => [ [], [ '_payjp_payment_flow_id' => '' ], [ 'total' => '5000' ] ],
			'no payment page'               => [ [], [ '_payjp_client_secret' => '' ], [ 'total' => '5000' ] ],
			'paid with the flow'            => [ [ 'status' => 'processing', 'transaction' => 'pfw_1' ], [], [ 'total' => '5000' ] ],
			'on hold for its payment'       => [ [ 'status' => 'on-hold', 'transaction' => 'pfw_1' ], [ self::HELD_META => '1' ], [ 'total' => '5000' ] ],
			'cancelled'                     => [ [ 'status' => 'cancelled' ], [], [ 'total' => '5000' ] ],
		];
	}

	/**
	 * @param array<string, mixed> $stored Differences of the order.
	 * @param array<string, mixed> $meta   Differences of its meta.
	 * @param array<string, mixed> $change What is saved.
	 */
	#[Test]
	#[DataProvider( 'changes_that_keep_the_flow' )]
	public function other_saves_send_nothing( array $stored, array $meta, array $change ): void {
		$this->stored         = $stored + $this->stored;
		$this->stored['meta'] = $meta + $this->stored['meta'];
		$before               = $this->stored['meta'];

		$this->save_with( $change );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->notes );
		$this->assertSame( $before, $this->stored['meta'] );
	}

	#[Test]
	public function another_currency_cancels_the_flow_too(): void {
		$this->flow['status'] = 'requires_action';

		$this->save_with( [ 'currency' => 'USD' ] );

		$this->assertContains( 'POST /payment_flows/pfw_1/cancel', $this->requests );
	}

	/**
	 * The customer has finished: the report of the payment puts the order on hold.
	 */
	#[Test]
	#[DataProvider( 'finished_flows' )]
	public function a_finished_flow_is_not_cancelled( string $status ): void {
		$this->flow['status'] = $status;

		$this->save_with( [ 'total' => '5000' ] );

		$this->assertSame( [ 'GET /payment_flows/pfw_1' ], $this->requests );
		$this->assertSame( [], $this->notes );
	}

	/**
	 * Otherwise the poll fails the order the store has just changed.
	 */
	#[Test]
	#[DataProvider( 'finished_flows' )]
	public function only_a_flow_that_took_no_payment_stops_the_polling( string $status ): void {
		$this->flow['status']                            = $status;
		$this->stored['meta']['_payjp_awaiting_webhook'] = '1';

		$this->save_with( [ 'total' => '5000' ] );

		$this->assertSame(
			in_array( $status, [ 'succeeded', 'requires_capture' ], true ),
			isset( $this->stored['meta']['_payjp_awaiting_webhook'] )
		);
	}

	/**
	 * PAY.JP cancelled the flow, but its answer was lost.
	 */
	#[Test]
	public function a_poll_does_not_fail_an_order_whose_total_changed(): void {
		$this->flow['status']                            = 'requires_action';
		$this->stored['meta']['_payjp_awaiting_webhook'] = '1';
		$this->fails                                     = 'POST';
		$this->fails_code                                = 0;
		$this->save_with( [ 'total' => '5000' ] );
		$this->assertArrayHasKey( '_payjp_awaiting_webhook', $this->stored['meta'] );

		$this->report( 'poller', 'canceled' );

		$this->assertSame( 'pending', $this->stored['status'] );
		$this->assertArrayNotHasKey( '_payjp_awaiting_webhook', $this->stored['meta'] );
	}

	#[Test]
	public function a_poll_still_fails_an_order_whose_payment_failed(): void {
		$this->report( 'poller', 'payment_failed' );

		$this->assertSame( 'failed', $this->stored['status'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function finished_flows(): array {
		return [
			'paid'       => [ 'succeeded' ],
			'authorized' => [ 'requires_capture' ],
			'cancelled'  => [ 'canceled' ],
			'failed'     => [ 'payment_failed' ],
		];
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function failing_requests(): array {
		return [
			'reading the flow' => [ 'GET' ],
			'cancelling it'    => [ 'POST' ],
		];
	}

	#[Test]
	#[DataProvider( 'failing_requests' )]
	public function a_flow_that_could_not_be_cancelled_is_noted_and_caught_later( string $fails ): void {
		$this->flow['status'] = 'requires_action';
		$this->fails          = $fails;

		$this->save_with( [ 'total' => '5000' ] );

		$this->assertSame( '5000', $this->stored['total'] );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'could not be cancelled', $this->notes[0] );

		$this->fails = '';
		$this->notes = [];
		$this->report( 'webhook', 'succeeded' );

		$this->assertHeld( 1 );
		$this->assertNotContains( 'POST /payment_refunds', $this->requests );
	}

	/**
	 * The cart can be empty or differ from the order by then.
	 */
	#[Test]
	public function returning_with_a_cancelled_flow_leads_to_the_payment_page_of_the_order(): void {
		$this->assertSame( self::PAY_URL, $this->report( 'return', 'canceled' ) );
		$this->assertSame( self::CHECKOUT_URL, $this->report( 'return', 'requires_payment_method' ) );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Check that the order is on hold for pfw_1 and that the store was told.
	 *
	 * @param int $times Times the store was told.
	 */
	private function assertHeld( int $times ): void {
		$this->assertSame( 'on-hold', $this->stored['status'] );
		$this->assertSame( 'pfw_1', $this->stored['transaction'] );
		$this->assertSame( '1', $this->stored['meta'][ self::HELD_META ] );
		$this->assertSame( [], $this->completed );
		$this->assertSame( array_fill( 0, $times, self::MAIL ), $this->mails );
		$notes = array_filter( $this->notes, static fn( string $note ): bool => str_contains( $note, 'PAY.JP: %1$s' ) || str_contains( $note, '1,000 JPY' ) );
		$this->assertCount( $times, $notes );
		$this->assertStringContainsString( '5,000 JPY', implode( '', $notes ) );
	}

	/**
	 * Put the order on hold for its payment, and forget what was sent for it.
	 *
	 * @param string $status Flow status.
	 */
	private function hold( string $status = 'succeeded' ): void {
		$this->stored['total'] = '5000';
		$this->report( 'webhook', $status );
		$this->assertHeld( 1 );
		$this->requests = [];
	}

	/**
	 * Give the order another flow in place of pfw_1.
	 */
	private function replace_flow(): void {
		$this->stored['meta']['_payjp_replaced_flow_id'] = 'pfw_1';
		$this->stored['meta']['_payjp_payment_flow_id']  = 'pfw_2';
	}

	/**
	 * Let the customer pay with a saved card.
	 */
	private function use_saved_card(): void {
		$token = new WC_Payment_Token_CC();
		$token->set_token( 'pm_1' );
		$token->set_gateway_id( 'payjp_card' );
		$token->set_user_id( 7 );
		WC_Payment_Tokens::$customer_tokens[3] = $token;
		$_POST['wc-payjp_card-payment-token']  = '3';
		$this->stored['method']                = 'payjp_card';
	}

	/**
	 * Make the order a renewal of a subscription with a card.
	 */
	private function use_subscription(): void {
		$this->stored['method'] = 'payjp_card';
		$subscription           = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( 'pm_1' );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_customer_id' )->andReturn( 'cus_1' );
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn( [ $subscription ] );
		Functions\when( 'get_user_meta' )->justReturn( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = [ 'id' => 'pm_1', 'customer_id' => 'cus_1', 'detached_at' => null ];
	}

	/**
	 * Save the order as WooCommerce does, with its hooks.
	 *
	 * @param array<string, mixed> $change Changed values.
	 */
	private function save_with( array $change ): void {
		$order = $this->copy();
		if ( isset( $change['total'] ) ) {
			$order->set_total( $change['total'] );
		}
		if ( isset( $change['currency'] ) ) {
			$order->set_currency( $change['currency'] );
		}
		Payjp_Flow_Amount::prepare_cancellation( $order );
		$order->save();
		Payjp_Flow_Amount::cancel_after_save( $order );
	}

	/**
	 * Let a path find the flow in a status.
	 *
	 * @param string $path   webhook, return or poller.
	 * @param string $status Flow status.
	 * @return string Address the customer is sent to, for the return URL.
	 */
	private function report( string $path, string $status ): string {
		$this->flow['status'] = $status;
		if ( 'webhook' === $path ) {
			$this->deliver( 'succeeded' === $status ? 'payment_flow.succeeded' : 'payment_flow.amount_capturable_updated', $this->flow );
			return '';
		}
		if ( 'poller' === $path ) {
			Payjp_Pending_Payment_Monitor::poll_flow( 1 );
			return '';
		}

		$_GET['payjp-return'] = '1';
		$_GET['order_id']     = '1';
		$_GET['key']          = 'wc_order_key';
		try {
			$this->gateway( WC_Gateway_Payjp_Paypay::class )->handle_return();
		} catch ( FlowAmountRedirect $redirect ) {
			return $redirect->getMessage();
		}
		$this->fail( 'handle_return() did not redirect.' );
	}

	/**
	 * @param string               $type Event type.
	 * @param array<string, mixed> $data Object of the event.
	 */
	private function deliver( string $type, array $data ): void {
		$response = Payjp_Webhook_Handler::handle_request(
			new WP_REST_Request(
				[ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ],
				[ 'type' => $type, 'data' => $data ]
			)
		);
		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Build a gateway that uses api().
	 *
	 * @param class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay> $class_name Gateway.
	 * @return WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay
	 */
	private function gateway( string $class_name ): object {
		$gateway = Mockery::mock( $class_name )->makePartial()->shouldAllowMockingProtectedMethods();
		$gateway->shouldReceive( 'get_api' )->andReturn( $this->api() );
		$gateway->shouldReceive( 'after_payment_complete' )->andReturnUsing( function (): void { ++$this->card_steps; } );
		$gateway->id = WC_Gateway_Payjp_Card::class === $class_name ? 'payjp_card' : 'payjp_paypay';
		return $gateway;
	}

	/**
	 * Build the API client that records the requests and answers with $this->flow.
	 *
	 * @return Payjp_API&\Mockery\MockInterface
	 */
	private function api(): Payjp_API {
		$send = function ( string $request ): void {
			$this->requests[] = $request;
			if ( $this->fails_all || ( '' !== $this->fails && str_starts_with( $request, $this->fails ) ) ) {
				throw new RuntimeException( 'PAY.JP API error.', $this->fails_code );
			}
		};

		$api = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->andReturnUsing(
			function ( string $endpoint ) use ( $send ): array {
				$send( 'GET ' . $endpoint );
				if ( null !== $this->on_get ) {
					$on_get       = $this->on_get;
					$this->on_get = null;
					$on_get();
				}
				return $this->flow;
			}
		);
		$api->shouldReceive( 'post' )->andReturnUsing(
			function ( string $endpoint ) use ( $send ): array {
				$send( 'POST ' . $endpoint );
				if ( '/payment_flows' === $endpoint && null !== $this->on_post ) {
					( $this->on_post )();
				}
				if ( str_ends_with( $endpoint, '/cancel' ) && null !== $this->on_cancel ) {
					$on_cancel       = $this->on_cancel;
					$this->on_cancel = null;
					$on_cancel();
				}
				return '/payment_flows' === $endpoint && [] !== $this->new_flow ? $this->new_flow : $this->flow;
			}
		);
		return $api;
	}

	/**
	 * Read a copy of the stored order. Changes are stored with save(), as WooCommerce does.
	 *
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function copy(): WC_Order {
		$base    = $this->stored;
		$data    = $this->stored;
		$changes = [];
		$edits   = [];
		$set     = static function ( string $key, mixed $value ) use ( &$data, &$changes ): void {
			$data[ $key ]    = $value;
			$changes[ $key ] = $value;
		};
		$edit    = static function ( string $key, mixed $value ) use ( &$data, &$edits ): void {
			$edits[ $key ] = $value;
			if ( null === $value ) {
				unset( $data['meta'][ $key ] );
			} else {
				$data['meta'][ $key ] = $value;
			}
		};
		$save    = function () use ( &$changes, &$edits ): void {
			$this->stored = $changes + $this->stored;
			foreach ( $edits as $key => $value ) {
				if ( null === $value ) {
					unset( $this->stored['meta'][ $key ] );
				} else {
					$this->stored['meta'][ $key ] = (string) $value;
				}
			}
			$changes = [];
			$edits   = [];
		};
		$get     = static function ( string $key ) use ( &$data ): callable {
			return static function () use ( &$data, $key ): string { return $data[ $key ]; };
		};

		$order = Mockery::mock( WC_Order::class );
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
		$order->shouldReceive( 'get_customer_id' )->andReturn( 7 );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/100' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( self::RECEIVED_URL );
		$order->shouldReceive( 'get_checkout_payment_url' )->andReturn( self::PAY_URL );
		$order->shouldReceive( 'needs_payment' )->andReturn( true );
		$order->shouldReceive( 'read_meta_data', 'set_payment_method_title' );
		$order->shouldReceive( 'get_base_data' )->andReturn( $base );
		$order->shouldReceive( 'get_total' )->andReturnUsing( $get( 'total' ) );
		$order->shouldReceive( 'get_currency' )->andReturnUsing( $get( 'currency' ) );
		$order->shouldReceive( 'get_payment_method' )->andReturnUsing( $get( 'method' ) );
		$order->shouldReceive( 'get_status' )->andReturnUsing( $get( 'status' ) );
		$order->shouldReceive( 'get_transaction_id' )->andReturnUsing( $get( 'transaction' ) );
		$order->shouldReceive( 'get_date_paid' )->andReturnUsing( static function () use ( &$data ): ?\DateTimeImmutable { return 'processing' === $data['status'] ? new \DateTimeImmutable() : null; } );
		$order->shouldReceive( 'is_paid' )->andReturnUsing( static function () use ( &$data ): bool { return in_array( $data['status'], [ 'processing', 'completed' ], true ); } );
		$order->shouldReceive( 'has_status' )->andReturnUsing( static function ( string|array $statuses ) use ( &$data ): bool { return in_array( $data['status'], (array) $statuses, true ); } );
		$order->shouldReceive( 'set_total' )->andReturnUsing( static fn( string $total ) => $set( 'total', $total ) );
		$order->shouldReceive( 'set_currency' )->andReturnUsing( static fn( string $currency ) => $set( 'currency', $currency ) );
		$order->shouldReceive( 'set_payment_method' )->andReturnUsing( static fn( string $method ) => $set( 'method', $method ) );
		$order->shouldReceive( 'set_transaction_id' )->andReturnUsing( static fn( string $id ) => $set( 'transaction', $id ) );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( static function ( string $key ) use ( &$data ): mixed { return $data['meta'][ $key ] ?? ''; } );
		$order->shouldReceive( 'get_meta_data' )->andReturnUsing(
			static function () use ( &$data ): array {
				return array_map( static fn( string $key, mixed $value ): object => (object) [ 'key' => $key, 'value' => $value ], array_keys( $data['meta'] ), $data['meta'] );
			}
		);
		$order->shouldReceive( 'update_meta_data', 'add_meta_data' )->andReturnUsing( static fn( string $key, mixed $value ) => $edit( $key, $value ) );
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing( static fn( string $key ) => $edit( $key, null ) );
		$order->shouldReceive( 'save' )->andReturnUsing( $save );
		$order->shouldReceive( 'add_order_note' )->andReturnUsing( function ( string $note ): void { $this->notes[] = $note; } );
		$order->shouldReceive( 'update_status' )->andReturnUsing(
			function ( string $status ) use ( $set, $save ): void {
				if ( null !== $this->before_status ) {
					$before              = $this->before_status;
					$this->before_status = null;
					$before();
				}
				$set( 'status', $status );
				$save();
			}
		);
		$order->shouldReceive( 'payment_complete' )->andReturnUsing(
			function ( string $flow_id ) use ( $set, $save ): void {
				$this->completed[] = $flow_id;
				$set( 'status', 'processing' );
				$set( 'transaction', $flow_id );
				$save();
			}
		);

		return $order;
	}
}

/**
 * Ends the request where wp_safe_redirect() is called. Not a RuntimeException, which
 * the code under test catches.
 */
class FlowAmountRedirect extends \Exception {}
