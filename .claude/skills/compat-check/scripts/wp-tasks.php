<?php
/**
 * WP-CLI tasks for the compat-check skill, run by env.sh through
 * `wp eval-file <this file> <task> [args...]` on the wp-env development site.
 *
 * Tasks:
 * - preflight <guest_email> <customer_login> <customer_email> <page_slug>: report the site and anything an earlier check left
 * - setup <guest_email> <customer_login> <customer_email> <page_slug> <run_token>: create the fixtures and print KEY=VALUE state
 * - orders <guest_email>: list the guest orders billed to the marker email (fixture=yes: the check created it)
 * - order <order_id> <guest_email>: one of those orders as JSON (check.js reads it)
 * - cleanup <guest_email> <customer_login> <customer_email> <page_slug>
 *           [product_id total_sales stock stock_status admin_order_id admin_order_edit_lock
 *            sessions_max_id mails_max_id lookup_max_id]
 *
 * Every deletion is keyed on the markers above (guest orders billed to the guest email, the user login and email,
 * the page slug) and on the compatcheck_ transient prefix the stub uses, never on an ID range. The page, the user and
 * the orders also carry the _compat_check_fixture meta from the moment they are created (setup writes it on the page
 * and the user, the stub on every guest order created while it is installed): a page, a user or a guest order with a
 * marker slug, login or email but without the meta is the store's, so preflight stops on it, setup does not reuse it
 * and cleanup leaves it (and the rows keyed on its email) alone. setup also writes a run token in the
 * compatcheck_run_token option, which env.sh compares with state.env before cleanup changes anything, and
 * records the highest ID of the session, mail log and customer lookup tables: cleanup takes only the newer
 * rows that name a marker email, so a row that named one before the check stays.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_CLI' ) || exit;

defined( 'COMPAT_CHECK_FIXTURE_META' ) || define( 'COMPAT_CHECK_FIXTURE_META', '_compat_check_fixture' );
defined( 'COMPAT_CHECK_RUN_OPTION' ) || define( 'COMPAT_CHECK_RUN_OPTION', 'compatcheck_run_token' );

/**
 * Print one line to the WP-CLI output.
 *
 * @param string $line Line to print.
 */
function compat_check_out( string $line ): void {
	WP_CLI::line( $line );
}

/**
 * IDs of every guest order (any status, checkout drafts included) billed to the marker email. The check
 * places only guest orders; an order of a registered customer is not its, whatever the billing email.
 *
 * @param string $email Marker billing email.
 * @return int[]
 */
function compat_check_order_ids( string $email ): array {
	$orders = wc_get_orders(
		array(
			'billing_email' => $email,
			'status'        => array_keys( wc_get_order_statuses() ),
			'limit'         => -1,
			'orderby'       => 'ID',
			'order'         => 'ASC',
		)
	);
	$ids    = array();
	foreach ( is_array( $orders ) ? $orders : array() as $order ) {
		if ( 0 === $order->get_customer_id() ) {
			$ids[] = $order->get_id();
		}
	}
	return $ids;
}

/**
 * IDs of every page with the marker slug, in any status: a trashed page still holds the slug, and
 * WordPress would give a new page another one.
 *
 * @param string $slug Marker page slug.
 * @return int[]
 */
function compat_check_pages_with_slug( string $slug ): array {
	$ids = get_posts(
		array(
			'post_type'   => 'page',
			'name'        => $slug,
			'post_status' => array_keys( get_post_stati() ),
			'numberposts' => -1,
			'fields'      => 'ids',
			'orderby'     => 'ID',
			'order'       => 'ASC',
		)
	);
	return array_map( 'intval', $ids );
}

/**
 * Whether setup created this page or user: it writes the meta in the same call that creates it.
 *
 * @param string $type 'post' or 'user'.
 * @param int    $id   Post or user ID.
 * @return bool
 */
function compat_check_is_fixture( string $type, int $id ): bool {
	return '1' === (string) get_metadata( $type, $id, COMPAT_CHECK_FIXTURE_META, true );
}

/**
 * Whether the check created this order: the stub writes the meta before an order is first saved,
 * while the stub is installed. Read through the order, so it works with HPOS.
 *
 * @param WC_Order $order Order.
 * @return bool
 */
