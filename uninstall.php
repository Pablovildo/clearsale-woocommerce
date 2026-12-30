<?php
/**
 * Borra los ajustes. Los datos de análisis quedan en cada pedido como historial.
 *
 * @package CSFW
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'woocommerce_csfw_settings' );
delete_transient( 'csfw_token' );
