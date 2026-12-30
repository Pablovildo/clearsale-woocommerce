<?php
/**
 * Cliente HTTP de la API de ClearSale.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

class Client {

	const TOKEN = 'csfw_token';

	/**
	 * Devuelve un token vigente.
	 *
	 * @throws ApiException Si el login falla.
	 */
	public function token() {
		// Al cambiar de cuenta o ambiente, el token anterior deja de servir.
		$owner  = md5( Options::api_base() . '|' . Options::get( 'api_key' ) . '|' . Options::get( 'client_id' ) . '|' . Options::get( 'client_secret' ) );
		$cached = get_transient( self::TOKEN );
		if ( is_array( $cached ) && $cached['owner'] === $owner ) {
			return $cached['value'];
		}

		try {
			$data = $this->request(
				'auth/login',
				array(
					'Login' => array(
						'ApiKey'       => Options::get( 'api_key' ),
						'ClientId'     => Options::get( 'client_id' ),
						'ClientSecret' => Options::get( 'client_secret' ),
					),
				)
			);
		} catch ( ApiException $e ) {
			// El comercio puede corregir las credenciales: el envío se reintenta.
			throw new ApiException( 'Login: ' . $e->getMessage(), $e->getCode(), true );
		}

		$value = $data['Token']['Value'] ?? '';
		if ( ! is_string( $value ) || '' === $value ) {
			throw new ApiException( 'Login: respuesta sin token', 0, true );
		}
		$expires = strtotime( (string) ( $data['Token']['ExpirationDate'] ?? '' ) );
		$ttl     = min( DAY_IN_SECONDS, ( $expires ? $expires - time() : HOUR_IN_SECONDS ) - 5 * MINUTE_IN_SECONDS );
		if ( $ttl > 0 ) {
			set_transient(
				self::TOKEN,
				array(
					'owner' => $owner,
					'value' => $value,
				),
				$ttl
			);
		}
		return $value;
	}

	/** @throws ApiException Si el envío falla. */
	public function send( array $order ) {
		return $this->authorized( 'order/send', array( 'Orders' => array( $order ) ) );
	}

	/** @throws ApiException Si la consulta falla. */
	public function get( $reference ) {
		return $this->authorized( 'order/get', array( 'Orders' => array( $reference ) ) );
	}

	/** Agrega credenciales y devuelve el primer OrderStatus. */
	private function authorized( $path, array $body ) {
		$attempt = function () use ( $path, $body ) {
			return $this->request(
				$path,
				array(
					'ApiKey'           => Options::get( 'api_key' ),
					'LoginToken'       => $this->token(),
					'AnalysisLocation' => Options::get( 'location', 'USA' ),
				) + $body
			);
		};

		try {
			$data = $attempt();
		} catch ( ApiException $e ) {
			if ( ! in_array( $e->getCode(), array( 401, 403 ), true ) ) {
				throw $e;
			}
			delete_transient( self::TOKEN ); // Token vencido: un solo reintento con uno nuevo.
			$data = $attempt();
		}

		$status = $data['Orders'][0] ?? null;
		if ( ! is_array( $status ) || empty( $status['Status'] ) ) {
			throw new ApiException( 'Respuesta sin estado del pedido', 0, true );
		}
		return $status;
	}

	private function request( $path, array $body ) {
		$response = wp_remote_post(
			Options::api_base() . '/api/' . $path,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type'     => 'application/json',
					'Accept'           => 'application/json',
					'analysisLocation' => Options::get( 'location', 'USA' ),
				),
				'body'        => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			throw new ApiException( $response->get_error_message(), 0, true );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$retryable = $code >= 500 || in_array( $code, array( 401, 403, 408, 429 ), true );
			throw new ApiException( "HTTP $code " . self::error_text( $data ), $code, $retryable );
		}
		return is_array( $data ) ? $data : array();
	}

	/** Une Message y ModelState en un texto corto. */
	private static function error_text( $data ) {
		if ( ! is_array( $data ) ) {
			return '';
		}
		$parts = array();
		array_walk_recursive(
			$data,
			static function ( $value, $key ) use ( &$parts ) {
				if ( is_string( $value ) ) {
					$parts[] = $value;
				}
			}
		);
		return mb_substr( sanitize_text_field( implode( ' | ', $parts ) ), 0, 500 );
	}
}
