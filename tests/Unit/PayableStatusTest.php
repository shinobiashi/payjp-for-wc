<?php
/**
 * Unit tests for issue #58: the order statuses from which a PAY.JP payment may
 * complete an order follow the WooCommerce status filters.
 *
 * Payjp_Settings::get_payable_statuses() always includes pending, failed and
 * on-hold. It adds a status that the store puts in both
 * woocommerce_valid_order_statuses_for_payment (read by WC_Order::needs_payment())
 * and woocommerce_valid_order_statuses_for_payment_complete (without which
 * WC_Order::payment_complete() leaves the order as it is). It never includes a
 * closed, paid or draft status (#22).
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Payjp_Settings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WC_Order;

/**
 * Tests for Payjp_Settings::get_payable_statuses() and is_payable_status().
 */
class PayableStatusTest extends TestCase {

	// Counts the Mockery expectations as assertions.
	use MockeryPHPUnitIntegration;

	/**
	 * The filter WC_Order::needs_payment() reads.
	 */
	private const PAYMENT_FILTER = 'woocommerce_valid_order_statuses_for_payment';

	/**
	 * The filter WC_Order::payment_complete() reads.
	 */
	private const COMPLETE_FILTER = 'woocommerce_valid_order_statuses_for_payment_complete';

	/**
	 * Defaults of the two filters in WooCommerce.
	 */
	private const PAYMENT_DEFAULT  = [ 'pending', 'failed' ];
	private const COMPLETE_DEFAULT = [ 'on-hold', 'pending', 'failed', 'cancelled' ];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Build an order in the given status. has_status() answers as the real
	 * WC_Order does, for a single status or a list.
	 *
	 * @param string $status Order status without the wc- prefix.
	 * @return WC_Order&\Mockery\MockInterface
	 */
	private function order( string $status ): WC_Order {
		$order = Mockery::mock( WC_Order::class );
		$order->shouldReceive( 'has_status' )->andReturnUsing(
			static fn( string|array $statuses ): bool => in_array( $status, (array) $statuses, true )
		);
		return $order;
	}

	/**
	 * Add statuses to the two filters, as a quote plugin does.
	 *
	 * @param string[] $for_payment  Statuses added to the payment filter.
	 * @param string[] $for_complete Statuses added to the payment-complete filter.
	 */
	private function add_statuses( array $for_payment, array $for_complete ): void {
		Filters\expectApplied( self::PAYMENT_FILTER )->andReturn( array_merge( self::PAYMENT_DEFAULT, $for_payment ) );
		Filters\expectApplied( self::COMPLETE_FILTER )->andReturn( array_merge( self::COMPLETE_DEFAULT, $for_complete ) );
	}

	/**
	 * Without filters the list is the one every guard used before #58, in the
	 * same order.
	 */
	#[Test]
	public function default_statuses_are_pending_failed_and_on_hold(): void {
		$this->assertSame( [ 'pending', 'failed', 'on-hold' ], Payjp_Settings::get_payable_statuses( $this->order( 'pending' ) ) );
	}

	/**
	 * Each filter gets the default and the order, as WooCommerce passes them.
	 */
	#[Test]
	public function filters_receive_the_defaults_and_the_order(): void {
		$order = $this->order( 'pending' );
		Filters\expectApplied( self::PAYMENT_FILTER )->once()->with( self::PAYMENT_DEFAULT, $order )->andReturn( self::PAYMENT_DEFAULT );
		Filters\expectApplied( self::COMPLETE_FILTER )->once()->with( self::COMPLETE_DEFAULT, $order )->andReturn( self::COMPLETE_DEFAULT );

		Payjp_Settings::get_payable_statuses( $order );
	}

	/**
	 * A status the store adds to both filters is added after the ones always
	 * included.
	 */
	#[Test]
	public function status_added_to_both_filters_is_payable(): void {
		$order = $this->order( 'quote-accepted' );
		$this->add_statuses( [ 'quote-accepted' ], [ 'quote-accepted' ] );

		$this->assertSame( [ 'pending', 'failed', 'on-hold', 'quote-accepted' ], Payjp_Settings::get_payable_statuses( $order ) );
		$this->assertTrue( Payjp_Settings::is_payable_status( $order ) );
	}