function compat_check_is_fixture_order( WC_Order $order ): bool {
	return '1' === (string) $order->get_meta( COMPAT_CHECK_FIXTURE_META );
}

/**
 * The guest rows of the customer lookup table that hold the marker email. WooCommerce counts the
 * check's guest orders on such a row (it finds guests by email), and deletes the row when cleanup
 * deletes those orders and the row has none left, so a row there before the check would go with them.
 *
 * @param string $email Marker guest email.
 * @return int[] Customer lookup IDs.
 */
function compat_check_guest_lookup_ids( string $email ): array {
	global $wpdb;

	$tables = compat_check_row_tables();
	if ( ! isset( $tables['lookup'] ) ) {
		return array();
	}
	$table = $tables['lookup'][0];
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from compat_check_row_tables().
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT customer_id FROM {$table} WHERE user_id IS NULL AND email = %s ORDER BY customer_id", $email ) );
	return array_map( 'intval', $ids );
}

/**
 * The guest orders billed to the marker email that the check did not create: the store's.
 *
 * @param string $email Marker guest email.
 * @return int[]
 */
function compat_check_store_order_ids( string $email ): array {
	$ids = array();
	foreach ( compat_check_order_ids( $email ) as $id ) {
		$order = wc_get_order( $id );
		if ( $order instanceof WC_Order && ! compat_check_is_fixture_order( $order ) ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

/**
 * The users that hold the marker login or one of the marker emails.
 *
 * @param string   $login  Marker customer login.
 * @param string[] $emails Marker emails.
 * @return WP_User[] Keyed by user ID.
 */
function compat_check_marker_users( string $login, array $emails ): array {
	$users = array();
	$found = array( get_user_by( 'login', $login ) );
	foreach ( $emails as $email ) {
		$found[] = get_user_by( 'email', $email );
	}
	foreach ( $found as $user ) {
		if ( $user instanceof WP_User ) {
			$users[ $user->ID ] = $user;
		}
	}
	return $users;
}

/**
 * The tables cleanup takes rows from by the marker emails, each with its auto-increment key: the
 * WooCommerce sessions, and the WP Mail Logging and customer lookup tables when they exist.
 *
 * @return array<string, string[]> Name => array( table, ID column ).
 */
function compat_check_row_tables(): array {
	global $wpdb;

	$tables = array( 'sessions' => array( $wpdb->prefix . 'woocommerce_sessions', 'session_id' ) );
	$extra  = array(
		'mails'  => array( $wpdb->prefix . 'wpml_mails', 'mail_id' ),
		'lookup' => array( $wpdb->prefix . 'wc_customer_lookup', 'customer_id' ),
	);
	foreach ( $extra as $name => $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- whether an optional table exists.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table[0] ) ) === $table[0] ) {
			$tables[ $name ] = $table;
		}
	}
	return $tables;
}

/**
 * The highest ID in each of those tables, taken by setup before it creates anything: a row the check
 * writes gets a higher one.
 *
 * @return array<string, int>
 */
function compat_check_row_max_ids(): array {
	global $wpdb;

	$ids = array();
	foreach ( compat_check_row_tables() as $name => $table ) {
		list( $table_name, $column ) = $table;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names from compat_check_row_tables().
		$ids[ $name ] = (int) $wpdb->get_var( "SELECT COALESCE(MAX({$column}), 0) FROM {$table_name}" );
	}
	return $ids;
}

/**
 * Whether a payment gateway is offered at checkout.
 *
 * @param string $id Gateway ID.
 * @return string
 */
function compat_check_gateway_state( string $id ): string {
	$gateways = WC()->payment_gateways()->payment_gateways();
	if ( ! isset( $gateways[ $id ] ) ) {
		return 'missing';
	}
	return $gateways[ $id ]->is_available() ? 'available' : 'not available';
}

/**
 * Report the site, and stop when it cannot run the check, an earlier check left something behind, or
 * the store has a page, a user or a guest order that a marker would pick.
 *
 * @param string[] $args Guest email, customer login, customer email, page slug.
 */
