<?php
/**
 * Unit tests for issue #75: the card selected for a subscription is the one it renews with.
 *
 * Covers: "Change payment" in My Account, where WooCommerce Subscriptions passes the
 * subscription itself to process_payment(); the filter that keeps the payment method
 * when no usable card was selected; and a ¥0 order (free trial) paid with a saved card.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Payjp_API;
use Payjp_Settings;
use Payjp_Subscriptions;
use Payjp_Token_Manager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Gateway_Payjp_Card;
use WC_Order;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;
use WC_Subscription;
use WC_Subscriptions_Change_Payment_Gateway;

/**
 * Tests for the card recorded on a subscription.
 */
class SubscriptionCardChangeTest extends TestCase {

	/**
	 * WordPress user ID of the customer in these tests.
	 */
	private const USER_ID = 7;

	/**
	 * Meta written to the subscription or order, by key.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = [];

	/**
	 * Messages passed to wc_add_notice().
	 *
	 * @var array<int, string>
	 */
	private array $notices = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'get_query_var' )->justReturn( '' );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'JPY' );
		Functions\when( 'get_current_user_id' )->justReturn( self::USER_ID );
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_public_key' => 'pk_test_x',
				'test_secret_key' => 'sk_test_x',
				'enabled_methods' => [ 'card' ],
			]
		);
		Functions\when( 'get_user_meta' )->alias(
			static fn( $user_id, $key ) => self::USER_ID === $user_id && Payjp_Token_Manager::USER_META_CUSTOMER_ID === $key ? 'cus_1' : ''
		);
		Functions\when( 'wc_add_notice' )->alias(
			function ( string $message ): void {
				$this->notices[] = $message;
			}
		);
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( false );
		Functions\when( 'wcs_get_subscriptions_for_order' )->justReturn( [] );
		Functions\when( 'doing_action' )->justReturn( true );

		$this->meta    = [];
		$this->notices = [];
		$_POST         = [];
		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
		WC_Payment_Tokens::$customer_tokens = [
			11 => self::token( 'pm_default', self::USER_ID ),
			22 => self::token( 'pm_selected', self::USER_ID ),
			33 => self::token( 'pm_other_user', 8 ),
			44 => self::token( 'tok_other_gateway', self::USER_ID, 'other' ),
			55 => self::token( '', self::USER_ID ),
		];
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;
	}

	protected function tearDown(): void {
		$_POST = [];
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = false;
		WC_Payment_Tokens::reset();
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	/**
	 * A saved card.
	 *
	 * @param string $pm_id      PAY.JP PaymentMethod ID.
	 * @param int    $user_id    Owner.
	 * @param string $gateway_id Gateway ID.
	 */
	private static function token( string $pm_id, int $user_id, string $gateway_id = 'payjp_card' ): WC_Payment_Token_CC {
		$token = new WC_Payment_Token_CC();
		$token->set_token( $pm_id );
		$token->set_user_id( $user_id );
		$token->set_gateway_id( $gateway_id );
		return $token;
	}

	/**
	 * A subscription that records its meta in $this->meta. It must never be completed.
	 *
	 * @param int    $customer_id Customer of the subscription.
	 * @param string $total       Total that WooCommerce Subscriptions reports.
	 * @return WC_Subscription&Mockery\MockInterface
	 */
	private function subscription( int $customer_id = self::USER_ID, string $total = '0' ) {
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_id' )->andReturn( 3 );
		$subscription->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$subscription->shouldReceive( 'get_customer_id' )->andReturn( $customer_id );
		$subscription->shouldReceive( 'get_total' )->andReturn( $total );
		$subscription->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$subscription->shouldReceive( 'get_meta' )->andReturnUsing( fn( string $key ) => $this->meta[ $key ] ?? '' );
		$subscription->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( string $key, $value ): void {
				$this->meta[ $key ] = $value;
			}
		);
		$subscription->shouldReceive( 'save' );
		$subscription->shouldNotReceive( 'payment_complete' );
		return $subscription;
	}

	/**
	 * Submit an order or subscription to the gateway.
	 *
	 * @param WC_Order    $order    Order or subscription.
	 * @param string|null $token_id Posted token ID; null posts none.
	 * @return array{result: string, redirect?: string}
	 */
	private function pay( WC_Order $order, ?string $token_id ): array {
		if ( null !== $token_id ) {
			$_POST['wc-payjp_card-payment-token'] = $token_id;
		}
		Functions\when( 'wc_get_order' )->justReturn( $order );
		$gateway          = new WC_Gateway_Payjp_Card();
		$gateway->enabled = 'yes';
		return $gateway->process_payment( 3 );
	}

	// ── "Change payment" in My Account ───────────────────────────────────────

	/**
	 * The hook runs first, as in WooCommerce Subscriptions, and must not win.
	 */
	#[Test]
	public function change_records_the_selected_card_without_a_charge(): void {
		$this->meta   = [ '_payjp_payment_method_id' => 'pm_default' ];
		$subscription = $this->subscription();
		Payjp_Subscriptions::on_payment_method_updated( $subscription, 'payjp_card' );

		$result = $this->pay( $subscription, '22' );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'https://example.com/my-account', $result['redirect'] );
		$this->assertSame( 'pm_selected', $this->meta['_payjp_payment_method_id'] );
		$this->assertSame( 'cus_1', $this->meta['_payjp_customer_id'] );
		$this->assertSame( [], Payjp_API::$post_calls );
		$this->assertSame( [], $this->notices );
		// WooCommerce Subscriptions changes the customer's other subscriptions next (#76).
		$this->assertSame( 20, has_filter( 'woocommerce_subscription_payment_gateway_supports', [ Payjp_Subscriptions::class, 'leave_out_unsupported_currency' ] ) );
	}

	/**
	 * Selections that name no card the customer can use.
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public static function unusable_selections(): array {
		return [
			'nothing posted'      => [ null ],
			'a new card'          => [ 'new' ],
			'another user\'s card' => [ '33' ],
			'another gateway'     => [ '44' ],
			'a card without ID'   => [ '55' ],
			'an unknown token'    => [ '99' ],
			'not a number'        => [ 'abc' ],
		];
	}

	#[Test]
	#[DataProvider( 'unusable_selections' )]
	public function change_without_a_usable_card_is_refused( ?string $token_id ): void {
		$result = $this->pay( $this->subscription(), $token_id );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [], Payjp_API::$post_calls );
		$this->assertCount( 1, $this->notices );
		$this->assertFalse( has_filter( 'woocommerce_subscription_payment_gateway_supports' ) );
	}

	/**
	 * An administrator's own card would be charged with the customer's PAY.JP Customer.
	 */
	#[Test]
	public function change_refuses_the_users_card_for_another_customers_subscription(): void {
		$result = $this->pay( $this->subscription( 8 ), '22' );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( [], $this->meta );
	}

	/**
	 * Only the customer chooses the card, even when another user names a valid one.
	 */
	#[Test]
	public function change_by_another_user_is_refused(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 8 );

		$result = $this->pay( $this->subscription(), '22' );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( [], $this->meta );
	}

	/**
	 * WooCommerce's pay form and the Store API reach this with the full total before
	 * WooCommerce Subscriptions 9.5.0.
	 */
	#[Test]
	public function subscription_outside_a_change_request_is_neither_charged_nor_changed(): void {
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = false;

		$result = $this->pay( $this->subscription( self::USER_ID, '1000' ), '22' );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [], Payjp_API::$post_calls );
		$this->assertCount( 1, $this->notices );
	}

	// ── keep_payment_method_without_usable_card() ────────────────────────────

	#[Test]
	public function payment_method_is_switched_for_a_usable_card(): void {
		$_POST['wc-payjp_card-payment-token'] = '22';

		$this->assertTrue( Payjp_Subscriptions::keep_payment_method_without_usable_card( true, 'payjp_card', $this->subscription() ) );
	}

	#[Test]
	#[DataProvider( 'unusable_selections' )]
	public function payment_method_is_kept_without_a_usable_card( ?string $token_id ): void {
		if ( null !== $token_id ) {
			$_POST['wc-payjp_card-payment-token'] = $token_id;
		}

		$this->assertFalse( Payjp_Subscriptions::keep_payment_method_without_usable_card( true, 'payjp_card', $this->subscription() ) );
	}

	#[Test]
	public function other_gateways_are_not_affected(): void {
		$this->assertTrue( Payjp_Subscriptions::keep_payment_method_without_usable_card( true, 'other', $this->subscription() ) );
	}

	/**
	 * WooCommerce Subscriptions applies the same filter to render the form.
	 */
	#[Test]
	public function rendering_the_form_is_not_affected(): void {
		Functions\when( 'doing_action' )->justReturn( false );

		$this->assertTrue( Payjp_Subscriptions::keep_payment_method_without_usable_card( true, 'payjp_card', $this->subscription() ) );
	}

	/**
	 * WooCommerce Subscriptions passes three arguments to the filter. The process is
	 * separate because the class must not exist for the other tests.
	 */
	#[Test]
	#[RunInSeparateProcess]
	public function filter_is_registered_with_its_three_arguments(): void {
		class_alias( \stdClass::class, 'WC_Subscriptions' );
		Filters\expectAdded( 'woocommerce_subscriptions_update_payment_via_pay_shortcode' )
			->once()
			->with( [ Payjp_Subscriptions::class, 'keep_payment_method_without_usable_card' ], 10, 3 );

		Payjp_Subscriptions::init();

		$this->addToAssertionCount( 1 );
	}

	// ── ¥0 order (free trial) ────────────────────────────────────────────────

	/**
	 * A ¥0 order whose subscription records its meta in $this->meta.
	 *
	 * @param int    $completions Expected calls of payment_complete().
	 * @param string $status      Order status.
	 * @return WC_Order&Mockery\MockInterface
	 */
	private function free_order( int $completions, string $status = 'pending' ) {
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( true );
		Functions\when( 'wcs_get_subscriptions_for_order' )->justReturn( [ $this->subscription() ] );

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_total' )->andReturn( '0' );
		$order->shouldReceive( 'has_status' )->andReturnUsing( static fn( $statuses ): bool => in_array( $status, (array) $statuses, true ) );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'get_payment_method' )->andReturn( 'payjp_card' );
		$order->shouldReceive( 'set_payment_method' );
		$order->shouldReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'get_checkout_order_received_url' )->andReturn( 'https://example.com/received' );
		$order->shouldReceive( 'payment_complete' )->times( $completions )->andReturnUsing(
			function (): void {
				$this->assertSame( 'pm_selected', $this->meta['_payjp_payment_method_id'] ?? null, 'The card is recorded before the subscription is activated.' );
			}
		);
		return $order;
	}

	#[Test]
	public function free_order_records_the_selected_card_on_the_subscription(): void {
		$result = $this->pay( $this->free_order( 1 ), '22' );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'pm_selected', $this->meta['_payjp_payment_method_id'] );
		$this->assertSame( 'cus_1', $this->meta['_payjp_customer_id'] );
		$this->assertSame( [], Payjp_API::$post_calls );
	}

	#[Test]
	#[DataProvider( 'unusable_selections' )]
	public function free_order_without_a_usable_card_is_not_completed( ?string $token_id ): void {
		$result = $this->pay( $this->free_order( 0 ), $token_id );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( [], $this->meta );
	}

	/**
	 * WooCommerce's payment_complete() would move a cancelled order to processing.
	 */
	#[Test]
	public function free_order_that_can_no_longer_be_paid_is_left_as_it_is(): void {
		$result = $this->pay( $this->free_order( 0, 'cancelled' ), '22' );

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( [], $this->meta );
		$this->assertSame( [ 'This order can no longer be paid.' ], $this->notices );
	}
}
