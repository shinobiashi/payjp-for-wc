<?php
/**
 * WP-CLI tasks for the compat-check skill, run by env.sh through
 * `wp eval-file <this file> <task> [args...]` on the wp-env development site.
 *
 * Tasks:
 * - preflight <guest_email> <customer_login> <page_slug>: report the site and anything an earlier check left
 * - setup <guest_email> <customer_login> <customer_email> <page_slug>: create the fixtures and print KEY=VALUE state
 * - orders <guest_email>: list the orders the check created
 * - order <order_id> <guest_email>: one of those orders as JSON (check.js reads it)
 * - cleanup <guest_email> <customer_login> <customer_email> <page_slug>
 *           [product_id total_sales stock stock_status admin_order_id admin_order_edit_lock]
 *
 * Every deletion is keyed on the markers above (the order billing email, the user login and email, the page slug)
 * and on the compatcheck_ transient prefix the stub uses, never on an ID range.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_CLI' ) || exit;

/**
 * Print one line to the WP-CLI output.
 *
 * @param string $line Line to print.
 */
function compat_check_out( string $line ): void {
	WP_CLI::line( $line );
}

/**
 * IDs of every order (any status, checkout drafts included) billed to the marker email.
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
		$ids[] = $order->get_id();
	}
	return $ids;
}

/**
 * The classic checkout page the check created, if it is still there.
 *
 * @param string $slug Marker page slug.
 * @return WP_Post|null
 */
