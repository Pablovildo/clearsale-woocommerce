<?php
/**
 * Datos de tarjeta de Payway Argentina (ex Decidir).
 *
 * Compatible con el plugin oficial payway-ar/plugin-woocommerce y su fork comunitario.
 * El titular y el DNI solo existen en el formulario del checkout: se guardan en el
 * pedido hasta que ClearSale lo recibe y después se borran.
 *
 * @package CSFW
 */

namespace CSFW\Gateways;

defined( 'ABSPATH' ) || exit;

final class Payway extends CardGateway {

	const ID        = 'payway_gateway';
	const META_CARD = '_csfw_payway_card';

	public static function init() {
		parent::init();
		add_filter( 'csfw_legal_document', array( __CLASS__, 'document' ), 5, 2 );
	}

	/** Lee el formulario de pago. Nunca toca el número completo ni el CVV. */
	public static function capture( $order ) {
		// WooCommerce ya verificó el nonce del checkout o de la página de pago.
		if ( ! self::is_analyzed() || self::ID !== self::posted( 'payment_method' ) ) {
			$order->delete_meta_data( self::META_CARD );
			return;
		}
		$order->update_meta_data(
			self::META_CARD,
			array(
				'bin'      => substr( self::digits( self::posted( self::ID . '_cc_bin' ) ), 0, 6 ),
				'last4'    => substr( self::digits( self::posted( self::ID . '_cc_last_digits' ) ), -4 ),
				'holder'   => self::holder( self::posted( self::ID . '_cc_holder_name' ) ),
				'document' => substr( self::digits( self::posted( self::ID . '_cc_doc_number' ) ), 0, 11 ),
				'expiry'   => self::expiry( self::posted( self::ID . '_cc_exp_month' ), self::posted( self::ID . '_cc_exp_year' ) ),
			)
		);
	}

	public static function payment_data( $data, $order ) {
		if ( self::ID !== $order->get_payment_method() ) {
			return $data;
		}
		$card     = self::card( $order );
		$response = self::payway_meta( $order, 'full_response' );
		$plan     = self::payway_meta( $order, 'promotion_applied' );

		$data['Type']           = 1;
		$data['CardBin']        = ! empty( $response['bin'] ) ? $response['bin'] : ( $card['bin'] ?? '' );
		$data['CardEndNumber']  = $card['last4'] ?? '';
		$data['CardHolderName'] = $card['holder'] ?? '';
		if ( ! empty( $card['expiry'] ) ) {
			$data['CardExpirationDate'] = $card['expiry'];
		}
		if ( ! empty( $response['card_brand'] ) ) {
			$data['CardType'] = \CSFW\PaymentData::card_type( $response['card_brand'] );
		} elseif ( '' !== $data['CardBin'] ) {
			$data['CardType'] = \CSFW\PaymentData::card_type_from_bin( $data['CardBin'] );
		}
		if ( ! empty( $response['status_details']['ticket'] ) ) {
			$data['Nsu'] = (string) $response['status_details']['ticket'];
		}
		// Payway usa códigos para algunos planes (13 = 3 cuotas): vale la cantidad real del plan.
		if ( ! empty( $plan['fee_period'] ) ) {
			$data['QtyInstallments'] = (int) $plan['fee_period'];
		}
		return $data;
	}

	public static function document( $document, $order ) {
		if ( '' !== $document || self::ID !== $order->get_payment_method() ) {
			return $document;
		}
		return self::card( $order )['document'] ?? '';
	}

	/** Payway escribe con update_post_meta: con HPOS el dato no está en el pedido. */
	private static function payway_meta( $order, $name ) {
		$value = get_post_meta( $order->get_id(), '_payway_' . $name, true );
		if ( ! $value ) {
			$value = $order->get_meta( '_payway_' . $name );
		}
		return is_array( $value ) ? $value : array();
	}
}
