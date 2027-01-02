<?php
/**
 * Redirects of the code under test.
 *
 * @package Payjp_For_WooCommerce
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;
defined( 'WP_CLI' ) || exit;

/**
 * Thrown in place of a redirect, so that the exit after it is not reached.
 */
class Flow_Scenarios_Redirect extends Exception {}
