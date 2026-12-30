<?php
/**
 * Datos de tarjeta de Fiserv (ex First Data) en Argentina.
 *
 * Compatible con el plugin "Fiserv - WooCommerce Gateway" 2.1, que cobra con Fiserv Connect.
 * Ese plugin recibe los datos de la tarjeta al confirmar el pago, pero no los guarda:
 * se leen de esa confirmación y se borran cuando ClearSale recibe el pedido.
 *
 * @package CSFW
 */

namespace CSFW\Gateways;

use CSFW\PaymentData;

defined( 'ABSPATH' ) || exit;

final class Fiserv extends CardGateway {

	const ID        = 'spyr_firstdata_gateway';
	const META_CARD = '_csfw_fiserv_card';

	/** Planes de cuotas del plugin de Fiserv. El nombre de la opción es así. */
	const PLANS = 'woocommerce_multiple_paymet_gateway';

	public static function init() {
		parent::init();
		add_action( 'woocommerce_pre_payment_complete', array( __CLASS__, 'capture_response' ), 10, 2 );
	}

	/** Cuotas elegidas en el checkout. El resto llega con la confirmación. */
	public static function capture( $order ) {
		$order->delete_meta_data( self::META_CARD );
		if ( ! self::is_analyzed() || self::ID !== self::posted( 'payment_method' ) ) {
			return;
		}
		$choice = self::posted( '_fullpaymet' );
		$count  = 'fullpayment' === $choice ? 1 : 0;
		if ( 'multiplepayment' === $choice ) {
			foreach ( (array) get_option( self::PLANS, array() ) as $plan ) {
				if ( (string) ( $plan['multipayment_id'] ?? '' ) === self::posted( '_multiplepayment' ) ) {
					$count = (int) ( $plan['multipayment_count'] ?? 0 );
				}
			}
		}
		if ( $count > 0 ) {
			$order->update_meta_data( self::META_CARD, array( 'installments' => $count ) );
		}
	}

	/**
	 * Lee la confirmación del pago. El plugin de Fiserv solo llega aquí si la firma es válida.
	 *
	 * La firma no cubre los datos de la tarjeta y una de las dos confirmaciones pasa por el
	 * navegador del comprador. Por eso vale más la notificación directa de Fiserv.
	 */
	public static function capture_response( $order_id, $transaction_id = '' ) {
		$direct = doing_action( 'woocommerce_api_fdnotify' );
		if ( ! $direct && ! doing_action( 'woocommerce_api_fdsuccess' ) && ! doing_action( 'woocommerce_api_fdfailed' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! self::is_analyzed() || self::ID !== $order->get_payment_method()
			|| (string) $order->get_id() !== self::posted( 'oid' )
			|| \CSFW\Analysis::is_submitted( $order ) ) {
			return;
		}
		$card = self::card( $order );
		if ( ! $direct && ! empty( $card['direct'] ) ) {
			return;
		}

		$new = array(
			'bin'          => substr( self::digits( self::posted( 'ccbin' ) ), 0, 6 ),
			'last4'        => substr( self::digits( self::posted( 'cardnumber' ) ), -4 ), // Llega enmascarado.
			'expiry'       => self::expiry( self::posted( 'expmonth' ), self::posted( 'expyear' ) ),
			'holder'       => self::holder( self::posted( 'bname' ) ),
			'brand'        => self::posted( 'ccbrand' ),
			'reference'    => self::posted( 'refnumber' ),
			'installments' => (int) self::posted( 'number_of_installments' ),
		);
		// El plugin de Fiserv envía el nombre de facturación como titular: si vuelve igual, no prueba nada.
		$billing = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
		if ( strtolower( remove_accents( $new['holder'] ) ) === strtolower( remove_accents( $billing ) ) ) {
			$new['holder'] = '';
		}
		if ( ! $new['installments'] ) {
			$new['installments'] = $card['installments'] ?? 0;
		}
		$new['direct'] = $direct;
		$order->update_meta_data( self::META_CARD, $new );
		$order->save_meta_data();
	}

	public static function payment_data( $data, $order ) {
		if ( self::ID !== $order->get_payment_method() ) {
			return $data;
		}
		$card  = self::card( $order );
		$bin   = $card['bin'] ?? '';
		$brand = strtoupper( $card['brand'] ?? '' );
		if ( '' === $bin && 'N/A' === $brand ) {
			return $data; // Medio local sin tarjeta.
		}

		$data['Type'] = PaymentData::CREDIT_CARD;
		$fields       = array(
			'CardBin'            => $bin,
			'CardEndNumber'      => $card['last4'] ?? '',
			'CardHolderName'     => $card['holder'] ?? '',
			'CardExpirationDate' => $card['expiry'] ?? '',
			'Nsu'                => $card['reference'] ?? '',
			'QtyInstallments'    => $card['installments'] ?? 0,
		);
		// Con una tarjeta guardada, WooCommerce ya aporta algunos datos: solo se pisan con otros.
		$data = array_filter( $fields ) + $data;
		if ( '' !== $brand && 'N/A' !== $brand ) {
			$data['CardType'] = PaymentData::card_type( $brand );
		} elseif ( '' !== $bin ) {
			$data['CardType'] = PaymentData::card_type_from_bin( $bin );
		}
		return $data;
	}
}
