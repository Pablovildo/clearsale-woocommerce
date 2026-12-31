<?php
/**
 * Convierte un pedido de WooCommerce al formato de ClearSale.
 *
 * Los datos opcionales que faltan se omiten: no se inventan.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class OrderMapper {

	/** Valores que usa el plugin oficial cuando falta un campo obligatorio. */
	const NO_STATE = 'XX';
	const NO_ZIP   = '00000000';

	public static function reference( \WC_Order $order ) {
		return Options::get( 'reference_prefix' ) . $order->get_id();
	}

	/** Pedido que corresponde a una referencia, o null. */
	public static function find( $reference ) {
		$prefix = Options::get( 'reference_prefix' );
		if ( '' !== $prefix ) {
			// ClearSale devuelve el ID en mayúsculas.
			if ( 0 !== stripos( $reference, $prefix ) ) {
				return null;
			}
			$reference = substr( $reference, strlen( $prefix ) );
		}
		if ( ! ctype_digit( $reference ) ) {
			return null;
		}
		$order = wc_get_order( (int) $reference );
		return $order instanceof \WC_Order ? $order : null;
	}

	public static function map( \WC_Order $order ) {
		$created     = $order->get_date_created();
		$ip          = (string) $order->get_meta( Analysis::META_IP );
		$items       = array();
		$total_items = 0.0;

		foreach ( $order->get_items() as $item ) {
			$total_items += (float) $item->get_total() + (float) $item->get_total_tax();
			$items[]      = array_filter(
				array(
					'ProductId'    => (string) ( $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id() ),
					'ProductTitle' => mb_substr( $item->get_name(), 0, 150 ),
					'Price'        => round( (float) $order->get_item_total( $item, true, false ), 4 ),
					'Quantity'     => $item->get_quantity(),
					'Category'     => self::category( $item->get_product_id() ),
				),
				static function ( $value ) {
					return '' !== $value;
				}
			);
		}

		// ClearSale responde error 500 si recibe un nombre que no conoce.
		$custom = array();
		$fields = array(
			'GATEWAY'        => $order->get_payment_method(),
			'TRANSACTION_ID' => $order->get_transaction_id(),
		);
		foreach ( $fields as $name => $value ) {
			if ( '' !== (string) $value ) {
				$custom[] = array(
					'Name'  => $name,
					'Value' => (string) $value,
					'Type'  => 1,
				);
			}
		}

		$data = array(
			'ID'            => self::reference( $order ),
			'Date'          => $created ? $created->format( 'c' ) : gmdate( 'c' ),
			'Email'         => $order->get_billing_email(),
			'TotalItems'    => round( $total_items, 4 ),
			'TotalOrder'    => round( (float) $order->get_total(), 4 ),
			'TotalShipping' => round( (float) $order->get_shipping_total() + (float) $order->get_shipping_tax(), 4 ),
			'Currency'      => $order->get_currency(),
			'IP'            => '' !== $ip ? $ip : $order->get_customer_ip_address(),
			'Origin'        => 'Website',
			'Obs'           => 'WooCommerce #' . $order->get_order_number(),
			'Payments'      => PaymentData::build( $order ),
			'BillingData'   => self::person( $order, 'billing' ),
			'ShippingData'  => self::person( $order, $order->has_shipping_address() ? 'shipping' : 'billing' ),
			'Items'         => $items,
			'CustomFields'  => $custom,
			'SessionID'     => (string) $order->get_meta( Analysis::META_SESSION ),
			'Reanalysis'    => '' !== (string) $order->get_meta( Analysis::META_CODE ) || Analysis::ACCEPTED === $order->get_meta( Analysis::META_KNOWN ),
		);

		/**
		 * Permite ajustar el pedido antes de enviarlo, por ejemplo para sumar AVS o CVV.
		 *
		 * @param array     $data  Pedido en formato ClearSale.
		 * @param \WC_Order $order Pedido.
		 */
		return (array) apply_filters( 'csfw_order_data', $data, $order );
	}

	private static function person( \WC_Order $order, $type ) {
		$address = $order->get_address( $type );
		$country = $address['country'];
		$name    = trim( $address['first_name'] . ' ' . $address['last_name'] );
		$email   = $order->get_billing_email();
		$phone   = ! empty( $address['phone'] ) ? $address['phone'] : $order->get_billing_phone();
		$key     = Options::get( 'document_meta_key' );
		// WooCommerce guarda algunas regiones con el país delante, como UY-MO.
		$state = preg_replace( '/^' . preg_quote( $country, '/' ) . '-/', '', $address['state'] );

		$person = array(
			'ID'            => $order->get_customer_id() ? (string) $order->get_customer_id() : 'guest-' . substr( md5( strtolower( $email ) ), 0, 12 ),
			'Type'          => 1,
			'Name'          => mb_substr( '' !== $name ? $name : $address['company'], 0, 500 ),
			'Email'         => $email,
			/**
			 * Documento del comprador.
			 *
			 * @param string    $document Documento o cadena vacía.
			 * @param \WC_Order $order    Pedido.
			 */
			'LegalDocument' => preg_replace( '/[^0-9A-Za-z]/', '', (string) apply_filters( 'csfw_legal_document', '' !== $key ? (string) $order->get_meta( $key ) : '', $order ) ),
			'Address'       => array(
				'AddressLine1' => mb_substr( $address['address_1'], 0, 250 ),
				'AddressLine2' => mb_substr( $address['address_2'], 0, 250 ),
				'City'         => mb_substr( $address['city'], 0, 150 ),
				'State'        => '' !== $state ? $state : self::NO_STATE,
				'ZipCode'      => '' !== $address['postcode'] ? mb_substr( $address['postcode'], 0, 10 ) : self::NO_ZIP,
				'Country'      => $country,
			),
			'Phones'        => Phone::parse( $phone, $country ),
		);
		// Quien recibe puede ser otra persona: no se le asigna el documento del comprador.
		$is_buyer = 'billing' === $type || 0 === strcasecmp( $name, trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ) );
		if ( '' === $person['LegalDocument'] || ! $is_buyer ) {
			unset( $person['LegalDocument'] );
		}
		return $person;
	}

	private static function category( $product_id ) {
		$terms = get_the_terms( $product_id, 'product_cat' );
		return is_array( $terms ) && $terms ? mb_substr( html_entity_decode( $terms[0]->name ), 0, 200 ) : '';
	}
}
