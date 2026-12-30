<?php
/**
 * Lectura de los ajustes.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Options {

	const KEY = 'woocommerce_csfw_settings';

	/** Credenciales que también se pueden definir en wp-config.php. */
	const CONSTANTS = array(
		'api_key'       => 'CSFW_API_KEY',
		'client_id'     => 'CSFW_CLIENT_ID',
		'client_secret' => 'CSFW_CLIENT_SECRET',
	);

	/**
	 * Pasarelas que no entregan los datos de tarjeta que ClearSale necesita.
	 *
	 * El plugin de Getnet Argentina cobra en la página de Getnet y su API no documenta esos datos.
	 */
	const EXCLUDED_METHODS = array( 'getnet_gateway' );

	/** Medios de pago a analizar, sin los excluidos. */
	public static function methods() {
		return array_diff( (array) self::get( 'methods', array() ), self::EXCLUDED_METHODS );
	}

	public static function get( $key, $fallback = '' ) {
		if ( isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] ) ) {
			return (string) constant( self::CONSTANTS[ $key ] );
		}
		$all = get_option( self::KEY, array() );
		return isset( $all[ $key ] ) && '' !== $all[ $key ] ? $all[ $key ] : $fallback;
	}

	public static function is_ready() {
		return 'yes' === self::get( 'enabled', 'no' )
			&& '' !== self::get( 'api_key' )
			&& '' !== self::get( 'client_id' )
			&& '' !== self::get( 'client_secret' );
	}

	public static function is_passive() {
		return 'yes' === self::get( 'passive', 'yes' );
	}

	/** El plugin oficial usa los primeros 10 caracteres del ClientID como APP_ID. */
	public static function app_id() {
		return self::get( 'app_id', substr( self::get( 'client_id' ), 0, 10 ) );
	}

	public static function api_base() {
		$base = 'production' === self::get( 'environment', 'sandbox' )
			? 'https://integration.clear.sale'
			: 'https://sandbox.clear.sale';

		/**
		 * Permite cambiar el servidor de ClearSale.
		 *
		 * @param string $base URL sin barra final.
		 */
		return untrailingslashit( apply_filters( 'csfw_api_base_url', $base ) );
	}
}