	/**
	 * A status in the payment filter only is refused: payment_complete() would
	 * leave the charged order unpaid, while refusing it keeps the late-webhook
	 * alert (#23).
	 */
	#[Test]
	public function status_added_to_the_payment_filter_only_is_not_payable(): void {
		$order = $this->order( 'quote-accepted' );
		$this->add_statuses( [ 'quote-accepted' ], [] );

		$this->assertSame( [ 'pending', 'failed', 'on-hold' ], Payjp_Settings::get_payable_statuses( $order ) );
		$this->assertFalse( Payjp_Settings::is_payable_status( $order ) );
	}

	/**
	 * A status in the payment-complete filter only is refused: the store does
	 * not take payment for it.
	 */
	#[Test]
	public function status_added_to_the_payment_complete_filter_only_is_not_payable(): void {
		$order = $this->order( 'quote-accepted' );
		$this->add_statuses( [], [ 'quote-accepted' ] );

		$this->assertFalse( Payjp_Settings::is_payable_status( $order ) );
	}

	/**
	 * Pending, failed and on-hold stay payable when the filters leave them out:
	 * a flow that failed once can still succeed on a retry (#30).
	 */
	#[Test]
	public function statuses_removed_by_the_filters_stay_payable(): void {
		Filters\expectApplied( self::PAYMENT_FILTER )->andReturn( [ 'quote-accepted' ] );
		Filters\expectApplied( self::COMPLETE_FILTER )->andReturn( [ 'quote-accepted' ] );

		$this->assertSame( [ 'pending', 'failed', 'on-hold', 'quote-accepted' ], Payjp_Settings::get_payable_statuses( $this->order( 'failed' ) ) );
	}

	/**
	 * Statuses that are closed, paid or not placed yet.
	 *
	 * @return array<string, array{string}>
	 */
	public static function never_payable_provider(): array {
		return [
			'cancelled'      => [ 'cancelled' ],
			'refunded'       => [ 'refunded' ],
			'processing'     => [ 'processing' ],
			'completed'      => [ 'completed' ],
			// WooCommerce Blocks adds checkout-draft to both filters in every store.
			'checkout-draft' => [ 'checkout-draft' ],
			'trash'          => [ 'trash' ],
		];
	}

	/**
	 * A closed, paid or draft status is never payable, even when both filters add it.
	 *
	 * @param string $status Order status.
	 */
	#[Test]
	#[DataProvider( 'never_payable_provider' )]
	public function status_that_must_not_be_completed_is_never_payable( string $status ): void {
		$order = $this->order( $status );
		$this->add_statuses( [ $status ], [ $status ] );

		$this->assertSame( [ 'pending', 'failed', 'on-hold' ], Payjp_Settings::get_payable_statuses( $order ) );
		$this->assertFalse( Payjp_Settings::is_payable_status( $order ) );
	}

	/**
	 * Values from the filters that are not a list of strings.
	 *
	 * @return array<string, array{mixed}>
	 */
	public static function malformed_filter_provider(): array {
		return [
			'string'          => [ 'quote-accepted' ],
			'null'            => [ null ],
			'false'           => [ false ],
			'non-string item' => [ [ 123, null, [ 'quote-accepted' ], true ] ],
		];
	}

	/**
	 * A malformed value from either filter leaves the statuses that are always
	 * included.
	 *
	 * @param mixed $filtered Value the filter returns.
	 */
	#[Test]
	#[DataProvider( 'malformed_filter_provider' )]
	public function malformed_payment_filter_value_is_ignored( mixed $filtered ): void {
		Filters\expectApplied( self::PAYMENT_FILTER )->andReturn( $filtered );
		Filters\expectApplied( self::COMPLETE_FILTER )->andReturn( array_merge( self::COMPLETE_DEFAULT, [ 'quote-accepted' ] ) );

		$this->assertSame( [ 'pending', 'failed', 'on-hold' ], Payjp_Settings::get_payable_statuses( $this->order( 'pending' ) ) );
	}

