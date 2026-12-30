<?php
/**
 * Información y acción en la pantalla del pedido.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class OrderAdmin {

	public static function init() {
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'render' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_csfw_refresh', array( __CLASS__, 'refresh' ) );
	}

	public static function render( $order ) {
		$state = (string) $order->get_meta( Analysis::META_STATE );
		if ( '' === $state ) {
			return;
		}
		$code   = (string) $order->get_meta( Analysis::META_CODE );
		$score  = (string) $order->get_meta( Analysis::META_SCORE );
		$states = array(
			Analysis::QUEUED => __( 'Pendiente de envío', 'clearsale-woocommerce' ),
			Analysis::FAILED => __( 'No se pudo analizar', 'clearsale-woocommerce' ),
		);
		$text   = $states[ $state ] ?? Status::label( $code );
		if ( '' !== $score ) {
			/* translators: %s: puntaje de riesgo. */
			$text .= '. ' . sprintf( __( 'Puntaje: %s', 'clearsale-woocommerce' ), $score );
		}
		if ( 'yes' === $order->get_meta( Analysis::META_NO_FP ) ) {
			$text .= '. ' . __( 'Sin fingerprint', 'clearsale-woocommerce' );
		}
		echo '<p class="form-field form-field-wide"><strong>ClearSale:</strong> ' . esc_html( $text ) . '</p>';
	}

	public static function add_action( $actions, $order = null ) {
		$allowed = true;
		if ( $order instanceof \WC_Order ) {
			$unpaid  = $order->has_status( array( 'auto-draft', 'checkout-draft', 'pending', 'failed', 'cancelled', 'refunded' ) );
			$allowed = ! in_array( $order->get_payment_method(), Options::EXCLUDED_METHODS, true )
				&& ( ! $unpaid || Analysis::is_submitted( $order ) );
		}
		if ( Options::is_ready() && $allowed ) {
			$actions['csfw_refresh'] = __( 'Enviar a ClearSale o actualizar', 'clearsale-woocommerce' );
		}
		return $actions;
	}

	public static function refresh( $order ) {
		if ( ! Analysis::is_submitted( $order ) ) {
			Analysis::enqueue( $order ); // Si ya había un envío programado, lo adelanta.
			return;
		}
		try {
			Analysis::refresh( $order );
		} catch ( ApiException $e ) {
			$order->add_order_note( 'ClearSale: ' . Logger::redact( $e->getMessage() ) );
		}
		$order = wc_get_order( $order->get_id() );
		if ( $order ) {
			Analysis::resume( $order );
		}
	}
}
