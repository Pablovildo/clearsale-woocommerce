<?php
/**
 * Registro en WooCommerce > Estado > Registros. No recibe datos personales ni credenciales.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Logger {

	public static function log( $level, $order_id, $message ) {
		foreach ( array_keys( Options::CONSTANTS ) as $key ) {
			$secret = Options::get( $key );
			if ( '' !== $secret ) {
				$message = str_replace( $secret, '***', $message );
			}
		}
		// ClearSale puede repetir un correo en sus mensajes de validación.
		$message = preg_replace( '/[^\s@|"]+@[^\s@|"]+/', '***', $message );
		wc_get_logger()->log( $level, "Pedido $order_id: $message", array( 'source' => 'clearsale' ) );
	}
}
