<?php
/**
 * Unit tests for issues #76, #84 and #85: WooCommerce Subscriptions can replace the card of a subscription.
 *
 * Covers: the payment meta declared to WooCommerce Subscriptions, and the check of the
 * card it is about to record (edit screen, REST API, "use for all of my subscriptions").
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Mockery;
use Payjp_API;
use Payjp_Settings;
use Payjp_Subscriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;
use WC_Subscription;

/**
 * Tests for the payment meta of a subscription.
 */
class SubscriptionPaymentMetaTest extends TestCase {

	/**
	 * WordPress user ID of the subscription's customer.
	 */
	private const USER_ID = 7;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'esc_attr' )->alias( static fn( $text ) => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => 'valid' === $nonce && 'wcs_change_payment_method_admin' === $action );
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( [] );
		// An administrator edits the subscription; the card belongs to its customer.
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		Payjp_Settings::flush_cache();
		Payjp_API::reset();
		WC_Payment_Tokens::reset();
		WC_Payment_Tokens::$customer_tokens = [
			11 => self::token( 'pm_saved', self::USER_ID ),
			22 => self::token( 'pm_other_user', 8 ),
			33 => self::token( 'tok_other_gateway', self::USER_ID, 'other' ),
			44 => self::token( 'tok_no_gateway', self::USER_ID, '' ),
			55 => self::token( 'pm_admin', 1 ),
		];
	}

	protected function tearDown(): void {
		$_POST = [];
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
	 * A subscription. Checking its meta must never write to it.
	 *
	 * @param string $recorded    Recorded PaymentMethod ID.
	 * @param string $gateway     Current gateway ID.
	 * @param string $currency    Currency.
	 * @param int    $customer_id Customer.
	 * @return WC_Subscription&Mockery\MockInterface
	 */
	private function subscription( string $recorded = 'pm_recorded', string $gateway = 'payjp_card', string $currency = 'JPY', int $customer_id = self::USER_ID ) {
		$subscription = Mockery::mock( WC_Subscription::class );
		$subscription->shouldReceive( 'get_customer_id' )->andReturn( $customer_id );
		$subscription->shouldReceive( 'get_payment_method' )->andReturn( $gateway );
		$subscription->shouldReceive( 'get_currency' )->andReturn( $currency );
		$subscription->shouldReceive( 'get_meta' )->with( '_payjp_payment_method_id' )->andReturn( $recorded );
		$subscription->shouldNotReceive( 'update_meta_data' );
		$subscription->shouldNotReceive( 'save' );
		return $subscription;
	}

	/**
	 * Check a card as WooCommerce Subscriptions does before recording it.
	 *
	 * @param mixed           $value        Submitted value.
	 * @param WC_Subscription $subscription Subscription.
	 * @return string|null Error message, or null when the card is accepted.
	 */
	private function error_for( $value, WC_Subscription $subscription ): ?string {
		try {
			Payjp_Subscriptions::validate_payment_meta(
				[ 'post_meta' => [ '_payjp_payment_method_id' => [ 'value' => $value ] ] ],
				$subscription
			);
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			$this->assertSame( [], Payjp_API::$post_calls );
		}
		return null;
	}

	// ── add_payment_meta() ───────────────────────────────────────────────────

	#[Test]
	public function declares_the_recorded_card_and_keeps_other_gateways(): void {
		$other = [ 'post_meta' => [ '_other' => [ 'value' => 'x' ] ] ];

		$meta = Payjp_Subscriptions::add_payment_meta( [ 'other' => $other ], $this->subscription() );

		$this->assertSame( $other, $meta['other'] );
		$this->assertSame( [ 'post_meta' ], array_keys( $meta['payjp_card'] ) );
		$this->assertSame( [ '_payjp_payment_method_id' ], array_keys( $meta['payjp_card']['post_meta'] ) );
		$this->assertSame( 'pm_recorded', $meta['payjp_card']['post_meta']['_payjp_payment_method_id']['value'] );
	}

	/**
	 * The edit screen writes the declared value back, so a fallback would be recorded.
	 */
	#[Test]
	public function declares_no_card_when_none_is_recorded(): void {
		$meta = Payjp_Subscriptions::add_payment_meta( [], $this->subscription( '' ) );

		$this->assertSame( '', $meta['payjp_card']['post_meta']['_payjp_payment_method_id']['value'] );
	}

	/**
	 * An administrator switches to PAY.JP on the edit screen, which needs the field.
	 */
	#[Test]
	public function declares_the_field_for_a_subscription_of_another_gateway(): void {
		$meta = Payjp_Subscriptions::add_payment_meta( [], $this->subscription( '', 'other' ) );

		$this->assertArrayHasKey( 'payjp_card', $meta );
	}

	#[Test]
	public function leaves_unexpected_arguments_as_they_are(): void {
		$this->assertSame( 'broken', Payjp_Subscriptions::add_payment_meta( 'broken', $this->subscription() ) );
		$this->assertSame( [], Payjp_Subscriptions::add_payment_meta( [], false ) );
	}

	// ── validate_payment_meta() ──────────────────────────────────────────────

	#[Test]
	public function a_saved_card_of_the_customer_is_accepted(): void {
		$this->assertNull( $this->error_for( 'pm_saved', $this->subscription() ) );
		$this->assertNull( $this->error_for( 'pm_saved', $this->subscription( '', 'other' ) ) );
	}

	/**
	 * A subscription that is saved for another reason must not be stopped, whatever card
	 * it has: "pm_recorded" is not a saved card.
	 */
	#[Test]
	public function the_recorded_card_is_accepted_as_it_is(): void {
		$this->assertNull( $this->error_for( 'pm_recorded', $this->subscription() ) );
		$this->assertNull( $this->error_for( '', $this->subscription( '' ) ) );
		$this->assertNull( $this->error_for( 'pm_recorded', $this->subscription( 'pm_recorded', 'payjp_card', 'USD' ) ) );
	}

	/**
	 * The meta can be left from the time before the subscription moved to another gateway.
	 */
	#[Test]
	public function the_recorded_card_is_checked_when_the_gateway_changes(): void {
		$this->assertNotNull( $this->error_for( 'pm_recorded', $this->subscription( 'pm_recorded', 'other' ) ) );
	}

	/**
	 * Without a recorded card, the renewal uses the customer's default card.
	 */
	#[Test]
	public function an_empty_card_is_accepted(): void {
		$this->assertNull( $this->error_for( '', $this->subscription() ) );
		$this->assertNull( $this->error_for( '', $this->subscription( '', 'other' ) ) );
	}

	/**
	 * Payment meta without a value for the card.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function payment_meta_without_a_value(): array {
		return [
			'null'     => [ [ 'post_meta' => [ '_payjp_payment_method_id' => [ 'value' => null ] ] ] ],
			'no value' => [ [ 'post_meta' => [ '_payjp_payment_method_id' => [ 'label' => 'Card' ] ] ] ],
			'no field' => [ [ 'post_meta' => [] ] ],
			'nothing'  => [ [] ],
		];
	}

	/**
	 * A missing value is read as "no card", not refused as a value that is not text (#85).
	 *
	 * @param array<string, mixed> $payment_meta Payment meta.
	 */
	#[Test]
	#[DataProvider( 'payment_meta_without_a_value' )]
	public function a_missing_value_is_accepted_as_an_empty_card( array $payment_meta ): void {
		$this->expectNotToPerformAssertions();

		Payjp_Subscriptions::validate_payment_meta( $payment_meta, $this->subscription() );
	}

	/**
	 * The currency is checked only when the gateway changes: a subscription that is
	 * already on PAY.JP can still get another card (#85).
	 */
	#[Test]
	public function the_card_of_a_subscription_in_another_currency_can_be_replaced(): void {
		$this->assertNull( $this->error_for( 'pm_saved', $this->subscription( 'pm_recorded', 'payjp_card', 'USD' ) ) );
	}

	/**
	 * Values that are not a saved PAY.JP card of the customer.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unusable_cards(): array {
		return [
			'an unknown card'           => [ 'pm_unknown' ],
			'another user\'s card'      => [ 'pm_other_user' ],
			'the administrator\'s card' => [ 'pm_admin' ],
			'another gateway\'s token'  => [ 'tok_other_gateway' ],
			'a token without gateway'   => [ 'tok_no_gateway' ],
			'different letter case'     => [ 'PM_SAVED' ],
		];
	}

	#[Test]
	#[DataProvider( 'unusable_cards' )]
	public function a_card_that_is_not_the_customers_is_refused( string $pm_id ): void {
		$error = $this->error_for( $pm_id, $this->subscription() );

		$this->assertStringContainsString( 'not one of the saved cards', (string) $error );
		$this->assertStringNotContainsString( $pm_id, (string) $error );
	}

	/**
	 * WooCommerce reads a user ID of 0 as "any user".
	 */
	#[Test]
	public function a_subscription_without_customer_has_no_saved_card(): void {
		$this->assertNotNull( $this->error_for( 'pm_saved', $this->subscription( '', 'payjp_card', 'JPY', 0 ) ) );
	}

	/**
	 * WooCommerce returns 10 cards when no limit is given.
	 */
	#[Test]
	public function a_card_beyond_the_first_ten_is_accepted(): void {
		for ( $i = 0; $i < 12; $i++ ) {
			WC_Payment_Tokens::$customer_tokens[ 100 + $i ] = self::token( 'pm_many_' . $i, self::USER_ID );
		}

		$this->assertNull( $this->error_for( 'pm_many_11', $this->subscription() ) );
	}

	/**
	 * The REST API passes the value of the request as it is.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function values_that_are_not_text(): array {
		return [
			'array'  => [ [ 'pm_saved' ] ],
			'number' => [ 123 ],
			'true'   => [ true ],
		];
	}

	/**
	 * @param mixed $value Submitted value.
	 */
	#[Test]
	#[DataProvider( 'values_that_are_not_text' )]
	public function a_value_that_is_not_text_is_refused( $value ): void {
		$this->assertStringContainsString( 'must be a text value', (string) $this->error_for( $value, $this->subscription() ) );
	}

	/**
	 * "Use for all of my current subscriptions" also reaches those paid in another
	 * currency through another gateway. PAY.JP could not renew them.
	 */
	#[Test]
	public function a_subscription_in_another_currency_is_not_switched(): void {
		foreach ( [ 'pm_saved', '' ] as $value ) {
			$this->assertStringContainsString( 'supports only Japanese yen', (string) $this->error_for( $value, $this->subscription( '', 'other', 'USD' ) ) );
		}
	}

	/**
	 * Refusing the currency in validate_payment_meta() is too late for "use for all": the
	 * other gateway has already been told to end its agreement.
	 */
	#[Test]
	public function a_subscription_in_another_currency_is_left_out_of_use_for_all(): void {
		$usd = $this->subscription( '', 'other', 'USD' );

		$this->assertFalse( Payjp_Subscriptions::leave_out_unsupported_currency( true, 'subscription_cancellation', $usd ) );
		$this->assertTrue( Payjp_Subscriptions::leave_out_unsupported_currency( true, 'subscription_suspension', $usd ) );
	}

	#[Test]
	public function other_subscriptions_are_not_left_out_of_use_for_all(): void {
		$feature = 'subscription_cancellation';

		$this->assertTrue( Payjp_Subscriptions::leave_out_unsupported_currency( true, $feature, $this->subscription( '', 'other' ) ) );
		$this->assertFalse( Payjp_Subscriptions::leave_out_unsupported_currency( false, $feature, $this->subscription( '', 'other' ) ) );
		$this->assertTrue( Payjp_Subscriptions::leave_out_unsupported_currency( true, $feature, $this->subscription( 'pm_recorded', 'payjp_card', 'USD' ) ) );
		$this->assertTrue( Payjp_Subscriptions::leave_out_unsupported_currency( true, $feature, false ) );
	}

	// ── Saving the edit screen (#84) ─────────────────────────────────────────

	/**
	 * Submit the subscription edit screen.
	 *
	 * @param array<string, mixed> $card_fields Fields of the card: "field" is the text field, "shown" the card shown.
	 * @param string               $nonce       Nonce.
	 * @param string[]             $actions     Actions that are running.
	 */
	private function submit_edit_screen( array $card_fields, string $nonce = 'valid', array $actions = [ 'woocommerce_process_shop_order_meta' ] ): void {
		Functions\when( 'doing_action' )->alias( static fn( $action ) => in_array( $action, $actions, true ) );

		$_POST = [
			'_wcsnonce'       => $nonce,
			'_payment_method' => 'payjp_card',
		];
		if ( array_key_exists( 'field', $card_fields ) ) {
			$_POST['_payment_method_meta']['payjp_card']['post_meta']['_payjp_payment_method_id'] = $card_fields['field'];
		}
		if ( array_key_exists( 'shown', $card_fields ) ) {
			$_POST['payjp_shown_payment_method_id'] = $card_fields['shown'];
		}
	}

	/**
	 * Whether the card is declared, so that WooCommerce Subscriptions records the submitted one.
	 *
	 * @param WC_Subscription $subscription Subscription.
	 */
	private function is_card_declared( WC_Subscription $subscription ): bool {
		$other = [ 'other' => [ 'post_meta' => [] ] ];
		$meta  = Payjp_Subscriptions::add_payment_meta( $other, $subscription );
		$this->assertSame( $other['other'], $meta['other'] );
		return isset( $meta['payjp_card'] );
	}

	/**
	 * Screens saved without a change to the card field.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function screens_without_a_card_change(): array {
		return [
			'the recorded card'                       => [ [ 'field' => 'pm_recorded', 'shown' => 'pm_recorded' ] ],
			'a card replaced since'                   => [ [ 'field' => 'pm_saved', 'shown' => 'pm_saved' ] ],
			'a card replaced and deleted since'       => [ [ 'field' => 'pm_deleted', 'shown' => 'pm_deleted' ] ],
			'no card, one was recorded since'         => [ [ 'field' => '', 'shown' => '' ] ],
			'opened by a version without the field'   => [ [] ],
		];
	}

	/**
	 * The recorded card stays: WooCommerce Subscriptions neither checks nor writes it.
	 *
	 * @param array<string, mixed> $card_fields Submitted fields.
	 */
	#[Test]
	#[DataProvider( 'screens_without_a_card_change' )]
	public function a_save_without_a_card_change_leaves_the_card_alone( array $card_fields ): void {
		$this->submit_edit_screen( $card_fields );

		$this->assertFalse( $this->is_card_declared( $this->subscription() ) );
	}

	/**
	 * Screens saved with a change, or from which it cannot be told.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function screens_with_a_card_change(): array {
		return [
			'another card'            => [ [ 'field' => 'pm_saved', 'shown' => 'pm_recorded' ] ],
			'emptied'                 => [ [ 'field' => '', 'shown' => 'pm_recorded' ] ],
			'filled in'               => [ [ 'field' => 'pm_saved', 'shown' => '' ] ],
			'shown card is missing'   => [ [ 'field' => 'pm_saved' ] ],
			'shown card is not text'  => [ [ 'field' => 'pm_saved', 'shown' => [ 'pm_saved' ] ] ],
			'the field is not text'   => [ [ 'field' => [ 'pm_saved' ], 'shown' => 'pm_saved' ] ],
		];
	}

	/**
	 * @param array<string, mixed> $card_fields Submitted fields.
	 */
	#[Test]
	#[DataProvider( 'screens_with_a_card_change' )]
	public function a_card_change_by_the_administrator_is_recorded( array $card_fields ): void {
		$this->submit_edit_screen( $card_fields );

		$this->assertTrue( $this->is_card_declared( $this->subscription() ) );
	}

	/**
	 * validate_payment_meta() must see the switch: it refuses other currencies.
	 */
	#[Test]
	public function a_switch_from_another_gateway_is_always_declared(): void {
		$this->submit_edit_screen( [ 'field' => '', 'shown' => '' ] );
		$this->assertTrue( $this->is_card_declared( $this->subscription( '', 'other', 'USD' ) ) );

		$this->submit_edit_screen( [] );
		$this->assertTrue( $this->is_card_declared( $this->subscription( '', 'other', 'USD' ) ) );
	}

	/**
	 * The card is also read to find the subscriptions of a deleted card (#76) and to copy
	 * the payment meta to an order.
	 */
	#[Test]
	public function the_card_is_declared_outside_the_save_of_the_edit_screen(): void {
		$unchanged = [ 'field' => 'pm_recorded', 'shown' => 'pm_recorded' ];

		$this->submit_edit_screen( $unchanged, 'valid', [] );
		$this->assertTrue( $this->is_card_declared( $this->subscription() ), 'not saving' );

		$this->submit_edit_screen( $unchanged, 'invalid' );
		$this->assertTrue( $this->is_card_declared( $this->subscription() ), 'invalid nonce' );

		// Order actions, such as "Process renewal", run after the save, on the same action.
		$this->submit_edit_screen( $unchanged );
		Functions\when( 'did_action' )->alias( static fn( $action ) => 'woocommerce_process_shop_subscription_meta' === $action ? 1 : 0 );
		$this->assertTrue( $this->is_card_declared( $this->subscription() ), 'after the save' );
	}

	#[Test]
	public function the_card_field_also_sends_the_card_it_shows(): void {
		$name = '_payment_method_meta[payjp_card][post_meta][_payjp_payment_method_id]';

		ob_start();
		Payjp_Subscriptions::render_card_field( $this->subscription(), $name, 'pm_"><b>' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<input type="text" class="short" name="' . $name . '" id="' . $name . '" value="pm_&quot;&gt;&lt;b&gt;"', $html );
		$this->assertStringContainsString( '<input type="hidden" name="payjp_shown_payment_method_id" value="pm_&quot;&gt;&lt;b&gt;">', $html );
	}

	/**
	 * WooCommerce Subscriptions passes null when no card is recorded.
	 */
	#[Test]
	public function the_card_field_is_empty_without_a_recorded_card(): void {
		ob_start();
		Payjp_Subscriptions::render_card_field( $this->subscription( '' ), 'card', null );

		$this->assertSame( 2, substr_count( (string) ob_get_clean(), 'value=""' ) );
	}

	// ── Hooks ────────────────────────────────────────────────────────────────

	/**
	 * The callbacks need more than the first argument. The process is separate
	 * because the class must not exist for the other tests.
	 */
	#[Test]
	#[RunInSeparateProcess]
	public function hooks_are_registered_with_their_arguments(): void {
		class_alias( \stdClass::class, 'WC_Subscriptions' );
		Filters\expectAdded( 'woocommerce_subscription_payment_meta' )
			->once()
			->with( [ Payjp_Subscriptions::class, 'add_payment_meta' ], 10, 2 );
		Actions\expectAdded( 'woocommerce_subscription_validate_payment_meta_payjp_card' )
			->once()
			->with( [ Payjp_Subscriptions::class, 'validate_payment_meta' ], 10, 2 );
		Actions\expectAdded( 'woocommerce_subscription_payment_meta_input_payjp_card_post_meta__payjp_payment_method_id' )
			->once()
			->with( [ Payjp_Subscriptions::class, 'render_card_field' ], 10, 3 );

		Payjp_Subscriptions::init();

		$this->addToAssertionCount( 1 );
	}
}
