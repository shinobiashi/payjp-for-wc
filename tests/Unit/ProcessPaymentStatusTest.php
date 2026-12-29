<?php
/**
 * Unit tests for issue #79: process_payment() refuses an order that a PAY.JP
 * payment could not complete, or that is already paid, before asking PAY.JP for
 * anything.
 *
 * WooCommerce lets the customer pay while WC_Order::needs_payment() is true. It
 * reads only woocommerce_valid_order_statuses_for_payment, so an order in a status
 * the store adds to that filter alone was charged first and refused afterwards.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;
use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_API;
use Payjp_Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Gateway_Payjp;
use WC_Gateway_Payjp_Card;
use WC_Gateway_Payjp_Paypay;
use WC_Order;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;

/**
 * Tests for the order check at the start of process_payment().
 */
class ProcessPaymentStatusTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	private const USER_ID  = 5;
	private const TOKEN_ID = 7;
	private const REFUSED  = 'This order can no longer be paid.';

	/**
	 * Notices shown to the customer.
	 *
	 * @var string[]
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
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.com/return' );
		Functions\when( 'wc_get_checkout_url' )->justReturn( 'https://example.com/checkout' );
		Functions\when( 'get_current_user_id' )->justReturn( self::USER_ID );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'wcs_order_contains_subscription' )->justReturn( false );
		Functions\when( 'wcs_is_manual_renewal_required' )->justReturn( false );
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_public_key' => 'pk_test_x',
				'test_secret_key' => 'sk_test_x',
				'enabled_methods' => [ 'card', 'paypay' ],
			]
		);
		Functions\when( 'wc_add_notice' )->alias(
			function ( string $message ): void {
				$this->notices[] = $message;
			}
		);

		$token = new WC_Payment_Token_CC();
		$token->set_token( 'pm_1' );
		$token->set_gateway_id( 'payjp_card' );
		$token->set_user_id( self::USER_ID );
		WC_Payment_Tokens::reset();
		WC_Payment_Tokens::$customer_tokens[ self::TOKEN_ID ] = $token;

		$_POST         = [];
		$this->notices = [];
		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		// A saved card that needs 3-D Secure goes to the order-pay page, as a new card does.
		Payjp_API::$post_response = [
			'id'            => 'pflw_1',
			'client_secret' => 'cs_1',
			'status'        => 'requires_action',
		];
	}

	protected function tearDown(): void {
		$_POST = [];
		WC_Payment_Tokens::reset();
		Payjp_API::reset();
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Add 'quote-accepted' to the WooCommerce payment status filters.
	 *
	 * @param bool $for_payment  Add it to the filter needs_payment() reads.
	 * @param bool $for_complete Add it to the filter payment_complete() reads.
	 */
	private function add_store_status( bool $for_payment, bool $for_complete ): void {
		$add = static fn( bool $added ): callable => static fn( array $statuses ): array => $added ? array_merge( $statuses, [ 'quote-accepted' ] ) : $statuses;
		Filters\expectApplied( 'woocommerce_valid_order_statuses_for_payment' )->andReturnUsing( $add( $for_payment ) );
		Filters\expectApplied( 'woocommerce_valid_order_statuses_for_payment_complete' )->andReturnUsing( $add( $for_complete ) );
	}

	/**
	 * Build a ¥1,000 order.
	 *
	 * @param string $status         Order status without the wc- prefix.
	 * @param string $transaction_id Transaction ID; an order that has one also has a paid date.
	 *                               Cancelling the order refunded 'pflw_refunded', and in
	 *                               1.0.3 or earlier 'pflw_legacy'.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function order( string $status, string $transaction_id = '' ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_id' )->andReturn( 1 );
		$order->shouldReceive( 'get_order_key' )->andReturn( 'wc_order_key' );
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$order->shouldReceive( 'get_date_paid' )->andReturn( '' === $transaction_id ? null : new \DateTimeImmutable() );
		$order->shouldReceive( 'get_meta' )->andReturnUsing(
			static fn( string $key ): string => '_payjp_cancel_refund_processed_pflw_refunded' === $key
				|| ( '_payjp_cancel_refund_processed' === $key && 'pflw_legacy' === $transaction_id ) ? '1' : ''
		);
		$order->shouldReceive( 'get_checkout_payment_url' )->andReturn( 'https://example.com/pay' );
		return $order;
	}

	/**
	 * Start a payment for the order.
	 *
	 * @param WC_Order                       $order         Order to pay.
	 * @param class-string<WC_Gateway_Payjp> $gateway_class Gateway class.
	 * @param bool                           $saved_card    Whether a saved card is selected.
	 * @return array{result: string, redirect?: string}
	 */
	private function pay( WC_Order $order, string $gateway_class, bool $saved_card ): array {
		Functions\when( 'wc_get_order' )->justReturn( $order );
		if ( $saved_card ) {
			$_POST['wc-payjp_card-payment-token'] = (string) self::TOKEN_ID;
		}
		return ( new $gateway_class() )->process_payment( 1 );
	}

	/**
	 * The three ways to start a payment.
	 *
	 * @return array<string, array{class-string<WC_Gateway_Payjp>, bool}>
	 */
	public static function payments(): array {
		return [
			'new card'   => [ WC_Gateway_Payjp_Card::class, false ],
			'saved card' => [ WC_Gateway_Payjp_Card::class, true ],
			'paypay'     => [ WC_Gateway_Payjp_Paypay::class, false ],
		];
	}

	/**
	 * Combine each payment with the given orders.
	 *
	 * @param array<string, array<int, mixed>> $orders Order arguments by name.
	 * @return array<string, array<int, mixed>>
	 */
	private static function with_payments( array $orders ): array {
		$cases = [];
		foreach ( self::payments() as $payment => $payment_args ) {
			foreach ( $orders as $order => $order_args ) {
				$cases[ "$payment, $order" ] = [ ...$payment_args, ...$order_args ];
			}
		}
		return $cases;
	}

	/**
	 * Orders that must not reach PAY.JP: status, transaction ID, and whether the
	 * status is in each filter.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function refused_orders(): array {
		return self::with_payments(
			[
				'status in the payment filter only'   => [ 'quote-accepted', '', true, false ],
				'status in the complete filter only'  => [ 'quote-accepted', '', false, true ],
				'cancelled'                           => [ 'cancelled', '', false, false ],
				'draft'                               => [ 'checkout-draft', '', false, false ],
				'paid, now in a status in both filters' => [ 'quote-accepted', 'pflw_0', true, true ],
				// The flag of 1.0.3 does not say which flow was refunded.
				'refund flag without a flow, status in both filters' => [ 'quote-accepted', 'pflw_legacy', true, true ],
			]
		);
	}

	/**
	 * Nothing is sent to PAY.JP, and the order is left as it is.
	 *
	 * @param class-string<WC_Gateway_Payjp> $gateway_class  Gateway class.
	 * @param bool                           $saved_card     Whether a saved card is selected.
	 * @param string                         $status         Order status.
	 * @param string                         $transaction_id Transaction ID of the order.
	 * @param bool                           $for_payment    Status is in the payment filter.
	 * @param bool                           $for_complete   Status is in the payment-complete filter.
	 */
	#[Test]
	#[DataProvider( 'refused_orders' )]
	public function order_that_cannot_be_paid_is_refused_before_the_request( string $gateway_class, bool $saved_card, string $status, string $transaction_id, bool $for_payment, bool $for_complete ): void {
		$this->add_store_status( $for_payment, $for_complete );
		$order = $this->order( $status, $transaction_id );
		$order->shouldNotReceive( 'set_payment_method' );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldNotReceive( 'save' );

		$result = $this->pay( $order, $gateway_class, $saved_card );

		$this->assertSame( [ 'result' => 'failure' ], $result );
		$this->assertSame( [ self::REFUSED ], $this->notices );
		$this->assertSame( [], Payjp_API::$post_calls );
	}

	/**
	 * Orders that can be paid, with the arguments of refused_orders().
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function payable_orders(): array {
		return self::with_payments(
			[
				'pending'                  => [ 'pending', '', false, false ],
				'failed'                   => [ 'failed', '', false, false ],
				'on hold'                  => [ 'on-hold', '', false, false ],
				'status in both filters'   => [ 'quote-accepted', '', true, true ],
				// Cancelled, refunded automatically, and reopened by the store.
				'refunded, status in both filters' => [ 'quote-accepted', 'pflw_refunded', true, true ],
				// Set back to pending by the store, to take another payment.
				'paid, now pending'        => [ 'pending', 'pflw_0', false, false ],
			]
		);
	}

	/**
	 * A payment is started as before.
	 *
	 * @param class-string<WC_Gateway_Payjp> $gateway_class  Gateway class.
	 * @param bool                           $saved_card     Whether a saved card is selected.
	 * @param string                         $status         Order status.
	 * @param string                         $transaction_id Transaction ID of the order.
	 * @param bool                           $for_payment    Status is in the payment filter.
	 * @param bool                           $for_complete   Status is in the payment-complete filter.
	 */
	#[Test]
	#[DataProvider( 'payable_orders' )]
	public function order_that_can_be_paid_gets_a_payment_flow( string $gateway_class, bool $saved_card, string $status, string $transaction_id, bool $for_payment, bool $for_complete ): void {
		$this->add_store_status( $for_payment, $for_complete );
		$order = $this->order( $status, $transaction_id );
		$order->shouldReceive( 'set_payment_method' );
		$order->shouldReceive( 'set_payment_method_title' );
		$order->shouldReceive( 'update_meta_data' );
		$order->shouldReceive( 'save', 'read_meta_data' );

		$result = $this->pay( $order, $gateway_class, $saved_card );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( [], $this->notices );
		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}

	/**
	 * Transaction ID of the order, and whether the log says it is already paid.
	 *
	 * @return array<string, array{string, bool, string}>
	 */
	public static function logged_orders(): array {
		return [
			'status in the payment filter only' => [ '', false, 'no' ],
			'already paid'                      => [ 'pflw_0', true, 'yes' ],
		];
	}

	/**
	 * The customer's notice does not say why the order was refused; the log does.
	 *
	 * @param string $transaction_id Transaction ID of the order.
	 * @param bool   $for_complete   Status is in the payment-complete filter.
	 * @param string $already_paid   Logged reason.
	 */
	#[Test]
	#[DataProvider( 'logged_orders' )]
	public function refusal_is_logged_with_the_status_and_the_reason( string $transaction_id, bool $for_complete, string $already_paid ): void {
		$this->add_store_status( true, $for_complete );
		Functions\when( 'wc_get_order' )->justReturn( $this->order( 'quote-accepted', $transaction_id ) );

		$logger = Mockery::mock( JP4WC_Logger::class );
		$logger->shouldReceive( 'log_event' )->once()->with(
			'payment_refused',
			1,
			[
				'order_status' => 'quote-accepted',
				'already_paid' => $already_paid,
			]
		);
		$gateway = Mockery::mock( WC_Gateway_Payjp_Paypay::class )->makePartial()->shouldAllowMockingProtectedMethods();
		$gateway->shouldReceive( 'get_logger' )->andReturn( $logger );

		$this->assertSame( [ 'result' => 'failure' ], $gateway->process_payment( 1 ) );
	}
}
