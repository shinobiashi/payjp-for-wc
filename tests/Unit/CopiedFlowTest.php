<?php
/**
 * Unit tests for issue #104: a renewal order with a copy of the parent order's flow ID.
 *
 * Until 1.0.5, WooCommerce Subscriptions could copy _payjp_payment_flow_id from an order
 * to its subscription, and from there to each renewal order. Nothing done with such a
 * renewal may reach the payment of the parent order, and an event for that payment may
 * not move the renewal.
 *
 * There are three stored objects: the parent order (1), its subscription (2) and the
 * renewal order (3). The renewal has the flow ID pfw_1 of the parent. Some tests add a
 * second renewal order (4).
 *
 * The parent can itself be made by resubscribing. Its own payment is then still its own,
 * also when a renewal was completed with it (issue #107).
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
use Payjp_Pending_Payment_Monitor;
use Payjp_Replaced_Flow;
use Payjp_Settings;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp_Card;
use WC_Gateway_Payjp_Paypay;
use WC_Order;
use WC_Subscription;
use WP_Error;
use WP_REST_Request;

/**
 * Tests for the flow ID that WooCommerce Subscriptions copied to a renewal order.
 */
class CopiedFlowTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const PARENT       = 1;
	private const SUBSCRIPTION = 2;
	private const RENEWAL      = 3;
	private const RENEWAL_2    = 4;

	/**
	 * Stored orders and the subscription, by ID.
	 *
	 * @var array<int, array{status: string, method: string, transaction: string, paid: bool, meta: array<string, string>}>
	 */
	private array $stored;

	/**
	 * Whether WooCommerce Subscriptions still finds the subscription of the renewal.
	 */
	private bool $has_subscription = true;

	/**
	 * Requests sent to PAY.JP.
	 *
	 * @var string[]
	 */
	private array $requests = [];

	/**
	 * Status PAY.JP has for each flow.
	 *
	 * @var array<string, string>
	 */
	private array $flows = [];

	/**
	 * Order notes, by order ID.
	 *
	 * @var array<int, string[]>
	 */
	private array $notes = [];

	/**
	 * Subjects of the emails sent.
	 *
	 * @var string[]
	 */
	private array $mails = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Payjp_Settings::flush_cache();
		JP4WC_Logger::$errors = [];

		$flow_meta    = [
			'_payjp_payment_flow_id' => 'pfw_1',
			'_payjp_client_secret'   => 'cs_1',
			'_payjp_payment_method'  => 'card',
			'_payjp_capture_method'  => 'automatic',
			'_payjp_flow_livemode'   => '0',
		];
		$order        = [
			'status'      => 'pending',
			'method'      => 'payjp_card',
			'transaction' => '',
			'paid'        => false,
			'meta'        => $flow_meta,
		];
		$this->stored = [
			self::PARENT       => [ 'status' => 'processing', 'transaction' => 'pfw_1', 'paid' => true ] + $order,
			self::SUBSCRIPTION => [ 'status' => 'active' ] + $order,
			self::RENEWAL      => [ 'meta' => $flow_meta + [ '_subscription_renewal' => '2' ] ] + $order,
		];
		$this->flows  = [ 'pfw_1' => 'succeeded', 'pfw_2' => 'succeeded' ];

		foreach ( [ '__', 'esc_html', 'esc_html__', 'esc_url', 'wp_specialchars_decode', 'sanitize_text_field', 'wp_unslash' ] as $function ) {
			Functions\when( $function )->returnArg( 1 );
		}
		Functions\when( 'esc_html_e' )->alias( static function ( string $text ): void { echo $text; } );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'absint' )->alias( static fn( mixed $value ): int => abs( (int) $value ) );
		Functions\when( 'is_wp_error' )->alias( static fn( mixed $value ): bool => $value instanceof WP_Error );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'as_has_scheduled_action' )->justReturn( false );
		Functions\when( 'as_schedule_single_action' )->justReturn( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Store' );
		Functions\when( 'is_email' )->justReturn( true );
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
		Functions\when( 'wc_add_notice' )->justReturn();
		Functions\when( 'wc_get_checkout_url' )->justReturn( 'https://example.com/checkout' );
		Functions\when( 'wc_get_order_status_name' )->returnArg( 1 );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ): void {
				throw new CopiedFlowRedirect( $url );
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( string $to, string $subject ): bool {
				$this->mails[] = $subject;
				return true;
			}
		);
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( false );
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( false );
		Functions\when( 'wcs_get_subscriptions_for_order' )->alias(
			function ( WC_Order $order, array $args ): array {
				$this->assertSame( [ 'order_type' => [ 'renewal', 'resubscribe' ] ], $args );
				return $this->has_subscription && $order->get_id() >= self::RENEWAL ? [ 2 => $this->order( self::SUBSCRIPTION ) ] : [];
			}
		);
		Functions\when( 'wc_get_order' )->alias( fn( int $id ): WC_Order => $this->order( $id ) );
		Functions\when( 'wc_get_orders' )->alias( fn( array $args ): array => $this->query( $args ) );

		$factory = fn(): Payjp_API => $this->api();
		Payjp_Webhook_Handler::set_api_factory( $factory );
		Payjp_Pending_Payment_Monitor::set_api_factory( $factory );
		Payjp_Replaced_Flow::set_api_factory( $factory );
	}

	protected function tearDown(): void {
		Payjp_Webhook_Handler::set_api_factory( null );
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Payjp_Replaced_Flow::set_api_factory( null );
		unset( $_GET['payjp-return'], $_GET['order_id'], $_GET['key'] );
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Nothing done with the renewal reaches the parent's payment ───────────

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
	public function cancelling_the_renewal_sends_nothing( string $gateway ): void {
		$this->gateway( $gateway )->cancel_order( self::RENEWAL );

		$this->assertSame( [], $this->requests );
		$this->assertSame( [], $this->notes );
	}

	/**
	 * The parent has its new flow only, so nothing but the subscription tells.
	 */
	#[Test]
	public function cancelling_the_renewal_sends_nothing_when_the_parent_moved_on(): void {
		$this->move_parent_to_another_flow();

		$this->gateway()->cancel_order( self::RENEWAL );

		$this->assertSame( [], $this->requests );
	}

	/**
	 * The lookup by transaction ID leaves out orders in the trash.
	 */
	#[Test]
	public function cancelling_the_renewal_sends_nothing_when_the_parent_is_in_the_trash(): void {
		$this->stored[ self::PARENT ]['status'] = 'trash';

		$this->gateway()->cancel_order( self::RENEWAL );

		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function cancelling_the_renewal_sends_nothing_when_the_subscription_is_gone(): void {
		$this->has_subscription = false;

		$this->gateway()->cancel_order( self::RENEWAL );

		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function an_order_made_by_resubscribing_is_treated_the_same(): void {
		unset( $this->stored[ self::RENEWAL ]['meta']['_subscription_renewal'] );
		$this->stored[ self::RENEWAL ]['meta']['_subscription_resubscribe'] = '2';

		$this->gateway()->cancel_order( self::RENEWAL );

		$this->assertSame( [], $this->requests );
	}

	#[Test]
	#[DataProvider( 'gateways' )]
	public function refunding_the_renewal_sends_nothing( string $gateway ): void {
		$this->stored[ self::RENEWAL ]['status'] = 'processing';

		$result = $this->gateway( $gateway )->process_refund( self::RENEWAL, 1000 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'no_flow_id', $result->get_error_code() );
		$this->assertSame( [], $this->requests );
	}

	#[Test]
	#[DataProvider( 'gateways' )]
	public function completing_the_renewal_does_not_capture_the_parents_authorization( string $gateway ): void {
		$this->flows['pfw_1'] = 'requires_capture';
		$this->stored[ self::RENEWAL ]['meta']['_payjp_capture_method'] = 'manual';

		$this->gateway( $gateway )->capture_payment( self::RENEWAL );

		$this->assertSame( [], $this->requests );
	}

	/**
	 * The customer knows the key of an unpaid renewal from its payment link.
	 */
	#[Test]
	#[TestWith( [ self::RENEWAL ] )]
	#[TestWith( [ self::SUBSCRIPTION ] )]
	public function the_return_url_does_not_complete_the_renewal( int $id ): void {
		// WooCommerce Subscriptions passes a payment of the subscription on to the renewal.
		$this->stored[ self::SUBSCRIPTION ]['status'] = 'on-hold';

		$this->open_return_url( $id );

		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertSame( 'on-hold', $this->stored[ self::SUBSCRIPTION ]['status'] );
		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function the_poller_does_not_complete_the_renewal(): void {
		Payjp_Pending_Payment_Monitor::poll_flow( self::RENEWAL );

		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertSame( [], $this->requests );
	}

	#[Test]
	#[DataProvider( 'gateways' )]
	public function the_payment_page_does_not_offer_the_parents_flow( string $gateway ): void {
		ob_start();
		$this->gateway( $gateway )->receipt_page( self::RENEWAL );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Payment session expired.', $html );
		$this->assertStringNotContainsString( 'pay-button', $html );
	}

	#[Test]
	#[DataProvider( 'gateways' )]
	public function the_payment_page_loads_the_widget_only_for_a_flow_of_the_order( string $gateway ): void {
		$secrets = [];
		Functions\when( 'is_checkout' )->justReturn( true );
		Functions\when( 'is_wc_endpoint_url' )->justReturn( true );
		Functions\when( 'get_query_var' )->justReturn( self::RENEWAL );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.com/?payjp-return=1' );
		Functions\when( 'wp_enqueue_style' )->justReturn();
		Functions\when( 'wp_enqueue_script' )->justReturn();
		Functions\when( 'wp_localize_script' )->alias(
			static function ( string $handle, string $name, array $data ) use ( &$secrets ): void {
				$secrets[] = $data['clientSecret'];
			}
		);
		$_GET['key'] = 'wc_order_key';
		$gateway     = $this->gateway( $gateway );
		$gateway->shouldReceive( 'is_available' )->andReturn( true );

		$gateway->payment_scripts();
		$this->assertSame( [], $secrets );

		$this->give_renewal_its_own_flow( 'requires_payment_method' );
		$gateway->payment_scripts();
		$this->assertSame( [ 'cs_1' ], $secrets );
	}

	/**
	 * A renewal charge that replaces the copied ID must not record the parent's flow
	 * as replaced: it would be cancelled or refunded.
	 */
	#[Test]
	public function a_new_flow_does_not_replace_the_copied_one_when_the_parent_moved_on(): void {
		$this->move_parent_to_another_flow();

		$this->assertNull( Payjp_Replaced_Flow::record( $this->order( self::RENEWAL ), 'pfw_3' ) );
		$this->assertArrayNotHasKey( Payjp_Replaced_Flow::META_KEY, $this->stored[ self::RENEWAL ]['meta'] );
	}

	// ── Events for the parent's flow do not move the renewal ─────────────────

	/**
	 * Money arrived for a flow that no order uses now, so the store has to hear of it.
	 * It is not refunded: the parent may have been paid with it earlier.
	 */
	#[Test]
	public function a_late_success_of_the_parents_earlier_flow_is_reported_on_the_parent_once(): void {
		$this->move_parent_to_another_flow();

		$this->webhook( 'payment_flow.succeeded', 'succeeded' );
		$this->webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertSame( 'processing', $this->stored[ self::PARENT ]['status'] );
		$this->assertSame( 'pfw_2', $this->stored[ self::PARENT ]['transaction'] );
		$this->assertSame( [ self::PARENT ], array_keys( $this->notes ) );
		$this->assertCount( 1, $this->notes[ self::PARENT ] );
		$this->assertStringContainsString( 'NOT reflected on this order', $this->notes[ self::PARENT ][0] );
		$this->assertStringContainsString( 'already marked as paid without it', $this->notes[ self::PARENT ][0] );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( [], $this->requests );
	}

	#[Test]
	public function a_success_already_applied_to_a_parent_in_the_trash_is_not_reported(): void {
		$this->stored[ self::PARENT ]['status'] = 'trash';

		$this->webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->mails );
	}

	#[Test]
	public function a_payment_for_an_unpaid_parent_in_the_trash_is_reported(): void {
		$this->stored[ self::PARENT ] = [ 'status' => 'trash', 'transaction' => '', 'paid' => false ] + $this->stored[ self::PARENT ];

		$this->webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertCount( 1, $this->notes[ self::PARENT ] );
		$this->assertCount( 1, $this->mails );
	}

	#[Test]
	public function a_late_success_is_logged_when_there_is_no_parent_to_report_it_on(): void {
		$this->move_parent_to_another_flow();
		$this->stored[ self::PARENT ]['status'] = 'deleted';

		$this->webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertSame( [], $this->notes );
		$this->assertCount( 1, JP4WC_Logger::$errors );
	}

	#[Test]
	#[TestWith( [ 'payment_flow.payment_failed', 'payment_failed' ] )]
	#[TestWith( [ 'payment_flow.amount_capturable_updated', 'requires_capture' ] )]
	public function other_events_of_the_parents_earlier_flow_leave_the_renewal( string $type, string $status ): void {
		$this->move_parent_to_another_flow();
		$this->flows['pfw_1'] = $status;

		$this->webhook( $type, $status );

		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertSame( [], $this->notes );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * The renewal is newer, so a lookup that stops at the first order never sees the parent.
	 */
	#[Test]
	public function a_success_finds_the_unpaid_parent_behind_the_copy(): void {
		$this->stored[ self::PARENT ] = [ 'status' => 'pending', 'transaction' => '', 'paid' => false ] + $this->stored[ self::PARENT ];

		$this->webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( 'processing', $this->stored[ self::PARENT ]['status'] );
		$this->assertSame( 'pfw_1', $this->stored[ self::PARENT ]['transaction'] );
		$this->assertSame( 'pending', $this->stored[ self::RENEWAL ]['status'] );
	}

	/**
	 * Up to 1.0.5 the return URL completed a renewal with the payment of the parent,
	 * so both have the flow as their transaction ID.
	 *
	 * @param bool $resubscribed Whether the parent was itself made by resubscribing (#107).
	 */
	#[Test]
	#[TestWith( [ false ] )]
	#[TestWith( [ true ] )]
	public function a_refund_is_recorded_on_the_order_the_payment_was_for( bool $resubscribed ): void {
		$this->complete_renewal_with_the_copied_flow();
		if ( $resubscribed ) {
			$this->make_parent_by_resubscribing();
		}

		$this->deliver(
			'payment_refund.completed',
			[ 'id' => 'pyr_9', 'payment_flow_id' => 'pfw_1', 'status' => 'succeeded', 'livemode' => false, 'amount' => 1000 ]
		);

		$this->assertSame( [ self::PARENT ], array_keys( $this->notes ) );
		$this->assertSame( '1', $this->stored[ self::PARENT ]['meta']['_payjp_refund_processed_pyr_9'] );
	}

	// ── A flow of the order's own is handled as before ───────────────────────

	#[Test]
	public function cancelling_a_renewal_cancels_its_own_open_flow(): void {
		$this->give_renewal_its_own_flow( 'requires_payment_method' );

		$this->gateway()->cancel_order( self::RENEWAL );

		$this->assertSame( [ 'GET /payment_flows/pfw_3', 'POST /payment_flows/pfw_3/cancel' ], $this->requests );
	}

	#[Test]
	public function cancelling_a_renewal_refunds_its_own_succeeded_flow(): void {
		$this->give_renewal_its_own_flow( 'succeeded' );

		$this->gateway()->cancel_order( self::RENEWAL );

		$this->assertSame( [ 'GET /payment_flows/pfw_3', 'POST /payment_refunds pfw_3' ], $this->requests );
	}

	#[Test]
	public function a_success_completes_a_renewal_with_its_own_flow(): void {
		$this->give_renewal_its_own_flow( 'succeeded' );

		$this->webhook( 'payment_flow.succeeded', 'succeeded', 'pfw_3' );

		$this->assertSame( 'processing', $this->stored[ self::RENEWAL ]['status'] );
		$this->assertSame( 'pfw_3', $this->stored[ self::RENEWAL ]['transaction'] );
	}

	/**
	 * The subscription has the same ID as the parent, too.
	 */
	#[Test]
	public function cancelling_the_parent_refunds_its_flow(): void {
		$this->gateway()->cancel_order( self::PARENT );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_refunds pfw_1' ], $this->requests );
	}

	/**
	 * Up to 1.0.5 the parent's earlier flow could complete the renewal. That payment
	 * is on the renewal, so it is refunded from there.
	 */
	#[Test]
	public function a_renewal_completed_by_the_copied_flow_can_be_refunded(): void {
		$this->move_parent_to_another_flow();
		$this->complete_renewal_with_the_copied_flow();

		$this->assertTrue( $this->gateway()->process_refund( self::RENEWAL, 1000 ) );
		$this->assertSame( [ 'POST /payment_refunds pfw_1' ], $this->requests );
	}

	/**
	 * Up to 1.0.5 the return URL completed a renewal with the payment of the parent.
	 */
	#[Test]
	public function a_renewal_completed_by_the_payment_of_the_parent_does_not_refund_it(): void {
		$this->complete_renewal_with_the_copied_flow();

		$this->gateway()->cancel_order( self::RENEWAL );
		$this->assertInstanceOf( WP_Error::class, $this->gateway()->process_refund( self::RENEWAL, 1000 ) );
		$this->assertSame( [], $this->requests );
	}

	// ── A resubscribe order whose payment also completed a renewal (#107) ─────

	#[Test]
	#[DataProvider( 'gateways' )]
	public function a_resubscribe_order_is_refunded_with_its_own_flow( string $gateway ): void {
		$this->make_parent_by_resubscribing();
		$this->complete_renewal_with_the_copied_flow();

		$this->assertTrue( $this->gateway( $gateway )->process_refund( self::PARENT, 1000 ) );
		$this->assertSame( [ 'POST /payment_refunds pfw_1' ], $this->requests );
	}

	#[Test]
	#[DataProvider( 'gateways' )]
	public function cancelling_a_resubscribe_order_refunds_its_own_flow( string $gateway ): void {
		$this->make_parent_by_resubscribing();
		$this->complete_renewal_with_the_copied_flow();

		$this->gateway( $gateway )->cancel_order( self::PARENT );

		$this->assertSame( [ 'GET /payment_flows/pfw_1', 'POST /payment_refunds pfw_1' ], $this->requests );
	}

	/**
	 * An authorization sets the transaction ID, too.
	 */
	#[Test]
	#[DataProvider( 'gateways' )]
	public function completing_a_resubscribe_order_captures_its_own_authorization( string $gateway ): void {
		$this->make_parent_by_resubscribing();
		$this->complete_renewal_with_the_copied_flow();
		$this->flows['pfw_1'] = 'requires_capture';
		$this->stored[ self::PARENT ]['meta']['_payjp_capture_method'] = 'manual';

		$this->gateway( $gateway )->capture_payment( self::PARENT );

		$this->assertSame( [ 'POST /payment_flows/pfw_1/capture' ], $this->requests );
	}

	#[Test]
	#[DataProvider( 'gateways' )]
	public function a_renewal_completed_by_a_resubscribe_order_still_sends_nothing( string $gateway ): void {
		$this->make_parent_by_resubscribing();
		$this->complete_renewal_with_the_copied_flow();
		$this->stored[ self::RENEWAL ]['meta']['_payjp_capture_method'] = 'manual';

		$gateway = $this->gateway( $gateway );
		$gateway->capture_payment( self::RENEWAL );
		$gateway->cancel_order( self::RENEWAL );
		$this->assertInstanceOf( WP_Error::class, $gateway->process_refund( self::RENEWAL, 1000 ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * The lookup returns the newest order first by default, which must not hide the older one.
	 */
	#[Test]
	public function an_older_order_is_seen_behind_a_newer_one_with_the_same_payment(): void {
		$this->make_parent_by_resubscribing();
		$this->complete_renewal_with_the_copied_flow();
		$this->stored[ self::RENEWAL_2 ] = $this->stored[ self::RENEWAL ];

		foreach ( [ self::RENEWAL_2, self::RENEWAL ] as $id ) {
			$this->assertInstanceOf( WP_Error::class, $this->gateway()->process_refund( $id, 1000 ) );
		}
		$this->assertSame( [], $this->requests );

		$this->assertTrue( $this->gateway()->process_refund( self::PARENT, 1000 ) );
		$this->assertSame( [ 'POST /payment_refunds pfw_1' ], $this->requests );
	}

	/**
	 * No order is left that the payment was made for, so the oldest one it completed has it.
	 */
	#[Test]
	public function only_the_oldest_of_two_renewals_completed_by_the_copied_flow_can_be_refunded(): void {
		$this->move_parent_to_another_flow();
		$this->complete_renewal_with_the_copied_flow();
		$this->stored[ self::RENEWAL_2 ] = $this->stored[ self::RENEWAL ];

		$this->assertInstanceOf( WP_Error::class, $this->gateway()->process_refund( self::RENEWAL_2, 1000 ) );
		$this->assertSame( [], $this->requests );

		$this->assertTrue( $this->gateway()->process_refund( self::RENEWAL, 1000 ) );
		$this->assertSame( [ 'POST /payment_refunds pfw_1' ], $this->requests );
	}

	/**
	 * The payment was applied to the newer order, so the unpaid one must not touch it.
	 *
	 * Up to 1.0.5 a success event completed the newest order with the flow. Nothing but that
	 * order tells the flow of the older renewal is a copy, once the subscription is gone.
	 */
	#[Test]
	#[TestWith( [ self::RENEWAL ] )]
	#[TestWith( [ self::PARENT ] )]
	public function an_unpaid_order_does_not_use_a_flow_that_completed_a_newer_one( int $id ): void {
		$this->has_subscription = false;
		if ( self::PARENT === $id ) {
			$this->make_parent_by_resubscribing();
			$this->stored[ self::PARENT ] = [ 'status' => 'pending', 'transaction' => '', 'paid' => false ] + $this->stored[ self::PARENT ];
			$this->complete_renewal_with_the_copied_flow();
		} else {
			$this->move_parent_to_another_flow();
			$this->stored[ self::RENEWAL_2 ] = [ 'status' => 'processing', 'transaction' => 'pfw_1', 'paid' => true ] + $this->stored[ self::RENEWAL ];
		}

		Payjp_Pending_Payment_Monitor::poll_flow( $id );
		$this->open_return_url( $id );
		$this->assertSame( 'pending', $this->stored[ $id ]['status'] );

		$this->gateway()->cancel_order( $id );
		$this->assertInstanceOf( WP_Error::class, $this->gateway()->process_refund( $id, 1000 ) );
		$this->assertSame( [], $this->requests );
	}

	/**
	 * The record of a replaced flow is copied in the same direction as the flow itself.
	 */
	#[Test]
	public function only_an_older_order_that_replaced_the_flow_makes_it_a_copy(): void {
		$this->make_parent_by_resubscribing();
		$this->move_parent_to_another_flow();
		$this->complete_renewal_with_the_copied_flow();
		$this->stored[ self::RENEWAL_2 ] = [ 'transaction' => 'pfw_4' ] + $this->stored[ self::RENEWAL ];
		$this->stored[ self::RENEWAL_2 ]['meta'][ Payjp_Replaced_Flow::META_KEY ] = 'pfw_1';

		$this->assertSame( 'pfw_1', Payjp_Replaced_Flow::get_own_flow_id( $this->order( self::RENEWAL ) ) );

		$this->stored[ self::PARENT ]['meta'][ Payjp_Replaced_Flow::META_KEY ] = 'pfw_1';
		$this->assertSame( '', Payjp_Replaced_Flow::get_own_flow_id( $this->order( self::RENEWAL ) ) );
	}

	/**
	 * When the resubscribe order is started over, its earlier flow is left alone: a refund
	 * would take back the payment that completed the renewal.
	 */
	#[Test]
	public function a_new_flow_does_not_replace_one_that_completed_a_newer_order(): void {
		$this->make_parent_by_resubscribing();
		$this->complete_renewal_with_the_copied_flow();
		$this->stored[ self::PARENT ] = [ 'status' => 'pending', 'transaction' => '', 'paid' => false ] + $this->stored[ self::PARENT ];

		$this->assertNull( Payjp_Replaced_Flow::record( $this->order( self::PARENT ), 'pfw_2' ) );
		$this->assertArrayNotHasKey( Payjp_Replaced_Flow::META_KEY, $this->stored[ self::PARENT ]['meta'] );
	}

	// ── Helpers ──────────────────────────────────────────────────────────────

	/**
	 * Open the return URL of an order, and check that it leads back to the checkout.
	 *
	 * @param int $id Order ID.
	 */
	private function open_return_url( int $id ): void {
		$_GET['payjp-return'] = '1';
		$_GET['order_id']     = (string) $id;
		$_GET['key']          = 'wc_order_key';

		try {
			$this->gateway()->handle_return();
			$this->fail( 'No redirect.' );
		} catch ( CopiedFlowRedirect $redirect ) {
			$this->assertSame( 'https://example.com/checkout', $redirect->getMessage() );
		}
	}

	/**
	 * The parent was started over with pfw_2 and paid with it, as up to 1.0.5: the
	 * earlier flow is recorded nowhere but on the subscription and its renewals.
	 */
	private function move_parent_to_another_flow(): void {
		$this->stored[ self::PARENT ]['transaction']                    = 'pfw_2';
		$this->stored[ self::PARENT ]['meta']['_payjp_payment_flow_id'] = 'pfw_2';
	}

	/**
	 * The parent was made from an earlier subscription (9), by resubscribing.
	 */
	private function make_parent_by_resubscribing(): void {
		$this->stored[ self::PARENT ]['meta']['_subscription_resubscribe'] = '9';
	}

	/**
	 * Up to 1.0.5 the return URL could complete a renewal with the flow copied to it.
	 */
	private function complete_renewal_with_the_copied_flow(): void {
		$this->stored[ self::RENEWAL ] = [ 'status' => 'processing', 'transaction' => 'pfw_1', 'paid' => true ] + $this->stored[ self::RENEWAL ];
	}

	/**
	 * The customer opened the payment page of the renewal.
	 *
	 * @param string $status Status of the new flow.
	 */
	private function give_renewal_its_own_flow( string $status ): void {
		$this->stored[ self::RENEWAL ]['meta']['_payjp_payment_flow_id'] = 'pfw_3';
		$this->flows['pfw_3'] = $status;
	}

	/**
	 * Answer wc_get_orders(): newest first unless sorted by ID, without subscriptions and the trash.
	 *
	 * @param array<string, mixed> $args Query.
	 * @return list<WC_Order|int>
	 */
	private function query( array $args ): array {
		$found = [];
		foreach ( [ self::RENEWAL_2, self::RENEWAL, self::PARENT ] as $id ) {
			$order = $this->stored[ $id ] ?? null;
			if ( null === $order ) {
				continue;
			}
			$matches = isset( $args['transaction_id'] )
				? $args['transaction_id'] === $order['transaction']
				: ( $order['meta'][ $args['meta_key'] ] ?? null ) === $args['meta_value'];
			if ( $matches && ! in_array( $order['status'], [ 'trash', 'deleted' ], true ) && ! in_array( $id, $args['exclude'] ?? [], true ) ) {
				$found[] = 'ids' === ( $args['return'] ?? '' ) ? $id : $this->order( $id );
			}
		}

		if ( [ 'ID', 'ASC' ] === [ $args['orderby'] ?? '', $args['order'] ?? '' ] ) {
			$found = array_reverse( $found );
		}

		return $args['limit'] > 0 ? array_slice( $found, 0, $args['limit'] ) : $found;
	}

	/**
	 * Read a stored order or the subscription. Changes are stored at once.
	 *
	 * @param int $id Order ID.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function order( int $id ): WC_Order {
		$data  = &$this->stored[ $id ];
		$order = Mockery::mock( self::SUBSCRIPTION === $id ? WC_Subscription::class : WC_Order::class );
		$order->shouldReceive( 'get_parent' )->andReturnUsing( fn(): WC_Order|false => 'deleted' === $this->stored[ self::PARENT ]['status'] ? false : $this->order( self::PARENT ) );
		$order->shouldReceive( 'get_id' )->andReturn( $id );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
		$order->shouldReceive( 'get_order_number' )->andReturn( (string) $id );
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' );
		$order->shouldReceive( 'needs_payment' )->andReturn( false );
		$order->shouldReceive( 'get_customer_id' )->andReturn( 7 );
		$order->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( 'https://example.com/order-received' );
		$order->shouldReceive( 'read_meta_data', 'save' );
		$order->shouldReceive( 'get_billing_email', 'get_billing_phone' )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->andReturnUsing( static function () use ( &$data ): string { return $data['method']; } );
		$order->shouldReceive( 'get_status' )->andReturnUsing( static function () use ( &$data ): string { return $data['status']; } );
		$order->shouldReceive( 'get_transaction_id' )->andReturnUsing( static function () use ( &$data ): string { return $data['transaction']; } );
		$order->shouldReceive( 'get_date_paid' )->andReturnUsing( static function () use ( &$data ): ?\DateTimeImmutable { return $data['paid'] ? new \DateTimeImmutable() : null; } );
		$order->shouldReceive( 'is_paid' )->andReturnUsing( static function () use ( &$data ): bool { return in_array( $data['status'], [ 'processing', 'completed' ], true ); } );
		$order->shouldReceive( 'has_status' )->andReturnUsing( static function ( string|array $statuses ) use ( &$data ): bool { return in_array( $data['status'], (array) $statuses, true ); } );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( static function ( string $key ) use ( &$data ): string { return $data['meta'][ $key ] ?? ''; } );
		$order->shouldReceive( 'get_meta_data' )->andReturnUsing(
			static function () use ( &$data ): array {
				return array_map( static fn( string $key, string $value ): object => (object) [ 'key' => $key, 'value' => $value ], array_keys( $data['meta'] ), $data['meta'] );
			}
		);
		$order->shouldReceive( 'update_meta_data', 'add_meta_data' )->andReturnUsing( static function ( string $key, mixed $value ) use ( &$data ): void { $data['meta'][ $key ] = (string) $value; } );
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing( static function ( string $key ) use ( &$data ): void { unset( $data['meta'][ $key ] ); } );
		$order->shouldReceive( 'set_transaction_id' )->andReturnUsing( static function ( string $flow_id ) use ( &$data ): void { $data['transaction'] = $flow_id; } );
		$order->shouldReceive( 'add_order_note' )->andReturnUsing( function ( string $note ) use ( $id ): void { $this->notes[ $id ][] = $note; } );
		$order->shouldReceive( 'update_status' )->andReturnUsing( static function ( string $status ) use ( &$data ): void { $data['status'] = $status; } );
		$order->shouldReceive( 'payment_complete' )->andReturnUsing(
			static function ( string $flow_id ) use ( &$data ): void {
				$data['status']      = 'processing';
				$data['transaction'] = $flow_id;
				$data['paid']        = true;
			}
		);

		return $order;
	}

	/**
	 * Build a PAY.JP mock that answers from $this->flows.
	 *
	 * @return Payjp_API&\Mockery\MockInterface
	 */
	private function api(): Payjp_API {
		$api = Mockery::mock( Payjp_API::class );
		$api->shouldReceive( 'get' )->andReturnUsing(
			function ( string $endpoint ): array {
				$this->requests[] = 'GET ' . $endpoint;
				return [ 'id' => basename( $endpoint ), 'status' => $this->flows[ basename( $endpoint ) ], 'amount' => 1000, 'currency' => 'jpy' ];
			}
		);
		$api->shouldReceive( 'post' )->andReturnUsing(
			function ( string $endpoint, array $body ): array {
				$this->requests[] = 'POST ' . $endpoint . ( isset( $body['payment_flow_id'] ) ? ' ' . $body['payment_flow_id'] : '' );
				return [ 'id' => 'pyr_1', 'amount' => 1000 ];
			}
		);
		return $api;
	}

	/**
	 * Build a gateway that uses api(), and give the renewal and the parent its payment method.
	 *
	 * @param class-string<WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay> $class_name Gateway.
	 * @return WC_Gateway_Payjp_Card|WC_Gateway_Payjp_Paypay
	 */
	private function gateway( string $class_name = WC_Gateway_Payjp_Card::class ): object {
		$gateway = Mockery::mock( $class_name )->makePartial()->shouldAllowMockingProtectedMethods();
		$gateway->shouldReceive( 'get_api' )->andReturn( $this->api() );
		$gateway->shouldReceive( 'after_payment_complete' );
		$gateway->id = WC_Gateway_Payjp_Card::class === $class_name ? 'payjp_card' : 'payjp_paypay';

		$this->stored[ self::PARENT ]['method']  = $gateway->id;
		$this->stored[ self::RENEWAL ]['method'] = $gateway->id;
		return $gateway;
	}

	/**
	 * Deliver a webhook event of a flow.
	 *
	 * @param string $type    Event type.
	 * @param string $status  Flow status in the event.
	 * @param string $flow_id Flow ID.
	 */
	private function webhook( string $type, string $status, string $flow_id = 'pfw_1' ): void {
		$this->deliver( $type, [ 'id' => $flow_id, 'status' => $status, 'livemode' => false, 'amount' => 1000, 'currency' => 'jpy' ] );
	}

	/**
	 * Deliver a webhook event, and check that PAY.JP does not deliver it again.
	 *
	 * @param string               $type Event type.
	 * @param array<string, mixed> $data Resource object of the event.
	 */
	private function deliver( string $type, array $data ): void {
		$request = Mockery::mock( WP_REST_Request::class );
		$request->shouldReceive( 'get_header' )->with( 'X-Payjp-Webhook-Token' )->andReturn( 'secret' );
		$request->shouldReceive( 'get_header' )->with( 'Content-Type' )->andReturn( 'application/json' );
		$request->shouldReceive( 'get_body' )->andReturn(
			json_encode(
				[
					'type' => $type,
					'data' => $data,
				]
			)
		);

		$this->assertSame( 200, Payjp_Webhook_Handler::handle_request( $request )->get_status() );
	}
}

/**
 * Thrown in place of a redirect, which ends the request.
 */
class CopiedFlowRedirect extends RuntimeException {}