	/**
	 * Same for the payment-complete filter.
	 *
	 * @param mixed $filtered Value the filter returns.
	 */
	#[Test]
	#[DataProvider( 'malformed_filter_provider' )]
	public function malformed_payment_complete_filter_value_is_ignored( mixed $filtered ): void {
		Filters\expectApplied( self::PAYMENT_FILTER )->andReturn( array_merge( self::PAYMENT_DEFAULT, [ 'quote-accepted' ] ) );
		Filters\expectApplied( self::COMPLETE_FILTER )->andReturn( $filtered );

		$this->assertSame( [ 'pending', 'failed', 'on-hold' ], Payjp_Settings::get_payable_statuses( $this->order( 'pending' ) ) );
	}

	/**
	 * Strings in a list are kept when other items are not strings.
	 */
	#[Test]
	public function strings_are_kept_from_a_mixed_list(): void {
		Filters\expectApplied( self::PAYMENT_FILTER )->andReturn( [ 'pending', 7, 'quote-accepted', null ] );
		Filters\expectApplied( self::COMPLETE_FILTER )->andReturn( [ false, 'quote-accepted' ] );

		$this->assertSame( [ 'pending', 'failed', 'on-hold', 'quote-accepted' ], Payjp_Settings::get_payable_statuses( $this->order( 'pending' ) ) );
	}

	/**
	 * A custom status is not payable unless the store adds it to the filters.
	 */
	#[Test]
	public function custom_status_without_the_filters_is_not_payable(): void {
		$this->assertFalse( Payjp_Settings::is_payable_status( $this->order( 'quote-accepted' ) ) );
	}

	/**
	 * Orders by status, transaction ID and paid date, and whether pflw_1 already
	 * completed them into a status the store added.
	 *
	 * @return array<string, array{string, string, bool, string, bool}>
	 */
	public static function completed_by_flow_provider(): array {
		return [
			'store status, paid with this flow'  => [ 'partial-payment', 'pflw_1', true, 'pflw_1', true ],
			// A flow that failed once and succeeds on a retry (#30) has no paid date.
			'store status, this flow, not paid'  => [ 'partial-payment', 'pflw_1', false, 'pflw_1', false ],
			'store status, paid with other flow' => [ 'partial-payment', 'pflw_0', true, 'pflw_1', false ],
			'store status, no transaction ID'    => [ 'partial-payment', '', true, 'pflw_1', false ],
			'empty flow ID matches no one'       => [ 'partial-payment', '', true, '', false ],
			// An authorised order moved to processing and back has both, and its
			// capture must still complete it.
			'on hold, paid with this flow'       => [ 'on-hold', 'pflw_1', true, 'pflw_1', false ],
			'pending, paid with this flow'       => [ 'pending', 'pflw_1', true, 'pflw_1', false ],
			'failed, paid with this flow'        => [ 'failed', 'pflw_1', true, 'pflw_1', false ],
		];
	}

	/**
	 * Only an order this flow already completed into a status the store added
	 * counts (#58).
	 *
	 * @param string $status         Order status without the wc- prefix.
	 * @param string $transaction_id Transaction ID of the order.
	 * @param bool   $paid           Whether the order has a paid date.
	 * @param string $flow_id        Payment Flow ID being settled.
	 * @param bool   $expected       Expected result.
	 */
	#[Test]
	#[DataProvider( 'completed_by_flow_provider' )]
	public function completed_by_flow_needs_a_store_status_this_flow_and_a_paid_date( string $status, string $transaction_id, bool $paid, string $flow_id, bool $expected ): void {
		$order = $this->order( $status );
		$order->shouldReceive( 'get_transaction_id' )->andReturn( $transaction_id );
		$order->shouldReceive( 'get_date_paid' )->andReturn( $paid ? new \DateTimeImmutable() : null );

		$this->assertSame( $expected, Payjp_Settings::is_completed_by_flow( $order, $flow_id ) );
	}
}
