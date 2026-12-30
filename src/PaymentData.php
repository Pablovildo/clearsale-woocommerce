<?php
/**
 * Datos del pago que se informan a ClearSale.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class PaymentData {

	const CREDIT_CARD = 1;
	const OTHER       = 14;

	/** Medios conocidos, con el código de la tabla Payment Method. */
	const TYPES = array(
		'bacs'         => 6,
		'cheque'       => 8,
		'cod'          => 9,
		'paypal'       => 13,
		'ppcp-gateway' => 13,
	);

	/** Pagos del pedido. Casi siempre es uno. */
	public static function build( \WC_Order $order ) {
		$method = $order->get_payment_method();
		$paid   = $order->get_date_paid();
		$date   = $paid ? $paid : $order->get_date_created();

		$data = array(
			'Date'   => $date ? $date->format( 'Y-m-d\TH:i:s' ) : gmdate( 'Y-m-d\TH:i:s' ),
			'Amount' => round( (float) $order->get_total(), 4 ),
			'Type'   => self::type( $method ),
		);

		foreach ( $order->get_payment_tokens() as $token_id ) {
			$token = \WC_Payment_Tokens::get( $token_id );
			if ( $token instanceof \WC_Payment_Token_CC ) {
				$data['Type']               = self::CREDIT_CARD;
				$data['CardEndNumber']      = $token->get_last4();
				$data['CardExpirationDate'] = $token->get_expiry_month() . '/' . $token->get_expiry_year();
				$data['CardType']           = self::card_type( $token->get_card_type() );
			}
		}

		/**
		 * Agrega lo que cada pasarela conozca: CardBin, CardEndNumber, CardHolderName,
		 * CardExpirationDate, CardType, QtyInstallments, Nsu o Type.
		 *
		 * @param array     $data  Datos del pago.
		 * @param \WC_Order $order Pedido.
		 */
		$data = (array) apply_filters( 'csfw_payment_data', $data, $order );

		/**
		 * Permite informar varios pagos, por ejemplo con dos tarjetas.
		 *
		 * @param array     $payments Lista de pagos.
		 * @param \WC_Order $order    Pedido.
		 */
		return array_map( array( __CLASS__, 'clean' ), array_values( (array) apply_filters( 'csfw_payments', array( $data ), $order ) ) );
	}

	public static function card_type( $brand ) {
		$brand = preg_replace( '/[^a-z]/', '', strtolower( (string) $brand ) );
		if ( 'mc' === $brand ) {
			return 2;
		}
		$map = array(
			'diners'     => 1,
			'master'     => 2,
			'maestro'    => 2,
			'visa'       => 3,
			'amex'       => 5,
			'american'   => 5,
			'hiper'      => 6,
			'aura'       => 7,
		);
		foreach ( $map as $needle => $code ) {
			if ( false !== strpos( $brand, $needle ) ) {
				return $code;
			}
		}
		return 4;
	}

	public static function card_type_from_bin( $bin ) {
		if ( preg_match( '/^4/', $bin ) ) {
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

	private static function type( $method ) {
		if ( in_array( $method, (array) Options::get( 'card_methods', array() ), true ) ) {
			return self::CREDIT_CARD;
		}
		return self::TYPES[ $method ] ?? self::OTHER;
	}

	/** Solo campos permitidos. Nunca deja pasar un número completo ni el CVV. */
	private static function clean( array $data ) {
		$allowed = array( 'Date', 'Amount', 'Type', 'QtyInstallments', 'CardBin', 'CardEndNumber', 'CardType', 'CardExpirationDate', 'CardHolderName', 'Nsu' );
		$data    = array_intersect_key( $data, array_flip( $allowed ) );
		if ( isset( $data['CardBin'] ) ) {
			$data['CardBin'] = substr( preg_replace( '/\D/', '', (string) $data['CardBin'] ), 0, 6 );
		}
		if ( isset( $data['CardEndNumber'] ) ) {
			$data['CardEndNumber'] = substr( preg_replace( '/\D/', '', (string) $data['CardEndNumber'] ), -4 );
		}
		return array_filter(
			$data,
			static function ( $value ) {
				return null !== $value && '' !== $value;
			}
		);
	}
}
