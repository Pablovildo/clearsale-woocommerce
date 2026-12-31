<?php
/**
 * Error al hablar con ClearSale.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

class ApiException extends \RuntimeException {

	/** @var bool */
	private $retryable;

	public function __construct( $message, $code, $retryable ) {
		parent::__construct( $message, $code );
		$this->retryable = $retryable;
	}

	public function is_retryable() {
		return $this->retryable;
	}

	/** ClearSale respondió que no tomó el pedido. Sin respuesta, o con un error suyo, no se sabe. */
	public function is_refused() {
		return $this->getCode() >= 400 && $this->getCode() < 500 && 408 !== $this->getCode();
	}

	public function is_duplicate() {
		return false !== stripos( $this->getMessage(), 'already exists' );
	}
}