function compat_check_page( string $slug ): ?WP_Post {
	$page = get_page_by_path( $slug, OBJECT, 'page' );
	if ( ! $page instanceof WP_Post || ! has_shortcode( $page->post_content, 'woocommerce_checkout' ) ) {
		return null;
	}
	return $page;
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
 * Report the site, and stop when it cannot run the check or an earlier check left something behind.
 *
 * @param string[] $args Guest email, customer login, page slug.
 */
function compat_check_preflight( array $args ): void {
	list( $guest_email, $customer_login, $page_slug ) = array_pad( $args, 3, '' );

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

	$leftovers = array();
	$orders    = $guest_email ? compat_check_order_ids( $guest_email ) : array();
	if ( $orders ) {
		$leftovers[] = 'orders ' . implode( ',', $orders );
	}
	if ( $customer_login && get_user_by( 'login', $customer_login ) ) {
		$leftovers[] = 'user ' . $customer_login;
	}
	if ( $page_slug && compat_check_page( $page_slug ) ) {
		$leftovers[] = 'page ' . $page_slug;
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
 * @param string[] $args Guest email, customer login, customer email, page slug.
 */
function compat_check_setup( array $args ): void {
	list( $guest_email, $customer_login, $customer_email, $page_slug ) = array_pad( $args, 4, '' );
	if ( '' === $guest_email || '' === $customer_login || '' === $customer_email || '' === $page_slug ) {
		WP_CLI::error( 'setup needs <guest_email> <customer_login> <customer_email> <page_slug>.' );
	}

	$product = compat_check_pick_product();
	if ( null === $product ) {
		WP_CLI::error( 'No published, purchasable simple product in stock priced at 50 or more.' );
	}

	$page = compat_check_page( $page_slug );
	if ( null === $page ) {
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Compat Check Classic Checkout',
				'post_name'    => $page_slug,
				'post_content' => '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->',
			),
			true
		);
		if ( is_wp_error( $page_id ) ) {
			WP_CLI::error( $page_id->get_error_message() );
		}
		$page = get_post( $page_id );
	}

	$password = wp_generate_password( 24, false );
	$user     = get_user_by( 'login', $customer_login );
	if ( $user ) {
		if ( $customer_email !== $user->user_email ) {
			WP_CLI::error( 'User ' . $customer_login . ' exists with another email; not touching it.' );
		}
		wp_set_password( $password, $user->ID );
		$user_id = $user->ID;
	} else {
		$user_id = wp_insert_user(
			array(
				'user_login' => $customer_login,
				'user_email' => $customer_email,
				'user_pass'  => $password,
				'role'       => 'customer',
			)
		);
		if ( is_wp_error( $user_id ) ) {
			WP_CLI::error( $user_id->get_error_message() );
		}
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

	compat_check_out( 'PRODUCT_ID=' . $product->get_id() );
	compat_check_out( 'PRODUCT_TOTAL_SALES=' . (int) $product->get_total_sales( 'edit' ) );
	compat_check_out( 'PRODUCT_STOCK=' . ( $product->managing_stock() ? (int) $product->get_stock_quantity( 'edit' ) : '' ) );
	compat_check_out( 'PRODUCT_STOCK_STATUS=' . $product->get_stock_status( 'edit' ) );
	compat_check_out( 'PAGE_ID=' . ( $page instanceof WP_Post ? $page->ID : '' ) );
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
				'#%d status=%s method=%s total=%s paid=%s txn=%s polls=%d payjp_meta=[%s]',
				$id,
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
	if ( ! $order instanceof WC_Order || '' === $email || $email !== $order->get_billing_email() ) {
		WP_CLI::error( 'Order ' . $id . ' is not one the check created.' );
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
 *                       _edit_lock, recorded by setup.
 */
function compat_check_cleanup( array $args ): void {
	global $wpdb;

	list( $guest_email, $customer_login, $customer_email, $page_slug, $product_id, $total_sales, $stock, $stock_status, $admin_order_id, $edit_lock ) = array_pad( $args, 10, '' );
	if ( '' === $guest_email || '' === $customer_login || '' === $customer_email || '' === $page_slug ) {
		WP_CLI::error( 'cleanup needs <guest_email> <customer_login> <customer_email> <page_slug>.' );
	}

	foreach ( compat_check_order_ids( $guest_email ) as $id ) {
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order || $guest_email !== $order->get_billing_email() ) {
			continue;
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'payjp_for_wc_poll_flow', array( 'order_id' => $id ), 'payjp-for-wc' );
		}
		$order->delete( true );
		compat_check_out( 'deleted order #' . $id );
	}

	$page = compat_check_page( $page_slug );
	if ( $page ) {
		wp_delete_post( $page->ID, true );
		compat_check_out( 'deleted page ' . $page_slug . ' (#' . $page->ID . ')' );
	}

	$user = get_user_by( 'login', $customer_login );
	if ( $user && $customer_email === $user->user_email ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $user->ID );
		compat_check_out( 'deleted user ' . $customer_login . ' (#' . $user->ID . ')' );
	} elseif ( $user ) {
		WP_CLI::warning( 'User ' . $customer_login . ' has another email; left alone.' );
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

	// The browser sessions of the check: their cart and customer data hold the marker emails.
	$sessions = $wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->prefix}woocommerce_sessions WHERE session_value LIKE %s OR session_value LIKE %s",
			'%' . $wpdb->esc_like( $guest_email ) . '%',
			'%' . $wpdb->esc_like( $customer_email ) . '%'
		)
	);
	compat_check_out( 'deleted WooCommerce session rows: ' . (int) $sessions );

	// WP Mail Logging (in .wp-env.json) logs the order emails; only the check's orders name the marker emails.
	$mails = $wpdb->prefix . 'wpml_mails';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $mails ) ) === $mails ) {
		$rows = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$mails} WHERE receiver LIKE %s OR receiver LIKE %s OR message LIKE %s OR message LIKE %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				'%' . $wpdb->esc_like( $guest_email ) . '%',
				'%' . $wpdb->esc_like( $customer_email ) . '%',
				'%' . $wpdb->esc_like( $guest_email ) . '%',
				'%' . $wpdb->esc_like( $customer_email ) . '%'
			)
		);
		compat_check_out( 'deleted mail log rows: ' . (int) $rows );
	}

	$lookup = $wpdb->prefix . 'wc_customer_lookup';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lookup ) ) === $lookup ) {
		$rows = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$lookup} WHERE email IN (%s, %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
				$guest_email,
				$customer_email
			)
		);
		compat_check_out( 'deleted customer lookup rows: ' . (int) $rows );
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
