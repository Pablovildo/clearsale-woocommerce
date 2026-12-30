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

	public function is_duplicate() {
		return false !== stripos( $this->getMessage(), 'already exists' );
	}
}
