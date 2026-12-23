<?php
/**
 * PAY.JP API stub for the compat-check skill.
 *
 * Installed by `env.sh setup` as a must-use plugin on the wp-env development
 * site and removed by `env.sh cleanup`. It answers every request to
 * PAYJP_API_BASE locally, so a check never reaches PAY.JP and needs no real
 * API key. The flows it creates go to `succeeded` on the first read, which is
 * what the return URL and the poller see after a customer pays.
 *
 * Three hours after it was copied (file mtime) the stub stops answering and
 * fails every PAY.JP request instead, so a check that was never cleaned up
 * cannot keep faking payments, and a late check cannot reach PAY.JP with the
 * site's keys either. `env.sh stub` copies it again.
 *
 * Markers that `env.sh cleanup` looks for (keep both files in step):
 * - IDs: pfw_compatcheck_*, sfw_compatcheck_*, cus_compatcheck_*, pr_compatcheck_*
 * - transients: compatcheck_* (compatcheck_site_probe is the token below)
 * - debug.log lines: [compat-check-stub]
 * - order meta: _compat_check_fixture = 1 on every guest order created while it is
 *   installed (below); cleanup deletes a guest order billed to the marker email only
 *   when it has this meta, so an order the store already had is never the check's
 *
 * It also proves to `env.sh` that the URL the browser and curl reach is this site:
 * env.sh writes a random token in the compatcheck_site_probe transient through the CLI
 * container, and the stub sends it back in the X-Compat-Check-Probe header of a front-end
 * page. Another site on the same URL has no such token.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		if ( ! defined( 'PAYJP_API_BASE' ) || ! is_string( $url ) || ! str_starts_with( $url, PAYJP_API_BASE ) ) {
			return $pre;
		}
		if ( time() - (int) filemtime( __FILE__ ) > 3 * HOUR_IN_SECONDS ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- tells why PAY.JP calls fail.
			error_log( '[compat-check-stub] expired: run env.sh stub or env.sh cleanup' );
			return new WP_Error( 'compat_check_stub_expired', 'The compat-check stub has expired. Run env.sh stub or env.sh cleanup.' );
		}

		$path   = (string) wp_parse_url( substr( $url, strlen( PAYJP_API_BASE ) ), PHP_URL_PATH );
		$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
		$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
		$body   = is_array( $body ) ? $body : array();
		$code   = 200;
		$data   = null;
		$ttl    = 6 * HOUR_IN_SECONDS;

		if ( 'POST' === $method && '/payment_flows' === $path ) {
			$id   = 'pfw_compatcheck_' . wp_generate_password( 12, false );
			$flow = array(
				'id'            => $id,
				'object'        => 'payment_flow',
				'client_secret' => $id . '_secret_stub',
				'status'        => 'requires_payment_method',
				'amount'        => (int) ( $body['amount'] ?? 0 ),
				'currency'      => 'jpy',
				'livemode'      => false,
			);
			set_transient( 'compatcheck_' . $id, $flow, $ttl );
			$data = $flow;
		} elseif ( preg_match( '#^/payment_flows/(pfw_compatcheck_[A-Za-z0-9]+)(/cancel)?$#', $path, $m ) ) {
			$flow = get_transient( 'compatcheck_' . $m[1] );
			if ( ! is_array( $flow ) ) {
				$code = 404;
			} elseif ( 'GET' === $method && empty( $m[2] ) ) {
				if ( 'requires_payment_method' === $flow['status'] ) {
					$flow['status']            = 'succeeded';
					$flow['payment_method_id'] = 'pm_compatcheck';
					set_transient( 'compatcheck_' . $m[1], $flow, $ttl );
				}
				$data = $flow;
			} elseif ( 'POST' === $method && ! empty( $m[2] ) && in_array( $flow['status'], array( 'requires_payment_method', 'requires_capture' ), true ) ) {
				$flow['status'] = 'canceled';
				set_transient( 'compatcheck_' . $m[1], $flow, $ttl );
				$data = $flow;
			} else {
				$code = 400;
			}
		} elseif ( 'POST' === $method && '/payment_refunds' === $path && str_starts_with( (string) ( $body['payment_flow_id'] ?? '' ), 'pfw_compatcheck_' ) ) {
			$data = array(
				'id'              => 'pr_compatcheck_' . wp_generate_password( 12, false ),
				'object'          => 'payment_refund',
				'payment_flow_id' => (string) $body['payment_flow_id'],
				'amount'          => (int) ( $body['amount'] ?? 0 ),
				'status'          => 'succeeded',
				'livemode'        => false,
			);
		} elseif ( 'POST' === $method && '/customers' === $path ) {
			$data = array(
				'id'       => 'cus_compatcheck_' . wp_generate_password( 12, false ),
				'object'   => 'customer',
				'livemode' => false,
			);
		} elseif ( 'POST' === $method && '/setup_flows' === $path ) {
			$id   = 'sfw_compatcheck_' . wp_generate_password( 12, false );
			$data = array(
				'id'            => $id,
				'object'        => 'setup_flow',
				'client_secret' => $id . '_secret_stub',
				'status'        => 'requires_payment_method',
				'customer_id'   => (string) ( $body['customer_id'] ?? '' ),
				'livemode'      => false,
			);
		} else {
			$code = 404;
		}

		if ( null === $data ) {
			$data = array(
				'error' => array(
					'type'    => 'client_error',
					'code'    => 'compat_check_not_stubbed',
					'message' => 'Not answered by the compat-check stub.',
				),
			);
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the check reads these lines, and cleanup removes them.
		error_log( '[compat-check-stub] ' . $method . ' ' . $path . ' -> ' . $code );

		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode( $data ),
			'response' => array(
				'code'    => $code,
				'message' => get_status_header_desc( $code ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

add_action(
	'send_headers',
	static function () {
		$token = get_transient( 'compatcheck_site_probe' );
		if ( is_string( $token ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $token ) ) {
			header( 'X-Compat-Check-Probe: ' . $token );
		}
	}
);

// Tag the guest orders created while the stub is installed, before their first save writes them
// (the ID is still 0), so the meta is there from the start. A later save does not tag: re-saving an
// order the store already had leaves it the store's. Every guest order, whatever its email: the first
// save can come before the email is set (wc_create_order() saves the order before its caller sets the
// billing email), and cleanup also wants the marker email. A tagged order whose email never becomes the
// marker is not found by cleanup (docs/review-backlog.md G1-17). Not tied to the expiry above: an
// order placed late is still the check's to clean up.
add_action(
	'woocommerce_before_order_object_save',
	static function ( $order ) {
		if ( $order instanceof WC_Order && 0 === $order->get_id() && 0 === $order->get_customer_id() ) {
			$order->update_meta_data( '_compat_check_fixture', '1' );
		}
	}
);
