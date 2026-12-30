<?php
/**
 * Ciclo de análisis: capturar sesión, enviar, consultar y aplicar la decisión.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Analysis {

	const META_SESSION  = '_csfw_session_id';
	const META_NO_FP    = '_csfw_without_fingerprint';
	const META_STATE    = '_csfw_state';
	const META_CODE     = '_csfw_status';
	const META_SCORE    = '_csfw_score';
	const META_PREVIOUS = '_csfw_previous_status';
	const META_MANAGED  = '_csfw_managed_status';

	const QUEUED = 'queued';
	const SENT   = 'sent';
	const DONE   = 'done';
	const FAILED = 'failed';

	const HOOK_SUBMIT = 'csfw_submit_order';
	const HOOK_POLL   = 'csfw_poll_order';

	/** Esperas entre reintentos de envío, en minutos. */
	const RETRY_MINUTES = array( 1, 5, 15, 60, 180, 360, 720 );

	/** Primeras esperas entre consultas; después, una por hora. */
	const POLL_MINUTES = array( 5, 10, 15, 30 );
	const MAX_POLLS    = 172; // Unos siete días.

	public static function init() {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_session' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'capture_session' ) );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'capture_session_on_pay' ) );

		foreach ( (array) Options::get( 'send_statuses', array() ) as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( __CLASS__, 'on_status' ), 20 );
		}
		add_action( self::HOOK_SUBMIT, array( __CLASS__, 'submit' ), 10, 2 );
		add_action( self::HOOK_POLL, array( __CLASS__, 'poll' ), 10, 2 );
	}

	/** Guarda en el pedido el mismo SessionID que usó el script. WooCommerce guarda después. */
	public static function capture_session( $order ) {
		if ( ! Options::is_ready() || '' !== (string) $order->get_meta( self::META_STATE ) ) {
			return;
		}
		$session = Fingerprint::session_id();
		$order->update_meta_data( self::META_SESSION, '' !== $session ? $session : wp_generate_uuid4() );
		if ( '' === $session ) {
			$order->update_meta_data( self::META_NO_FP, 'yes' );
		} else {
			$order->delete_meta_data( self::META_NO_FP );
		}

		/**
		 * Se ejecuta en el checkout. Permite guardar datos que solo están en el formulario de pago.
		 *
		 * @param \WC_Order $order Pedido, todavía sin guardar.
		 */
		do_action( 'csfw_session_captured', $order );
	}

	public static function capture_session_on_pay( $order ) {
		self::capture_session( $order );
		$order->save_meta_data();
	}

	public static function on_status( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! Options::is_ready() ) {
			return;
		}
		// Sin sesión no pasó por el checkout con el plugin activo: importados, panel o pedidos viejos.
		$should = '' !== (string) $order->get_meta( self::META_SESSION )
			&& '' === (string) $order->get_meta( self::META_STATE )
			&& in_array( $order->get_payment_method(), (array) Options::get( 'methods', array() ), true );

		/**
		 * Decide si un pedido se analiza.
		 *
		 * @param bool      $should Decisión según los ajustes.
		 * @param \WC_Order $order  Pedido.
		 */
		if ( apply_filters( 'csfw_should_analyze_order', $should, $order ) ) {
			// La pausa da tiempo a la pasarela para guardar los datos del pago.
			self::enqueue( $order, 30 );
		}
	}

	public static function enqueue( \WC_Order $order, $delay = 0 ) {
		if ( '' === (string) $order->get_meta( self::META_SESSION ) ) {
			$order->update_meta_data( self::META_SESSION, wp_generate_uuid4() );
			$order->update_meta_data( self::META_NO_FP, 'yes' );
		}
		$order->update_meta_data( self::META_STATE, self::QUEUED );
		$order->save_meta_data();
		as_schedule_single_action( time() + $delay, self::HOOK_SUBMIT, array( $order->get_id(), 0 ), 'csfw' );
	}

	public static function submit( $order_id, $attempt = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::QUEUED !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		if ( $order->has_status( array( 'cancelled', 'refunded', 'failed', 'trash' ) ) ) {
			$order->delete_meta_data( self::META_STATE ); // Si se vuelve a pagar, se analiza.
			$order->save_meta_data();
			return;
		}

		try {
			self::hold( $order );
			$result = ( new Client() )->send( OrderMapper::map( $order ) );
		} catch ( ApiException $e ) {
			if ( $e->is_duplicate() ) {
				// Un envío anterior llegó aunque no recibimos la respuesta.
				$result = array( 'Status' => 'NVO' );
			} elseif ( $e->is_retryable() && isset( self::RETRY_MINUTES[ $attempt ] ) ) {
				Logger::log( 'warning', $order_id, 'envío fallido, se reintenta. ' . $e->getMessage() );
				as_schedule_single_action( time() + self::RETRY_MINUTES[ $attempt ] * MINUTE_IN_SECONDS, self::HOOK_SUBMIT, array( $order_id, $attempt + 1 ), 'csfw' );
				return;
			} else {
				self::fail( $order, $e->getMessage() );
				return;
			}
		} catch ( \Throwable $e ) {
			self::fail( $order, $e->getMessage() );
			return;
		}

		/**
		 * ClearSale recibió el pedido.
		 *
		 * @param \WC_Order $order Pedido.
		 */
		do_action( 'csfw_order_submitted', $order );

		self::apply( $order, (string) $result['Status'], (string) ( $result['Score'] ?? '' ) );
		if ( self::SENT === $order->get_meta( self::META_STATE ) ) {
			self::schedule_poll( $order_id, 0 );
		}
	}

	/** Respaldo del webhook. */
	public static function poll( $order_id, $attempt = 0 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::SENT !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		try {
			self::refresh( $order );
		} catch ( ApiException $e ) {
			if ( ! $e->is_retryable() ) {
				self::fail( $order, $e->getMessage() );
				return;
			}
			Logger::log( 'warning', $order_id, 'consulta fallida. ' . $e->getMessage() );
		}
		if ( self::SENT !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		if ( $attempt >= self::MAX_POLLS ) {
			$order->add_order_note( __( 'ClearSale: sin decisión después de siete días. Se dejó de consultar.', 'clearsale-woocommerce' ) );
			return;
		}
		self::schedule_poll( $order_id, $attempt + 1 );
	}

	/** ClearSale ya recibió el pedido. */
	public static function is_submitted( \WC_Order $order ) {
		return in_array( $order->get_meta( self::META_STATE ), array( self::SENT, self::DONE ), true );
	}

	/** @throws ApiException Si la consulta falla. */
	public static function refresh( \WC_Order $order ) {
		$result = ( new Client() )->get( OrderMapper::reference( $order ) );
		self::apply( $order, (string) $result['Status'], (string) ( $result['Score'] ?? '' ) );
	}

	private static function schedule_poll( $order_id, $attempt ) {
		$minutes = self::POLL_MINUTES[ $attempt ] ?? 60;
		as_schedule_single_action( time() + $minutes * MINUTE_IN_SECONDS, self::HOOK_POLL, array( $order_id, $attempt ), 'csfw' );
	}

	/** Retiene el pedido mientras no hay decisión. */
	private static function hold( \WC_Order $order ) {
		if ( Options::is_passive() || '' !== (string) $order->get_meta( self::META_MANAGED ) ) {
			return;
		}
		$status = Options::get( 'status_analyzing', OrderStatuses::ANALYZING );
		$order->update_meta_data( self::META_PREVIOUS, $order->get_status() );
		$order->update_meta_data( self::META_MANAGED, $status );
		$order->set_status( $status, __( 'ClearSale: retenido hasta tener una decisión.', 'clearsale-woocommerce' ) );
		$order->save();
	}

	private static function fail( \WC_Order $order, $message ) {
		$order->update_meta_data( self::META_STATE, self::FAILED );
		$order->save_meta_data();
		/* translators: %s: mensaje de error. */
		$order->add_order_note( sprintf( __( 'ClearSale: el pedido no se pudo analizar. %s Corrige el problema y usa la acción "Enviar a ClearSale o actualizar".', 'clearsale-woocommerce' ), $message ) );
		Logger::log( 'error', $order->get_id(), $message );
	}

	/** Guarda la respuesta y, fuera del modo pasivo, actualiza el pedido. */
	public static function apply( \WC_Order $order, $code, $score ) {
		$group    = Status::group( $code );
		$is_new   = $code !== $order->get_meta( self::META_CODE );
		$is_final = in_array( $group, array( Status::APPROVED, Status::REJECTED ), true );
		$state    = $is_final ? self::DONE : ( Status::ERROR === $group ? self::FAILED : self::SENT );

		$order->update_meta_data( self::META_STATE, $state );
		$order->update_meta_data( self::META_CODE, $code );
		if ( '' !== $score ) {
			$order->update_meta_data( self::META_SCORE, $score );
		}
		$order->save_meta_data();
		if ( ! $is_new ) {
			return;
		}

		$note = sprintf( 'ClearSale: %1$s (%2$s).', Status::label( $code ), $code );
		if ( '' !== $score ) {
			/* translators: %s: puntaje de riesgo. */
			$note .= ' ' . sprintf( __( 'Puntaje: %s.', 'clearsale-woocommerce' ), $score );
		}

		$managed = (string) $order->get_meta( self::META_MANAGED );
		if ( ! $is_final || Options::is_passive() || '' === $managed ) {
			$order->add_order_note( $note );
		} elseif ( ! $order->has_status( $managed ) ) {
			$order->add_order_note( $note . ' ' . __( 'El estado no se cambió porque alguien lo modificó antes.', 'clearsale-woocommerce' ) );
		} else {
			$target = Status::APPROVED === $group
				? Options::get( 'status_approved', (string) $order->get_meta( self::META_PREVIOUS ) )
				: Options::get( 'status_rejected', OrderStatuses::REJECTED );
			$order->update_meta_data( self::META_MANAGED, $target );
			$order->set_status( $target, $note );
			$order->save();
		}

		/**
		 * Se ejecuta con cada estado nuevo de ClearSale.
		 *
		 * @param \WC_Order $order Pedido.
		 * @param string    $code  Código de ClearSale.
		 */
		do_action( 'csfw_status_received', $order, $code );
	}
}
