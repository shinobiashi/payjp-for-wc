<?php
/**
 * Unit tests for issue #47: a failed renewal always leaves its reason as an order note.
 *
 * WooCommerce keeps the note passed to update_status() only when the status changes,
 * and the admin "Retry Renewal Payment" action of WooCommerce Subscriptions runs on a
 * renewal order that is already failed. Every failure branch of
 * Payjp_Subscriptions::handle_scheduled_payment() is run against an order that is
 * already failed and against a pending one.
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
use Payjp_Subscriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Order;
use WC_Payment_Tokens;
use WC_Subscription;

/**
 * Tests for the failure note of subscription renewals.
 */
class SubscriptionRenewalFailureNoteTest extends TestCase {

	// Counts the Mockery expectations as assertions: most tests here assert only them.
	use MockeryPHPUnitIntegration;

	/**
	 * WordPress user ID of the customer in these tests.
	 */
	private const USER_ID = 7;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'get_option' )->justReturn(
			[
				'test_mode'       => true,
				'test_public_key' => 'pk_test_x',
				'test_secret_key' => 'sk_test_x',
				'enabled_methods' => [ 'card', 'paypay' ],
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( 'cus_1' );
		Functions\when( 'clean_post_cache' )->justReturn();

		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
	}

	protected function tearDown(): void {
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Every failure branch of handle_scheduled_payment(), with the note it leaves.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function failure_provider(): array {
		return [
			'currency is not JPY'           => [ 'currency', '/only Japanese yen \(JPY\)\. The order currency is USD\./' ],
			'no subscription'               => [ 'no_subscription', '/No subscription found for this renewal order/' ],
			'no saved payment method'       => [ 'no_payment_method', '/No saved payment method found/' ],
			'saved card cannot be used'     => [ 'card_unusable', '/saved card for this subscription could not be used/' ],
			'Payment Flow request fails'    => [ 'request_failed', '/^Card declined\.$/' ],
			'Payment Flow does not succeed' => [ 'not_succeeded', '/failed or requires additional authentication/' ],
		];
	}

	/**
	 * Build a renewal order and the state that makes handle_scheduled_payment() take
	 * the given failure branch.
	 *
	 * @param string $failure        Key from failure_provider().
	 * @param bool   $already_failed Whether the renewal order is already failed.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function arrange( string $failure, bool $already_failed ): WC_Order {
		$subscription = Mockery::mock( WC_Subscription::class );
		if ( 'no_payment_method' === $failure ) {
			$subscription->shouldReceive( 'get_meta' )->andReturn( '' );
			$subscription->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		} else {
			$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( 'pm_1' );
		}
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn(
			'no_subscription' === $failure ? [] : [ $subscription ]
		);

		Payjp_API::$get_responses['/payment_methods/pm_1'] = [
			'id'          => 'pm_1',
			'customer_id' => 'cus_1',
			'detached_at' => 'card_unusable' === $failure ? '2026-12-11T07:50:02Z' : null,
		];
		Payjp_API::$post_responses['/payment_flows'] = 'request_failed' === $failure
			? new RuntimeException( 'Card declined.', 402 )
			: [
				'id'     => 'pflw_r',
				'status' => 'requires_action',
			];

		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_currency' )->andReturn( 'currency' === $failure ? 'USD' : 'JPY' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( self::USER_ID );
		// WooCommerce Subscriptions does not copy the transaction ID to a renewal order.
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' );
		$order->shouldReceive( 'has_status' )->with( [ 'pending', 'failed', 'on-hold' ] )->andReturn( true );
		$order->shouldReceive( 'has_status' )->with( 'failed' )->andReturn( $already_failed );
		$order->shouldNotReceive( 'payment_complete' );
		// The charge has ended, so the next attempt gets a new Idempotency-Key (#57).
		$order->shouldReceive( 'get_id' )->andReturn( 5 );
		$order->shouldReceive( 'get_meta' )->with( '_payjp_renewal_attempt' )->andReturn( '' );
		$order->shouldReceive( 'update_meta_data' )->with( '_payjp_renewal_attempt', '1' );
		$order->shouldReceive( 'save' );
		// A failed charge is recorded on the order read again (#57); here it is unchanged.
		$order->shouldReceive( 'read_meta_data' );
		Functions\when( 'wc_get_order' )->justReturn( $order );
		return $order;
	}

	/**
	 * The admin "Retry Renewal Payment" case: the status cannot change, so the note
	 * is added on its own.
	 *
	 * @param string $failure      Key from failure_provider().
	 * @param string $note_pattern Pattern the note must match.
	 */
	#[Test]
	#[DataProvider( 'failure_provider' )]
	public function already_failed_renewal_gets_the_note_without_a_status_change( string $failure, string $note_pattern ): void {
		$order = $this->arrange( $failure, true );
		$order->shouldReceive( 'add_order_note' )->once()->with( Mockery::pattern( $note_pattern ) );
		$order->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );
	}

	/**
	 * A scheduled renewal or an automatic retry: the order changes to failed with the
	 * note, as before, so WooCommerce Subscriptions still sees the status change.
	 * The note is not added a second time.
	 *
	 * @param string $failure      Key from failure_provider().
	 * @param string $note_pattern Pattern the note must match.
	 */
	#[Test]
	#[DataProvider( 'failure_provider' )]
	public function pending_renewal_changes_to_failed_with_the_note( string $failure, string $note_pattern ): void {
		$order = $this->arrange( $failure, false );
		$order->shouldReceive( 'update_status' )->once()->with( 'failed', Mockery::pattern( $note_pattern ) );
		$order->shouldNotReceive( 'add_order_note' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );
	}

	/**
	 * Failures before the charge never reach the Payment Flow API.
	 */
	#[Test]
	public function already_failed_renewal_with_a_removed_card_is_not_charged(): void {
		$order = $this->arrange( 'card_unusable', true );
		$order->shouldReceive( 'add_order_note' )->once();

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], Payjp_API::$post_calls );
	}
}
