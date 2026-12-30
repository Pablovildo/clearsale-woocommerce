<?php
/**
 * Separa un teléfono en país, área y número.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Phone {

	/** Áreas argentinas de tres dígitos. La 11 tiene dos y el resto, cuatro. */
	const AR_AREAS_3 = '220|221|223|230|236|237|249|260|261|263|264|266|280|291|294|297|298|299|336|341|342|343|345|348|351|353|358|362|364|370|376|379|380|381|383|385|387|388';

	public static function parse( $phone, $country ) {
		$number = preg_replace( '/\D/', '', (string) $phone );
		if ( '' === $number ) {
			return array();
		}
		$calling = WC()->countries->get_country_calling_code( $country );
		$calling = preg_replace( '/\D/', '', is_array( $calling ) ? (string) reset( $calling ) : (string) $calling );
		$plus    = 0 === strpos( trim( (string) $phone ), '+' ) || 0 === strpos( $number, '00' );
		$number  = preg_replace( '/^00/', '', $number );

		if ( $plus && ( '' === $calling || 0 !== strpos( $number, $calling ) ) ) {
			return self::result( '', '', $number ); // Teléfono de otro país.
		}
		if ( $plus ) {
			$number = substr( $number, strlen( $calling ) );
		}
		if ( 'AR' === $country ) {
			return self::argentina( $number );
		}
		if ( in_array( $country, array( 'US', 'CA' ), true ) ) {
			$number = preg_replace( '/^1(\d{10})$/', '$1', $number );
			return self::result( $calling, substr( $number, 0, 3 ), substr( $number, 3 ) );
		}
		if ( 'BR' === $country ) {
			return self::result( $calling, substr( $number, 0, 2 ), substr( $number, 2 ) );
		}
		return self::result( $calling, '', $number );
	}

	/** Lleva cualquier forma usual (0, 15, 54, 9) a los diez dígitos nacionales. */
	private static function argentina( $number ) {
		if ( strlen( $number ) > 10 ) {
			$number = preg_replace( '/^54(?=\d{10,11}$)/', '', $number );
		}
		$number = preg_replace( '/^0/', '', $number );
		$number = preg_replace( '/^9(\d{10})$/', '$1', $number );
		$area   = '(11|' . self::AR_AREAS_3 . '|[23]\d{3})';
		if ( 12 === strlen( $number ) ) {
			$number = preg_replace( "/^{$area}15(\\d{6,8})$/", '$1$2', $number );
		}
		if ( 10 === strlen( $number ) && preg_match( "/^{$area}(\\d+)$/", $number, $match ) && strlen( $match[1] ) <= 3 ) {
			return self::result( '54', $match[1], $match[2] );
		}
		// ClearSale admite tres dígitos de área: con cuatro, va todo en el número.
		return self::result( '54', '', $number );
	}

	private static function result( $calling, $area, $number ) {
		$data = array(
			'Type'     => 0,
			'AreaCode' => $area,
			'Number'   => $number,
		);
		if ( '' !== $calling ) {
			$data['CountryCode'] = $calling;
		}
		return array( $data );
	}
}
