<?php
/**
 * Runs order and Payment Flow scenarios on wp-env with PAY.JP answered here.
 *
 * No request leaves the site and no mail is sent or logged. Every order, subscription,
 * refund and product the process creates carries the META marker from its first save and
 * is deleted at the end, with its notes and scheduled actions.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_CLI' ) || exit;

require_once __DIR__ . '/class-flow-scenarios-redirect.php';

/**
 * The stub, the fixtures, the entry points and the printed result of a scenario file.
 */
class Flow_Scenarios {
 // phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound

	const META  = '_flow_scenarios_run';
	const EMAIL = 'flow-scenarios@example.com';

	/**
	 * Log message that marks the scheduled actions a run created, so that cleanup() takes no other.
	 */
	const ACTION_LOG = 'created by flow-scenarios';

	/**
	 * ID of this run, unique among runs at the same time.
	 *
	 * @var string
	 */
	private string $run;

	/**
	 * Flows PAY.JP knows, by ID.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $flows = array();

	/**
	 * Requests to PAY.JP since the last printed step.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	/**
	 * Mails since the last printed step.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $mails = array();

	/**
	 * Warnings and errors of the PAY.JP log since the last printed step.
	 *
	 * @var string[]
	 */
	private array $logs = array();

	/**
	 * Notes already printed, by order.
	 *
	 * @var array<int, int>
	 */
	private array $seen_notes = array();

	/**
	 * IDs of the orders (of any type) created by this process.
	 *
	 * @var int[]
	 */
	private array $order_ids = array();

	/**
	 * Products created by this process: whether the order needs processing => product ID.
	 *
	 * @var array<int, int>
	 */
	private array $product_ids = array();

	/**
	 * Actions scheduled by this process.
	 *
	 * @var int[]
	 */
	private array $action_ids = array();

	/**
	 * What to print in place of values that differ between runs.
	 *
	 * @var array<string, string>
	 */
	private array $names = array();

	/**
	 * Reasons why this run is not valid.
	 *
	 * @var string[]
	 */
	private array $failures = array();

	/**
	 * Answers a request in place of the stub. See answer_with().
	 *
	 * @var callable|null
	 */
	private $answer = null;

	/**
	 * Counter for IDs made here.
	 *
	 * @var int
	 */
	private int $counter = 0;

	/**
	 * Database errors before the scenarios started.
	 *
	 * @var int
	 */
	private int $database_errors = 0;

	/**
	 * Whether finish() ran.
	 *
	 * @var bool
	 */
	private bool $finished = false;

