<?php
/**
 * Base de los adaptadores: guarda datos de tarjeta en el pedido hasta que ClearSale lo recibe.
 *
 * @package CSFW
 */

namespace CSFW\Gateways;

defined( 'ABSPATH' ) || exit;

abstract class CardGateway {

	const ID        = '';
	const META_CARD = '';

	public static function init() {
		add_action( 'csfw_session_captured', array( static::class, 'capture' ) );
		add_filter( 'csfw_payment_data', array( static::class, 'payment_data' ), 5, 2 );
		add_action( 'csfw_order_submitted', array( static::class, 'forget' ) );
		foreach ( array( 'failed', 'cancelled' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( static::class, 'forget' ) );
		}
	}

	/** Lee del checkout los datos permitidos. El pedido se guarda después. */
	abstract public static function capture( $order );

	/** Agrega los datos de la tarjeta al pago. */
	abstract public static function payment_data( $data, $order );

	/** @param \WC_Order|int $order Pedido o su ID. */
	public static function forget( $order ) {
		$order = wc_get_order( $order );
		if ( ! $order || ! $order->meta_exists( static::META_CARD ) ) {
			return;
		}
		$order->delete_meta_data( static::META_CARD );
		$order->save_meta_data();
	}

	protected static function is_analyzed() {
		return in_array( static::ID, (array) \CSFW\Options::get( 'methods', array() ), true );
	}

	protected static function card( $order ) {
		$card = $order->get_meta( static::META_CARD );
		return is_array( $card ) ? $card : array();
	}

	protected static function posted( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	protected static function digits( $value ) {
		return preg_replace( '/\D/', '', $value );
	}

	/** Un número de tarjeta escrito por error en el campo del titular no se guarda. */
	protected static function holder( $value ) {
		return strlen( self::digits( $value ) ) > 6 ? '' : $value;
	}

	/** Vencimiento en formato MM/AAAA, o cadena vacía. */
	protected static function expiry( $month, $year ) {
		$month = str_pad( substr( self::digits( $month ), 0, 2 ), 2, '0', STR_PAD_LEFT );
		$year  = self::digits( $year );
		$year  = 2 === strlen( $year ) ? '20' . $year : $year;
		return '00' !== $month && 4 === strlen( $year ) ? $month . '/' . $year : '';
	}
}
