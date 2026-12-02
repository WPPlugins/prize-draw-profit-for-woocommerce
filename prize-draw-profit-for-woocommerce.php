<?php
/**
 * Plugin Name:       Prize Draw Profit for WooCommerce
 * Plugin URI:        https://thelotterycfo.com/prize-draw-profit
 * Description:       See what each prize draw really made: ticket money, VAT on HMRC's view and the exempt view, card fees, prize cost, free entries and break-even.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            The Lottery CFO
 * Author URI:        https://thelotterycfo.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       prize-draw-profit-for-woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package DrawPnL
 */

defined( 'ABSPATH' ) || exit;

define( 'DRAWPNL_VERSION', '0.1.0' );

// Declare compatibility with WooCommerce's order storage (HPOS).
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		require_once __DIR__ . '/includes/class-calculator.php';
		require_once __DIR__ . '/includes/class-sales.php';
		require_once __DIR__ . '/includes/class-readers.php';
		if ( is_admin() ) {
			require_once __DIR__ . '/includes/class-admin.php';
			\DrawPnL\Admin::init();
		}
	}
);
