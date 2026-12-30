<?php
/**
 * Estados de pedido propios.
 *
 * Son propios para no repetir correos: WooCommerce vuelve a avisar al cliente
 * cuando un pedido pasa de "En espera" a "Procesando". Analysis evita el de "Completado".
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class OrderStatuses {

	const ANALYZING = 'csfw-review';
	const REJECTED  = 'csfw-rejected';

	public static function init() {
		add_filter( 'woocommerce_register_shop_order_post_statuses', array( __CLASS__, 'register' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_labels' ) );
	}

	private static function labels() {
		return array(
			'wc-' . self::ANALYZING => __( 'En análisis de fraude', 'clearsale-woocommerce' ),
			'wc-' . self::REJECTED  => __( 'Rechazado por fraude', 'clearsale-woocommerce' ),
		);
	}

	public static function register( $statuses ) {
		foreach ( self::labels() as $slug => $label ) {
			$count             = esc_html( $label ) . ' <span class="count">(%s)</span>';
			$statuses[ $slug ] = array(
				'label'                     => $label,
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'label_count'               => array(
					0          => $count,
					1          => $count,
					'singular' => $count,
					'plural'   => $count,
					'context'  => null,
					'domain'   => null,
				),
			);
		}
		return $statuses;
	}

	public static function add_labels( $statuses ) {
		if ( ! is_admin() && did_action( 'wp' ) && is_account_page() ) {
			// El cliente no tiene por qué leer una acusación de fraude.
			return $statuses + array(
				'wc-' . self::ANALYZING => __( 'En revisión', 'clearsale-woocommerce' ),
				'wc-' . self::REJECTED  => __( 'No aprobado', 'clearsale-woocommerce' ),
			);
		}
		return $statuses + self::labels();
	}
}
