<?php
/**
 * Unit tests for issue #42: a subscription renews with the card used at checkout,
 * so that card must be attached to the customer's PAY.JP Customer.
 *
 * Covers: the forced save in process_payment(),
 * Payjp_Token_Manager::ensure_payment_method_attached(), the note when the save
 * fails, the repair before a renewal, the card step on the webhook and poller
 * paths, the order types that receive the card, and the cart check behind the
 * checkout notice.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Payjp_API;
use Payjp_Pending_Payment_Monitor;
use Payjp_Settings;
use Payjp_Subscriptions;
use Payjp_Token_Manager;
use Payjp_Webhook_Handler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Gateway_Payjp_Card;
use WC_Order;
use WC_Payment_Tokens;
use WC_Subscription;
use WC_Subscriptions_Cart;
use WP_REST_Request;

/**
 * Tests for saving the card of subscription orders.
 */
class SubscriptionCardSaveTest extends TestCase {

	/**
	 * WordPress user ID of the customer in these tests.
	 */
	private const USER_ID = 7;

	/**
	 * User meta written through update_user_meta(), by user ID and key.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $user_meta = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_html_e' )->echoArg( 1 );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\when( 'get_query_var' )->justReturn( '' );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'JPY' );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_public_key' => 'pk_test_x',
				'test_secret_key' => 'sk_test_x',
				'webhook_secret'  => 'secret',
				'enabled_methods' => [ 'card', 'paypay' ],
			]
		);

		// WooCommerce Subscriptions functions. Tests override what they need.
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( false );
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( false );
		Functions\when( 'wcs_get_subscriptions_for_order' )->justReturn( [] );
		Functions\when( 'wcs_cart_contains_renewal' )->justReturn( false );

		$this->user_meta = [];
		Functions\when( 'get_user_meta' )->alias(
			fn( $user_id, $key ) => $this->user_meta[ $user_id ][ $key ] ?? ''
		);
		Functions\when( 'update_user_meta' )->alias(
			function ( $user_id, $key, $value ): bool {
				$this->user_meta[ $user_id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'add_user_meta' )->alias(
			function ( $user_id, $key, $value, $unique = false ) {
				if ( $unique && isset( $this->user_meta[ $user_id ][ $key ] ) ) {
					return false;
				}
				$this->user_meta[ $user_id ][ $key ] = $value;
				return 1;
			}
		);
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'wc_get_logger' )->justReturn(
			new class() {
				/**
				 * @param mixed ...$args Ignored.
				 */
				public function warning( ...$args ): void {}
			}
		);

		$_POST = [];
		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
		WC_Subscriptions_Cart::$contains_subscription = false;
	}

	protected function tearDown(): void {
		$_POST = [];
		Payjp_Webhook_Handler::set_api_factory( null );
		Payjp_Pending_Payment_Monitor::set_api_factory( null );
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * Give the test customer a PAY.JP Customer ID.
	 *
	 * @param string $customer_id PAY.JP Customer ID.
	 */
	private function give_customer( string $customer_id ): void {
		$this->user_meta[ self::USER_ID ][ Payjp_Token_Manager::USER_META_CUSTOMER_ID ] = $customer_id;
	}

	/**
	 * A PaymentMethod object as GET /payment_methods/{id} returns it.
	 *
	 * @param string|null $customer_id Customer it is attached to, or null.
	 * @param string|null $detached_at When it was detached, or null.
	 * @return array<string, mixed>
	 */
	private static function payment_method( ?string $customer_id, ?string $detached_at = null ): array {
		return [
			'id'          => 'pm_1',
			'customer_id' => $customer_id,
			'detached_at' => $detached_at,
			'card'        => [
				'brand'     => 'Visa',
				'last4'     => '4242',
				'exp_month' => 12,
				'exp_year'  => 2030,
			],
		];
	}

	/**
	 * Endpoints of the POST requests made through the Payjp_API stub.
	 *
	 * @return array<int, string>
	 */
	private static function posted_endpoints(): array {
		return array_column( Payjp_API::$post_calls, 'endpoint' );
	}

	// ── process_payment(): which orders save the card ────────────────────────

	/**
	 * Run process_payment() for a new card and return the order meta it wrote.
	 *
	 * @param bool $box_checked Whether "save card" was ticked.
	 * @return array<string, mixed>
	 */
	private function pay_with_new_card( bool $box_checked ): array {
		if ( $box_checked ) {
			$_POST['wc-payjp_card-new-payment-method'] = 'true';
		}
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$meta  = [];
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'has_status' )->with( [ 'pending', 'failed', 'on-hold' ] )->andReturn( true );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'set_payment_method' );
		$order->shouldReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( string $key, $value ) use ( &$meta ): void {
				$meta[ $key ] = $value;
			}
		);
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'save', 'read_meta_data' );
		$order->shouldReceive( 'get_checkout_payment_url' )->andReturn( 'https://example.com/pay' );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Payjp_API::$post_response = [
			'id'            => 'pflw_1',
			'client_secret' => 'cs_1',
		];

		$gateway          = new WC_Gateway_Payjp_Card();
		$gateway->enabled = 'yes';
		$result           = $gateway->process_payment( 1 );

		$this->assertSame( 'success', $result['result'] );
		return $meta;
	}

	#[Test]
	public function subscription_order_saves_the_card_even_when_the_box_is_unchecked(): void {
		$order_types = [];
		Functions\when( 'wcs_order_contains_subscription' )->alias(
			function ( $order, $order_type ) use ( &$order_types ): bool {
				$order_types[] = $order_type;
				return true;
			}
		);

		$meta = $this->pay_with_new_card( false );

		$this->assertSame( '1', $meta['_payjp_save_card'] ?? null );
		// Renewals paid at checkout count as well, not only parent orders.
		$this->assertSame( [ 'any' ], $order_types );
	}

	/**
	 * Acceptance criterion 4: other orders still depend on the checkbox.
	 */
	#[Test]
	public function ordinary_order_does_not_save_the_card_when_the_box_is_unchecked(): void {
		$meta = $this->pay_with_new_card( false );

		$this->assertArrayNotHasKey( '_payjp_save_card', $meta );
	}

	#[Test]
	public function ordinary_order_saves_the_card_when_the_box_is_checked(): void {
		$meta = $this->pay_with_new_card( true );

		$this->assertSame( '1', $meta['_payjp_save_card'] ?? null );
	}

	/**
	 * With "turn off automatic payments", subscriptions renew by hand and need no card.
	 */
	#[Test]
	public function subscription_order_does_not_force_the_save_when_renewals_are_manual(): void {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( true );

		$meta = $this->pay_with_new_card( false );

		$this->assertArrayNotHasKey( '_payjp_save_card', $meta );
	}

	// ── ensure_payment_method_attached() ──────────────────────────────────────

	#[Test]
	public function card_already_attached_to_the_customer_needs_no_call(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( 'cus_1' );

		$result = Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );

		$this->assertSame( 'cus_1', $result['customer_id'] );
		$this->assertFalse( $result['attached_now'] );
		$this->assertSame( 'Visa', $result['card']['brand'] );
		$this->assertSame( [], Payjp_API::$post_calls );
	}

	#[Test]
	public function card_never_attached_is_attached_to_a_new_customer(): void {
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );
		Payjp_API::$post_responses['/customers']           = [ 'id' => 'cus_new' ];

		$result = Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );

		$this->assertSame( [ '/customers', '/payment_methods/pm_1/attach' ], self::posted_endpoints() );
		$this->assertSame( 'payjp-for-wc-customer-' . self::USER_ID . '-pm_1', Payjp_API::$post_calls[0]['idempotency_key'] );
		$this->assertSame( [ 'customer_id' => 'cus_new' ], Payjp_API::$post_calls[1]['body'] );
		$this->assertSame( '', Payjp_API::$post_calls[1]['idempotency_key'] );
		$this->assertSame( 'cus_new', $this->user_meta[ self::USER_ID ][ Payjp_Token_Manager::USER_META_CUSTOMER_ID ] );
		$this->assertSame( 'cus_new', $result['customer_id'] );
		$this->assertTrue( $result['attached_now'] );
	}

	/**
	 * PAY.JP keeps customer_id after a detach and refuses to attach the card again.
	 * The customer removed it, so it must not be charged.
	 */
	#[Test]
	public function detached_card_is_refused_without_any_post(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( 'cus_1', '2026-12-11T07:50:02Z' );

		try {
			Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );
			$this->fail( 'A detached card must be refused.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'removed', $e->getMessage() );
		}

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	#[Test]
	public function card_of_another_customer_is_refused_without_any_post(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( 'cus_other' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'different PAY.JP customer' );

		try {
			Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );
		} finally {
			$this->assertSame( [], Payjp_API::$post_calls );
		}
	}

	/**
	 * The webhook and the return URL can both try to attach the card. The loser's
	 * attach fails, but the card is attached, so that is not a failure.
	 */
	#[Test]
	public function failed_attach_is_accepted_when_the_card_turns_out_attached(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1']         = [
			self::payment_method( null ),
			self::payment_method( 'cus_1' ),
		];
		Payjp_API::$post_responses['/payment_methods/pm_1/attach'] = new RuntimeException( 'This payment method is already attached to a customer.' );

		$result = Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );

		$this->assertSame( 'cus_1', $result['customer_id'] );
		$this->assertSame( [ '/payment_methods/pm_1', '/payment_methods/pm_1' ], Payjp_API::$get_calls );
	}

	#[Test]
	public function failed_attach_is_rethrown_when_the_card_is_still_unattached(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1']         = self::payment_method( null );
		Payjp_API::$post_responses['/payment_methods/pm_1/attach'] = new RuntimeException( 'attach failed' );

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'attach failed' );

		Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );
	}

	// ── maybe_save_card_after_payment(): failures ─────────────────────────────

	/**
	 * Build an order flagged for saving its card.
	 *
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function order_flagged_for_saving(): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		payjp_tests_without_refunds( $order );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_save_card' )->andReturn( '1' );
		return $order;
	}

	/**
	 * Acceptance criterion 5: the merchant sees a failed save on a subscription order.
	 */
	#[Test]
	public function failed_save_on_a_subscription_order_adds_notes_to_the_order_and_subscription(): void {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );
		Payjp_API::$post_responses['/customers']           = new RuntimeException( 'value is not a valid email address' );

		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be saved.*valid email/' ) );
		$queries = self::record_subscription_queries( [ $subscription ] );

		$order = $this->order_flagged_for_saving();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be saved.*valid email/' ) );
		$order->shouldNotReceive( 'delete_meta_data' );

		Payjp_Token_Manager::maybe_save_card_after_payment( $order, [ 'payment_method_id' => 'pm_1' ], new Payjp_API( 'sk' ) );

		$this->assertSame( [], WC_Payment_Tokens::$saved );
		$this->assertSame( [ [ 1, [ 'order_type' => 'any' ] ] ], $queries->getArrayCopy() );
	}

	#[Test]
	public function failed_save_on_an_ordinary_order_adds_no_note(): void {
		Payjp_API::$get_responses['/payment_methods/pm_1'] = new RuntimeException( 'boom' );

		$order = $this->order_flagged_for_saving();
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'delete_meta_data' );

		Payjp_Token_Manager::maybe_save_card_after_payment( $order, [ 'payment_method_id' => 'pm_1' ], new Payjp_API( 'sk' ) );

		$this->assertSame( [], WC_Payment_Tokens::$saved );
	}

	#[Test]
	public function successful_save_attaches_the_card_saves_a_token_and_clears_the_flag(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );

		$order = $this->order_flagged_for_saving();
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_save_card' );
		$order->shouldReceive( 'save' )->once();

		Payjp_Token_Manager::maybe_save_card_after_payment( $order, [ 'payment_method_id' => 'pm_1' ], new Payjp_API( 'sk' ) );

		$this->assertSame( [ '/payment_methods/pm_1/attach' ], self::posted_endpoints() );
		$this->assertCount( 1, WC_Payment_Tokens::$saved );
		$this->assertSame( 'pm_1', WC_Payment_Tokens::$saved[0]->get_token() );
	}

	/**
	 * The return URL and a webhook confirm the same order at once, and both read the
	 * flag before either clears it. The second reaches save_wc_token() after the first
	 * saved the card (attaching it costs each path a PAY.JP request first), so it must
	 * find that token instead of saving another.
	 */
	#[Test]
	public function a_second_path_that_read_the_flag_first_saves_no_second_token(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );

		$first = $this->order_flagged_for_saving();
		$first->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_save_card' );
		$first->shouldReceive( 'save' )->once();
		Payjp_Token_Manager::maybe_save_card_after_payment( $first, [ 'payment_method_id' => 'pm_1' ], new Payjp_API( 'sk' ) );

		// The first path attached the card. The second loaded the order earlier, so it
		// still carries the flag.
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( 'cus_1' );
		$second = $this->order_flagged_for_saving();
		$second->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_save_card' );
		$second->shouldReceive( 'save' )->once();
		Payjp_Token_Manager::maybe_save_card_after_payment( $second, [ 'payment_method_id' => 'pm_1' ], new Payjp_API( 'sk' ) );

		$this->assertSame( [ '/payment_methods/pm_1/attach' ], self::posted_endpoints() );
		$this->assertCount( 1, WC_Payment_Tokens::$saved );
	}

	// ── handle_scheduled_payment(): repair before charging ────────────────────

	/**
	 * Build a JPY renewal order for the test customer.
	 *
	 * @param WC_Subscription $subscription Subscription the renewal belongs to.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function renewal_order( WC_Subscription $subscription ): WC_Order {
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn( [ $subscription ] );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		// WooCommerce Subscriptions does not copy the transaction ID to a renewal order.
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'has_status' )->with( [ 'pending', 'failed', 'on-hold' ] )->andReturn( true )->byDefault();
		$order->shouldReceive( 'has_status' )->with( 'failed' )->andReturn( false )->byDefault();
		// Read again after the charge (#56): unchanged.
		$order->shouldReceive( 'get_id' )->andReturn( 5 )->byDefault();
		$order->shouldReceive( 'read_meta_data' )->byDefault();
		$order->shouldReceive( 'delete_meta_data' )->byDefault();
		// No charge has ended yet: the Idempotency-Key uses attempt 0 (#57).
		$order->shouldReceive( 'get_meta' )->with( '_payjp_renewal_attempt' )->andReturn( '' )->byDefault();
		Functions\when( 'wc_get_order' )->justReturn( $order );
		return $order;
	}

	/**
	 * Build a subscription holding pm_1.
	 *
	 * @return WC_Subscription&\Mockery\MockInterface
	 */
	private static function subscription_with_card(): WC_Subscription {
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( 'pm_1' );
		return $subscription;
	}

	/**
	 * Case 1 and 2 of the reproduction: a card bought without "save card" before the
	 * fix is attached, saved as a token, and charged with the customer's Customer ID.
	 */
	#[Test]
	public function renewal_attaches_a_card_that_was_never_attached_and_charges_it(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );
		Payjp_API::$post_responses['/payment_flows']       = [
			'id'     => 'pflw_r',
			'amount' => 1000,
			'currency' => 'jpy',
			'status' => 'succeeded',
		];

		$subscription = self::subscription_with_card();
		$subscription->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_customer_id', 'cus_1' );
		$subscription->shouldReceive( 'save' )->once();
		$subscription->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/had not been saved/' ) );

		$order = $this->renewal_order( $subscription );
		$order->shouldReceive( 'update_meta_data' );
		$order->shouldReceive( 'save' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_r' );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_methods/pm_1/attach', '/payment_flows' ], self::posted_endpoints() );
		$charge = Payjp_API::$post_calls[1]['body'];
		$this->assertSame( 'pm_1', $charge['payment_method_id'] );
		$this->assertSame( 'cus_1', $charge['customer_id'] );
		$this->assertTrue( $charge['confirm'] );
		$this->assertCount( 1, WC_Payment_Tokens::$saved );
	}

	/**
	 * Acceptance criterion 6: a renewal with a saved PaymentMethod and Customer is
	 * charged without touching the subscription.
	 */
	#[Test]
	public function renewal_charges_an_attached_card_without_repairing(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( 'cus_1' );
		Payjp_API::$post_responses['/payment_flows']       = [
			'id'     => 'pflw_r',
			'amount' => 1000,
			'currency' => 'jpy',
			'status' => 'succeeded',
		];

		$subscription = self::subscription_with_card();
		$subscription->shouldNotReceive( 'add_order_note' );
		$subscription->shouldNotReceive( 'update_meta_data' );

		$order = $this->renewal_order( $subscription );
		$order->shouldReceive( 'update_meta_data' );
		$order->shouldReceive( 'save' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_r' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows' ], self::posted_endpoints() );
		$this->assertSame( 'cus_1', Payjp_API::$post_calls[0]['body']['customer_id'] );
		$this->assertSame( [], WC_Payment_Tokens::$saved );
	}

	#[Test]
	public function renewal_with_a_removed_card_fails_without_charging(): void {
		$this->give_customer( 'cus_1' );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( 'cus_1', '2026-12-11T07:50:02Z' );

		$order = $this->renewal_order( self::subscription_with_card() );
		$order->shouldReceive( 'update_status' )->once()->with( 'failed', Mockery::pattern( '/could not be used.*removed/' ) );
		$order->shouldNotReceive( 'payment_complete' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	#[Test]
	public function renewal_without_a_card_fails_without_any_api_call(): void {
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_meta' )->andReturn( '' );
		$subscription->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );

		$order = $this->renewal_order( $subscription );
		$order->shouldReceive( 'update_status' )->once()->with( 'failed', Mockery::pattern( '/No saved payment method/' ) );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], Payjp_API::$get_calls );
		$this->assertSame( [], Payjp_API::$post_calls );
	}

	// ── Card step on every confirming path ────────────────────────────────────

	/**
	 * Expect the card to be recorded on the order's subscription.
	 */
	/**
	 * Stub wcs_get_subscriptions_for_order() and record the arguments it receives.
	 *
	 * Brain Monkey does not let expect() replace the when() stub from setUp(),
	 * so the calls are recorded by hand.
	 *
	 * @param array<int, WC_Subscription> $subscriptions Subscriptions to return.
	 * @return \ArrayObject<int, array<int, mixed>> The recorded argument lists.
	 */
	private static function record_subscription_queries( array $subscriptions ): \ArrayObject {
		$calls = new \ArrayObject();
		Functions\when( 'wcs_get_subscriptions_for_order' )->alias(
			static function ( ...$args ) use ( $calls, $subscriptions ): array {
				$calls[] = $args;
				return $subscriptions;
			}
		);
		return $calls;
	}

	private function expect_card_recorded_on_subscription(): void {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_payment_method_id', 'pm_1' );
		$subscription->shouldReceive( 'update_meta_data' )->once()->with( '_payjp_customer_id', 'cus_1' );
		$subscription->shouldReceive( 'save' )->once();
		Functions\when( 'wcs_get_subscriptions_for_order' )->justReturn( [ $subscription ] );
	}

	/**
	 * Send a webhook event for a flow without a payment_method_id, so that the card
	 * can only come from the flow fetched from the API.
	 *
	 * @param string $type   Event type.
	 * @param string $status Flow status in the payload.
	 */
	private static function send_webhook( string $type, string $status ): void {
		$payload  = [
			'type' => $type,
			'data' => [
				'id'       => 'pflw_card',
				'amount'   => 1000,
				'currency' => 'jpy',
				'status'   => $status,
				'livemode' => false,
			],
		];
		$request  = new WP_REST_Request( [ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ], $payload );
		$response = Payjp_Webhook_Handler::handle_request( $request );
		self::assertSame( 200, $response->get_status() );
	}

	/**
	 * When the webhook confirms the payment first, the return URL stops at its
	 * is_paid() guard, so the webhook must save the card itself. The card is read
	 * from the flow fetched from the API, not from the payload.
	 */
	#[Test]
	public function webhook_confirming_a_card_payment_saves_the_card_and_records_it(): void {
		$this->give_customer( 'cus_1' );
		$this->expect_card_recorded_on_subscription();
		Payjp_API::$get_responses['/payment_flows/pflw_card']   = [
			'id'                => 'pflw_card',
			'amount'            => 1000,
			'currency'          => 'jpy',
			'status'            => 'succeeded',
			'payment_method_id' => 'pm_1',
		];
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );
		Payjp_Webhook_Handler::set_api_factory( static fn( string $key ) => new Payjp_API( $key ) );

		$order = $this->order_flagged_for_saving();
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'has_status' )->andReturn( true );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_card' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/webhook/' ) );
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save' );
		Functions\when( 'wc_get_orders' )->justReturn( [ $order ] );

		self::send_webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( '/payment_flows/pflw_card', Payjp_API::$get_calls[0] );
		$this->assertSame( [ '/payment_methods/pm_1/attach' ], self::posted_endpoints() );
		$this->assertCount( 1, WC_Payment_Tokens::$saved );
	}

	/**
	 * A card order that neither saves its card nor belongs to a subscription needs
	 * nothing more from PAY.JP.
	 */
	#[Test]
	public function webhook_for_an_ordinary_card_order_makes_no_api_call(): void {
		Payjp_Webhook_Handler::set_api_factory( static fn( string $key ) => new Payjp_API( $key ) );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		payjp_tests_without_refunds( $order );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_save_card' )->andReturn( '' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'has_status' )->andReturn( true );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'payment_complete' )->once();
		$order->shouldReceive( 'add_order_note' )->once();
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save' );
		Functions\when( 'wc_get_orders' )->justReturn( [ $order ] );

		self::send_webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( [], Payjp_API::$get_calls );
		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * Manual capture: the webhook that reports the authorisation must save the card too.
	 */
	#[Test]
	public function webhook_authorising_a_card_payment_saves_the_card(): void {
		$this->give_customer( 'cus_1' );
		$this->expect_card_recorded_on_subscription();
		Payjp_API::$get_responses['/payment_flows/pflw_card']   = [
			'id'                => 'pflw_card',
			'amount'            => 1000,
			'currency'          => 'jpy',
			'status'            => 'requires_capture',
			'payment_method_id' => 'pm_1',
		];
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );
		Payjp_Webhook_Handler::set_api_factory( static fn( string $key ) => new Payjp_API( $key ) );

		$order = $this->order_flagged_for_saving();
		$order->shouldReceive( 'has_status' )->andReturn( true );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_card' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_client_secret' )->andReturn( 'cs_1' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'card' );
		$order->shouldReceive( 'set_transaction_id' )->once()->with( 'pflw_card' );
		$order->shouldReceive( 'update_status' )->once()->with( 'processing', Mockery::type( 'string' ) );
		$order->shouldNotReceive( 'payment_complete' );
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save', 'read_meta_data' );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Functions\when( 'wc_get_orders' )->justReturn( [ $order ] );

		self::send_webhook( 'payment_flow.amount_capturable_updated', 'requires_capture' );

		// The order is moved and the card is saved from one read of the flow (#99).
		$this->assertCount( 1, array_keys( Payjp_API::$get_calls, '/payment_flows/pflw_card', true ) );
		$this->assertSame( [ '/payment_methods/pm_1/attach' ], self::posted_endpoints() );
		$this->assertCount( 1, WC_Payment_Tokens::$saved );
	}

	/**
	 * Build a card order that the poller finds awaiting confirmation.
	 *
	 * @param string $save_flag Value of the order's _payjp_save_card meta.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function polled_card_order( string $save_flag = '' ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		payjp_tests_without_refunds( $order );
		$order->shouldReceive( 'get_id' )->andReturn( 42 );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'has_status' )->andReturn( true );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_poll' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_client_secret' )->andReturn( 'cs_1' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_flow_livemode' )->andReturn( '0' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_save_card' )->andReturn( $save_flag );
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save' );
		// Read again after PAY.JP is asked (#56): unchanged.
		$order->shouldReceive( 'read_meta_data' );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		Payjp_Pending_Payment_Monitor::set_api_factory( static fn( string $key ) => new Payjp_API( $key ) );
		return $order;
	}

	/**
	 * Manual capture: polling that finds the authorisation must record the card too.
	 */
	#[Test]
	public function poller_authorising_a_card_payment_records_the_card(): void {
		$this->give_customer( 'cus_1' );
		$this->expect_card_recorded_on_subscription();
		Payjp_API::$get_responses['/payment_flows/pflw_poll'] = [
			'amount'            => 1000,
			'currency'          => 'jpy',
			'status'            => 'requires_capture',
			'payment_method_id' => 'pm_1',
		];

		$order = $this->polled_card_order();
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_method' )->andReturn( 'card' );
		$order->shouldReceive( 'set_transaction_id' )->once()->with( 'pflw_poll' );
		$order->shouldReceive( 'update_status' )->once()->with( 'processing', Mockery::type( 'string' ) );
		$order->shouldNotReceive( 'payment_complete' );

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * When the customer never comes back, polling confirms the payment and must
	 * record the card on the subscription.
	 */
	#[Test]
	public function poller_confirming_a_card_payment_records_the_card(): void {
		$this->give_customer( 'cus_1' );
		$this->expect_card_recorded_on_subscription();
		Payjp_API::$get_responses['/payment_flows/pflw_poll'] = [
			'amount'            => 1000,
			'currency'          => 'jpy',
			'status'            => 'succeeded',
			'payment_method_id' => 'pm_1',
		];

		$order = $this->polled_card_order();
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_poll' );
		$order->shouldReceive( 'add_order_note' )->once();

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * A failed renewal paid at checkout with a new card must become the card the
	 * subscription renews with.
	 */
	#[Test]
	public function card_is_recorded_on_subscriptions_of_renewal_orders_too(): void {
		$this->give_customer( 'cus_1' );
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'update_meta_data' )->twice();
		$subscription->shouldReceive( 'save' )->once();
		$queries = self::record_subscription_queries( [ $subscription ] );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );

		Payjp_Subscriptions::store_payment_method_on_subscriptions( $order, [ 'payment_method_id' => 'pm_1' ] );

		$this->assertSame(
			[ [ 1, [ 'order_type' => [ 'parent', 'switch', 'resubscribe', 'renewal' ] ] ] ],
			$queries->getArrayCopy()
		);
	}

	// ── cart_requires_saved_card(): what the checkout tells the customer ─────

	#[Test]
	public function cart_check_is_false_until_the_cart_is_loaded(): void {
		WC_Subscriptions_Cart::$contains_subscription = true;

		$this->assertFalse( Payjp_Subscriptions::cart_requires_saved_card() );
	}

	#[Test]
	public function cart_with_a_subscription_requires_a_saved_card(): void {
		WC_Subscriptions_Cart::$contains_subscription = true;
		do_action( 'woocommerce_cart_loaded_from_session' );

		$this->assertTrue( Payjp_Subscriptions::cart_requires_saved_card() );
	}

	#[Test]
	public function cart_with_a_renewal_requires_a_saved_card(): void {
		Functions\when( 'wcs_cart_contains_renewal' )->justReturn( [ 'subscription_renewal' => [ 'subscription_id' => 3 ] ] );
		do_action( 'woocommerce_cart_loaded_from_session' );

		$this->assertTrue( Payjp_Subscriptions::cart_requires_saved_card() );
	}

	#[Test]
	public function cart_check_matches_the_order_check_when_renewals_are_manual(): void {
		WC_Subscriptions_Cart::$contains_subscription = true;
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( true );
		do_action( 'woocommerce_cart_loaded_from_session' );

		$this->assertFalse( Payjp_Subscriptions::cart_requires_saved_card() );
	}

	#[Test]
	public function cart_without_a_subscription_keeps_the_checkbox(): void {
		do_action( 'woocommerce_cart_loaded_from_session' );

		$this->assertFalse( Payjp_Subscriptions::cart_requires_saved_card() );
	}

	// ── R1 review: concurrent paths, malformed responses, failed fetches ─────

	/**
	 * The return URL and the webhook can both reach the card save before either has
	 * saved a Customer. The second Customer must not replace the first: the card is
	 * attached to the first, so it could never be charged for this user (R1-2).
	 */
	#[Test]
	public function customer_saved_by_the_other_path_meanwhile_is_used(): void {
		Payjp_API::$get_responses['/payment_methods/pm_1']         = [
			self::payment_method( null ),
			self::payment_method( 'cus_A' ),
		];
		Payjp_API::$post_responses['/customers']                   = [ 'id' => 'cus_B' ];
		Payjp_API::$post_responses['/payment_methods/pm_1/attach'] = new RuntimeException( 'This payment method is already attached to a customer.' );
		// The other path saves cus_A while this one is creating cus_B.
		Functions\when( 'add_user_meta' )->alias(
			function ( $user_id, $key ): bool {
				$this->user_meta[ $user_id ][ $key ] = 'cus_A';
				return false;
			}
		);
		// The user meta read before the POST is cached; it must be read again.
		$cache_deletes = new \ArrayObject();
		Functions\when( 'wp_cache_delete' )->alias(
			static function ( ...$args ) use ( $cache_deletes ): bool {
				$cache_deletes[] = $args;
				return true;
			}
		);

		$result = Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );

		$this->assertSame( [ [ self::USER_ID, 'user_meta' ] ], $cache_deletes->getArrayCopy() );
		$this->assertSame( 'cus_A', $result['customer_id'] );
		$this->assertSame( [ 'customer_id' => 'cus_A' ], Payjp_API::$post_calls[1]['body'] );
		$this->assertSame( 'cus_A', $this->user_meta[ self::USER_ID ][ Payjp_Token_Manager::USER_META_CUSTOMER_ID ] );
	}

	/**
	 * add_user_meta() checks and inserts in two queries, so the return URL and the
	 * webhook can both save a Customer (Codex review on PR #45). They must still end
	 * on one Customer: both send the same Idempotency-Key, and PAY.JP returns the
	 * Customer of the first request to the others (checked in test mode, 2026-12-13).
	 */
	#[Test]
	public function both_paths_saving_a_customer_at_once_end_on_one_customer(): void {
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );
		// Both requests read the user meta before either saved it, and both inserts succeed.
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'add_user_meta' )->justReturn( 1 );
		// PAY.JP: a request with a key it has seen gets the first response.
		$api = new class( 'sk' ) extends Payjp_API {
			/**
			 * Customers created, by Idempotency-Key.
			 *
			 * @var array<string, string>
			 */
			public array $by_key = [];

			/**
			 * Number of Customers created.
			 *
			 * @var int
			 */
			public int $created = 0;

			/**
			 * @param string               $endpoint        Relative endpoint.
			 * @param array<string, mixed> $body            Request body.
			 * @param int|null             $order_id        Order ID.
			 * @param string               $idempotency_key Idempotency-Key.
			 * @return array<string, mixed>
			 */
			public function post( string $endpoint, array $body, ?int $order_id = null, string $idempotency_key = '', int $timeout = 30 ): array {
				$response = parent::post( $endpoint, $body, $order_id, $idempotency_key );
				if ( '/customers' !== $endpoint ) {
					return $response;
				}
				if ( '' === $idempotency_key || ! isset( $this->by_key[ $idempotency_key ] ) ) {
					$id = 'cus_' . ++$this->created;
					if ( '' !== $idempotency_key ) {
						$this->by_key[ $idempotency_key ] = $id;
					}
					return [ 'id' => $id ];
				}
				return [ 'id' => $this->by_key[ $idempotency_key ] ];
			}
		};

		$return_url = Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', $api );
		$webhook    = Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', $api );

		$this->assertSame( 1, $api->created );
		$this->assertSame( 'cus_1', $return_url['customer_id'] );
		$this->assertSame( 'cus_1', $webhook['customer_id'] );
		$key = Payjp_API::$post_calls[0]['idempotency_key'];
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{1,255}$/', $key );
		$this->assertSame( [ $key, '', $key, '' ], array_column( Payjp_API::$post_calls, 'idempotency_key' ) );
	}

	/**
	 * Only an explicit null customer_id means "never attached". A response without
	 * the field must not lead to an attach (R1-3, CLAUDE.md decision 10).
	 */
	#[Test]
	public function payment_method_without_customer_id_is_refused_without_any_post(): void {
		$this->give_customer( 'cus_1' );
		$pm = self::payment_method( null );
		unset( $pm['customer_id'] );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = $pm;

		try {
			Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );
			$this->fail( 'A PaymentMethod without customer_id must be refused.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'unexpected format', $e->getMessage() );
		}

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function malformed_customer_id_provider(): array {
		return [
			'empty string' => [ '' ],
			'integer'      => [ 123 ],
		];
	}

	/**
	 * A customer_id that is neither null nor a non-empty string is refused before
	 * hash_equals(), which would throw a TypeError on an integer (R2-1).
	 *
	 * @param mixed $customer_id customer_id in the PaymentMethod response.
	 */
	#[Test]
	#[DataProvider( 'malformed_customer_id_provider' )]
	public function payment_method_with_a_malformed_customer_id_is_refused_without_any_post( mixed $customer_id ): void {
		$this->give_customer( 'cus_1' );
		$pm                = self::payment_method( null );
		$pm['customer_id'] = $customer_id;
		Payjp_API::$get_responses['/payment_methods/pm_1'] = $pm;

		try {
			Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );
			$this->fail( 'A malformed customer_id must be refused.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'unexpected format', $e->getMessage() );
		}

		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * Any detached_at but null counts as detached, whatever its type (R1-3).
	 */
	#[Test]
	public function card_detached_with_a_numeric_timestamp_is_refused(): void {
		$this->give_customer( 'cus_1' );
		$pm                = self::payment_method( 'cus_1' );
		$pm['detached_at'] = 1765439402;
		Payjp_API::$get_responses['/payment_methods/pm_1'] = $pm;

		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'removed' );

		Payjp_Token_Manager::ensure_payment_method_attached( self::USER_ID, 'pm_1', new Payjp_API( 'sk' ) );
	}

	/**
	 * When the webhook confirms the payment but cannot fetch the flow, nothing else
	 * records the card, so the merchant must see it on the order and the
	 * subscription (R1-1).
	 */
	#[Test]
	public function webhook_that_cannot_fetch_the_flow_leaves_notes_on_a_subscription_order(): void {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		Payjp_API::$get_responses['/payment_flows/pflw_card'] = new RuntimeException( 'Service Unavailable' );
		Payjp_Webhook_Handler::set_api_factory( static fn( string $key ) => new Payjp_API( $key ) );

		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be retrieved/' ) );
		$subscription->shouldNotReceive( 'update_meta_data' );
		self::record_subscription_queries( [ $subscription ] );

		$order = $this->order_flagged_for_saving();
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'has_status' )->andReturn( true );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_card' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/webhook/' ) );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be retrieved/' ) );
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save' );
		Functions\when( 'wc_get_orders' )->justReturn( [ $order ] );

		self::send_webhook( 'payment_flow.succeeded', 'succeeded' );

		$this->assertSame( [], Payjp_API::$post_calls );
		$this->assertSame( [], WC_Payment_Tokens::$saved );
	}

	/**
	 * Without a boolean livemode the webhook has no API client to fetch the flow
	 * with, so it cannot save the card either; the merchant must see that (R2-1).
	 */
	#[Test]
	public function webhook_without_an_api_client_leaves_notes_on_a_subscription_order(): void {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		Payjp_Webhook_Handler::set_api_factory( static fn( string $key ) => new Payjp_API( $key ) );

		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be retrieved/' ) );
		self::record_subscription_queries( [ $subscription ] );

		$order = $this->order_flagged_for_saving();
		$order->shouldReceive( 'is_paid' )->andReturn( false );
		$order->shouldReceive( 'has_status' )->andReturn( true );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_card' );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/webhook/' ) );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be retrieved/' ) );
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save' );
		Functions\when( 'wc_get_orders' )->justReturn( [ $order ] );

		$payload  = [
			'type' => 'payment_flow.succeeded',
			'data' => [
				'id'     => 'pflw_card',
				'amount' => 1000,
				'currency' => 'jpy',
				'status' => 'succeeded',
			],
		];
		$request  = new WP_REST_Request( [ 'x-payjp-webhook-token' => 'secret', 'content-type' => 'application/json' ], $payload );
		$response = Payjp_Webhook_Handler::handle_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [], Payjp_API::$get_calls );
		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * A confirmed flow without a payment_method_id leaves nothing to save or record.
	 * The subscription would have no card to renew with, so the merchant must see it
	 * (Copilot review on PR #45).
	 */
	#[Test]
	public function confirmed_payment_without_a_payment_method_leaves_notes_on_a_subscription_order(): void {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be retrieved/' ) );
		$subscription->shouldNotReceive( 'update_meta_data' );
		self::record_subscription_queries( [ $subscription ] );

		$order = $this->order_flagged_for_saving();
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( '/could not be retrieved/' ) );
		$order->shouldNotReceive( 'delete_meta_data' );

		Payjp_Token_Manager::after_card_payment( $order, [ 'id' => 'pflw_1', 'amount' => 1000, 'currency' => 'jpy', 'status' => 'succeeded' ], new Payjp_API( 'sk' ) );

		$this->assertSame( [], Payjp_API::$get_calls );
		$this->assertSame( [], Payjp_API::$post_calls );
		$this->assertSame( [], WC_Payment_Tokens::$saved );
	}

	#[Test]
	public function confirmed_payment_without_a_payment_method_adds_no_note_to_an_ordinary_order(): void {
		$order = $this->order_flagged_for_saving();
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'delete_meta_data' );

		Payjp_Token_Manager::after_card_payment( $order, [ 'id' => 'pflw_1', 'amount' => 1000, 'currency' => 'jpy', 'status' => 'succeeded' ], new Payjp_API( 'sk' ) );

		$this->assertSame( [], Payjp_API::$get_calls );
		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * The poller confirms the payment of a flagged order: it must save the card,
	 * not only record it (R1-4).
	 */
	#[Test]
	public function poller_confirming_a_flagged_order_saves_the_card(): void {
		$this->give_customer( 'cus_1' );
		$this->expect_card_recorded_on_subscription();
		Payjp_API::$get_responses['/payment_flows/pflw_poll'] = [
			'amount'            => 1000,
			'currency'          => 'jpy',
			'status'            => 'succeeded',
			'payment_method_id' => 'pm_1',
		];
		Payjp_API::$get_responses['/payment_methods/pm_1']    = self::payment_method( null );

		$order = $this->polled_card_order( '1' );
		$order->shouldReceive( 'payment_complete' )->once()->with( 'pflw_poll' );
		$order->shouldReceive( 'add_order_note' )->once();

		Payjp_Pending_Payment_Monitor::poll_flow( 42 );

		$this->assertSame( [ '/payment_methods/pm_1/attach' ], self::posted_endpoints() );
		$this->assertCount( 1, WC_Payment_Tokens::$saved );
	}

	/**
	 * The first confirming path deletes the flag once the card is saved, so a second
	 * path makes no call to PAY.JP for the card (R1-4).
	 */
	#[Test]
	public function second_confirming_path_does_nothing_once_the_card_is_saved(): void {
		$this->give_customer( 'cus_1' );
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'update_meta_data' );
		$subscription->shouldReceive( 'save' );
		Functions\when( 'wcs_get_subscriptions_for_order' )->justReturn( [ $subscription ] );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = self::payment_method( null );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_save_card' )->andReturn( '1', '' );
		$order->shouldReceive( 'delete_meta_data' )->once()->with( '_payjp_save_card' );
		$order->shouldReceive( 'save' )->once();
		$flow = [ 'payment_method_id' => 'pm_1' ];

		Payjp_Token_Manager::after_card_payment( $order, $flow, new Payjp_API( 'sk' ) );
		Payjp_Token_Manager::after_card_payment( $order, $flow, new Payjp_API( 'sk' ) );

		$this->assertSame( [ '/payment_methods/pm_1' ], Payjp_API::$get_calls );
		$this->assertSame( [ '/payment_methods/pm_1/attach' ], self::posted_endpoints() );
		$this->assertCount( 1, WC_Payment_Tokens::$saved );
	}

	// ── What the checkout tells the customer (R1-4) ───────────────────────────

	/**
	 * Render the Classic Checkout payment fields for a logged-in customer.
	 *
	 * @param bool $cart_has_subscription Whether the cart holds a subscription.
	 */
	private function render_payment_fields( bool $cart_has_subscription ): string {
		Functions\when( 'is_wc_endpoint_url' )->justReturn( false );
		Functions\when( 'is_checkout_pay_page' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );
		Functions\when( 'wpautop' )->returnArg( 1 );
		WC_Subscriptions_Cart::$contains_subscription = $cart_has_subscription;
		do_action( 'woocommerce_cart_loaded_from_session' );

		ob_start();
		( new WC_Gateway_Payjp_Card() )->payment_fields();
		return (string) ob_get_clean();
	}

	#[Test]
	public function classic_checkout_replaces_the_checkbox_with_the_notice_for_a_subscription(): void {
		$html = $this->render_payment_fields( true );

		$this->assertStringContainsString( 'payjp-save-card-notice', $html );
		$this->assertStringNotContainsString( 'new-payment-method', $html );
	}

	#[Test]
	public function classic_checkout_keeps_the_checkbox_without_a_subscription(): void {
		$html = $this->render_payment_fields( false );

		$this->assertStringContainsString( 'wc-payjp_card-new-payment-method', $html );
		$this->assertStringNotContainsString( 'payjp-save-card-notice', $html );
	}

	/**
	 * Render the order-pay page, where the card is entered.
	 *
	 * @param bool $subscription Whether the order belongs to a subscription.
	 */
	private function render_receipt_page( bool $subscription ): string {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( $subscription );
		Functions\when( 'wc_get_checkout_url' )->justReturn( 'https://example.com/checkout' );
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_meta' )->with( Mockery::anyOf( '_subscription_renewal', '_subscription_resubscribe' ) )->andReturn( '' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_client_secret' )->andReturn( 'cs_1' );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_1' );
		Functions\when( 'wc_get_order' )->justReturn( $order );

		ob_start();
		( new WC_Gateway_Payjp_Card() )->receipt_page( 1 );
		return (string) ob_get_clean();
	}

	#[Test]
	public function order_pay_page_shows_the_notice_for_a_subscription_order(): void {
		$this->assertStringContainsString( 'payjp-save-card-notice', $this->render_receipt_page( true ) );
	}

	#[Test]
	public function order_pay_page_shows_no_notice_for_an_ordinary_order(): void {
		$this->assertStringNotContainsString( 'payjp-save-card-notice', $this->render_receipt_page( false ) );
	}
}