function compat_check_preflight( array $args ): void {
	list( $guest_email, $customer_login, $customer_email, $page_slug ) = array_pad( $args, 4, '' );
	if ( '' === $guest_email || '' === $customer_login || '' === $customer_email || '' === $page_slug ) {
		WP_CLI::error( 'preflight needs <guest_email> <customer_login> <customer_email> <page_slug>.' );
	}

	$blockers = array();
	$settings = get_option( 'payjp_settings', array() );
	$settings = is_array( $settings ) ? $settings : array();
	$checkout = wc_get_page_id( 'checkout' );
	$currency = get_woocommerce_currency();
	$card     = compat_check_gateway_state( 'payjp_card' );

	compat_check_out( 'HOME=' . home_url() );
	compat_check_out( 'BLOGNAME=' . rawurlencode( (string) get_option( 'blogname' ) ) );
	compat_check_out( 'WP_VERSION=' . get_bloginfo( 'version' ) );
	compat_check_out( 'WC_VERSION=' . WC()->version );
	compat_check_out( 'WC_DB_VERSION=' . get_option( 'woocommerce_db_version' ) );
	compat_check_out( 'WC_OPTION_VERSION=' . get_option( 'woocommerce_version' ) );
	compat_check_out( 'PHP_VERSION=' . PHP_VERSION );
	compat_check_out( 'PAYJP_VERSION=' . ( defined( 'PAYJP_FOR_WC_VERSION' ) ? PAYJP_FOR_WC_VERSION : 'not loaded' ) );
	compat_check_out( 'HPOS=' . ( 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ) ? 'yes' : 'no' ) );
	compat_check_out( 'CHECKOUT_BLOCK=' . ( $checkout > 0 && has_block( 'woocommerce/checkout', $checkout ) ? 'yes' : 'no' ) );
	$test_mode = class_exists( 'Payjp_Settings' ) ? Payjp_Settings::is_test_mode() : ! empty( $settings['test_mode'] );
	compat_check_out( 'TEST_MODE=' . ( $test_mode ? 'yes' : 'no' ) );
	compat_check_out( 'CURRENCY=' . $currency );
	compat_check_out( 'GUEST_CHECKOUT=' . get_option( 'woocommerce_enable_guest_checkout' ) );
	compat_check_out( 'COMING_SOON=' . get_option( 'woocommerce_coming_soon' ) );
	compat_check_out( 'GATEWAY_payjp_card=' . $card );
	compat_check_out( 'GATEWAY_payjp_paypay=' . compat_check_gateway_state( 'payjp_paypay' ) );

	if ( ! defined( 'PAYJP_API_BASE' ) ) {
		$blockers[] = 'payjp-for-wc is not active (PAYJP_API_BASE is not defined)';
	}
	if ( 'JPY' !== $currency ) {
		$blockers[] = 'the store currency is ' . $currency . ', not JPY';
	}
	if ( 'available' !== $card ) {
		$blockers[] = 'payjp_card is ' . $card . ' (enable it and save test keys; dummy keys are enough)';
	}
	if ( 'yes' !== get_option( 'woocommerce_enable_guest_checkout' ) ) {
		$blockers[] = 'guest checkout is off';
	}
	if ( 'yes' === get_option( 'woocommerce_coming_soon' ) ) {
		$blockers[] = 'coming soon mode is on';
	}
	if ( ! $test_mode ) {
		$blockers[] = 'PAY.JP test mode is off';
	}

	// Ours (the meta) go to LEFTOVERS, for cleanup. The store's go to BLOCKER: cleanup leaves them,
	// so "run cleanup first" would never clear them, and setup must not take them over.
	$leftovers = array();
	$store     = compat_check_store_order_ids( $guest_email );
	$orders    = array_values( array_diff( compat_check_order_ids( $guest_email ), $store ) );
	if ( $orders ) {
		$leftovers[] = 'orders ' . implode( ',', $orders );
	}
	foreach ( $store as $order_id ) {
		$blockers[] = 'guest order #' . $order_id . ' is billed to ' . $guest_email . ' but was not created by this check; change its billing email by hand';
	}
	// Not told apart from a run's own row by its content, and setup would let WooCommerce delete it.
	foreach ( compat_check_guest_lookup_ids( $guest_email ) as $lookup_id ) {
		$blockers[] = 'customer lookup row #' . $lookup_id . ' is a guest with the email ' . $guest_email . ': WooCommerce would count the check\'s guest orders on it and delete it when cleanup deletes them; delete it or change its email by hand';
	}
	if ( false !== get_option( COMPAT_CHECK_RUN_OPTION ) ) {
		$leftovers[] = 'run token (option ' . COMPAT_CHECK_RUN_OPTION . ')';
	}
	foreach ( compat_check_marker_users( $customer_login, array( $customer_email, $guest_email ) ) as $user ) {
		if ( compat_check_is_fixture( 'user', $user->ID ) ) {
			$leftovers[] = 'user ' . $user->user_login . ' (#' . $user->ID . ')';
		} else {
			$blockers[] = 'user #' . $user->ID . ' (' . $user->user_login . ', ' . $user->user_email . ') has a marker login or email but was not created by this check; change it by hand';
		}
	}
	foreach ( compat_check_pages_with_slug( $page_slug ) as $page_id ) {
		if ( compat_check_is_fixture( 'post', $page_id ) ) {
			$leftovers[] = 'page ' . $page_slug . ' (#' . $page_id . ')';
		} else {
			$blockers[] = 'page #' . $page_id . ' has the marker slug ' . $page_slug . ' but was not created by this check; change its slug by hand';
		}
	}
	compat_check_out( 'LEFTOVERS=' . ( $leftovers ? rawurlencode( implode( '; ', $leftovers ) ) : 'none' ) );

	foreach ( $blockers as $blocker ) {
		compat_check_out( 'BLOCKER=' . rawurlencode( $blocker ) );
	}
}

