<?php
/**
 * Fingerprint y mapper de ClearSale en la tienda.
 *
 * El SessionID se crea en el navegador para que una página en caché
 * no reparta el mismo identificador entre varios clientes.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Fingerprint {

	const COOKIE = 'csfw_sid';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_head', array( __CLASS__, 'page_meta' ) );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'remember' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'remember' ) );
	}

	/** SessionID que envió el navegador, o cadena vacía. */
	public static function session_id() {
		$value = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		return preg_match( '/^[a-f0-9-]{36}$/', $value ) ? $value : '';
	}

	/** Recuerda qué pedido usó la sesión. */
	public static function remember( $order ) {
		if ( WC()->session ) {
			WC()->session->set( 'csfw_order', $order instanceof \WC_Order ? $order->get_id() : (int) $order );
		}
	}

	/** La sesión ya se usó en un pedido pagado, aunque el cliente no viera la página de gracias. */
	private static function is_used() {
		$id    = WC()->session ? (int) WC()->session->get( 'csfw_order' ) : 0;
		$order = $id ? wc_get_order( $id ) : null;
		if ( ! $order || $order->needs_payment() || $order->has_status( 'checkout-draft' ) ) {
			return false;
		}
		WC()->session->set( 'csfw_order', null );
		return true;
	}

	private static function is_active() {
		/**
		 * Permite esperar el consentimiento de cookies.
		 *
		 * @param bool $load Si se cargan los scripts.
		 */
		return Options::is_ready() && '' !== Options::app_id() && apply_filters( 'csfw_load_fingerprint', true );
	}

	public static function enqueue() {
		if ( ! self::is_active() ) {
			return;
		}
		wp_enqueue_script( 'csfw-fingerprint', plugins_url( 'assets/fingerprint.js', CSFW_FILE ), array(), CSFW_VERSION, true );
		wp_add_inline_script(
			'csfw-fingerprint',
			'window.csfwConfig=' . wp_json_encode(
				array(
					'appId'  => Options::app_id(),
					'cookie' => self::COOKIE,
					'fresh'  => ! is_order_received_page() && self::is_used(),
					'rotate' => is_order_received_page(),
				)
			) . ';',
			'before'
		);
	}

	/** Identifica la página según la tabla List of Page Types. */
	public static function page_meta() {
		if ( ! self::is_active() ) {
			return;
		}
		$page    = '';
		$details = '';
		if ( is_order_received_page() ) {
			$page = 'purchaseconfirmation';
		} elseif ( is_checkout() ) {
			$page = 'checkout';
		} elseif ( is_cart() ) {
			$page = 'cart';
		} elseif ( is_product() ) {
			$page    = 'product';
			$product = wc_get_product( get_queried_object_id() );
			if ( $product ) {
				$details = 'name=' . str_replace( ',', ' ', $product->get_name() ) . ', sku=' . $product->get_sku();
			}
		} elseif ( is_product_category() ) {
			$page = 'category';
		} elseif ( is_search() ) {
			$page = 'search';
		} elseif ( is_wc_endpoint_url( 'lost-password' ) ) {
			$page = 'password-reset';
		} elseif ( is_account_page() ) {
			$page = is_user_logged_in() ? 'edit-account' : 'create-account';
		} elseif ( is_front_page() ) {
			$page = 'home';
		}
		if ( '' !== $page ) {
			printf( '<meta name="cs:page" content="%s">' . "\n", esc_attr( $page ) );
		}
		if ( '' !== $details ) {
			printf( '<meta name="cs:description" content="%s">' . "\n", esc_attr( $details ) );
		}
	}
}
