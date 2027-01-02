<?php
/**
 * Unit tests for issue #57: the renewal charge carries an Idempotency-Key.
 *
 * WooCommerce Subscriptions can fire the renewal hook for one renewal order more
 * than once at a time, and the status checks do not lock anything. The charge sends
 * an Idempotency-Key made from the order ID, an attempt counter, the amount and the
 * PaymentMethod, so PAY.JP runs overlapping calls once. PAY.JP keeps a key for at
 * least 24 hours and replays declines too, so the attempt moves on once the charge
 * has ended, and only then. A succeeded flow still reads succeeded after a refund,
 * so a charge that got no answer moves the attempt on as well. A call that gets the
 * flow another call has already completed the order with must not refund it.
 *
 * A failed charge is recorded on the order read again. When another call failed that
 * order during the charge, its status no longer changes, so the failure is passed to
 * WooCommerce Subscriptions directly and the automatic retry still schedules the next
 * one (#63).
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_API;
use Payjp_Settings;
use Payjp_Subscriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Order;
use WC_Payment_Tokens;
use WC_Subscription;

/**
 * Tests for the Idempotency-Key of the renewal charge.
 */
class SubscriptionRenewalIdempotencyTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	/**
	 * Meta key of the attempt counter.
	 */
	private const ATTEMPT_META = '_payjp_renewal_attempt';

	/**
	 * Key sent with the first charge of renewal order 5 for 1000 yen on pm_1.
	 */
	private const FIRST_KEY = 'payjp-for-wc-renewal-5-0-1000-pm_1';

	/**
	 * Meta of the renewal order, shared by the mocks that stand for it.
	 *
	 * @var array<string, mixed>
	 */
	private array $meta = array();

	/**
	 * What happened to the renewal order, in order.
	 *
	 * @var list<string>
	 */
	private array $events = array();

	/**
	 * Notes added to the order read again.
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
	 * Subscription of the renewal order.
	 *
	 * @var WC_Subscription&\Mockery\MockInterface
	 */
	private WC_Subscription $subscription;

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
				'alert_email'     => 'ops@example.com',
			]
		);
		Functions\when( 'get_user_meta' )->justReturn( 'cus_1' );
		Functions\when( 'clean_post_cache' )->justReturn();
		Functions\when( 'as_unschedule_action' )->justReturn( 0 );

		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();

		$this->subscription = Mockery::mock( WC_Subscription::class );
		$this->subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( 'pm_1' );
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn( [ $this->subscription ] );
		Functions\when( 'wcs_is_order_last_renewal_of_subscription' )->justReturn( true );
		Payjp_API::$get_responses['/payment_methods/pm_1'] = [
			'id'          => 'pm_1',
			'customer_id' => 'cus_1',
			'detached_at' => null,
		];

		$this->meta   = array();
		$this->events = array();
	}

	protected function tearDown(): void {
		OrderUtil::reset();
		Payjp_Settings::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build renewal order 5 in the given status. Its meta lives in $this->meta, so
	 * that a second call for the same order reads what the first one saved, and
	 * what is done to it is recorded in $this->events.
	 *
	 * @param string $status Order status without the wc- prefix.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function renewal_order( string $status = 'pending' ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$order->shouldReceive( 'get_id' )->andReturn( 5 );
		$order->shouldReceive( 'get_status' )->andReturn( $status );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$order->shouldReceive( 'is_paid' )->andReturn( in_array( $status, [ 'processing', 'completed' ], true ) );
		$order->shouldReceive( 'get_currency' )->andReturn( 'JPY' );
		$order->shouldReceive( 'get_customer_id' )->andReturn( 7 );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( '' )->byDefault();
		$order->shouldReceive( 'read_meta_data' );
		$order->shouldReceive( 'get_data_store' )->andReturn(
			new class() {
				public function get_current_class_name(): string {
					return static::class;
				}
			}
		);
		$order->shouldReceive( 'get_meta' )->andReturnUsing( fn( string $key ): mixed => $this->meta[ $key ] ?? '' )->byDefault();
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( string $key, mixed $value ): void {
				$this->meta[ $key ] = $value;
				$this->events[]     = 'update_meta_data:' . $key;
			}
		);
		$order->shouldReceive( 'delete_meta_data' );
		$order->shouldReceive( 'save' )->andReturnUsing(
			function (): void {
				$this->events[] = 'save';
			}
		)->byDefault();
		$order->shouldReceive( 'payment_complete' )->andReturnUsing(
			function ( string $flow_id ): void {
				$this->events[] = 'payment_complete:' . $flow_id;
			}
		)->byDefault();
		$order->shouldReceive( 'update_status' )->andReturnUsing(
			function ( string $status ): void {
				$this->events[] = 'update_status:' . $status;
			}
		)->byDefault();
		$order->shouldReceive( 'add_order_note' )->byDefault();
		Functions\when( 'wc_get_order' )->justReturn( $order );
		return $order;
	}

	/**
	 * Idempotency-Keys sent with the renewal charges, in order.
	 *
	 * @return list<string>
	 */
	private static function charge_keys(): array {
		$keys = array();
		foreach ( Payjp_API::$post_calls as $call ) {
			if ( '/payment_flows' === $call['endpoint'] ) {
				$keys[] = $call['idempotency_key'];
			}
		}
		return $keys;
	}

	/**
	 * Answer the renewal charge with a succeeded flow.
	 */
	private static function charge_succeeds(): void {
		Payjp_API::$post_responses['/payment_flows'] = [
			'id'     => 'pflw_r',
			'amount' => 1000,
			'currency' => 'jpy',
			'status' => 'succeeded',
		];
	}

	// ── The key ──────────────────────────────────────────────────────────────

	/**
	 * The first charge sends the key of attempt 0, made from the renewal order,
	 * the amount and the PaymentMethod.
	 */
	#[Test]
	public function first_charge_sends_the_key_of_attempt_zero(): void {
		self::charge_succeeds();

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->renewal_order() );

		$this->assertSame( [ self::FIRST_KEY ], self::charge_keys() );
	}

	/**
	 * Calls for the same renewal that read the order before either has an answer
	 * send the same key, so PAY.JP charges once.
	 */
	#[Test]
	public function calls_that_overlap_send_the_same_key(): void {
		self::charge_succeeds();
		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->renewal_order() );
		$this->assertSame( '1', $this->meta[ self::ATTEMPT_META ] );

		// The second call read its copy of the order before the first charge ended.
		$second = $this->renewal_order();
		$second->shouldReceive( 'get_meta' )->with( self::ATTEMPT_META )->andReturn( '' );
		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $second );

		$this->assertSame( [ self::FIRST_KEY, self::FIRST_KEY ], self::charge_keys() );
	}

	/**
	 * A stored attempt is used, and a different amount gives a different key, so
	 * that one key always carries one request body.
	 */
	#[Test]
	public function key_holds_the_stored_attempt_and_the_amount(): void {
		self::charge_succeeds();
		$this->meta[ self::ATTEMPT_META ] = '3';

		Payjp_Subscriptions::handle_scheduled_payment( 1500.0, $this->renewal_order() );

		$this->assertSame( [ 'payjp-for-wc-renewal-5-3-1500-pm_1' ], self::charge_keys() );
	}

	/**
	 * Characters PAY.JP does not accept in a key are left out of the PaymentMethod part.
	 */
	#[Test]
	public function key_leaves_out_characters_pay_jp_does_not_accept(): void {
		self::charge_succeeds();
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( 'pm_1/x y' );
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->justReturn( [ $subscription ] );
		Payjp_API::$get_responses['/payment_methods/pm_1%2Fx%20y'] = [
			'id'          => 'pm_1/x y',
			'customer_id' => 'cus_1',
			'detached_at' => null,
		];

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->renewal_order() );

		$this->assertSame( [ 'payjp-for-wc-renewal-5-0-1000-pm_1xy' ], self::charge_keys() );
	}

	// ── When the attempt moves on ───────────────────────────────────────────

	/**
	 * A completed renewal moves the attempt on, after payment_complete(): a call
	 * that reads the order before then still gets this charge back.
	 */
	#[Test]
	public function completed_renewal_moves_the_attempt_on_after_payment_complete(): void {
		self::charge_succeeds();

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->renewal_order() );

		$this->assertSame( '1', $this->meta[ self::ATTEMPT_META ] );
		$completed = array_search( 'payment_complete:pflw_r', $this->events, true );
		$advanced  = array_search( 'update_meta_data:' . self::ATTEMPT_META, $this->events, true );
		$this->assertIsInt( $completed );
		$this->assertIsInt( $advanced );
		$this->assertGreaterThan( $completed, $advanced );
		$this->assertSame( 'save', $this->events[ $advanced + 1 ] );
	}

	/**
	 * Failed charges: answers PAY.JP keeps for the key (400, 402, 404, 500), one it
	 * does not (422), and no answer at all (a transport error, 502, 503, 504).
	 *
	 * @return array<string, array{int}>
	 */
	public static function failure_provider(): array {
		return [
			'400 bad request'         => [ 400 ],
			'402 card declined'       => [ 402 ],
			'404 not found'           => [ 404 ],
			'422 validation'          => [ 422 ],
			'500 internal error'      => [ 500 ],
			'no response'             => [ 0 ],
			'502 bad gateway'         => [ 502 ],
			'503 service unavailable' => [ 503 ],
			'504 gateway timeout'     => [ 504 ],
		];
	}

	/**
	 * A failed charge fails the renewal and moves the attempt on, so that the retry
	 * is charged again: with the same key PAY.JP would give the same error, or the
	 * first result of a charge that got no answer, which reads succeeded even if the
	 * charge was refunded in the PAY.JP dashboard meanwhile.
	 *
	 * @param int $status Exception code: HTTP status, or 0 for no response.
	 */
	#[Test]
	#[DataProvider( 'failure_provider' )]
	public function failed_charge_moves_the_attempt_on( int $status ): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', $status );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->renewal_order() );
		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->renewal_order( 'failed' ) );

		$this->assertContains( 'update_status:failed', $this->events );
		$this->assertSame( [ self::FIRST_KEY, 'payjp-for-wc-renewal-5-1-1000-pm_1' ], self::charge_keys() );
	}

	/**
	 * A flow that does not succeed (3-D Secure cannot be completed in a renewal) is
	 * an answer too.
	 */
	#[Test]
	public function flow_that_does_not_succeed_moves_the_attempt_on(): void {
		Payjp_API::$post_responses['/payment_flows'] = [
			'id'     => 'pflw_r',
			'status' => 'requires_action',
		];

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $this->renewal_order() );

		$this->assertSame( '1', $this->meta[ self::ATTEMPT_META ] );
		$this->assertContains( 'update_status:failed', $this->events );
		$this->assertNotContains( 'payment_complete:pflw_r', $this->events );
	}

	/**
	 * A 409 means PAY.JP gave up waiting for an earlier request with this key. That
	 * request records the result, so this call only leaves a note.
	 */
	#[Test]
	public function charge_still_in_progress_leaves_the_order_as_it_is(): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Idempotent request timed out.', 409 );
		$order = $this->renewal_order();
		$order->shouldReceive( 'add_order_note' )->once()->with(
			Mockery::pattern( '/^PAY\.JP: This renewal payment was not processed because another request for the same renewal charge is still in progress.*Error: Idempotent request timed out\.$/' )
		);

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], $this->events );
		$this->assertArrayNotHasKey( self::ATTEMPT_META, $this->meta );
	}

	/**
	 * The attempt never moves back: a copy of the order read before another call
	 * moved it on still writes the next one after the stored value.
	 */
	#[Test]
	public function attempt_never_moves_back(): void {
		self::charge_succeeds();
		$this->meta[ self::ATTEMPT_META ] = '2';
		$order                            = $this->renewal_order();
		$stored                           = $this->renewal_order();
		$stored->shouldReceive( 'get_meta' )->with( self::ATTEMPT_META )->andReturn( '4' );
		Functions\when( 'wc_get_order' )->justReturn( $stored );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ 'payjp-for-wc-renewal-5-2-1000-pm_1' ], self::charge_keys() );
		$this->assertSame( '5', $this->meta[ self::ATTEMPT_META ] );
	}

	// ── A failed charge is recorded on the order read again ─────────────────

	/**
	 * Charges that do not succeed: one PAY.JP refuses, and a flow that cannot
	 * complete in a renewal.
	 *
	 * @return array<string, array{RuntimeException|array<string, string>, string}>
	 */
	public static function failed_charge_provider(): array {
		return [
			'charge refused'           => [ new RuntimeException( 'Card declined.', 402 ), 'Card declined.' ],
			'flow that does not succeed' => [
				[
					'id'     => 'pflw_r',
					'status' => 'requires_action',
				],
				'PAY.JP: Renewal payment failed or requires additional authentication.',
			],
		];
	}

	/**
	 * The admin "Retry Renewal Payment" read the order while it was failed (with a
	 * retry rule that leaves the order failed); the automatic retry has set it to
	 * pending since. The failure is recorded on the stored order, so it changes to
	 * failed and WooCommerce Subscriptions records the failure.
	 *
	 * @param RuntimeException|array<string, string> $response Answer to the charge.
	 * @param string                                  $note     Note left on the order.
	 */
	#[Test]
	#[DataProvider( 'failed_charge_provider' )]
	public function failed_charge_is_recorded_on_the_order_read_again( RuntimeException|array $response, string $note ): void {
		Payjp_API::$post_responses['/payment_flows'] = $response;
		$order = $this->renewal_order( 'failed' );
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );
		$stored = $this->renewal_order( 'pending' );
		$stored->shouldReceive( 'update_status' )->once()->with( 'failed', $note );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );
	}

	/**
	 * Another call moved the attempt on while this one charged. The failed charge
	 * moves it on from the stored value, not from the copy read before the charge.
	 *
	 * @param RuntimeException|array<string, string> $response Answer to the charge.
	 */
	#[Test]
	#[DataProvider( 'failed_charge_provider' )]
	public function failed_charge_moves_on_from_the_stored_attempt( RuntimeException|array $response ): void {
		Payjp_API::$post_responses['/payment_flows'] = $response;
		$this->meta[ self::ATTEMPT_META ] = '2';
		$order                            = $this->renewal_order();
		$order->shouldReceive( 'get_meta' )->with( self::ATTEMPT_META )->andReturn( '0' );
		$order->shouldNotReceive( 'update_meta_data' );
		$this->renewal_order();

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ self::FIRST_KEY ], self::charge_keys() );
		$this->assertSame( '3', $this->meta[ self::ATTEMPT_META ] );
	}

	/**
	 * Statuses an order can reach during the charge in which it can no longer be
	 * paid: cancelled by an administrator, or paid in another way.
	 *
	 * @return array<string, array{string}>
	 */
	public static function closed_status_provider(): array {
		return [
			'cancelled'  => [ 'cancelled' ],
			'processing' => [ 'processing' ],
		];
	}

	/**
	 * An order cancelled or paid during a failed charge keeps its status: failed,
	 * it could be paid again. It receives the note only.
	 *
	 * @param string $status Status of the order read again.
	 */
	#[Test]
	#[DataProvider( 'closed_status_provider' )]
	public function failed_charge_on_an_order_closed_meanwhile_keeps_its_status( string $status ): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', 402 );
		$order = $this->renewal_order();
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );
		$stored = $this->renewal_order( $status );
		$stored->shouldReceive( 'add_order_note' )->once()->with( 'Card declined.' );
		$stored->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( '1', $this->meta[ self::ATTEMPT_META ] );
	}

	/**
	 * An order deleted during a failed charge receives nothing.
	 */
	#[Test]
	public function failed_charge_on_a_deleted_order_records_nothing(): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', 402 );
		$order = $this->renewal_order();
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );
		Functions\when( 'wc_get_order' )->justReturn( false );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [], $this->events );
	}

	// ── A failure on an order another call failed meanwhile (#63) ───────────

	/**
	 * Charges that do not succeed, with the note each leaves: one PAY.JP refuses, a
	 * flow that cannot complete in a renewal, and one that got no answer.
	 *
	 * @return array<string, array{RuntimeException|array<string, string>, string}>
	 */
	public static function failure_passed_on_provider(): array {
		return [
			'charge refused'             => [ new RuntimeException( 'Card declined.', 402 ), 'Card declined.' ],
			'flow that does not succeed' => [
				[
					'id'     => 'pflw_r',
					'status' => 'requires_action',
				],
				'PAY.JP: Renewal payment failed or requires additional authentication.',
			],
			'no answer'                  => [ new RuntimeException( 'Could not reach PAY.JP.', 0 ), 'Could not reach PAY.JP.' ],
		];
	}

	/**
	 * The automatic retry read the order as pending; the admin "Retry Renewal Payment"
	 * failed it during this charge. The status no longer changes, so the failure is
	 * passed to WooCommerce Subscriptions with the order read again: its retry rule
	 * then sets that order back to pending and schedules the next retry.
	 *
	 * @param RuntimeException|array<string, string> $response Answer to the charge.
	 * @param string                                  $note     Note left on the order.
	 */
	#[Test]
	#[DataProvider( 'failure_passed_on_provider' )]
	public function failure_on_an_order_failed_meanwhile_is_passed_to_subscriptions( RuntimeException|array $response, string $note ): void {
		Payjp_API::$post_responses['/payment_flows'] = $response;
		$order = $this->renewal_order( 'pending' );
		$order->shouldNotReceive( 'add_order_note' );
		$order->shouldNotReceive( 'update_status' );
		$stored = $this->renewal_order( 'failed' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( $note );
		$stored->shouldNotReceive( 'update_status' );
		$this->subscription->shouldReceive( 'payment_failed_for_related_order' )
			->once()
			->with( 'on-hold', Mockery::on( static fn( mixed $related ): bool => $related === $stored ) );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( '1', $this->meta[ self::ATTEMPT_META ] );
	}

	/**
	 * WooCommerce Subscriptions throws when it cannot set a status (a retry rule
	 * putting a subscription cancelled meanwhile on hold). The renewal hook does not
	 * throw; the order keeps a note naming the subscription and the error.
	 */
	#[Test]
	public function failure_that_subscriptions_cannot_record_leaves_a_note(): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', 402 );
		$order  = $this->renewal_order( 'pending' );
		$stored = $this->renewal_order( 'failed' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( 'Card declined.' );
		$stored->shouldReceive( 'add_order_note' )->once()->with(
			'PAY.JP: WooCommerce Subscriptions could not record this failed renewal payment for subscription #9. Error: Unable to change subscription status to "on-hold".'
		);
		$this->subscription->shouldReceive( 'get_id' )->andReturn( 9 );
		$this->subscription->shouldReceive( 'payment_failed_for_related_order' )
			->once()
			->andThrow( new \Exception( 'Unable to change subscription status to "on-hold".' ) );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( '1', $this->meta[ self::ATTEMPT_META ] );
	}

	/**
	 * WooCommerce Subscriptions records a failure only for a subscription's latest
	 * renewal order. A failure on an older one is not passed on either.
	 */
	#[Test]
	public function failure_on_a_renewal_that_is_not_the_latest_is_not_passed_on(): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', 402 );
		Functions\when( 'wcs_is_order_last_renewal_of_subscription' )->justReturn( false );
		$order  = $this->renewal_order( 'pending' );
		$stored = $this->renewal_order( 'failed' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( 'Card declined.' );
		$stored->shouldNotReceive( 'update_status' );
		$this->subscription->shouldNotReceive( 'payment_failed_for_related_order' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );
	}

	/**
	 * The admin "Retry Renewal Payment" on a renewal that was already failed: the
	 * failure was recorded when it failed, so this one only leaves the note (#47).
	 */
	#[Test]
	public function failure_on_an_order_failed_before_the_charge_only_adds_the_note(): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', 402 );
		$order = $this->renewal_order( 'failed' );
		$order->shouldNotReceive( 'add_order_note' );
		$stored = $this->renewal_order( 'failed' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( 'Card declined.' );
		$stored->shouldNotReceive( 'update_status' );
		$this->subscription->shouldNotReceive( 'payment_failed_for_related_order' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );
	}

	/**
	 * WooCommerce Subscriptions before 7.9.0 has no payment_failed_for_related_order().
	 * The order keeps the note, and nothing else is called.
	 */
	#[Test]
	public function failure_is_not_passed_on_to_subscriptions_before_7_9(): void {
		Payjp_API::$post_responses['/payment_flows'] = new RuntimeException( 'Card declined.', 402 );
		// The first lookup resolves the card to charge; the one after the failure gets
		// a subscription without the method.
		$answers = [ [ $this->subscription ], [ Mockery::mock( WC_Order::class ) ] ];
		Functions\when( 'wcs_get_subscriptions_for_renewal_order' )->alias(
			static function () use ( &$answers ): array {
				return array_shift( $answers ) ?? [];
			}
		);
		$order  = $this->renewal_order( 'pending' );
		$stored = $this->renewal_order( 'failed' );
		$stored->shouldReceive( 'add_order_note' )->once()->with( 'Card declined.' );
		$stored->shouldNotReceive( 'update_status' );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );
	}

	// ── A call that gets the flow another call completed the order with ─────

	/**
	 * Statuses a renewal completed with the flow can be in when read again: paid,
	 * and cancelled by an administrator since (its cancellation refunds the flow).
	 *
	 * @return array<string, array{string}>
	 */
	public static function completed_by_flow_provider(): array {
		return [
			'processing' => [ 'processing' ],
			'completed'  => [ 'completed' ],
			'cancelled'  => [ 'cancelled' ],
		];
	}

	/**
	 * The overlapping call gets the same succeeded flow from PAY.JP. The order read
	 * again already has it as its payment, so it is neither refunded nor completed
	 * again, and the note tells the administrator.
	 *
	 * @param string $status Status of the order read again.
	 */
	#[Test]
	#[DataProvider( 'completed_by_flow_provider' )]
	public function flow_another_call_completed_the_order_with_is_not_refunded( string $status ): void {
		self::charge_succeeds();
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		$order = $this->renewal_order();
		$order->shouldNotReceive( 'add_order_note' );

		$stored = Mockery::mock( WC_Order::class );
		$stored->shouldReceive( 'get_total' )->andReturn( '1000' )->byDefault();
		$stored->shouldReceive( 'get_currency' )->andReturn( 'JPY' )->byDefault();
		$stored->shouldReceive( 'get_id' )->andReturn( 5 );
		$stored->shouldReceive( 'read_meta_data' )->once()->with( true );
		$stored->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		$stored->shouldReceive( 'is_paid' )->andReturn( 'cancelled' !== $status );
		$stored->shouldReceive( 'get_meta' )->with( '_payjp_payment_flow_id' )->andReturn( 'pflw_r' );
		$stored->shouldReceive( 'get_transaction_id' )->andReturn( 'pflw_r' );
		$stored->shouldReceive( 'get_date_paid' )->andReturn( new \DateTimeImmutable() );
		$stored->shouldReceive( 'add_order_note' )->once()->with(
			'PAY.JP: Another request for this renewal completed it with the same charge (Payment Flow ID: pflw_r). The customer was not charged again.'
		);
		$stored->shouldNotReceive( 'payment_complete' );
		$stored->shouldNotReceive( 'update_status' );
		$stored->shouldNotReceive( 'update_meta_data' );
		$stored->shouldNotReceive( 'save' );
		Functions\when( 'wc_get_order' )->justReturn( $stored );

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}

	/**
	 * What the order can look like while the other call saves it: posts storage stores
	 * the status before the transaction ID, but the flow is on the order before both
	 * (#112). A renewal that was paid before and reopened still has the earlier
	 * transaction; the store can move paid orders to a status both payment filters list
	 * (#58), "partial-payment" here.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function being_completed_provider(): array {
		return [
			'processing'                => [ 'processing', '' ],
			'completed'                 => [ 'completed', '' ],
			'store status'              => [ 'shipped', '' ],
			'reopened'                  => [ 'processing', 'pflw_old' ],
			'reopened, payable status'  => [ 'partial-payment', 'pflw_old' ],
		];
	}

	/**
	 * The transaction ID is there after the wait: the charge is the payment on the order.
	 *
	 * @param string $status         Status of the order read again.
	 * @param string $transaction_id Transaction ID during the save.
	 */
	#[Test]
	#[DataProvider( 'being_completed_provider' )]
	public function charge_another_call_is_completing_the_order_with_is_kept( string $status, string $transaction_id ): void {
		$waits = $this->arrange_overlap( $status, [ $transaction_id, 'pflw_r' ] );

		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
		$this->assertSame( [ Payjp_Settings::ORDER_SAVE_WAIT ], $waits );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'completed it with the same charge', $this->notes[0] );
		$this->assertSame( [], $this->mails );
		$this->assertSame( [], $this->events );
	}

	/**
	 * The transaction ID does not come: the save takes longer, or the other call stopped
	 * and the order was paid in another way. The store is told; the charge is not
	 * refunded and does not replace the other payment.
	 *
	 * @param string $status         Status of the order read again.
	 * @param string $transaction_id Transaction ID of the order.
	 */
	#[Test]
	#[DataProvider( 'being_completed_provider' )]
	public function charge_that_may_not_be_on_the_order_is_reported( string $status, string $transaction_id ): void {
		foreach ( [ false, true ] as $hpos ) {
			OrderUtil::$hpos       = $hpos;
			Payjp_API::$post_calls = [];
			$this->notes           = [];
			$this->mails           = [];
			$this->meta            = [];
			$this->events          = [];

			$waits = $this->arrange_overlap( $status, [ $transaction_id ] );

			$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
			$this->assertSame( $hpos ? [] : [ Payjp_Settings::ORDER_SAVE_WAIT ], $waits );
			$this->assertCount( 1, $this->notes );
			$this->assertStringContainsString( 'NOT reflected on this order', $this->notes[0] );
			$this->assertCount( 1, $this->mails );
			$this->assertNotContains( 'payment_complete:pflw_r', $this->events );
			// A later charge must not get this flow back.
			$this->assertSame( '1', $this->meta[ self::ATTEMPT_META ] );
		}
	}

	/**
	 * The same for a renewal that was not paid before, in a store that moves paid orders
	 * to a status both payment filters list: the order is not completed a second time.
	 */
	#[Test]
	public function charge_being_completed_into_a_payable_status_is_waited_for(): void {
		$waits = $this->arrange_overlap( 'partial-payment', [ '', 'pflw_r' ] );

		$this->assertSame( [ Payjp_Settings::ORDER_SAVE_WAIT ], $waits );
		$this->assertCount( 1, $this->notes );
		$this->assertStringContainsString( 'completed it with the same charge', $this->notes[0] );
		$this->assertSame( [], $this->events );
	}

	/**
	 * The other call stopped before it completed the order, which still awaits payment
	 * in such a status: this call completes it.
	 */
	#[Test]
	public function charge_of_an_order_still_awaiting_payment_completes_it(): void {
		$this->arrange_overlap( 'partial-payment', [ '' ] );

		$this->assertSame( [ '/payment_flows' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
		$this->assertContains( 'payment_complete:pflw_r', $this->events );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * The same for an order that is still pending: there is nothing to wait for.
	 */
	#[Test]
	public function charge_of_a_pending_order_with_the_flow_completes_it_without_a_wait(): void {
		$waits = $this->arrange_overlap( 'pending', [ '' ] );

		$this->assertSame( [], $waits );
		$this->assertContains( 'payment_complete:pflw_r', $this->events );
	}

	/**
	 * A renewal that was paid before and reopened keeps that transaction and its paid
	 * date. Closed during the charge, it does not take the charge.
	 *
	 * @param string $status Status of the order read again.
	 */
	#[Test]
	#[TestWith( [ 'cancelled' ] )]
	#[TestWith( [ 'refunded' ] )]
	public function charge_of_a_reopened_order_closed_meanwhile_is_refunded( string $status ): void {
		$waits = $this->arrange_overlap( $status, [ 'pflw_old' ] );

		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
		$this->assertSame( [], $waits );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * The order was cancelled during the wait, and has no payment.
	 */
	#[Test]
	public function charge_of_an_order_cancelled_during_the_wait_is_refunded(): void {
		$this->arrange_overlap( 'shipped', [ '' ], 'cancelled' );

		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
		$this->assertSame( [], $this->mails );
	}

	/**
	 * Charge a renewal while another call stores the flow on the order.
	 *
	 * @param string       $status          Status of the order read again.
	 * @param list<string> $transaction_ids Transaction ID at each read; the last one stays.
	 * @param string       $later_status    Status from the second read on; empty for the same.
	 * @return list<int> Seconds of each wait.
	 */
	private function arrange_overlap( string $status, array $transaction_ids, string $later_status = '' ): array {
		$waits = [];
		Functions\when( 'sleep' )->alias(
			static function ( int $seconds ) use ( &$waits ): int {
				$waits[] = $seconds;
				return 0;
			}
		);
		Functions\when( 'wc_get_order_status_name' )->returnArg( 1 );
		Functions\when( 'get_bloginfo' )->justReturn( 'Shop' );
		Functions\when( 'wp_specialchars_decode' )->returnArg( 1 );
		Functions\when( 'is_email' )->justReturn( true );
		Functions\when( 'wp_mail' )->alias(
			function ( string $to, string $subject ): bool {
				$this->mails[] = $subject;
				return true;
			}
		);
		Functions\when( 'apply_filters' )->alias(
			static fn( string $hook, mixed $value ): mixed => str_starts_with( $hook, 'woocommerce_valid_order_statuses_for_payment' )
				? array_merge( $value, [ 'partial-payment' ] )
				: $value
		);
		self::charge_succeeds();
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];

		$order = $this->renewal_order();
		$reads = 0;
		$build = function () use ( $status, $later_status, $transaction_ids, &$reads ): WC_Order {
			$transaction_id = $transaction_ids[ min( $reads, count( $transaction_ids ) - 1 ) ];
			$stored         = $this->renewal_order( 0 < $reads && '' !== $later_status ? $later_status : $status );
			++$reads;
			$stored->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
			// Posts storage stores the paid date after the transaction ID, so it can still be missing.
			$stored->shouldReceive( 'get_date_paid' )->andReturn( 'pflw_old' === $transaction_id ? new \DateTimeImmutable() : null );
			$stored->shouldReceive( 'get_order_number' )->andReturn( '5' );
			$stored->shouldReceive( 'get_edit_order_url' )->andReturn( 'https://example.com/order/5' );
			$stored->shouldReceive( 'get_meta_data' )->andReturn( [] );
			$stored->shouldReceive( 'add_order_note' )->andReturnUsing(
				function ( string $note ): void {
					$this->notes[] = $note;
				}
			);
			return $stored;
		};
		// Built before the call: renewal_order() replaces wc_get_order().
		$stored = [ $build(), $build() ];
		Functions\when( 'wc_get_order' )->alias(
			static function () use ( &$stored ): WC_Order {
				return 1 < count( $stored ) ? array_shift( $stored ) : $stored[0];
			}
		);
		$this->meta['_payjp_payment_flow_id'] = 'pflw_r';

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		return $waits;
	}

	/**
	 * The order was closed before the other call completed it, or was paid with another
	 * flow: the charge is still refunded (#56).
	 *
	 * @param string $status  Status of the order read again.
	 * @param string $flow_id Flow on the order read again.
	 */
	#[Test]
	#[TestWith( [ 'cancelled', 'pflw_r' ] )]
	#[TestWith( [ 'refunded', 'pflw_r' ] )]
	#[TestWith( [ 'processing', 'pflw_page' ] )]
	#[TestWith( [ 'shipped', '' ] )]
	public function charge_that_is_not_on_the_order_is_refunded( string $status, string $flow_id ): void {
		Functions\when( 'wc_get_order_status_name' )->returnArg( 1 );
		self::charge_succeeds();
		Payjp_API::$post_responses['/payment_refunds'] = [ 'id' => 'pyre_1' ];
		$order = $this->renewal_order();
		$this->renewal_order( $status );
		$this->meta['_payjp_payment_flow_id'] = $flow_id;

		Payjp_Subscriptions::handle_scheduled_payment( 1000.0, $order );

		$this->assertSame( [ '/payment_flows', '/payment_refunds' ], array_column( Payjp_API::$post_calls, 'endpoint' ) );
	}
}