/**
 * Pick a product a guest can buy: published, simple, purchasable, in stock, priced at ¥50 or more
 * (the card gateway refuses smaller orders), unmanaged stock first.
 *
 * @return WC_Product|null
 */
function compat_check_pick_product(): ?WC_Product {
	$products = wc_get_products(
		array(
			'status'       => 'publish',
			'type'         => 'simple',
			'stock_status' => 'instock',
			'limit'        => 50,
			'orderby'      => 'ID',
			'order'        => 'ASC',
		)
	);
	$fallback = null;
	foreach ( $products as $product ) {
		if ( ! $product->is_purchasable() || (float) $product->get_price() < 50 ) {
			continue;
		}
		if ( ! $product->managing_stock() ) {
			return $product;
		}
		if ( null === $fallback && (int) $product->get_stock_quantity() >= 10 ) {
			$fallback = $product;
		}
	}
	return $fallback;
}

/**
 * Create the fixtures and print the state env.sh stores.
 *
 * @param string[] $args Guest email, customer login, customer email, page slug, run token.
 */
function compat_check_setup( array $args ): void {
	list( $guest_email, $customer_login, $customer_email, $page_slug, $token ) = array_pad( $args, 5, '' );
	if ( '' === $guest_email || '' === $customer_login || '' === $customer_email || '' === $page_slug ) {
		WP_CLI::error( 'setup needs <guest_email> <customer_login> <customer_email> <page_slug> <run_token>.' );
	}
	// env.sh makes the token, so it knows whose it is when this setup fails: a setup that lost a race
	// for the option must not clean up the run that holds it.
	if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $token ) ) {
		WP_CLI::error( 'The run token must be 32 lowercase hex characters.' );
	}

	$product = compat_check_pick_product();
	if ( null === $product ) {
		WP_CLI::error( 'No published, purchasable simple product in stock priced at 50 or more.' );
	}

	// Nothing is reused: before anything is created, any page with the slug and any user with the
	// login or a marker email stops setup, ours (left by an earlier check) or the store's.
	$pages = compat_check_pages_with_slug( $page_slug );
	if ( $pages ) {
		WP_CLI::error( 'A page with the slug ' . $page_slug . ' exists (#' . implode( ', #', $pages ) . '). Run env.sh preflight.' );
	}
	$users = compat_check_marker_users( $customer_login, array( $customer_email, $guest_email ) );
	if ( $users ) {
		WP_CLI::error( 'A user with the login ' . $customer_login . ' or a marker email exists (#' . implode( ', #', array_keys( $users ) ) . '). Run env.sh preflight.' );
	}
	$store_orders = compat_check_store_order_ids( $guest_email );
	if ( $store_orders ) {
		WP_CLI::error( 'A guest order billed to ' . $guest_email . ' exists that this check did not create (#' . implode( ', #', $store_orders ) . '). Run env.sh preflight.' );
	}
	$lookup_ids = compat_check_guest_lookup_ids( $guest_email );
	if ( $lookup_ids ) {
		WP_CLI::error( 'A customer lookup row for a guest with the email ' . $guest_email . ' exists (#' . implode( ', #', $lookup_ids ) . '). Run env.sh preflight.' );
	}
	if ( false !== get_option( COMPAT_CHECK_RUN_OPTION ) ) {
		WP_CLI::error( 'The option ' . COMPAT_CHECK_RUN_OPTION . ' exists: an earlier check was not cleaned up. Run env.sh preflight.' );
	}

	// The database's half of the run token; state.env keeps the other. env.sh compares them before cleanup
	// changes anything, so a state.env from before wp-env was cleaned or recreated (the same container name,
	// another database) cannot restore a product or an order there by its stale IDs.
	// Not add_option(): it upserts (INSERT ... ON DUPLICATE KEY UPDATE), so two setups that both passed the
	// check above would both "write" the token, and each reads its own back from this process's cache. A
	// plain INSERT fails on the existing key, so at most one setup gets the row; it is read back from the
	// database. The token is what tells the runs apart, so only the setup that wrote it goes on.
	global $wpdb;
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the insert must fail on an existing option, and the read skip the cache.
	$suppressed = $wpdb->suppress_errors( true );
	$inserted   = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", COMPAT_CHECK_RUN_OPTION, $token ) );
	$wpdb->suppress_errors( $suppressed );
	$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", COMPAT_CHECK_RUN_OPTION ) );
	// phpcs:enable WordPress.DB.DirectDatabaseQuery
	// The existence check above cached the option as missing.
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( COMPAT_CHECK_RUN_OPTION, 'options' );
	if ( 1 !== $inserted || $stored !== $token ) {
		WP_CLI::error( 'Could not write the run token (option ' . COMPAT_CHECK_RUN_OPTION . '): another setup may have written it first.' );
	}
	// Before anything is created: the rows the check writes (the customer's lookup row included) come after.
	$max_ids = compat_check_row_max_ids();

	// The meta goes in with the insert, so there is no moment when the page or the user exists without it.
	$page_id = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'publish',
			'post_title'   => 'Compat Check Classic Checkout',
			'post_name'    => $page_slug,
			'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
			'meta_input'   => array( COMPAT_CHECK_FIXTURE_META => '1' ),
		),
		true
	);
	if ( is_wp_error( $page_id ) ) {
		WP_CLI::error( $page_id->get_error_message() );
	}
	$page = get_post( $page_id );
	if ( ! $page instanceof WP_Post || $page_slug !== $page->post_name || ! compat_check_is_fixture( 'post', $page->ID ) ) {
		// cleanup finds pages by the slug, so one with another slug (WordPress also keeps slugs apart from
		// attachments) would be left behind: it goes here, by the ID just created.
		wp_delete_post( (int) $page_id, true );
		WP_CLI::error( 'The checkout page #' . $page_id . ' did not get the slug ' . $page_slug . ' and the marker meta, so it was deleted again. Is the slug taken by an attachment?' );
	}

	$password = wp_generate_password( 24, false );
	$user_id  = wp_insert_user(
		array(
			'user_login' => $customer_login,
			'user_email' => $customer_email,
			'user_pass'  => $password,
			'role'       => 'customer',
			'meta_input' => array( COMPAT_CHECK_FIXTURE_META => '1' ),
		)
	);
	if ( is_wp_error( $user_id ) ) {
		WP_CLI::error( $user_id->get_error_message() );
	}
	if ( ! compat_check_is_fixture( 'user', (int) $user_id ) ) {
		// cleanup deletes only a customer with the meta, so this one goes here, by the ID just created.
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( (int) $user_id );
		WP_CLI::error( 'The customer #' . $user_id . ' did not get the marker meta, so it was deleted again.' );
	}

	// The admin check opens a paid card order that can still be refunded, so the refund
	// button the gateway adds (do-api-refund) is expected. Opening it writes _edit_lock,
	// which cleanup puts back.
	$recent      = wc_get_orders(
		array(
			'payment_method' => 'payjp_card',
			'limit'          => 20,
			'orderby'        => 'ID',
			'order'          => 'DESC',
		)
	);
	$admin_order = null;
	foreach ( is_array( $recent ) ? $recent : array() as $candidate ) {
		if ( $candidate->is_paid() && $guest_email !== $candidate->get_billing_email() && (float) $candidate->get_total() - (float) $candidate->get_total_refunded() > 0 ) {
			$admin_order = $candidate;
			break;
		}
	}

	compat_check_out( 'RUN_TOKEN=' . $token );
	compat_check_out( 'SESSIONS_MAX_ID=' . $max_ids['sessions'] );
	compat_check_out( 'MAILS_MAX_ID=' . ( $max_ids['mails'] ?? '' ) );
	compat_check_out( 'LOOKUP_MAX_ID=' . ( $max_ids['lookup'] ?? '' ) );
	compat_check_out( 'PRODUCT_ID=' . $product->get_id() );
	compat_check_out( 'PRODUCT_TOTAL_SALES=' . (int) $product->get_total_sales( 'edit' ) );
	compat_check_out( 'PRODUCT_STOCK=' . ( $product->managing_stock() ? (int) $product->get_stock_quantity( 'edit' ) : '' ) );
	compat_check_out( 'PRODUCT_STOCK_STATUS=' . $product->get_stock_status( 'edit' ) );
	compat_check_out( 'PAGE_ID=' . $page->ID );
	compat_check_out( 'CUSTOMER_ID=' . (int) $user_id );
	compat_check_out( 'CUSTOMER_PASS=' . $password );
	compat_check_out( 'ADMIN_ORDER_ID=' . ( $admin_order ? $admin_order->get_id() : '' ) );
	compat_check_out( 'ADMIN_ORDER_EDIT_LOCK=' . ( $admin_order ? (string) $admin_order->get_meta( '_edit_lock' ) : '' ) );
}

