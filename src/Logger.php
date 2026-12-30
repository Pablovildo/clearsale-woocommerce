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
		wc_get_logger()->log( $level, "Pedido $order_id: " . self::redact( $message ), array( 'source' => 'clearsale' ) );
	}

	/** Quita credenciales y correos. */
	public static function redact( $message ) {
		foreach ( array_keys( Options::CONSTANTS ) as $key ) {
			$secret = Options::get( $key );
			if ( '' !== $secret ) {
				$message = str_replace( $secret, '***', $message );
			}
		}
		// ClearSale puede repetir un correo en sus mensajes de validación.
		return preg_replace( '/[^\s@|"]+@[^\s@|"]+/', '***', $message );
	}
}
