<?php
/**
 * Datos del pago de Getnet Argentina.
 *
 * Compatible con el plugin "Getnet Argentina para WooCommerce" 0.1.5, que cobra en la página de Getnet.
 * La API que usa no documenta datos de la tarjeta: solo se obtiene la referencia del pago.
 *
 * @package CSFW
 */

namespace CSFW\Gateways;

use CSFW\PaymentData;

defined( 'ABSPATH' ) || exit;

final class Getnet extends CardGateway {

	const ID        = 'getnet_gateway';
	const META_CARD = '_csfw_getnet_payment';

	/** Consulta con la que el plugin de Getnet confirma el pago. */
	const ORDERS_URL = 'https://api.globalgetnet.com.ar/api/v2/orders/';

	/** Referencia del pago aprobado, leída en esta misma petición. */
	private static $reference = '';

	public static function init() {
		parent::init();
		add_filter( 'http_response', array( __CLASS__, 'read_response' ), 10, 3 );
		add_action( 'woocommerce_pre_payment_complete', array( __CLASS__, 'capture_reference' ) );
	}

	/** El formulario de Getnet no tiene datos. Solo se borran los de un intento anterior. */
	public static function capture( $order ) {
		$order->delete_meta_data( self::META_CARD );
	}

	/**
	 * Lee la respuesta de Getnet a la consulta del plugin.
	 *
	 * No se usa el cuerpo de la notificación porque no viene firmado.
	 */
	public static function read_response( $response, $args, $url ) {
		if ( ! doing_action( 'woocommerce_api_getnet' ) || 0 !== strpos( (string) $url, self::ORDERS_URL ) ) {
			return $response;
		}
		self::$reference = '';
		$data            = json_decode( wp_remote_retrieve_body( $response ), true );
		$data            = $data['data']['attributes'] ?? $data;
		$payments        = array_merge( array( $data['payment'] ?? null ), (array) ( $data['payments'] ?? array() ) );
		foreach ( $payments as $payment ) {
			if ( is_array( $payment ) && 'APPROVED' === ( $payment['status'] ?? '' ) && is_scalar( $payment['reference_number'] ?? null ) ) {
				self::$reference = sanitize_text_field( (string) $payment['reference_number'] );
			}
		}
		return $response;
	}

	public static function capture_reference( $order_id ) {
		$reference       = self::$reference;
		self::$reference = '';
		$order           = wc_get_order( $order_id );
		if ( '' === $reference || ! doing_action( 'woocommerce_api_getnet' ) || ! $order || ! self::is_analyzed()
			|| self::ID !== $order->get_payment_method() || \CSFW\Analysis::is_submitted( $order ) ) {
			return;
		}
		$order->update_meta_data( self::META_CARD, array( 'reference' => $reference ) );
		$order->save_meta_data();
	}

	public static function payment_data( $data, $order ) {
		if ( self::ID !== $order->get_payment_method() ) {
			return $data;
		}
		$data['Type'] = PaymentData::CREDIT_CARD; // El plugin de Getnet solo ofrece tarjetas.
		$reference    = self::card( $order )['reference'] ?? '';
		return '' === $reference ? $data : array( 'Nsu' => $reference ) + $data;
	}
}