/**
 * List the orders the check created, with what the plugin stored on them.
 *
 * @param string[] $args Guest email.
 */
function compat_check_orders( array $args ): void {
	$email = (string) ( $args[0] ?? '' );
	$ids   = $email ? compat_check_order_ids( $email ) : array();
	if ( ! $ids ) {
		compat_check_out( 'No orders billed to ' . $email . '.' );
		return;
	}
	foreach ( $ids as $id ) {
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order ) {
			continue;
		}
		$meta = array();
		foreach ( $order->get_meta_data() as $item ) {
			$data = $item->get_data();
			if ( str_starts_with( (string) $data['key'], '_payjp_' ) ) {
				$meta[] = $data['key'];
			}
		}
		$pending = function_exists( 'as_get_scheduled_actions' ) ? count(
			as_get_scheduled_actions(
				array(
					'hook'     => 'payjp_for_wc_poll_flow',
					'args'     => array( 'order_id' => $id ),
					'status'   => 'pending',
					'per_page' => 10,
				),
				'ids'
			)
		) : 0;
		compat_check_out(
			sprintf(
				'#%d fixture=%s status=%s method=%s total=%s paid=%s txn=%s polls=%d payjp_meta=[%s]',
				$id,
				compat_check_is_fixture_order( $order ) ? 'yes' : 'no',
				$order->get_status(),
				$order->get_payment_method(),
				$order->get_total(),
				$order->is_paid() ? 'yes' : 'no',
				'' === $order->get_transaction_id() ? '-' : $order->get_transaction_id(),
				$pending,
				implode( ',', $meta )
			)
		);
		foreach ( array_reverse( wc_get_order_notes( array( 'order_id' => $id ) ) ) as $note ) {
			compat_check_out( '    note: ' . wp_strip_all_tags( $note->content ) );
		}
	}
}

