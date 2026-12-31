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
	const META_ATTEMPT  = '_csfw_attempt';
	const META_KNOWN    = '_csfw_known';

	/** Valores de META_KNOWN: si ClearSale pudo recibir el pedido o lo confirmó. */
	const TRIED    = 'tried';
	const ACCEPTED = 'accepted';

	/** Transacción analizada: distingue un aviso repetido de otro pago. */
	const META_TRANSACTION = '_csfw_transaction';

	/** Por dónde pasó el pedido desde el análisis: LEFT_UNPAID o LEFT_HOLD. */
	const META_LEFT   = '_csfw_left';
	const LEFT_UNPAID = 'unpaid';
	const LEFT_HOLD   = 'hold';

	const META_IP = '_csfw_ip';

	const UNPAID_STATUSES = array( 'pending', 'failed', 'cancelled' );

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

	/** @var bool El cambio de estado en curso es de este plugin. */
	private static $is_updating = false;

	/** @var bool Se está ejecutando una tarea programada. */
	private static $is_task = false;

	/** @var int[] Pedidos por retener al final de la petición. */
	private static $to_hold = array();

	public static function init() {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_session' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'capture_session' ) );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'capture_session_on_pay' ) );

		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status' ), 20, 3 );
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( __CLASS__, 'allow_payment' ), 10, 2 );
		add_action( self::HOOK_SUBMIT, array( __CLASS__, 'submit' ) );
		add_action( self::HOOK_POLL, array( __CLASS__, 'poll' ) );

		// Antes que los avisos de WooCommerce a otros sistemas, que salen con prioridad 10.
		add_action( 'shutdown', array( __CLASS__, 'hold_new' ), 0 );

		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( __CLASS__, 'forget_ip' ) );
		add_action( 'action_scheduler_before_execute', array( __CLASS__, 'task_started' ), 0 );
		foreach ( array( 'after_execute', 'failed_execution', 'execution_ignored' ) as $event ) {
			add_action( 'action_scheduler_' . $event, array( __CLASS__, 'task_ended' ), 0 );
		}
	}

	/** WooCommerce guarda el pedido después. */
	public static function forget_ip( $order ) {
		$order->delete_meta_data( self::META_IP );
	}

	public static function task_started() {
		self::$is_task = true;
	}

	public static function task_ended() {
		self::$is_task = false;
	}

	/** Guarda en el pedido el mismo SessionID que usó el script. WooCommerce guarda después. */
	public static function capture_session( $order ) {
		if ( ! Options::is_ready() ) {
			return;
		}
		$session = Fingerprint::session_id();
		$order->update_meta_data( self::META_SESSION, '' !== $session ? $session : wp_generate_uuid4() );
		$order->update_meta_data( self::META_IP, CustomerIp::current() );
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

	/**
	 * Reacciona a cada cambio de estado.
	 *
	 * Un pago nuevo se analiza. Si una pasarela saca un pedido de la retención o de un rechazo,
	 * vuelve a su lugar: solo una persona puede liberarlo.
	 */
	public static function on_status( $order_id, $from, $to ) {
		if ( self::$is_updating || ! Options::is_ready() ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$is_start    = in_array( $to, (array) Options::get( 'send_statuses', array() ), true );
		$is_analyzed = '' !== (string) $order->get_meta( self::META_STATE );
		if ( $is_analyzed ) {
			self::remember_path( $order, $from, $to );
		}
		if ( ! $is_start ) {
			return;
		}
		if ( $is_analyzed ) {
			self::on_repeated_status( $order, $from, $to );
			return;
		}
		// Sin sesión no pasó por el checkout con el plugin activo: importados, panel o pedidos viejos.
		$should = '' !== (string) $order->get_meta( self::META_SESSION )
			&& in_array( $order->get_payment_method(), Options::methods(), true );

		/**
		 * Decide si un pedido se analiza.
		 *
		 * @param bool      $should Decisión según los ajustes.
		 * @param \WC_Order $order  Pedido.
		 */
		if ( apply_filters( 'csfw_should_analyze_order', $should, $order ) ) {
			self::start( $order );
		}
	}

	/** Encola un pago nuevo y lo retiene al final de esta petición, sin esperar a la cola. */
	private static function start( \WC_Order $order ) {
		// La pausa da tiempo a la pasarela para guardar los datos del pago.
		self::enqueue( $order, 30 );
		self::$to_hold[] = $order->get_id();
	}

	/** Retiene los pedidos pagados en esta petición, cuando la pasarela ya terminó con ellos. */
	public static function hold_new() {
		$orders        = array_unique( self::$to_hold );
		self::$to_hold = array();
		foreach ( $orders as $order_id ) {
			self::locked(
				$order_id,
				static function ( \WC_Order $order ) {
					if ( self::QUEUED === $order->get_meta( self::META_STATE ) && $order->has_status( (array) Options::get( 'send_statuses', array() ) ) ) {
						self::hold( $order );
					}
				}
			);
		}
	}

	/**
	 * Anota si el pedido dejó de estar pagado o si una pasarela lo sacó de la retención.
	 *
	 * Puede volver a figurar como pagado después de pasar por otro estado, como "En espera".
	 */
	private static function remember_path( \WC_Order $order, $from, $to ) {
		$left    = (string) $order->get_meta( self::META_LEFT );
		$new     = $left;
		$managed = (string) $order->get_meta( self::META_MANAGED );
		if ( in_array( $to, self::UNPAID_STATUSES, true ) ) {
			$new = self::LEFT_UNPAID;
		} elseif ( self::is_person() ) {
			$new = ''; // Una persona decidió dónde va.
		} elseif ( '' === $left && '' !== $managed && $from === $managed ) {
			$new = self::LEFT_HOLD;
		}
		if ( $new !== $left ) {
			$order->update_meta_data( self::META_LEFT, $new );
			$order->save_meta_data();
		}
	}

	/** El pedido ya tenía un análisis y vuelve a figurar como pagado. */
	private static function on_repeated_status( \WC_Order $order, $from, $to ) {
		$managed = (string) $order->get_meta( self::META_MANAGED );
		$state   = $order->get_meta( self::META_STATE );
		$left    = $order->get_meta( self::META_LEFT );
		$is_held = '' !== $managed && ( $from === $managed || self::LEFT_HOLD === $left );
		$unpaid  = in_array( $from, self::UNPAID_STATUSES, true ) || self::LEFT_UNPAID === $left;
		if ( self::is_person() || ( ! $is_held && ! $unpaid ) ) {
			return;
		}

		$group       = self::DONE === $state ? Status::group( $order->get_meta( self::META_CODE ) ) : '';
		$transaction = $order->get_transaction_id();
		$is_same     = ! $order->meta_exists( self::META_TRANSACTION ) || $transaction === $order->get_meta( self::META_TRANSACTION );
		if ( '' === $transaction && Status::APPROVED === $group ) {
			$is_same = false; // Sin número no se sabe si es el pago aprobado: se analiza.
		}
		if ( Gateways\Fiserv::ID === $order->get_payment_method() && Status::REJECTED === $group ) {
			$is_same = true; // Con Fiserv, solo una persona levanta un rechazo.
		}
		if ( $unpaid && ( self::QUEUED === $state || ! $is_same ) ) {
			// Otro intento de pago, con otra tarjeta: el análisis anterior no sirve.
			self::reset( $order );
			self::start( $order );
			return;
		}
		if ( '' === $managed || Status::APPROVED === $group ) {
			return;
		}
		if ( $is_held && self::DONE !== $state ) {
			// La pasarela terminó de cobrar durante el análisis: al aprobar, vuelve al estado nuevo.
			$order->update_meta_data( self::META_PREVIOUS, $to );
			$order->update_meta_data( self::META_TRANSACTION, $order->get_transaction_id() );
		}
		self::set_status( $order, $managed, __( 'ClearSale: el análisis sigue vigente.', 'clearsale-woocommerce' ) );
	}

	/**
	 * Cambio hecho desde el panel o por un usuario de la API con permiso sobre pedidos.
	 *
	 * Las tareas programadas no cuentan: pueden correr con la sesión de quien tenía el panel abierto.
	 */
	private static function is_person() {
		if ( self::$is_task || wp_doing_cron() ) {
			return false;
		}
		return ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) && current_user_can( 'edit_shop_orders' );
	}

	/** Una pasarela que autoriza primero puede registrar el cobro mientras el pedido está retenido. */
	public static function allow_payment( $statuses, $order = null ) {
		if ( $order instanceof \WC_Order && 'on-hold' === $order->get_meta( self::META_PREVIOUS ) ) {
			$statuses[] = (string) $order->get_meta( self::META_MANAGED );
		}
		return $statuses;
	}

	/** Olvida el análisis anterior. ClearSale recibirá el pedido como reanálisis. */
	private static function reset( \WC_Order $order ) {
		if ( '' !== (string) $order->get_meta( self::META_CODE ) ) {
			$order->update_meta_data( self::META_KNOWN, self::ACCEPTED );
		}
		foreach ( array( self::META_STATE, self::META_CODE, self::META_SCORE, self::META_PREVIOUS, self::META_MANAGED, self::META_ATTEMPT, self::META_TRANSACTION, self::META_LEFT ) as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->save_meta_data();
	}

	public static function enqueue( \WC_Order $order, $delay = 0 ) {
		if ( '' === (string) $order->get_meta( self::META_SESSION ) ) {
			$order->update_meta_data( self::META_SESSION, wp_generate_uuid4() );
			$order->update_meta_data( self::META_NO_FP, 'yes' );
		}
		$order->update_meta_data( self::META_STATE, self::QUEUED );
		$order->update_meta_data( self::META_ATTEMPT, 0 );
		$order->save_meta_data();
		self::schedule( self::HOOK_SUBMIT, $order->get_id(), $delay );
	}

	/** Deja una sola tarea de cada tipo por pedido. */
	private static function schedule( $hook, $order_id, $delay ) {
		as_unschedule_all_actions( $hook, array( $order_id ), 'csfw' );
		as_schedule_single_action( time() + $delay, $hook, array( $order_id ), 'csfw' );
	}

	/**
	 * Vuelve a leer el pedido: pudo cambiar durante la llamada a ClearSale.
	 *
	 * @return \WC_Order|null
	 */
	private static function reload( $order_id ) {
		if ( wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * Hace un cambio con el pedido recién leído y sin otro proceso a la vez.
	 *
	 * @return bool Falso si el pedido está en uso o no existe.
	 */
	private static function locked( $order_id, callable $change ) {
		global $wpdb;
		$name = 'csfw_' . md5( DB_NAME . $wpdb->prefix . $order_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, 10 )', $name ) ) ) {
			return false;
		}
		try {
			$order = self::reload( $order_id );
			if ( $order ) {
				$change( $order );
			}
			return (bool) $order;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
		}
		// phpcs:enable
	}

	public static function submit( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::QUEUED !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		if ( $order->has_status( array( 'pending', 'cancelled', 'refunded', 'failed', 'trash' ) ) ) {
			self::reset( $order ); // Si se vuelve a pagar, se analiza.
			return;
		}

		$is_first = '' === (string) $order->get_meta( self::META_KNOWN );
		$result   = array();
		$error    = null;
		try {
			self::locked( $order_id, array( __CLASS__, 'hold' ) );
			$order  = self::reload( $order_id );
			$data   = OrderMapper::map( $order );
			$client = new Client();
			$client->token(); // Si las credenciales fallan, ClearSale todavía no recibió nada.
			// Se anota antes de enviar: si el proceso se corta, el próximo "ya existe" es de este pedido.
			if ( $is_first ) {
				$order->update_meta_data( self::META_KNOWN, self::TRIED );
			}
			$order->update_meta_data( self::META_TRANSACTION, $order->get_transaction_id() );
			$order->save_meta_data();
			$result = $client->send( $data );
		} catch ( \Throwable $e ) {
			$error = $e;
		}

		$order = self::reload( $order_id );
		if ( ! $order || self::QUEUED !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		if ( $is_first && $error instanceof ApiException && $error->is_refused() ) {
			$order->delete_meta_data( self::META_KNOWN );
			$order->save_meta_data();
		}
		if ( $error instanceof ApiException && $error->is_duplicate() ) {
			if ( $is_first ) {
				/* translators: %s: identificador enviado a ClearSale. */
				self::fail( $order, sprintf( __( 'ClearSale ya tiene un pedido con el ID %s que esta tienda no envió. Define un "Prefijo del pedido" en los ajustes.', 'clearsale-woocommerce' ), OrderMapper::reference( $order ) ) );
				return;
			}
			// Un envío anterior llegó aunque no recibimos la respuesta.
			$result = array( 'Status' => 'NVO' );
			$error  = null;
		}
		if ( $error ) {
			$attempt = (int) $order->get_meta( self::META_ATTEMPT );
			if ( $error instanceof ApiException && $error->is_retryable() && isset( self::RETRY_MINUTES[ $attempt ] ) ) {
				Logger::log( 'warning', $order_id, 'envío fallido, se reintenta. ' . $error->getMessage() );
				$order->update_meta_data( self::META_ATTEMPT, $attempt + 1 );
				$order->save_meta_data();
				self::schedule( self::HOOK_SUBMIT, $order_id, self::RETRY_MINUTES[ $attempt ] * MINUTE_IN_SECONDS );
			} else {
				self::fail( $order, $error->getMessage() );
			}
			return;
		}

		/**
		 * ClearSale recibió el pedido.
		 *
		 * @param \WC_Order $order Pedido.
		 */
		do_action( 'csfw_order_submitted', $order );

		$order = self::reload( $order_id );
		$order->update_meta_data( self::META_KNOWN, self::ACCEPTED );
		$order->delete_meta_data( self::META_CODE ); // Una respuesta igual a la anterior también es nueva.
		$order->update_meta_data( self::META_STATE, self::SENT );
		$order->save_meta_data();
		self::apply( $order, (string) $result['Status'], (string) ( $result['Score'] ?? '' ) );
		$order = self::reload( $order_id );
		if ( $order && self::SENT === $order->get_meta( self::META_STATE ) ) {
			self::schedule_poll( $order, 0 );
		}
	}

	/** Respaldo del webhook. */
	public static function poll( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::SENT !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		$error = null;
		try {
			self::refresh( $order );
		} catch ( ApiException $e ) {
			$error = $e;
			Logger::log( 'warning', $order_id, 'consulta fallida. ' . $e->getMessage() );
		}
		$order = self::reload( $order_id );
		if ( ! $order || self::SENT !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		if ( $error && ! $error->is_retryable() ) {
			self::fail( $order, $error->getMessage() );
			return;
		}
		$attempt = (int) $order->get_meta( self::META_ATTEMPT );
		if ( $attempt >= self::MAX_POLLS ) {
			$order->add_order_note( __( 'ClearSale: sin decisión después de siete días. Se dejó de consultar.', 'clearsale-woocommerce' ) );
			return;
		}
		self::schedule_poll( $order, $attempt + 1 );
	}

	/** Recupera pedidos sin tarea: por ejemplo, tras desactivar el plugin o si se cortó un envío. */
	public static function recover() {
		if ( ! Options::is_ready() ) {
			return;
		}
		foreach ( array( self::QUEUED, self::SENT ) as $state ) {
			$orders = wc_get_orders(
				array(
					'limit'      => 200,
					'orderby'    => 'ID',
					'type'       => 'shop_order',
					'status'     => array_keys( wc_get_order_statuses() ),
					'meta_key'   => self::META_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => $state, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			array_map( array( __CLASS__, 'resume' ), $orders );
		}
	}

	/** Programa la tarea que le falta a un pedido pendiente. */
	public static function resume( \WC_Order $order ) {
		$state = $order->get_meta( self::META_STATE );
		if ( self::QUEUED === $state && ! as_has_scheduled_action( self::HOOK_SUBMIT, array( $order->get_id() ), 'csfw' ) ) {
			self::enqueue( $order );
		}
		$attempt = (int) $order->get_meta( self::META_ATTEMPT );
		if ( self::SENT === $state && $attempt < self::MAX_POLLS && ! as_has_scheduled_action( self::HOOK_POLL, array( $order->get_id() ), 'csfw' ) ) {
			self::schedule_poll( $order, $attempt );
		}
	}

	/** ClearSale ya recibió el pedido. */
	public static function is_submitted( \WC_Order $order ) {
		return in_array( $order->get_meta( self::META_STATE ), array( self::SENT, self::DONE ), true );
	}

	/** Un aviso solo vale si este pedido lo envió esta tienda: otra puede usar la misma cuenta y los mismos números. */
	public static function can_receive( \WC_Order $order ) {
		return self::is_submitted( $order )
			|| ( self::FAILED === $order->get_meta( self::META_STATE ) && self::ACCEPTED === $order->get_meta( self::META_KNOWN ) );
	}

	/** @throws ApiException Si la consulta falla. */
	public static function refresh( \WC_Order $order ) {
		$result = ( new Client() )->get( OrderMapper::reference( $order ) );
		$order  = self::reload( $order->get_id() );
		if ( ! $order || ! self::is_submitted( $order ) ) {
			return;
		}
		self::apply( $order, (string) $result['Status'], (string) ( $result['Score'] ?? '' ) );
	}

	/** Programa la consulta siguiente. */
	private static function schedule_poll( \WC_Order $order, $attempt ) {
		$order->update_meta_data( self::META_ATTEMPT, $attempt );
		$order->save_meta_data();
		self::schedule( self::HOOK_POLL, $order->get_id(), ( self::POLL_MINUTES[ $attempt ] ?? 60 ) * MINUTE_IN_SECONDS );
	}

	/** Cambia el estado sin volver a reaccionar a ese cambio. */
	private static function set_status( \WC_Order $order, $status, $note ) {
		self::$is_updating = true;
		try {
			$order->set_status( $status, $note );
			$order->save();
		} finally {
			self::$is_updating = false;
		}
	}

	/** Retiene el pedido mientras no hay decisión. */
	private static function hold( \WC_Order $order ) {
		if ( Options::is_passive() || '' !== (string) $order->get_meta( self::META_MANAGED ) ) {
			return;
		}
		$status = Options::get( 'status_analyzing', OrderStatuses::ANALYZING );
		$order->update_meta_data( self::META_PREVIOUS, $order->get_status() );
		$order->update_meta_data( self::META_MANAGED, $status );
		self::set_status( $order, $status, __( 'ClearSale: retenido hasta tener una decisión.', 'clearsale-woocommerce' ) );
	}

	private static function fail( \WC_Order $order, $message ) {
		$message = Logger::redact( $message );
		$order->update_meta_data( self::META_STATE, self::FAILED );
		$order->save_meta_data();
		/* translators: %s: mensaje de error. */
		$order->add_order_note( sprintf( __( 'ClearSale: el pedido no se pudo analizar. %s Corrige el problema y usa la acción "Enviar a ClearSale o actualizar".', 'clearsale-woocommerce' ), $message ) );
		Logger::log( 'error', $order->get_id(), $message );
	}

	/**
	 * Guarda la respuesta y, fuera del modo pasivo, actualiza el pedido.
	 *
	 * @return bool Falso si otro proceso tiene el pedido en uso.
	 */
	public static function apply( \WC_Order $order, $code, $score ) {
		$changed = null;
		$is_done = self::locked(
			$order->get_id(),
			static function ( \WC_Order $order ) use ( $code, $score, &$changed ) {
				$changed = self::apply_locked( $order, $code, $score ) ? $order : null;
			}
		);
		if ( $changed ) {
			/**
			 * Se ejecuta con cada estado nuevo de ClearSale.
			 *
			 * @param \WC_Order $order Pedido.
			 * @param string    $code  Código de ClearSale.
			 */
			do_action( 'csfw_status_received', $changed, $code );
		}
		return $is_done;
	}

	/** @return bool Verdadero si la respuesta es nueva. */
	private static function apply_locked( \WC_Order $order, $code, $score ) {
		$group = Status::group( $code );
		if ( self::DONE === $order->get_meta( self::META_STATE ) && ! in_array( $group, array( Status::APPROVED, Status::REJECTED ), true ) ) {
			return false; // Un aviso atrasado no reabre una decisión.
		}
		$managed  = (string) $order->get_meta( self::META_MANAGED );
		$previous = $order->get_meta( self::META_CODE );
		$is_new   = $code !== $previous;
		$is_final = in_array( $group, array( Status::APPROVED, Status::REJECTED ), true );
		$state    = $is_final ? self::DONE : ( Status::ERROR === $group ? self::FAILED : self::SENT );

		$order->update_meta_data( self::META_STATE, $state );
		$order->update_meta_data( self::META_CODE, $code );
		if ( '' !== $score ) {
			$order->update_meta_data( self::META_SCORE, $score );
		}
		$order->save_meta_data();

		// Un pedido retenido espera la decisión aunque el código ya estuviera anotado.
		$is_waiting = $is_final && '' !== $managed && $order->has_status( $managed )
			&& Options::get( 'status_analyzing', OrderStatuses::ANALYZING ) === $managed;
		if ( ! $is_new && ! $is_waiting && Status::ERROR !== $group ) {
			return false;
		}

		$note = sprintf( 'ClearSale: %1$s (%2$s).', Status::label( $code ), $code );
		if ( '' !== $score ) {
			/* translators: %s: puntaje de riesgo. */
			$note .= ' ' . sprintf( __( 'Puntaje: %s.', 'clearsale-woocommerce' ), $score );
		}

		if ( ! $is_final || '' === $managed ) {
			$order->add_order_note( $note );
		} elseif ( ! $order->has_status( $managed ) ) {
			$order->add_order_note( $note . ' ' . __( 'El estado no se cambió porque alguien lo modificó antes.', 'clearsale-woocommerce' ) );
		} else {
			$target = Status::APPROVED === $group
				? Options::get( 'status_approved', (string) $order->get_meta( self::META_PREVIOUS ) )
				: Options::get( 'status_rejected', OrderStatuses::REJECTED );
			if ( Status::APPROVED === $group && Status::REJECTED === Status::group( $previous ) ) {
				// Con el rechazo, la pasarela pudo anular el pago: no se da por pagado lo que no lo estaba.
				$target = (string) $order->get_meta( self::META_PREVIOUS );
			}
			$is_repeated = $target === $order->get_meta( self::META_PREVIOUS );
			$order->update_meta_data( self::META_MANAGED, $target );
			if ( $is_repeated ) {
				// El cliente ya recibió este correo al pagar.
				add_filter( 'woocommerce_email_enabled_customer_' . $target . '_order', '__return_false', 99 );
			}
			self::set_status( $order, $target, $note );
			remove_filter( 'woocommerce_email_enabled_customer_' . $target . '_order', '__return_false', 99 );
		}
		return true;
	}
}
