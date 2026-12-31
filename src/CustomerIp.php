<?php
/**
 * IP del comprador.
 *
 * WooCommerce acepta la que venga en X-Real-IP o al principio de X-Forwarded-For, y esas
 * cabeceras las puede escribir el comprador. Cada proxy agrega al final la dirección que vio:
 * por eso se lee desde el final y se saltan los proxies conocidos.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class CustomerIp {

	/** Direcciones de Cloudflare: https://www.cloudflare.com/ips/ */
	const CLOUDFLARE = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/** IP de la petición en curso, o cadena vacía si no se puede saber. */
	public static function current() {
		$remote = self::header( 'REMOTE_ADDR' );
		$chain  = array_map( 'trim', explode( ',', self::header( 'HTTP_X_FORWARDED_FOR' ) ) );
		$ip     = self::pick( array_merge( $chain, array( $remote ) ) );
		if ( '' === $ip && ! self::is_public( $remote ) ) {
			// Hay un proxy interno que no informa la cadena.
			$ip = self::pick( array( self::header( 'HTTP_X_REAL_IP' ) ) );
		}

		/**
		 * IP del comprador que se informa a ClearSale. Ajústala si la tienda usa otro proxy o CDN.
		 *
		 * @param string $ip IP detectada, o vacía para usar la que guardó WooCommerce.
		 */
		return (string) apply_filters( 'csfw_customer_ip', $ip );
	}

	/** Última dirección pública que no es de un proxy conocido. */
	private static function pick( array $chain ) {
		foreach ( array_reverse( $chain ) as $ip ) {
			if ( self::is_public( $ip ) && ! self::is_cloudflare( $ip ) ) {
				return $ip;
			}
		}
		return '';
	}

	private static function is_public( $ip ) {
		return false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	private static function is_cloudflare( $ip ) {
		$ip = inet_pton( $ip );
		foreach ( self::CLOUDFLARE as $range ) {
			list( $network, $bits ) = explode( '/', $range );
			$network                = inet_pton( $network );
			if ( strlen( $network ) !== strlen( $ip ) ) {
				continue;
			}
			$bytes = intdiv( (int) $bits, 8 );
			$mask  = 0xff << ( 8 - (int) $bits % 8 ) & 0xff;
			if ( 0 === strncmp( $ip, $network, $bytes ) && ( ord( $ip[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask ) ) {
				return true;
			}
		}
		return false;
	}

	private static function header( $name ) {
		return isset( $_SERVER[ $name ] ) && is_string( $_SERVER[ $name ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $name ] ) ) : '';
	}
}
