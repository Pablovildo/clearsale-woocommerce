<?php
/**
 * Recibe las decisiones de ClearSale.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Webhook {

	public static function init() {
		add_action(
			'rest_api_init',
			static function () {
				register_rest_route(
					'csfw/v1',
					'/status',
					array(
						'methods'             => 'POST',
						'callback'            => array( __CLASS__, 'handle' ),
						'permission_callback' => array( __CLASS__, 'is_authentic' ),
					)
				);
			}
		);
	}

	public static function url() {
		return rest_url( 'csfw/v1/status' );
	}

	public static function is_authentic( \WP_REST_Request $request ) {
		$key = Options::get( 'api_key' );
		return Options::is_ready() && hash_equals( $key, (string) $request->get_header( 'clearsale-apikey' ) );
	}

	public static function handle( \WP_REST_Request $request ) {
		$body = $request->get_json_params();
		$id   = $body['ID'] ?? null;
		$code = $body['Status'] ?? null;
		if ( ! is_scalar( $id ) || ! is_string( $code ) || null === Status::group( $code ) ) {
			return new \WP_Error( 'csfw_invalid', 'ID o Status no válido.', array( 'status' => 400 ) );
		}
		$order = OrderMapper::find( (string) $id );
		if ( ! $order || '' === (string) $order->get_meta( Analysis::META_STATE ) ) {
			return new \WP_Error( 'csfw_not_found', 'Pedido no encontrado.', array( 'status' => 404 ) );
		}
		$score = $body['Score'] ?? '';
		if ( ! Analysis::can_receive( $order )
			|| ! Analysis::apply( $order, $code, is_scalar( $score ) ? sanitize_text_field( (string) $score ) : '' ) ) {
			// Todavía se procesa el envío y la consulta periódica recogerá la decisión, o el aviso es de otra tienda.
			return new \WP_Error( 'csfw_busy', 'Pedido en proceso de envío, o no enviado por esta tienda.', array( 'status' => 409 ) );
		}
		return new \WP_REST_Response( array( 'ok' => true ) );
	}
}
