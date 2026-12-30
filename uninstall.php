<?php
/**
 * Borra los ajustes y los datos de tarjeta. El resultado del análisis queda en cada pedido como historial.
 *
 * @package CSFW
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$csfw_sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( get_current_blog_id() );
foreach ( $csfw_sites as $csfw_site ) {
	if ( is_multisite() ) {
		switch_to_blog( $csfw_site );
	}
	delete_option( 'woocommerce_csfw_settings' );
	delete_transient( 'csfw_token' );
	wp_clear_scheduled_hook( 'csfw_daily' );

	// El pedido puede estar en las tablas de WooCommerce o en las de WordPress.
	foreach ( array( $wpdb->postmeta, $wpdb->prefix . 'wc_orders_meta' ) as $csfw_table ) {
		// phpcs:disable WordPress.DB
		if ( $csfw_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $csfw_table ) ) ) ) {
			$wpdb->query( "DELETE FROM `$csfw_table` WHERE meta_key IN ( '_csfw_payway_card', '_csfw_fiserv_card' )" );
		}
		// phpcs:enable
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
