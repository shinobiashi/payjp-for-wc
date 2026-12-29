<?php
/**
 * Minimal Payjp_API stub for unit tests.
 *
 * @package Payjp_For_WooCommerce
 */

use ArtisanWorkshop\WCLogger\v1_0_0\JP4WC_Logger;

/**
 * Stub for Payjp_API used in PHPUnit tests.
 * The real class is replaced by Mockery in tests that exercise API calls.
 *
 * Code that builds its own instance (Payjp_Subscriptions::handle_scheduled_payment())
 * cannot receive a mock, so post() also records its calls in $post_calls and answers
 * from $post_responses (by endpoint) or else $post_response, and get() records its
 * calls in $get_calls and answers from $get_responses (by endpoint) or else array().
 * A Throwable as a response is thrown instead. Call reset() in setUp() when relying
 * on them.
 */
class Payjp_API {

	/**
	 * Calls made to post() on instances that are not mocked.
	 *
	 * @var array<int, array{endpoint: string, body: array<string, mixed>, idempotency_key: string}>
	 */
	public static array $post_calls = array();

	/**
	 * Response returned by post() on instances that are not mocked.
	 *
	 * @var array<string, mixed>
	 */
	public static array $post_response = array();

	/**
	 * Responses for post() by endpoint, taking precedence over $post_response.
	 *
	 * @var array<string, array<string, mixed>|Throwable>
	 */
	public static array $post_responses = array();

	/**
	 * Endpoints requested through get() on instances that are not mocked.
	 *
	 * @var array<int, string>
	 */
	public static array $get_calls = array();

	/**
	 * Responses for get() by endpoint. Endpoints not listed answer array().
	 * A list answers its entries in turn, for an endpoint fetched more than once.
	 *
	 * @var array<string, array<string, mixed>|Throwable|list<array<string, mixed>|Throwable>>
	 */
	public static array $get_responses = array();

	/**
	 * Clear the recorded calls and canned responses.
	 */
	public static function reset(): void {
		self::$post_calls     = array();
		self::$post_response  = array();
		self::$post_responses = array();
		self::$get_calls      = array();
		self::$get_responses  = array();
	}

	/**
	 * Return a canned response, throwing it if it is an exception.
	 *
	 * @param mixed $response Canned response.
	 * @return array<string, mixed>
	 */
	private static function answer( mixed $response ): array {
		if ( $response instanceof Throwable ) {
			throw $response;
		}
		return is_array( $response ) ? $response : array();
	}

	/**
	 * @param string            $secret_key PAY.JP secret key.
	 * @param JP4WC_Logger|null $logger     Optional logger instance.
	 */
	public function __construct( string $secret_key, ?JP4WC_Logger $logger = null ) {}

	/**
	 * @param string               $endpoint  Relative endpoint.
	 * @param array<string, mixed> $body      Request body.
	 * @param int|null             $order_id  WooCommerce order ID for log correlation.
	 * @param string               $idempotency_key Optional Idempotency-Key.
	 * @param int                  $timeout   Seconds to wait.
	 * @return array<string, mixed>
	 * @throws RuntimeException On HTTP or API error.
	 */
	public function post( string $endpoint, array $body, ?int $order_id = null, string $idempotency_key = '', int $timeout = 30 ): array {
		self::$post_calls[] = array(
			'endpoint'        => $endpoint,
			'body'            => $body,
			'idempotency_key' => $idempotency_key,
		);
		return self::answer( self::$post_responses[ $endpoint ] ?? self::$post_response );
	}

	/**
	 * @param string   $endpoint  Relative endpoint.
	 * @param int|null $order_id  WooCommerce order ID for log correlation.
	 * @param int      $timeout   Seconds to wait.
	 * @return array<string, mixed>
	 * @throws RuntimeException On HTTP or API error.
	 */
	public function get( string $endpoint, ?int $order_id = null, int $timeout = 30 ): array {
		self::$get_calls[] = $endpoint;
		$response          = self::$get_responses[ $endpoint ] ?? array();
		if ( is_array( $response ) && array_is_list( $response ) && array() !== $response ) {
			$response = count( $response ) > 1 ? array_shift( self::$get_responses[ $endpoint ] ) : $response[0];
		}
		return self::answer( $response );
	}
}