	/**
	 * Install the stub and print which code runs.
	 *
	 * @param string $run ID of the run.
	 */
	public function __construct( string $run ) {
		$this->run = $run;
		self::wait_for_turn();
		$this->database_errors = count( $GLOBALS['EZSQL_ERROR'] ?? array() );

		add_filter( 'pre_http_request', array( $this, 'answer_request' ), PHP_INT_MAX, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'catch_mail' ), PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_logger_log_message', array( $this, 'catch_log' ), PHP_INT_MAX, 3 );
		// First: WP-CLI prints a warning with a backtrace for every redirect.
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ), PHP_INT_MIN );
		// There is no browser, and WooCommerce would log that it cannot set the session cookie.
		add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- printed with the step, not in debug.log.
		set_error_handler( array( $this, 'catch_php_message' ) );
		add_action( 'action_scheduler_stored_action', array( $this, 'remember_action' ) );
		foreach ( array( 'order', 'subscription', 'order_refund' ) as $type ) {
			add_action( "woocommerce_before_{$type}_object_save", array( $this, 'mark_order' ) );
			add_action( "woocommerce_after_{$type}_object_save", array( $this, 'remember_order' ) );
		}
		self::leave_reports_alone();
		register_shutdown_function(
			function () {
				if ( ! $this->finished ) {
					$this->fail( 'the process stopped early: an exit or a fatal error (see debug.log)' );
					$this->finish();
				}
			}
		);

		WC()->mailer();
		WC()->payment_gateways();

		$expected = '' !== (string) getenv( 'FS_PLUGIN_DIR' ) ? (string) getenv( 'FS_PLUGIN_DIR' ) : WP_PLUGIN_DIR . '/payjp-for-wc';
		$file     = (string) ( new ReflectionClass( 'Payjp_Webhook_Handler' ) )->getFileName();
		if ( ! str_starts_with( $file, rtrim( $expected, '/' ) . '/includes/' ) ) {
			$this->fail( 'the wrong version of the plugin is loaded: ' . $file );
		}
		$hpos = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( ( 'posts' !== getenv( 'FS_STORAGE' ) ) !== $hpos ) {
			$this->fail( 'the order storage is not the one asked for' );
		}
		if ( 'sk_test_flow_scenarios' !== Payjp_Settings::get_secret_key() ) {
			$this->fail( 'the settings of the site are in use' );
		}
		if ( $this->failures ) {
			$this->finish();
			exit( 1 );
		}
	}

	// ── What a scenario file calls ────────────────────────────────────────────

	/**
	 * Run one scenario. An exception ends this scenario only, and the run counts as failed.
	 *
	 * @param string   $title What the scenario is, the same in every run.
	 * @param callable $run   Gets this object.
	 */
	public function scenario( string $title, callable $run ): void {
		$this->names  = array();
		$this->answer = null;
		$this->next_request();
		$this->forget();
		WP_CLI::line( '## ' . $title );
		try {
			$run( $this );
		} catch ( Throwable $e ) {
			$this->fail( $title . ': ' . get_class( $e ) . ': ' . $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ')' );
		}
		$this->print_setup( 'outside a step' );
	}

	/**
	 * Create an order as it is after the customer opened the PAY.JP payment.
	 *
	 * @param string               $method card or paypay.
	 * @param array<string, mixed> $args   total (1000), capture_method (automatic or manual), flow (data of the
	 *                                     flow, or false for an order without one), needs_processing (true; false
	 *                                     for downloads only), customer_id, meta (more order meta).
	 * @return int Order ID.
	 * @throws RuntimeException If WooCommerce cannot create the order.
	 */
	public function order( string $method = 'card', array $args = array() ): int {
		$args += array(
			'total'            => 1000,
			'capture_method'   => 'automatic',
			'flow'             => array(),
			'needs_processing' => true,
			'customer_id'      => 0,
			'meta'             => array(),
		);

		$this->next_request();
		$order = wc_create_order( array( 'customer_id' => (int) $args['customer_id'] ) );
		if ( is_wp_error( $order ) ) {
			throw new RuntimeException( esc_html( $order->get_error_message() ) );
		}
		$item = new WC_Order_Item_Product();
		$item->set_product( $this->product( (bool) $args['needs_processing'] ) );
		$item->set_subtotal( (string) $args['total'] );
		$item->set_total( (string) $args['total'] );
		$item->set_tax_class( '' );
		$order->add_item( $item );
		$order->set_billing_email( self::EMAIL );
		$order->set_currency( 'JPY' );
		$order->set_payment_method( WC()->payment_gateways()->payment_gateways()[ 'payjp_' . $method ] );

		$meta = $args['meta'];
		if ( is_array( $args['flow'] ) ) {
			$flow_id = $this->add_flow(
				$args['flow'] + array(
					'amount'         => (int) $args['total'],
					'capture_method' => $args['capture_method'],
				)
			);
			$meta   += array(
				'_payjp_payment_flow_id' => $flow_id,
				'_payjp_client_secret'   => $flow_id . '_secret',
				'_payjp_payment_method'  => $method,
				'_payjp_capture_method'  => $args['capture_method'],
				'_payjp_flow_livemode'   => '0',
			);
		}
		// The total first, as at the checkout: an order with a flow whose total changes
		// has the flow cancelled.
		$order->calculate_totals( false );
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$order->save();
		$this->print_setup( 'order' );
		$this->seen_notes[ $order->get_id() ] = count( $this->notes( $order->get_id() ) );
		return $order->get_id();
	}

	/**
	 * ID of the flow the order has now.
	 *
	 * @param int $order_id Order ID.
	 */
	public function flow( int $order_id ): string {
		$this->next_request();
		return (string) wc_get_order( $order_id )->get_meta( '_payjp_payment_flow_id' );
	}

	/**
	 * Add a flow to PAY.JP.
	 *
	 * @param array<string, mixed> $data Values other than the default ones, such as status or amount.
	 * @return string Flow ID.
	 */
	public function add_flow( array $data = array() ): string {
		$id                 = $this->new_id( 'pfw', 'flow' );
		$this->flows[ $id ] = $data + array(
			'id'                => $id,
			'object'            => 'payment_flow',
			'status'            => 'requires_payment_method',
			'amount'            => 1000,
			'currency'          => 'jpy',
			'capture_method'    => 'automatic',
			'payment_method_id' => 'pm_flow_scenarios',
			'livemode'          => false,
		);
		return $id;
	}

	/**
	 * Change what PAY.JP knows about a flow, for example when the customer pays.
	 *
	 * @param string               $flow_id Flow ID.
	 * @param array<string, mixed> $data    New values.
	 * @throws InvalidArgumentException For a flow that was not added.
	 */
	public function set_flow( string $flow_id, array $data ): void {
		if ( ! isset( $this->flows[ $flow_id ] ) ) {
			throw new InvalidArgumentException( 'Unknown flow.' );
		}
		$this->flows[ $flow_id ] = $data + $this->flows[ $flow_id ];
	}

	/**
	 * Change the order in a request of its own and print nothing, as preparation.
	 *
	 * @param int                  $order_id Order ID.
	 * @param array<string, mixed> $props    Order properties; status is set last. meta: an array of order meta.
	 * @throws InvalidArgumentException For a property the order does not have.
	 */
	public function change( int $order_id, array $props ): void {
		$this->next_request();
		$order = wc_get_order( $order_id );
		foreach ( $props['meta'] ?? array() as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		$status = $props['status'] ?? null;
		unset( $props['meta'], $props['status'] );
		$result = $order->set_props( $props );
		if ( is_wp_error( $result ) ) {
			throw new InvalidArgumentException( esc_html( $result->get_error_message() ) );
		}
		if ( null !== $status ) {
			$order->set_status( $status );
		}
		$order->save();
		$this->print_setup( 'change' );
		$this->seen_notes[ $order_id ] = count( $this->notes( $order_id ) );
	}

	/**
	 * Do one thing as a request of its own, then print the order, the requests to PAY.JP,
	 * the new notes, the mails and the errors in the log.
	 *
	 * @param string   $label    What happens, the same in every run.
	 * @param int      $order_id Order to print.
	 * @param callable $run      What to do. A returned string, number or error is printed.
	 */
	public function step( string $label, int $order_id, callable $run ): void {
		$this->next_request();
		$this->print_setup( 'outside a step' );
		try {
			$result = $run();
		} catch ( Flow_Scenarios_Redirect $e ) {
			$result = 'redirect to ' . $e->getMessage();
		}
		if ( is_wp_error( $result ) ) {
			$result = 'WP_Error ' . $result->get_error_code() . ': ' . $result->get_error_message();
		}

		$this->next_request();
		$order = wc_get_order( $order_id );
		$this->line( '  [' . $label . ']' . ( is_scalar( $result ) ? ' -> ' . ( is_bool( $result ) ? wp_json_encode( $result ) : $result ) : '' ) );
		$this->line(
			sprintf(
				'      order: %s | %s (%s) | transaction: %s | paid date: %s',
				$order->get_status(),
				$order->get_payment_method(),
				$order->get_payment_method_title(),
				$order->get_transaction_id() ? $order->get_transaction_id() : '-',
				$order->get_date_paid() ? 'yes' : 'no'
			)
		);
		foreach ( $this->requests as $request ) {
			$this->line( '      PAY.JP: ' . $request );
		}
		$notes = $this->notes( $order_id );
		foreach ( array_slice( $notes, $this->seen_notes[ $order_id ] ?? 0 ) as $note ) {
			$this->line( '      note: ' . $note );
		}
		$this->seen_notes[ $order_id ] = count( $notes );
		foreach ( $this->mails as $mail ) {
			$this->line( '      mail: ' . implode( ', ', (array) $mail['to'] ) . ' | ' . $mail['subject'] );
			if ( in_array( 'flow-scenarios-alert@example.com', (array) $mail['to'], true ) ) {
				$this->line( '        ' . str_replace( "\n", "\n        ", trim( wp_strip_all_tags( (string) $mail['message'] ) ) ) );
			}
		}
		foreach ( $this->logs as $log ) {
			$this->line( '      log: ' . $log );
		}
		$this->forget();
	}

	/**
	 * Deliver a webhook.
	 *
	 * @param string               $type    Event type, such as payment_flow.succeeded.
	 * @param string               $flow_id Flow the event is about.
	 * @param array<string, mixed> $data    Values of the event other than those of the flow now.
	 * @return string HTTP status.
	 */
	public function webhook( string $type, string $flow_id, array $data = array() ): string {
		$request = new WP_REST_Request( 'POST', '/payjp/v2/webhook' );
		$request->set_header( 'X-Payjp-Webhook-Token', 'flow_scenarios' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'type' => $type,
					'data' => $data + ( $this->flows[ $flow_id ] ?? array() ),
				)
			)
		);
		return 'HTTP ' . rest_do_request( $request )->get_status();
	}

	/**
	 * Run the scheduled status check of the order.
	 *
	 * @param int $order_id Order ID.
	 */
	public function poll( int $order_id ): void {
		Payjp_Pending_Payment_Monitor::poll_flow( $order_id );
	}

	/**
	 * Open the return URL as the customer, with a session.
	 *
	 * @param int $order_id Order ID.
	 * @return string Where the customer is sent, and the notices.
	 */
	public function return_url( int $order_id ): string {
		wc_load_cart();
		$get  = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$_GET = array(
			'payjp-return' => '1',
			'order_id'     => (string) $order_id,
			'key'          => wc_get_order( $order_id )->get_order_key(),
		);
		$to   = 'no redirect';
		try {
			foreach ( array( 'payjp_card', 'payjp_paypay' ) as $id ) {
				WC()->payment_gateways()->payment_gateways()[ $id ]->handle_return();
			}
		} catch ( Flow_Scenarios_Redirect $e ) {
			$to = 'redirect to ' . $e->getMessage();
		} finally {
			$_GET    = $get;
			$notices = wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
			WC()->session->destroy_session();
			// What wc_load_cart() made would be saved at the end of the process, without a session.
			remove_action( 'shutdown', array( WC()->customer, 'save' ), 10 );
			WC()->customer = null;
			WC()->cart     = null;
			WC()->session  = null;
		}
		return $to . ( $notices ? ' | notice: ' . implode( ' / ', $notices ) : '' );
	}

	/**
	 * Save the order edit screen. WooCommerce writes back every field of the screen, so the
	 * fields not given in $fields get the values the order had when $opened was taken.
	 *
	 * @param array<string, mixed> $opened Result of open_edit_screen().
	 * @param array<string, mixed> $fields Fields the store changes, such as order_status.
	 */
	public function save_edit_screen( array $opened, array $fields ): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		require_once WC_ABSPATH . 'includes/admin/wc-meta-box-functions.php';
		require_once WC_ABSPATH . 'includes/admin/meta-boxes/class-wc-meta-box-order-data.php';
		$post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		set_current_screen( 'woocommerce_page_wc-orders' );
		$_POST = $fields + $opened['fields'];
		try {
			WC_Meta_Box_Order_Data::save( $opened['order_id'] );
		} finally {
			$_POST = $post;
			unset( $GLOBALS['current_screen'] );
		}
	}

	/**
	 * Values of the order edit screen at this moment.
	 *
	 * @param int $order_id Order ID.
	 * @return array<string, mixed>
	 */
	public function open_edit_screen( int $order_id ): array {
		$this->next_request();
		$order = wc_get_order( $order_id );
		$date  = $order->get_date_created();
		return array(
			'order_id' => $order_id,
			'fields'   => array(
				'_payment_method'   => $order->get_payment_method(),
				'_transaction_id'   => $order->get_transaction_id(),
				'customer_user'     => $order->get_customer_id(),
				'order_status'      => 'wc-' . $order->get_status(),
				'order_date'        => $date ? $date->date( 'Y-m-d' ) : '',
				'order_date_hour'   => $date ? $date->date( 'H' ) : '',
				'order_date_minute' => $date ? $date->date( 'i' ) : '',
				'order_date_second' => $date ? $date->date( 's' ) : '',
				'_billing_email'    => $order->get_billing_email(),
			),
		);
	}

	/**
	 * Answer requests to PAY.JP in place of the stub, until the scenario ends.
	 *
	 * @param callable|null $answer Gets the method, the path, the body and the stub's flows. Returns null to
	 *                              leave the request to the stub, a WP_Error for no answer, or
	 *                              array( HTTP status, body ).
	 */
	public function answer_with( ?callable $answer ): void {
		$this->answer = $answer;
	}

	/**
	 * Print a line, with IDs that differ between runs replaced.
	 *
	 * @param string $text Text.
	 */
	public function line( string $text ): void {
		// Longest first: an ID can be the start of another one.
		$names = $this->names;
		uksort( $names, static fn( $a, $b ) => strlen( (string) $b ) <=> strlen( (string) $a ) );
		foreach ( $names as $value => $name ) {
			$text = (string) preg_replace( '/(?<![A-Za-z0-9])' . preg_quote( (string) $value, '/' ) . '(?![A-Za-z0-9])/', $name, $text );
		}
		$text = (string) preg_replace( '/wc_order_[A-Za-z0-9]+/', '{key}', $text );
		// The edit link depends on the order storage.
		WP_CLI::line( (string) preg_replace( '#https?://\S+/wp-admin/(?:post\.php\?post=|admin\.php\?page=wc-orders&action=edit&id=)(\{order \d+\})(?:&action=edit)?#', '{edit link of $1}', $text ) );
	}

	/**
	 * Mark the run as not valid.
	 *
	 * @param string $reason Why.
	 */
	public function fail( string $reason ): void {
		$this->failures[] = $reason;
		$this->line( '  FAILED: ' . $reason );
	}

	/**
	 * Delete everything the process created, look for leftovers and print the result. Runs once.
	 */
	public function finish(): void {
		if ( $this->finished ) {
			return;
		}
		$this->finished = true;
		$this->answer   = null;
		$this->next_request();

		$left = self::delete( $this->order_ids, array_values( $this->product_ids ), $this->action_ids );
		if ( $left ) {
			$this->failures[] = 'left on the site: ' . implode( ', ', $left );
		}
		// The actions that are kept belong to the site.
		foreach ( $this->action_ids as $action_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Action Scheduler cannot delete one line of a log.
			$GLOBALS['wpdb']->delete(
				$GLOBALS['wpdb']->prefix . 'actionscheduler_logs',
				array(
					'action_id' => $action_id,
					'message'   => self::ACTION_LOG,
				)
			);
		}
		$this->failures = array_merge( $this->failures, self::database_errors_since( $this->database_errors ) );
		WP_CLI::line( '== created and deleted: ' . count( $this->order_ids ) . ' orders, ' . count( $this->product_ids ) . ' products' );
		WP_CLI::line( $this->failures ? 'RESULT failed: ' . implode( ' / ', $this->failures ) : 'RESULT ok' );
	}

	/**
	 * Delete what killed runs left in the current order storage.
	 */
	public static function cleanup(): void {
		global $wpdb;
		self::wait_for_turn();
		add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked', 'Blocked by flow-scenarios.' ), PHP_INT_MAX );
		add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
		self::leave_reports_alone();
		$errors = count( $GLOBALS['EZSQL_ERROR'] ?? array() );

		$hpos = Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$orders   = $hpos
			? $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT order_id FROM %i WHERE meta_key = %s', $wpdb->prefix . 'wc_orders_meta', self::META ) )
			: $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type LIKE %s', $wpdb->postmeta, $wpdb->posts, self::META, 'shop_%' ) );
		$products = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s', $wpdb->postmeta, $wpdb->posts, self::META, 'product' ) );
		$actions  = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT action_id FROM %i WHERE message = %s', $wpdb->prefix . 'actionscheduler_logs', self::ACTION_LOG ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$left     = self::delete( array_map( 'intval', $orders ), array_map( 'intval', $products ), array_map( 'intval', $actions ) );
		$failures = $left ? array( 'left on the site: ' . implode( ', ', $left ) ) : array();
		// A search that failed looks like one that found nothing.
		$failures = array_merge( $failures, self::database_errors_since( $errors ) );
		WP_CLI::line( '== deleted: ' . count( $orders ) . ' orders, ' . count( $products ) . ' products' );
		WP_CLI::line( $failures ? 'RESULT failed: ' . implode( ' / ', $failures ) : 'RESULT ok' );
	}

	// ── Hooks ─────────────────────────────────────────────────────────────────

	/**
	 * Answer a request. PAY.JP is the stub; anything else gets no answer.
	 *
	 * @param mixed                $pre  Unused.
	 * @param array<string, mixed> $args Request.
	 * @param string               $url  URL.
	 * @return array<string, mixed>|WP_Error
	 */
	public function answer_request( $pre, $args, $url ) {
		if ( ! str_starts_with( (string) $url, PAYJP_API_BASE . '/' ) ) {
			return new WP_Error( 'blocked', 'Blocked by flow-scenarios.' );
		}
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$path   = substr( (string) $url, strlen( PAYJP_API_BASE ) );
		$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
		$body   = is_array( $body ) ? $body : array();

		$answer = $this->answer ? ( $this->answer )( $method, $path, $body, $this->flows ) : null;
		if ( null === $answer ) {
			$answer = $this->answer_as_payjp( $method, $path, $body );
		}
		$shown            = array_intersect_key( $body, array_flip( array( 'payment_flow_id', 'amount', 'capture_method' ) ) );
		$this->requests[] = $method . ' ' . $path . ( $shown ? ' ' . wp_json_encode( $shown ) : '' ) . ' -> ' . ( is_wp_error( $answer ) ? 'no answer' : $answer[0] );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => (string) wp_json_encode( $answer[1] ),
			'response' => array(
				'code'    => $answer[0],
				'message' => get_status_header_desc( $answer[0] ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Keep a mail in place of sending it.
	 *
	 * @param mixed                $pre  Unused.
	 * @param array<string, mixed> $mail Mail.
	 */
	public function catch_mail( $pre, $mail ): bool {
		$this->mails[] = $mail;
		return true;
	}

	/**
	 * Keep the warnings and errors of PAY.JP, and write nothing to the log of the site.
	 *
	 * @param mixed                $message Message.
	 * @param string               $level   Level.
	 * @param array<string, mixed> $context Context.
	 * @return null
	 */
	public function catch_log( $message, $level, $context ) {
		$entry = $level . ' ' . $message;
		if ( str_contains( (string) ( $context['source'] ?? '' ), 'payjp' ) && WC_Log_Levels::get_level_severity( $level ) >= WC_Log_Levels::get_level_severity( 'warning' ) && ! in_array( $entry, $this->logs, true ) ) {
			$this->logs[] = $entry;
		}
		return null;
	}

	/**
	 * Keep a PHP message, without the line: it differs between versions of the code.
	 *
	 * @param int    $level   Level.
	 * @param string $message Message.
	 * @param string $file    File.
	 */
	public function catch_php_message( $level, $message, $file ): bool {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- read only.
		if ( error_reporting() & $level ) {
			$entry = 'PHP message in ' . basename( $file ) . ': ' . wp_strip_all_tags( $message );
			if ( ! in_array( $entry, $this->logs, true ) ) {
				$this->logs[] = $entry;
			}
		}
		return true;
	}

	/**
	 * Stop at a redirect.
	 *
	 * @param string $url URL.
	 * @throws Flow_Scenarios_Redirect Always.
	 */
	public function catch_redirect( $url ) {
		throw new Flow_Scenarios_Redirect( esc_url_raw( str_replace( home_url(), '', (string) $url ) ) );
	}

	/**
	 * Mark an order before its first save, whoever creates it.
	 *
	 * @param WC_Abstract_Order $order Order, subscription or refund.
	 */
	public function mark_order( $order ): void {
		if ( 0 === $order->get_id() ) {
			$order->update_meta_data( self::META, $this->run );
		}
	}

	/**
	 * Remember a marked order of this run, to delete it.
	 *
	 * @param WC_Abstract_Order $order Order, subscription or refund.
	 */
	public function remember_order( $order ): void {
		$id = $order->get_id();
		if ( $this->run !== $order->get_meta( self::META ) ) {
			return;
		}
		if ( ! in_array( $id, $this->order_ids, true ) ) {
			$this->order_ids[] = $id;
			$this->name( (string) $id, 'order' );
		}
	}

	/**
	 * Remember a scheduled action, and mark it in its log for cleanup().
	 *
	 * @param int $action_id Action ID.
	 */
	public function remember_action( $action_id ): void {
		$this->action_ids[] = (int) $action_id;
		ActionScheduler::logger()->log( (string) $action_id, self::ACTION_LOG );
	}

	// ── Internals ─────────────────────────────────────────────────────────────

	/**
	 * What PAY.JP would answer. An endpoint that is not here makes the run fail.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path after the API base.
	 * @param array<string, mixed> $body   Body.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function answer_as_payjp( string $method, string $path, array $body ): array {
		if ( 'POST' === $method && '/payment_flows' === $path ) {
			$status = 'requires_payment_method';
			if ( ! empty( $body['confirm'] ) ) {
				$status = 'manual' === ( $body['capture_method'] ?? '' ) ? 'requires_capture' : 'succeeded';
			}
			$id = $this->add_flow( array( 'status' => $status ) + $body );
			return array( 200, $this->flows[ $id ] + array( 'client_secret' => $id . '_secret' ) );
		}

		if ( 'POST' === $method && '/payment_refunds' === $path ) {
			$id   = (string) ( $body['payment_flow_id'] ?? '' );
			$flow = $this->flows[ $id ] ?? null;
			if ( null === $flow ) {
				return $this->error( 404, 'not_found' );
			}
			$rest   = (int) $flow['amount'] - (int) ( $flow['stub_refunded'] ?? 0 );
			$amount = (int) ( $body['amount'] ?? $rest );
			if ( 'succeeded' !== $flow['status'] || $amount < 1 || $amount > $rest ) {
				return $this->error( 400, 'invalid_status' );
			}
			$this->flows[ $id ]['stub_refunded'] = (int) $flow['amount'] - $rest + $amount;
			return array(
				200,
				array(
					'id'              => $this->new_id( 're', 'refund' ),
					'object'          => 'payment_refund',
					'payment_flow_id' => $id,
					'amount'          => $amount,
					'status'          => 'succeeded',
					'livemode'        => false,
				),
			);
		}

		if ( preg_match( '#^/payment_flows/([^/?]+)(?:/(capture|cancel))?$#', $path, $m ) ) {
			$id     = rawurldecode( $m[1] );
			$action = $m[2] ?? '';
			if ( ! isset( $this->flows[ $id ] ) ) {
				return $this->error( 404, 'not_found' );
			}
			$status = $this->flows[ $id ]['status'];
			if ( 'POST' === $method && 'capture' === $action ) {
				if ( 'requires_capture' !== $status ) {
					return $this->error( 400, 'invalid_status' );
				}
				$this->flows[ $id ]['status'] = 'succeeded';
			} elseif ( 'POST' === $method && 'cancel' === $action ) {
				if ( in_array( $status, array( 'succeeded', 'canceled' ), true ) ) {
					return $this->error( 400, 'invalid_status' );
				}
				$this->flows[ $id ]['status'] = 'canceled';
			} elseif ( 'GET' !== $method || '' !== $action ) {
				return $this->unknown( $method, $path );
			}
			return array( 200, $this->flows[ $id ] );
		}

		return $this->unknown( $method, $path );
	}

	/**
	 * An error body of PAY.JP (RFC 9457).
	 *
	 * @param int    $status HTTP status.
	 * @param string $code   Error code.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function error( int $status, string $code ): array {
		return array(
			$status,
			array(
				'status' => $status,
				'code'   => $code,
				'title'  => $code,
				'detail' => 'flow-scenarios stub: ' . $code,
			),
		);
	}

	/**
	 * Fail the run for a request the stub does not know.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function unknown( string $method, string $path ): array {
		$this->fail( 'the stub has no answer for ' . $method . ' ' . $path . '; use answer_with()' );
		return $this->error( 404, 'not_found' );
	}

	/**
	 * Make an ID that is printed the same in every run.
	 *
	 * @param string $prefix Prefix of the ID.
	 * @param string $kind   Name to print.
	 */
	private function new_id( string $prefix, string $kind ): string {
		++$this->counter;
		$id = $prefix . '_fs' . $this->run . 'n' . $this->counter;
		$this->name( $id, $kind );
		return $id;
	}

	/**
	 * Print a value as {kind number}, numbered in each scenario.
	 *
	 * @param string $value Value.
	 * @param string $kind  Name to print.
	 */
	private function name( string $value, string $kind ): void {
		$number                = count( array_filter( $this->names, static fn( $name ) => str_starts_with( $name, '{' . $kind . ' ' ) ) ) + 1;
		$this->names[ $value ] = '{' . $kind . ' ' . $number . '}';
	}

	/**
	 * Forget what was read, as at the start of a request without a session (a webhook or cron).
	 */
	private function next_request(): void {
		wp_cache_flush_runtime();
		Payjp_Settings::flush_cache();
		WC()->session = null;
	}

	/**
	 * Print the requests and the log entries made outside a step, if any, and drop the mails.
	 *
	 * @param string $label Where they were made.
	 */
	private function print_setup( string $label ): void {
		if ( $this->requests || $this->logs ) {
			$this->line( '  (' . $label . ')' );
		}
		foreach ( $this->requests as $request ) {
			$this->line( '      PAY.JP: ' . $request );
		}
		foreach ( $this->logs as $log ) {
			$this->line( '      log: ' . $log );
		}
		$this->forget();
	}

	/**
	 * Drop the requests, mails and log entries not printed yet.
	 */
	private function forget(): void {
		$this->requests = array();
		$this->mails    = array();
		$this->logs     = array();
	}

	/**
	 * Notes of the order, oldest first.
	 *
	 * @param int $order_id Order ID.
	 * @return string[]
	 */
	private function notes( int $order_id ): array {
		$notes = wc_get_order_notes(
			array(
				'order_id' => $order_id,
				'orderby'  => 'comment_ID',
				'order'    => 'ASC',
			)
		);
		return array_map( static fn( $note ) => $note->content, $notes );
	}

	/**
	 * A product for the order. Without one, WooCommerce completes a paid order at once.
	 *
	 * @param bool $needs_processing False for a downloadable product.
	 * @throws RuntimeException If the product was deleted meanwhile.
	 */
	private function product( bool $needs_processing ): WC_Product {
		$key = (int) $needs_processing;
		if ( ! isset( $this->product_ids[ $key ] ) ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'flow-scenarios' );
			$product->set_status( 'private' );
			$product->set_regular_price( '1000' );
			$product->set_virtual( ! $needs_processing );
			$product->set_downloadable( ! $needs_processing );
			$product->update_meta_data( self::META, $this->run );
			$this->product_ids[ $key ] = $product->save();
		}
		$product = wc_get_product( $this->product_ids[ $key ] );
		if ( ! $product ) {
			throw new RuntimeException( 'The product is gone.' );
		}
		return $product;
	}

	/**
	 * Wait until no other run uses the site. Two at once make the database deadlock, and an order
	 * is then created or deleted in part. MySQL drops the lock when the process ends.
	 */
	private static function wait_for_turn(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a lock, not data.
		if ( '1' !== (string) $wpdb->get_var( "SELECT GET_LOCK( 'flow-scenarios', 600 )" ) ) {
			WP_CLI::line( 'RESULT failed: another run did not end within 10 minutes' );
			exit( 1 );
		}
	}

	/**
	 * Keep WooCommerce Subscriptions from scheduling an update of its reports at the end of the
	 * process. It would also cancel the updates the site has scheduled.
	 */
	private static function leave_reports_alone(): void {
		global $wp_filter;
		foreach ( $wp_filter['shutdown']->callbacks ?? array() as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( is_array( $function ) && is_object( $function[0] ) && 'WCS_Report_Cache_Manager' === get_class( $function[0] ) ) {
					remove_action( 'shutdown', $function, $priority );
				}
			}
		}
	}

	/**
	 * The database errors after the first ones. After a query that failed (a deadlock, for example)
	 * WooCommerce goes on with wrong data.
	 *
	 * @param int $known How many to skip.
	 * @return string[]
	 */
	private static function database_errors_since( int $known ): array {
		return array_map(
			static fn( $error ) => 'database error: ' . $error['error_str'],
			array_slice( $GLOBALS['EZSQL_ERROR'] ?? array(), $known )
		);
	}

	/**
	 * Delete orders, products and the scheduled actions about them.
	 *
	 * @param int[] $order_ids   Orders, subscriptions and refunds.
	 * @param int[] $product_ids Products.
	 * @param int[] $action_ids  Scheduled actions the run created. Those about none of the above are kept: loading
	 *                           WooCommerce can schedule actions the site needs, and cleanup() passes those of
	 *                           the other order storage too.
	 * @return string[] What is still there.
	 */
	private static function delete( array $order_ids, array $product_ids, array $action_ids ): array {
		global $wpdb;
		// Deleting makes WooCommerce schedule updates about what was deleted.
		foreach ( array( 'enqueue_async', 'schedule_single', 'schedule_recurring', 'schedule_cron' ) as $kind ) {
			add_filter( "pre_as_{$kind}_action", '__return_zero', PHP_INT_MAX );
		}

		// Refunds and renewal orders are newer than the order they belong to.
		foreach ( array_reverse( $order_ids ) as $id ) {
			$order = wc_get_order( $id );
			if ( $order ) {
				$order->delete( true );
			}
		}
		foreach ( $product_ids as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				$product->delete( true );
			}
		}

		$ids   = array_merge( $order_ids, $product_ids );
		$left  = array();
		$store = ActionScheduler::store();
		foreach ( $action_ids as $action_id ) {
			$args = $store->fetch_action( (string) $action_id )->get_args();
			$own  = false;
			array_walk_recursive(
				$args,
				static function ( $value ) use ( $ids, &$own ) {
					$own = $own || ( is_numeric( $value ) && in_array( (int) $value, $ids, true ) );
				}
			);
			if ( $own ) {
				$store->delete_action( (string) $action_id );
			}
		}
		if ( ! $ids ) {
			return $left;
		}

		$tables = array(
			$wpdb->posts                              => 'ID',
			$wpdb->postmeta                           => 'post_id',
			$wpdb->comments                           => 'comment_post_ID',
			$wpdb->prefix . 'wc_orders'               => 'id',
			$wpdb->prefix . 'wc_orders_meta'          => 'order_id',
			$wpdb->prefix . 'wc_order_stats'          => 'order_id',
			$wpdb->prefix . 'woocommerce_order_items' => 'order_id',
		);
		foreach ( $tables as $table => $column ) {
			$places = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE %i IN ( $places )", $table, $column, ...$ids ) );
			if ( $rows ) {
				$left[] = $rows . ' in ' . $table;
			}
		}
		return $left;
	}
}
