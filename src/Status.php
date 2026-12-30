<?php
/**
 * Estados de ClearSale.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Status {

	const ANALYZING = 'analyzing';
	const APPROVED  = 'approved';
	const REJECTED  = 'rejected';
	const ERROR     = 'error';

	const GROUPS = array(
		'NVO' => self::ANALYZING,
		'AMA' => self::ANALYZING,
		'APG' => self::ANALYZING,
		'APA' => self::APPROVED,
		'APM' => self::APPROVED,
		'RPM' => self::REJECTED,
		'RPA' => self::REJECTED,
		'RPP' => self::REJECTED,
		'SUS' => self::REJECTED,
		'FRD' => self::REJECTED,
		'CAN' => self::REJECTED,
		'ERR' => self::ERROR,
	);

	public static function group( $code ) {
		return self::GROUPS[ $code ] ?? null;
	}

	public static function label( $code ) {
		$labels = array(
			'NVO' => __( 'Pedido recibido', 'clearsale-woocommerce' ),
			'AMA' => __( 'En análisis manual', 'clearsale-woocommerce' ),
			'APG' => __( 'Aprobado en la primera etapa, en espera del pago', 'clearsale-woocommerce' ),
			'APA' => __( 'Aprobado automáticamente', 'clearsale-woocommerce' ),
			'APM' => __( 'Aprobado por un analista', 'clearsale-woocommerce' ),
			'RPM' => __( 'Rechazado: no se pudo contactar al cliente', 'clearsale-woocommerce' ),
			'RPA' => __( 'Rechazado automáticamente por riesgo alto', 'clearsale-woocommerce' ),
			'RPP' => __( 'Rechazado por política', 'clearsale-woocommerce' ),
			'SUS' => __( 'Rechazado por sospecha de fraude', 'clearsale-woocommerce' ),
			'FRD' => __( 'Fraude confirmado', 'clearsale-woocommerce' ),
			'CAN' => __( 'El cliente pidió cancelar', 'clearsale-woocommerce' ),
			'ERR' => __( 'Error de integración', 'clearsale-woocommerce' ),
		);
		return $labels[ $code ] ?? $code;
	}
}
