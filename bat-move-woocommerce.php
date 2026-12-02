<?php
/**
 * Plugin Name:       Bat Move for WooCommerce
 * Description:       Send WooCommerce orders to Bat Move same-day delivery and keep tracking in sync.
 * Version:           1.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Bat Move
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       bat-move
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:    11.3
 *
 * @package BatMove
 */

defined( 'ABSPATH' ) || exit;

define( 'BATMOVE_VERSION', '1.1.0' );
define( 'BATMOVE_FILE', __FILE__ );
define( 'BATMOVE_DIR', plugin_dir_path( __FILE__ ) );

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', BATMOVE_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'bat-move', false, dirname( plugin_basename( BATMOVE_FILE ) ) . '/languages' );
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		foreach ( array( 'logic', 'api', 'meta', 'settings', 'push', 'webhook', 'returns', 'display' ) as $name ) {
			require_once BATMOVE_DIR . 'includes/class-batmove-' . $name . '.php';
		}
		BatMove_Settings::register();
		BatMove_Push::register();
		BatMove_Webhook::register();
		BatMove_Returns::register();
		BatMove_Display::register();

		add_action(
			'woocommerce_shipping_init',
			static function () {
				require_once BATMOVE_DIR . 'includes/class-batmove-shipping-method.php';
			}
		);
		add_filter(
			'woocommerce_shipping_methods',
			static function ( $methods ) {
				$methods['batmove'] = 'BatMove_Shipping_Method';
				return $methods;
			}
		);

		add_filter(
			'woocommerce_get_settings_pages',
			static function ( $pages ) {
				require_once BATMOVE_DIR . 'includes/class-batmove-settings-tab.php';
				$pages[] = new BatMove_Settings_Tab();
				return $pages;
			}
		);
	}
);
