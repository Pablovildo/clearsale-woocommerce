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

final class Payway {

	const ID        = 'payway_gateway';
	const META_CARD = '_csfw_payway_card';

	public static function init() {
		add_action( 'csfw_session_captured', array( __CLASS__, 'capture' ) );
		add_filter( 'csfw_payment_data', array( __CLASS__, 'payment_data' ), 5, 2 );
		add_filter( 'csfw_legal_document', array( __CLASS__, 'document' ), 5, 2 );
		add_action( 'csfw_order_submitted', array( __CLASS__, 'forget' ) );
		foreach ( array( 'failed', 'cancelled' ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'forget' ) );
		}
	}

	/** Lee el formulario de pago. Nunca toca el número completo ni el CVV. */
	public static function capture( $order ) {
		// WooCommerce ya verificó el nonce del checkout o de la página de pago.
		$analyzed = in_array( self::ID, (array) \CSFW\Options::get( 'methods', array() ), true );
		if ( ! $analyzed || self::ID !== self::posted( 'payment_method' ) ) {
			$order->delete_meta_data( self::META_CARD );
			return;
		}
		$year = self::digits( self::posted( self::ID . '_cc_exp_year' ) );
		$card = array(
			'bin'       => substr( self::digits( self::posted( self::ID . '_cc_bin' ) ), 0, 6 ),
			'last4'     => substr( self::digits( self::posted( self::ID . '_cc_last_digits' ) ), -4 ),
			'holder'    => self::posted( self::ID . '_cc_holder_name' ),
			'document'  => substr( self::digits( self::posted( self::ID . '_cc_doc_number' ) ), 0, 11 ),
			'exp_month' => str_pad( substr( self::digits( self::posted( self::ID . '_cc_exp_month' ) ), 0, 2 ), 2, '0', STR_PAD_LEFT ),
			'exp_year'  => 2 === strlen( $year ) ? '20' . $year : $year,
		);
		// Un número de tarjeta escrito por error en el campo del titular no se guarda.
		if ( strlen( self::digits( $card['holder'] ) ) > 6 ) {
			$card['holder'] = '';
		}
		$order->update_meta_data( self::META_CARD, $card );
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
		if ( ! empty( $card['exp_year'] ) ) {
			$data['CardExpirationDate'] = $card['exp_month'] . '/' . $card['exp_year'];
		}
		if ( ! empty( $response['card_brand'] ) ) {
			$data['CardType'] = \CSFW\PaymentData::card_type( $response['card_brand'] );
		} elseif ( '' !== $data['CardBin'] ) {
			$data['CardType'] = self::brand_from_bin( $data['CardBin'] );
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

	/** @param \WC_Order|int $order Pedido o su ID. */
	public static function forget( $order ) {
		$order = wc_get_order( $order );
		if ( ! $order || ! $order->meta_exists( self::META_CARD ) ) {
			return;
		}
		$order->delete_meta_data( self::META_CARD );
		$order->save_meta_data();
	}

	private static function card( $order ) {
		$card = $order->get_meta( self::META_CARD );
		return is_array( $card ) ? $card : array();
	}

	/** Payway escribe con update_post_meta: con HPOS el dato no está en el pedido. */
	private static function payway_meta( $order, $name ) {
		$value = get_post_meta( $order->get_id(), '_payway_' . $name, true );
		if ( ! $value ) {
			$value = $order->get_meta( '_payway_' . $name );
		}
		return is_array( $value ) ? $value : array();
	}

	private static function brand_from_bin( $bin ) {
		if ( '4' === $bin[0] ) {
			return 3;
		}
		if ( preg_match( '/^3[47]/', $bin ) ) {
			return 5;
		}
		if ( preg_match( '/^(5[1-5]|2[2-7])/', $bin ) ) {
			return 2;
		}
		return 4;
	}

	private static function posted( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	private static function digits( $value ) {
		return preg_replace( '/\D/', '', $value );
	}
}
