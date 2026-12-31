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

	/** Intentos de enviar un pago anterior de este pedido. */
	const TRIED_BEFORE = 'tried_before';

	/** Transacción analizada: distingue un aviso repetido de otro pago. */
	const META_TRANSACTION = '_csfw_transaction';

	/** Por dónde pasó el pedido desde el análisis: LEFT_UNPAID o LEFT_HOLD. */
	const META_LEFT   = '_csfw_left';
	const LEFT_UNPAID = 'unpaid';
	const LEFT_HOLD   = 'hold';

	/**
	 * Cambio empezado: from, to, meta, note y code. Se guarda en un solo dato y antes que todo lo demás,
	 * para poder terminarlo si el proceso se corta. Con solo "code", falta avisar a las pasarelas.
	 */
	const META_MOVE = '_csfw_move';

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

	/** @var bool Otros plugins están reaccionando a una decisión de ClearSale. */
	private static $is_deciding = false;

	/** @var bool Se está ejecutando una tarea programada. */
	private static $is_task = false;

	/** @var int[] Pedidos por retener al final de la petición. */
	private static $to_hold = array();

	public static function init() {
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'capture_session' ) );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'capture_session' ) );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'capture_session_on_pay' ) );

		add_action( 'woocommerce_before_order_object_save', array( __CLASS__, 'ensure_task' ) );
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
	 * Programa el análisis antes de guardar el estado que lo inicia.
	 *
	 * WooCommerce envía correos entre ese guardado y el aviso que usa on_status(): si el proceso
	 * se corta ahí, el pedido quedaría pagado y sin analizar.
	 */
	public static function ensure_task( $order ) {
		if ( self::$is_updating || ! $order instanceof \WC_Order || ! $order->get_id() || ! isset( $order->get_changes()['status'] ) || ! Options::is_ready() ) {
			return;
		}
		if ( '' === (string) $order->get_meta( self::META_STATE ) && in_array( $order->get_status(), (array) Options::get( 'send_statuses', array() ), true ) && self::is_eligible( $order ) ) {
			self::schedule( self::HOOK_SUBMIT, $order->get_id(), 2 * MINUTE_IN_SECONDS );
		}
	}

	/** Sin sesión no pasó por el checkout con el plugin activo: importados, panel o pedidos viejos. */
	private static function is_eligible( \WC_Order $order ) {
		return '' !== (string) $order->get_meta( self::META_SESSION ) && in_array( $order->get_payment_method(), Options::methods(), true );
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
			self::finish_move( $order ); // Si se había cortado un cambio, este otro lo reemplaza.
			self::remember_path( $order, $from, $to );
		}
		if ( ! $is_start ) {
			return;
		}
		if ( $is_analyzed ) {
			self::on_repeated_status( $order, $from, $to );
			return;
		}
		$should = self::is_eligible( $order );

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
		if ( '' === $managed ) {
			return;
		}
		if ( Status::APPROVED === $group ) {
			if ( 'on-hold' === $from && $from === $managed && $order->has_status( $to ) ) {
				// La pasarela cobró lo que ClearSale aprobó: un rechazo posterior todavía puede actuar.
				$order->update_meta_data( self::META_PREVIOUS, $to );
				$order->update_meta_data( self::META_MANAGED, $to );
				$order->delete_meta_data( self::META_LEFT );
				$order->save_meta_data();
			}
			return;
		}
		$meta = array();
		if ( $is_held && self::DONE !== $state ) {
			// La pasarela terminó de cobrar durante el análisis: al aprobar, vuelve al estado nuevo.
			$meta = array(
				self::META_PREVIOUS    => $to,
				self::META_TRANSACTION => $order->get_transaction_id(),
			);
		}
		self::move( $order, $managed, __( 'ClearSale: el análisis sigue vigente.', 'clearsale-woocommerce' ), $meta );
	}

	/**
	 * Cambio hecho desde el panel o por un usuario de la API con permiso sobre pedidos.
	 *
	 * Las tareas programadas no cuentan: pueden correr con la sesión de quien tenía el panel abierto.
	 */
	private static function is_person() {
		if ( self::$is_task || self::$is_deciding || wp_doing_cron() ) {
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
		} elseif ( self::TRIED === $order->get_meta( self::META_KNOWN ) ) {
			$order->update_meta_data( self::META_KNOWN, self::TRIED_BEFORE );
		}
		foreach ( array( self::META_STATE, self::META_CODE, self::META_SCORE, self::META_PREVIOUS, self::META_MANAGED, self::META_ATTEMPT, self::META_TRANSACTION, self::META_LEFT, self::META_MOVE ) as $key ) {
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
		$order->delete_meta_data( self::META_LEFT );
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
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( '' === (string) $order->get_meta( self::META_STATE ) && ( $order->is_paid() || '' !== $order->get_transaction_id() ) ) {
			// El proceso que registró el pago se cortó antes de iniciar el análisis.
			self::on_status( $order_id, 'pending', $order->get_status() );
			return;
		}
		if ( self::QUEUED !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		if ( self::LEFT_UNPAID === $order->get_meta( self::META_LEFT ) || $order->has_status( array( 'pending', 'cancelled', 'refunded', 'failed', 'trash' ) ) ) {
			// El pago que inició este análisis ya no existe, aunque haya otro intento sin confirmar.
			self::reset( $order ); // Si se vuelve a pagar, se analiza.
			return;
		}

		$is_first = false;
		$result   = array();
		$error    = null;
		try {
			self::locked( $order_id, array( __CLASS__, 'hold' ) );
			$order  = self::reload( $order_id );
			$data   = OrderMapper::map( $order );
			$client = new Client();
			$client->token(); // Si las credenciales fallan, ClearSale todavía no recibió nada.
			$order    = self::reload( $order_id );
			$is_first = '' === (string) $order->get_meta( self::META_KNOWN );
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
			if ( self::TRIED_BEFORE === $order->get_meta( self::META_KNOWN ) ) {
				// Lo que llegó fue el pago anterior: el de ahora se envía como reanálisis.
				$order->update_meta_data( self::META_KNOWN, self::ACCEPTED );
				$order->save_meta_data();
				self::schedule( self::HOOK_SUBMIT, $order_id, 0 );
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

		if ( Status::ERROR !== Status::group( (string) $result['Status'] ) ) {
			/**
			 * ClearSale recibió el pedido sin errores: los datos de la tarjeta ya no hacen falta.
			 *
			 * @param \WC_Order $order Pedido.
			 */
			do_action( 'csfw_order_submitted', $order );
		}

		$order = self::reload( $order_id );
		$order->update_meta_data( self::META_KNOWN, self::ACCEPTED );
		$order->delete_meta_data( self::META_CODE ); // Una respuesta igual a la anterior también es nueva.
		$order->update_meta_data( self::META_STATE, self::SENT );
		self::schedule_poll( $order, 0 ); // Antes de aplicar la respuesta: si el proceso se corta, sigue.
		self::apply( $order, (string) $result['Status'], (string) ( $result['Score'] ?? '' ) );
	}

	/** Respaldo del webhook. */
	public static function poll( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( $order->meta_exists( self::META_MOVE ) ) {
			self::locked( $order_id, array( __CLASS__, 'finish_move' ) );
			self::notify( $order_id );
			$order = self::reload( $order_id );
		}
		if ( ! $order ) {
			return;
		}
		if ( self::is_waiting( $order ) ) {
			// La decisión se guardó, pero el proceso se cortó antes de aplicarla.
			self::apply( $order, $order->get_meta( self::META_CODE ), '' );
			return;
		}
		if ( self::SENT !== $order->get_meta( self::META_STATE ) ) {
			return;
		}
		// Antes de consultar: si el proceso se corta, sigue.
		$attempt = (int) $order->get_meta( self::META_ATTEMPT );
		if ( $attempt < self::MAX_POLLS ) {
			self::schedule_poll( $order, $attempt + 1 );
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
		if ( $attempt >= self::MAX_POLLS ) {
			$order->add_order_note( __( 'ClearSale: sin decisión después de siete días. Se dejó de consultar.', 'clearsale-woocommerce' ) );
		}
	}

	/** Tiene la decisión anotada y sigue retenido. */
	private static function is_waiting( \WC_Order $order ) {
		return self::DONE === $order->get_meta( self::META_STATE ) && self::is_held( $order );
	}

	private static function is_held( \WC_Order $order ) {
		$managed = (string) $order->get_meta( self::META_MANAGED );
		return '' !== $managed && $order->has_status( $managed ) && Options::get( 'status_analyzing', OrderStatuses::ANALYZING ) === $managed;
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
		// Cambios que se cortaron y se quedaron sin tarea.
		$orders = wc_get_orders(
			array(
				'limit'        => 200,
				'orderby'      => 'ID',
				'type'         => 'shop_order',
				'status'       => array_keys( wc_get_order_statuses() ),
				'meta_key'     => self::META_MOVE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			)
		);
		foreach ( $orders as $order ) {
			self::schedule( self::HOOK_POLL, $order->get_id(), 0 );
		}
	}

	/** Programa la tarea que le falta a un pedido pendiente. */
	public static function resume( \WC_Order $order ) {
		$state = $order->get_meta( self::META_STATE );
		if ( self::QUEUED === $state && ! as_has_scheduled_action( self::HOOK_SUBMIT, array( $order->get_id() ), 'csfw' ) ) {
			self::schedule( self::HOOK_SUBMIT, $order->get_id(), 0 );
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
		$is_same  = $status === $order->get_meta( self::META_PREVIOUS );
		$email    = 'woocommerce_email_enabled_customer_' . $status . '_order';
		$queue    = array( 'WC_Emails', 'queue_transactional_email' );
		$priority = $is_same ? has_action( 'woocommerce_order_status_' . $status, $queue ) : false;
		if ( $is_same ) {
			// El cliente ya recibió este correo al pagar.
			add_filter( $email, '__return_false', 99 );
		}
		if ( false !== $priority ) {
			remove_action( 'woocommerce_order_status_' . $status, $queue, $priority ); // Correos diferidos: salen en otro proceso.
		}
		self::$is_updating = true;
		try {
			$order->set_status( $status, $note );
			$order->save();
		} finally {
			self::$is_updating = false;
			remove_filter( $email, '__return_false', 99 );
			if ( false !== $priority ) {
				add_action( 'woocommerce_order_status_' . $status, $queue, $priority, 10 );
			}
		}
	}


	/**
	 * Cambia el estado y los datos del análisis de forma que, si el proceso se corta, se pueda terminar después.
	 *
	 * @param \WC_Order $order  Pedido.
	 * @param string    $status Estado nuevo, o el mismo para dejar solo la nota.
	 * @param string    $note   Nota.
	 * @param array     $meta   Datos que se guardan con el cambio.
	 * @param string    $code   Código de ClearSale que se avisa a las pasarelas, si es una decisión.
	 */
	private static function move( \WC_Order $order, $status, $note, array $meta, $code = '' ) {
		if ( $order->get_status() !== $status || self::DONE === ( $meta[ self::META_STATE ] ?? '' ) ) {
			self::schedule( self::HOOK_POLL, $order->get_id(), 2 * MINUTE_IN_SECONDS ); // Lo termina si el proceso se corta.
		}
		$order->update_meta_data(
			self::META_MOVE,
			array(
				'from' => $order->get_status(),
				'to'   => $status,
				'meta' => $meta,
				'note' => $note,
				'code' => $code,
			)
		);
		$order->save_meta_data();
		self::finish_move( $order );
	}

	/** Hace un cambio anotado, o termina el que se cortó. */
	private static function finish_move( \WC_Order $order ) {
		$move = $order->get_meta( self::META_MOVE );
		if ( ! is_array( $move ) || ! isset( $move['to'] ) ) {
			return;
		}
		$is_changed = ! $order->has_status( array( $move['from'], $move['to'] ) );
		if ( $is_changed && '' === $move['code'] ) {
			// No llegó a retenerse y ya está en otro estado: la retención se decide de nuevo.
			$order->delete_meta_data( self::META_MOVE );
			$order->save_meta_data();
			return;
		}
		foreach ( $move['meta'] as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
		if ( $move['from'] !== $move['to'] && $order->has_status( $move['from'] ) ) {
			self::set_status( $order, $move['to'], $move['note'] );
		} else {
			$order->save_meta_data();
			if ( $is_changed ) {
				$move['note'] .= ' ' . __( 'El estado no se cambió porque alguien lo modificó antes.', 'clearsale-woocommerce' );
			}
			if ( $is_changed || $move['from'] === $move['to'] ) {
				$order->add_order_note( $move['note'] );
			}
		}
		if ( '' === $move['code'] ) {
			$order->delete_meta_data( self::META_MOVE );
		} else {
			$order->update_meta_data( self::META_MOVE, array( 'code' => $move['code'] ) );
		}
		$order->save_meta_data();
	}

	/** Retiene el pedido mientras no hay decisión. */
	private static function hold( \WC_Order $order ) {
		self::finish_move( $order );
		if ( Options::is_passive() || '' !== (string) $order->get_meta( self::META_MANAGED ) ) {
			return;
		}
		$status = Options::get( 'status_analyzing', OrderStatuses::ANALYZING );
		self::move(
			$order,
			$status,
			__( 'ClearSale: retenido hasta tener una decisión.', 'clearsale-woocommerce' ),
			array(
				self::META_PREVIOUS => $order->get_status(),
				self::META_MANAGED  => $status,
			)
		);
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
		$order_id = $order->get_id();
		$is_done  = self::locked(
			$order_id,
			static function ( \WC_Order $order ) use ( $code, $score ) {
				self::apply_locked( $order, $code, $score );
			}
		);
		if ( $is_done ) {
			self::notify( $order_id );
		}
		return $is_done;
	}

	/** Avisa la respuesta anotada. Si el proceso se corta antes de terminar, la consulta siguiente repite el aviso. */
	private static function notify( $order_id ) {
		$order = self::reload( $order_id );
		$move  = $order ? $order->get_meta( self::META_MOVE ) : '';
		if ( ! is_array( $move ) || isset( $move['to'] ) ) {
			return;
		}
		self::$is_deciding = true;
		try {
			/**
			 * Se ejecuta con cada estado nuevo de ClearSale.
			 *
			 * @param \WC_Order $order Pedido.
			 * @param string    $code  Código de ClearSale.
			 */
			do_action( 'csfw_status_received', $order, $move['code'] );
		} finally {
			self::$is_deciding = false;
		}
		$order = self::reload( $order_id );
		if ( $order && $move === $order->get_meta( self::META_MOVE ) ) {
			$order->delete_meta_data( self::META_MOVE );
			$order->save_meta_data();
		}
	}

	private static function apply_locked( \WC_Order $order, $code, $score ) {
		self::finish_move( $order );
		$group    = Status::group( $code );
		$is_final = in_array( $group, array( Status::APPROVED, Status::REJECTED ), true );
		if ( self::DONE === $order->get_meta( self::META_STATE ) && ! $is_final ) {
			return; // Un aviso atrasado no reabre una decisión.
		}
		$managed  = (string) $order->get_meta( self::META_MANAGED );
		$previous = $order->get_meta( self::META_CODE );
		$meta     = array(
			self::META_STATE => $is_final ? self::DONE : ( Status::ERROR === $group ? self::FAILED : self::SENT ),
			self::META_CODE  => $code,
		);
		if ( '' !== $score ) {
			$meta[ self::META_SCORE ] = $score;
		}

		// Un pedido retenido espera la decisión aunque el código ya estuviera anotado.
		$is_waiting = $is_final && self::is_held( $order );
		if ( $code === $previous && ! $is_waiting && Status::ERROR !== $group ) {
			foreach ( $meta as $key => $value ) {
				$order->update_meta_data( $key, $value );
			}
			$order->save_meta_data();
			return;
		}

		$note = sprintf( 'ClearSale: %1$s (%2$s).', Status::label( $code ), $code );
		if ( '' !== $score ) {
			/* translators: %s: puntaje de riesgo. */
			$note .= ' ' . sprintf( __( 'Puntaje: %s.', 'clearsale-woocommerce' ), $score );
		}

		$target = $order->get_status();
		// La primera aprobación ya decidió el estado: la segunda no lo cambia.
		$is_repeated = $group === Status::group( $previous ) && ! $is_waiting;
		if ( $is_final && '' !== $managed && ! $is_repeated ) {
			if ( ! $order->has_status( $managed ) ) {
				$note .= ' ' . __( 'El estado no se cambió porque alguien lo modificó antes.', 'clearsale-woocommerce' );
			} else {
				$target = Status::APPROVED === $group
					? Options::get( 'status_approved', (string) $order->get_meta( self::META_PREVIOUS ) )
					: Options::get( 'status_rejected', OrderStatuses::REJECTED );
				if ( Status::APPROVED === $group && Status::REJECTED === Status::group( $previous ) ) {
					// Con el rechazo, la pasarela pudo anular el pago: no se da por pagado lo que no lo estaba.
					$target = (string) $order->get_meta( self::META_PREVIOUS );
				}
				$meta[ self::META_MANAGED ] = $target;
			}
		}
		self::move( $order, $target, $note, $meta, $code );
	}
}