/**
 * Print one order the check created as JSON: what the plugin stored on it.
 *
 * @param string[] $args Order ID, guest email.
 */
function compat_check_order( array $args ): void {
	list( $id, $email ) = array_pad( $args, 2, '' );
	$order              = wc_get_order( (int) $id );
	if ( ! $order instanceof WC_Order || '' === $email || $email !== $order->get_billing_email() || 0 !== $order->get_customer_id() ) {
		WP_CLI::error( 'Order ' . $id . ' is not one the check created.' );
	}
	if ( ! compat_check_is_fixture_order( $order ) ) {
		// Said here, where check.js reports it: cleanup deletes only tagged orders, so this one would stay.
		WP_CLI::error( 'Order ' . $id . ' has no ' . COMPAT_CHECK_FIXTURE_META . ' meta, so cleanup will leave it: the stub tags the orders created while it is installed.' );
	}
	$meta = array();
	foreach ( $order->get_meta_data() as $item ) {
		$data = $item->get_data();
		if ( str_starts_with( (string) $data['key'], '_payjp_' ) ) {
			$meta[] = (string) $data['key'];
		}
	}
	compat_check_out(
		(string) wp_json_encode(
			array(
				'id'             => $order->get_id(),
				'status'         => $order->get_status(),
				'payment_method' => $order->get_payment_method(),
				'paid'           => $order->is_paid(),
				'transaction_id' => $order->get_transaction_id(),
				'payjp_meta'     => $meta,
			)
		)
	);
}

