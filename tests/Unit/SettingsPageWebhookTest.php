<?php
/**
 * Unit tests for the webhook token field and guide on the PAY.JP settings page (issue #43).
 *
 * PAY.JP v2 sends every event to the registered URL, and its dashboard calls the
 * verification token 「発信元トークン」 (it starts with whook_). The settings page
 * must not ask merchants to pick events, and must keep the field ID and storage
 * key of the token unchanged so that tokens saved before the rename keep working.
 *
 * @package Payjp_For_WooCommerce
 */

namespace Payjp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Payjp_Admin_Settings_Page;
use Payjp_Settings;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the webhook token field, its guide, and how the token is saved.
 */
class SettingsPageWebhookTest extends TestCase {

	/**
	 * Settings returned by get_option( 'payjp_settings' ).
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = array();

	/**
	 * Options written through update_option(), keyed by option name.
	 *
	 * @var array<string, mixed>
	 */
	private array $updated = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->stored  = array(
			'test_mode'       => true,
			'test_public_key' => 'pk_test_x',
			'test_secret_key' => 'sk_test_x',
			'webhook_secret'  => 'whook_saved_before_the_rename',
			'enabled_methods' => array( 'card' ),
		);
		$this->updated = array();

		Functions\when( '__' )->returnArg( 1 );
		Functions\when( 'esc_html_e' )->echoArg( 1 );
		Functions\when( 'esc_url' )->returnArg( 1 );
		Functions\when( 'admin_url' )->returnArg( 1 );
		// Keep only the allowed tags, as wp_kses() does, so a tag missing from an
		// allow list is caught.
		Functions\when( 'wp_kses' )->alias(
			static fn( string $html, array $allowed ): string => strip_tags( $html, array_keys( $allowed ) )
		);
		Functions\when( 'rest_url' )->alias(
			static fn( string $path ): string => 'https://example.com/wp-json/' . $path
		);
		Functions\when( 'get_option' )->alias(
			fn( string $name, $fallback = false ) => match ( $name ) {
				Payjp_Settings::OPTION_KEY => $this->stored,
				'admin_email'              => 'admin@example.com',
				default                    => $fallback,
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->updated[ $name ] = $value;
				return true;
			}
		);

		Payjp_Settings::flush_cache();
	}

	protected function tearDown(): void {
		$_POST = array();
		Monkey\tearDown();
		Payjp_Settings::flush_cache();
		parent::tearDown();
	}

	/**
	 * Find a field definition by its ID.
	 *
	 * @param string $id Field ID.
	 * @return array<string, mixed>
	 */
	private function field( string $id ): array {
		foreach ( ( new Payjp_Admin_Settings_Page() )->get_settings() as $field ) {
			if ( isset( $field['id'] ) && $id === $field['id'] && 'password' === ( $field['type'] ?? '' ) ) {
				return $field;
			}
		}
		$this->fail( "Field {$id} is not defined." );
	}

	#[Test]
	public function token_field_uses_the_payjp_name_and_keeps_its_id(): void {
		$field = $this->field( 'payjp_webhook_secret' );

		$this->assertSame( 'Webhook Token', $field['title'] );
		$this->assertSame( 'whook_', $field['placeholder'] );
		$this->assertStringContainsString( '発信元トークン', $field['desc'] );
		$this->assertStringContainsString( 'API設定', $field['desc'] );
		$this->assertStringContainsString( '<code>whook_</code>', $field['desc'] );
	}

	#[Test]
	public function saving_keeps_storing_the_token_under_webhook_secret(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg( 1 );
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( 'sanitize_email' )->returnArg( 1 );

		// The settings form always posts every field.
		$_POST = array(
			'payjp_test_mode'       => '1',
			'payjp_test_public_key' => 'pk_test_x',
			'payjp_test_secret_key' => 'sk_test_x',
			'payjp_live_public_key' => '',
			'payjp_live_secret_key' => '',
			'payjp_webhook_secret'  => 'whook_new_token',
			'payjp_alert_email'     => '',
			'payjp_enabled_methods' => array( 'card' ),
		);

		( new Payjp_Admin_Settings_Page() )->save();

		$this->assertSame( 'whook_new_token', $this->updated[ Payjp_Settings::OPTION_KEY ]['webhook_secret'] );
	}

	#[Test]
	public function a_token_saved_before_the_rename_is_shown_in_the_field(): void {
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'JPY' );

		// output() feeds the stored values to WooCommerce's field renderer through
		// pre_option_{field ID} filters. If the token's filter returned anything else,
		// the field would render empty and the next save would erase the token.
		$shown = null;
		Filters\expectAdded( 'pre_option_payjp_webhook_secret' )
			->once()
			->whenHappen(
				static function ( callable $callback ) use ( &$shown ): void {
					$shown = $callback();
				}
			);

		( new Payjp_Admin_Settings_Page() )->output();

		$this->assertSame( 'whook_saved_before_the_rename', $shown );
	}

	#[Test]
	public function webhook_guide_does_not_ask_to_select_events(): void {
		ob_start();
		( new Payjp_Admin_Settings_Page() )->output_webhook_info_field( array() );
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'Enable the following events', $html );
		$this->assertStringNotContainsString( 'payment_flow.', $html );
		$this->assertStringNotContainsString( 'refund.created', $html );
		$this->assertStringContainsString( 'sends all events', $html );
		$this->assertStringContainsString( '<strong>発信元トークン</strong>', $html );
		$this->assertStringContainsString( '<code>whook_</code>', $html );
		$this->assertStringContainsString( 'API設定', $html );
		$this->assertStringContainsString( 'https://example.com/wp-json/payjp/v2/webhook', $html );
	}
}
