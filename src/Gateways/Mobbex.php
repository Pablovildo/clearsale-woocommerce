<?php
/**
 * Datos de tarjeta de Mobbex.
 *
 * Compatible con el plugin oficial mobbexco/woocommerce 6.0. Ese plugin guarda en el pedido
 * la notificación de Mobbex con la tarjeta enmascarada: aquí solo se lee, no se copia.
 *
 * @package CSFW
 */

namespace CSFW\Gateways;

use CSFW\Analysis;
use CSFW\PaymentData;

defined( 'ABSPATH' ) || exit;

final class Mobbex {

	/** Página de Mobbex y formulario propio (Transparent). */
	const IDS = array( 'mobbex', 'mobbex_transparent' );

	/** Notificación completa, guardada por el plugin de Mobbex. */
	const META_WEBHOOK = 'mobbex_webhook';

	const APPROVED = array( 200, 210, 300, 301, 302, 303 );

	public static function init() {
		add_filter( 'csfw_payment_data', array( __CLASS__, 'payment_data' ), 5, 2 );
		add_filter( 'csfw_payments', array( __CLASS__, 'split_cards' ), 5, 2 );
		add_filter( 'csfw_legal_document', array( __CLASS__, 'document' ), 5, 2 );
		add_filter( 'mobbex_order_webhook', array( __CLASS__, 'keep_hold' ) );
	}

	public static function payment_data( $data, $order ) {
		$payment = self::notification( $order )['payment'] ?? array();
		return self::source_data( $payment['source'] ?? array() ) + $data;
	}

	/** Un pago con varias tarjetas llega sin tarjeta principal y con el detalle de cada una. */
	public static function split_cards( $payments, $order ) {
		$data = self::notification( $order );
		if ( empty( $data['childs'] ) || ! is_array( $data['childs'] ) || ! empty( $data['payment']['source']['number'] ) ) {
			return $payments;
		}
		$cards = array();
		foreach ( $data['childs'] as $child ) {
			$payment = $child['payment'] ?? array();
			if ( empty( $payment['total'] ) || ! in_array( (int) ( $payment['status']['code'] ?? 0 ), self::APPROVED, true ) ) {
				continue;
			}
			$cards[] = self::source_data( $payment['source'] ?? array() ) + array(
				'Date'   => $payments[0]['Date'],
				'Amount' => round( (float) $payment['total'], 4 ),
				'Type'   => $payments[0]['Type'],
			);
		}
		return $cards ? $cards : $payments;
	}

	/** DNI del titular. Con varias tarjetas o sin tarjeta, el del comprador. */
	public static function document( $document, $order ) {
		if ( '' !== $document ) {
			return $document;
		}
		$data   = self::notification( $order );
		$number = $data['payment']['source']['cardholder']['identification'] ?? '';
		$number = '' !== (string) $number ? $number : ( $data['customer']['identification'] ?? '' );
		return substr( preg_replace( '/\D/', '', (string) $number ), 0, 11 );
	}

	/**
	 * Un aviso repetido de pago aprobado no saca el pedido de la retención de ClearSale.
	 *
	 * El plugin de Mobbex vuelve a poner el estado de "aprobado" si el pedido no figura como pagado.
	 */
	public static function keep_hold( $body ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$order = wc_get_order( isset( $_GET['mobbex_order_id'] ) ? absint( $_GET['mobbex_order_id'] ) : 0 );
		$held  = $order instanceof \WC_Order ? (string) $order->get_meta( Analysis::META_MANAGED ) : '';
		if ( '' === $held || ! $order->has_status( $held ) ) {
			return $body;
		}
		$settings = (array) get_option( 'woocommerce_mobbex_settings', array() );
		$paid     = array( $held, $settings['order_status_approved'] ?? 'wc-processing' );
		add_filter(
			'woocommerce_order_is_paid_statuses',
			static function ( $statuses ) use ( $paid ) {
				return array_merge( $statuses, $paid );
			}
		);
		return $body;
	}

	private static function notification( $order ) {
		$data = in_array( $order->get_payment_method(), self::IDS, true ) ? $order->get_meta( self::META_WEBHOOK ) : array();
		return is_array( $data ) ? $data : array();
	}

	private static function source_data( array $source ) {
		if ( 'card' !== ( $source['type'] ?? '' ) ) {
			return array(); // Efectivo, transferencia o DEBIN.
		}
		$number = (string) ( $source['number'] ?? '' ); // Enmascarado: 450799******0010.
		$bin    = preg_match( '/^\d{6}/', $number, $match ) ? $match[0] : '';
		$brand  = PaymentData::card_type( $source['reference'] ?? '' );
		$year   = (string) ( $source['expiration']['year'] ?? '' );
		$month  = (string) ( $source['expiration']['month'] ?? '' );
		$detail = $source['transaction'] ?? array();

		return array_filter(
			array(
				'Type'               => PaymentData::CREDIT_CARD,
				'CardBin'            => $bin,
				'CardEndNumber'      => preg_match( '/\d{4}$/', $number, $match ) ? $match[0] : '',
				'CardHolderName'     => sanitize_text_field( $source['cardholder']['name'] ?? '' ),
				'CardExpirationDate' => CardGateway::expiry( $month, $year ),
				// La referencia de Mobbex no siempre nombra la marca.
				'CardType'           => 4 === $brand && '' !== $bin ? PaymentData::card_type_from_bin( $bin ) : $brand,
				'QtyInstallments'    => (int) ( $source['installment']['count'] ?? 0 ),
				'Nsu'                => sanitize_text_field( ! empty( $detail['retrievalReferenceNo'] ) ? $detail['retrievalReferenceNo'] : ( $detail['ticketNo'] ?? '' ) ),
			)
		);
	}
}