/**
 * Delete what the check created and put the product's counters back.
 *
 * @param string[] $args Guest email, customer login, customer email, page slug, then optionally
 *                       product ID, total sales, stock, stock status, admin order ID and its
 *                       _edit_lock, and the highest session, mail log and customer lookup IDs,
 *                       recorded by setup.
 */
function compat_check_cleanup( array $args ): void {
	global $wpdb;

	list( $guest_email, $customer_login, $customer_email, $page_slug, $product_id, $total_sales, $stock, $stock_status, $admin_order_id, $edit_lock, $sessions_max, $mails_max, $lookup_max ) = array_pad( $args, 13, '' );
	$row_baseline = array(
		'sessions' => $sessions_max,
		'mails'    => $mails_max,
		'lookup'   => $lookup_max,
	);
	if ( '' === $guest_email || '' === $customer_login || '' === $customer_email || '' === $page_slug ) {
		WP_CLI::error( 'cleanup needs <guest_email> <customer_login> <customer_email> <page_slug>.' );
	}

	// A marker email that a user or a guest order this check did not create holds is the store's: its sessions,
	// mail log rows and customer lookup row are left alone. Checked before the fixture user goes.
	$store_orders = compat_check_store_order_ids( $guest_email );
	$emails       = array();
	foreach ( array( $guest_email, $customer_email ) as $email ) {
		$owner = get_user_by( 'email', $email );
		if ( $owner instanceof WP_User && ! compat_check_is_fixture( 'user', $owner->ID ) ) {
			WP_CLI::warning( 'User #' . $owner->ID . ' was not created by this check but has ' . $email . '; the rows keyed on that email are left alone.' );
			continue;
		}
		if ( $guest_email === $email && $store_orders ) {
			WP_CLI::warning( 'Guest order #' . implode( ', #', $store_orders ) . ' is billed to ' . $email . ' but was not created by this check; it and the rows keyed on that email are left alone.' );
			continue;
		}
		$emails[] = $email;
	}

	// Only the orders the stub tagged: the meta, not the email, says the check created them.
	foreach ( compat_check_order_ids( $guest_email ) as $id ) {
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order || $guest_email !== $order->get_billing_email() || 0 !== $order->get_customer_id() || ! compat_check_is_fixture_order( $order ) ) {
			continue;
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'payjp_for_wc_poll_flow', array( 'order_id' => $id ), 'payjp-for-wc' );
		}
		$order->delete( true );
		compat_check_out( 'deleted order #' . $id );
	}

	foreach ( compat_check_pages_with_slug( $page_slug ) as $page_id ) {
		if ( ! compat_check_is_fixture( 'post', $page_id ) ) {
			WP_CLI::warning( 'Page #' . $page_id . ' has the slug ' . $page_slug . ' but was not created by this check; left alone.' );
			continue;
		}
		wp_delete_post( $page_id, true );
		compat_check_out( 'deleted page ' . $page_slug . ' (#' . $page_id . ')' );
	}

	$user = get_user_by( 'login', $customer_login );
	if ( $user instanceof WP_User && $customer_email === $user->user_email && compat_check_is_fixture( 'user', $user->ID ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user->ID );
		compat_check_out( 'deleted user ' . $customer_login . ' (#' . $user->ID . ')' );
	} elseif ( $user instanceof WP_User ) {
		WP_CLI::warning( 'User ' . $customer_login . ' (#' . $user->ID . ') was not created by this check; left alone.' );
	}

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-off cleanup of rows only this check writes.
	$transients = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_compatcheck_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_compatcheck_' ) . '%'
		)
	);
	compat_check_out( 'deleted transient rows: ' . (int) $transients );

	// Only the rows written since setup took the highest IDs: a row that named a marker email before the
	// check is not told apart from the check's by its content, so it stays. Without those IDs (cleanup by
	// the markers only) none of these rows go.
	$labels = array(
		'sessions' => 'WooCommerce session rows',
		'mails'    => 'mail log rows',
		'lookup'   => 'customer lookup rows',
	);
	foreach ( compat_check_row_tables() as $name => $table ) {
		list( $table_name, $column ) = $table;
		$after                       = (string) ( $row_baseline[ $name ] ?? '' );
		if ( ! ctype_digit( $after ) ) {
			WP_CLI::warning( 'No highest ID from setup for ' . $table_name . ': its rows that name a marker email are left alone.' );
			continue;
		}
		$deleted = 0;
		foreach ( $emails as $email ) {
			$like = '%' . $wpdb->esc_like( $email ) . '%';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names from compat_check_row_tables().
			if ( 'sessions' === $name ) {
				// The browser sessions of the check: their cart and customer data hold the marker emails.
				$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE {$column} > %d AND session_value LIKE %s", (int) $after, $like ) );
			} elseif ( 'mails' === $name ) {
				// WP Mail Logging (in .wp-env.json) logs the order emails.
				$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE {$column} > %d AND ( receiver LIKE %s OR message LIKE %s )", (int) $after, $like, $like ) );
			} else {
				$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table_name} WHERE {$column} > %d AND email = %s", (int) $after, $email ) );
			}
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		compat_check_out( 'deleted ' . $labels[ $name ] . ': ' . $deleted );
	}
	// phpcs:enable WordPress.DB.DirectDatabaseQuery

	$product = '' !== $product_id ? wc_get_product( (int) $product_id ) : null;
	if ( $product instanceof WC_Product ) {
		$changed = array();
		if ( '' !== $total_sales && (int) $total_sales !== (int) $product->get_total_sales( 'edit' ) ) {
			$product->set_total_sales( (int) $total_sales );
			$changed[] = 'total_sales=' . (int) $total_sales;
		}
		if ( '' !== $stock && $product->managing_stock() && (int) $stock !== (int) $product->get_stock_quantity( 'edit' ) ) {
			$product->set_stock_quantity( (int) $stock );
			$changed[] = 'stock=' . (int) $stock;
		}
		if ( '' !== $stock_status && $stock_status !== $product->get_stock_status( 'edit' ) ) {
			$product->set_stock_status( $stock_status );
			$changed[] = 'stock_status=' . $stock_status;
		}
		if ( $changed ) {
			$product->save();
		}
		compat_check_out( 'product #' . $product->get_id() . ': ' . ( $changed ? 'restored ' . implode( ', ', $changed ) : 'unchanged' ) );
	}

	$admin_order = '' !== $admin_order_id ? wc_get_order( (int) $admin_order_id ) : null;
	if ( $admin_order instanceof WC_Order && (string) $admin_order->get_meta( '_edit_lock' ) !== $edit_lock ) {
		if ( '' === $edit_lock ) {
			$admin_order->delete_meta_data( '_edit_lock' );
		} else {
			$admin_order->update_meta_data( '_edit_lock', $edit_lock );
		}
		$admin_order->save_meta_data();
		compat_check_out( 'order #' . $admin_order->get_id() . ': restored _edit_lock' );
	}

	if ( delete_option( COMPAT_CHECK_RUN_OPTION ) ) {
		compat_check_out( 'deleted the run token' );
	}
}

// `wp eval-file` passes the words after the file name in $args.
$compat_check_argv = isset( $args ) && is_array( $args ) ? array_values( $args ) : array();
$compat_check_task = (string) ( $compat_check_argv[0] ?? '' );
$compat_check_args = array_map( 'strval', array_slice( $compat_check_argv, 1 ) );

switch ( $compat_check_task ) {
	case 'preflight':
		compat_check_preflight( $compat_check_args );
		break;
	case 'setup':
		compat_check_setup( $compat_check_args );
		break;
	case 'orders':
		compat_check_orders( $compat_check_args );
		break;
	case 'order':
		compat_check_order( $compat_check_args );
		break;
	case 'cleanup':
		compat_check_cleanup( $compat_check_args );
		break;
	default:
		WP_CLI::error( 'Unknown task "' . $compat_check_task . '". Use preflight, setup, orders, order or cleanup.' );
}
