<?php
/**
 * Plugin Name:          Antifraude ClearSale para WooCommerce
 * Plugin URI:           https://github.com/Pablovildo/clearsale-woocommerce
 * Description:          Envía los pedidos a ClearSale para el análisis de fraude y aplica su decisión en la tienda. Plugin independiente, no oficial.
 * Version:              0.7.1
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.2
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          clearsale-woocommerce
 *
 * @package CSFW
 */

defined( 'ABSPATH' ) || exit;

define( 'CSFW_VERSION', '0.7.1' );
define( 'CSFW_FILE', __FILE__ );

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'CSFW\\' ) ) {
			return;
		}
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, 5 ) ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CSFW_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', CSFW_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'WooCommerce' ) ) {
			\CSFW\Plugin::boot();
		}
	}
);

register_deactivation_hook(
	__FILE__,
	static function ( $network_wide ) {
		// Al reactivarlo, la tarea diaria retoma los pedidos pendientes.
		$sites = is_multisite() && $network_wide ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );
		foreach ( $sites as $site ) {
			if ( is_multisite() ) {
				switch_to_blog( $site );
			}
			wp_clear_scheduled_hook( 'csfw_daily' );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( '', array(), 'csfw' );
			}
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
	}
);
