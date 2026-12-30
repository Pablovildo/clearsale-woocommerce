<?php
/**
 * Pantalla de ajustes: WooCommerce > Ajustes > Integración > ClearSale.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

class Settings extends \WC_Integration {

	const SECRETS = array( 'api_key', 'client_secret' );

	public function __construct() {
		$this->id                 = 'csfw';
		$this->method_title       = 'ClearSale';
		$this->method_description = __( 'Análisis de fraude de pedidos con ClearSale.', 'clearsale-woocommerce' )
			. '<br>' . sprintf(
				/* translators: %s: URL del webhook. */
				__( 'URL del webhook para entregar a ClearSale: %s', 'clearsale-woocommerce' ),
				'<code>' . esc_html( Webhook::url() ) . '</code>'
			);

		$this->init_settings();
		// Los campos necesitan las pasarelas, que solo hacen falta en el panel.
		if ( is_admin() ) {
			add_action( 'woocommerce_update_options_integration_csfw', array( $this, 'save' ) );
		}
	}

	public function get_form_fields() {
		if ( ! $this->form_fields ) {
			$this->init_form_fields();
		}
		return parent::get_form_fields();
	}

	public function init_form_fields() {
		$gateways = array();
		foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
			if ( in_array( $gateway->id, Options::EXCLUDED_METHODS, true ) ) {
				continue;
			}
			$gateways[ $gateway->id ] = wp_strip_all_tags( $gateway->get_method_title() ) . ' (' . $gateway->id . ')';
		}
		$statuses = array();
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$statuses[ substr( $slug, 3 ) ] = $label;
		}

		$this->form_fields = array(
			'enabled'           => array(
				'title'   => __( 'Activar', 'clearsale-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enviar pedidos a ClearSale', 'clearsale-woocommerce' ),
				'default' => 'no',
			),
			'environment'       => array(
				'title'   => __( 'Ambiente', 'clearsale-woocommerce' ),
				'type'    => 'select',
				'default' => 'sandbox',
				'options' => array(
					'sandbox'    => __( 'Pruebas (sandbox)', 'clearsale-woocommerce' ),
					'production' => __( 'Producción', 'clearsale-woocommerce' ),
				),
			),
			'api_key'           => array(
				'title' => 'ApiKey',
				'type'  => 'csfw_secret',
			),
			'client_id'         => array(
				'title' => 'ClientID',
				'type'  => 'text',
			),
			'client_secret'     => array(
				'title' => 'ClientSecret',
				'type'  => 'csfw_secret',
			),
			'app_id'            => array(
				'title'       => __( 'APP_ID del fingerprint', 'clearsale-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Es visible en la tienda. Si queda vacío se usan los primeros 10 caracteres del ClientID.', 'clearsale-woocommerce' ),
			),
			'location'          => array(
				'title'       => __( 'Región de análisis', 'clearsale-woocommerce' ),
				'type'        => 'select',
				'default'     => 'USA',
				'options'     => array(
					'USA' => 'USA',
					'BRA' => 'BRA',
				),
				'description' => __( 'La que ClearSale asignó a tu cuenta.', 'clearsale-woocommerce' ),
			),
			'methods'           => array(
				'title'       => __( 'Medios de pago a analizar', 'clearsale-woocommerce' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'default'     => array_merge( array( 'pwfw', Gateways\Payway::ID, Gateways\Fiserv::ID ), Gateways\Mobbex::IDS ),
				'options'     => $gateways,
				'description' => __( 'Getnet Argentina no aparece porque no entrega los datos de tarjeta que ClearSale necesita.', 'clearsale-woocommerce' ),
			),
			'card_methods'      => array(
				'title'       => __( 'Medios que cobran con tarjeta', 'clearsale-woocommerce' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'default'     => array(),
				'options'     => $gateways,
				'description' => __( 'Se informan a ClearSale como tarjeta de crédito aunque la pasarela no guarde sus datos.', 'clearsale-woocommerce' ),
			),
			'send_statuses'     => array(
				'title'       => __( 'Estados que inician el análisis', 'clearsale-woocommerce' ),
				'type'        => 'multiselect',
				'class'       => 'wc-enhanced-select',
				'default'     => array( 'processing', 'completed' ),
				'options'     => $statuses,
				'description' => __( 'Agrega "En espera" si tu pasarela autoriza primero y cobra después: el pedido se analiza antes del cobro.', 'clearsale-woocommerce' ),
			),
			'passive'           => array(
				'title'       => __( 'Modo pasivo', 'clearsale-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Registrar la decisión sin cambiar el estado del pedido', 'clearsale-woocommerce' ),
				'default'     => 'yes',
				'description' => __( 'Recomendado para empezar.', 'clearsale-woocommerce' ),
			),
			'status_analyzing'  => array(
				'title'   => __( 'Estado: en análisis', 'clearsale-woocommerce' ),
				'type'    => 'select',
				'default' => OrderStatuses::ANALYZING,
				'options' => $statuses,
			),
			'status_approved'   => array(
				'title'   => __( 'Estado: aprobado', 'clearsale-woocommerce' ),
				'type'    => 'select',
				'default' => '',
				'options' => array( '' => __( 'Volver al estado anterior al análisis', 'clearsale-woocommerce' ) ) + $statuses,
			),
			'status_rejected'   => array(
				'title'       => __( 'Estado: rechazado', 'clearsale-woocommerce' ),
				'type'        => 'select',
				'default'     => OrderStatuses::REJECTED,
				'options'     => $statuses,
				'description' => __( 'El plugin nunca reembolsa por su cuenta.', 'clearsale-woocommerce' ),
			),
			'document_meta_key' => array(
				'title'       => __( 'Campo del documento', 'clearsale-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Metadato del pedido con el documento del comprador, por ejemplo _billing_dni. Con Payway y Mobbex es opcional: se usa el DNI del titular. Fiserv no lo pide.', 'clearsale-woocommerce' ),
			),
			'reference_prefix'  => array(
				'title'       => __( 'Prefijo del pedido', 'clearsale-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Imprescindible si varias tiendas, o una tienda y su copia de pruebas, comparten la cuenta de ClearSale. Por ejemplo, AR-. No lo cambies con análisis en curso.', 'clearsale-woocommerce' ),
			),
		);
	}

	/** Campo secreto: nunca imprime el valor guardado. */
	public function generate_csfw_secret_html( $key, $data ) {
		$name     = $this->get_field_key( $key );
		$constant = Options::CONSTANTS[ $key ];
		$fixed    = defined( $constant );
		if ( $fixed ) {
			/* translators: %s: nombre de la constante. */
			$hint = sprintf( __( 'Definido en wp-config.php (%s).', 'clearsale-woocommerce' ), $constant );
		} elseif ( '' !== Options::get( $key ) ) {
			$hint = __( 'Guardado. Déjalo vacío para conservarlo.', 'clearsale-woocommerce' );
		} else {
			$hint = '';
		}
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $data['title'] ); ?></label></th>
			<td class="forminp">
				<input type="password" class="input-text regular-input" autocomplete="new-password" value=""
					id="<?php echo esc_attr( $name ); ?>" name="<?php echo esc_attr( $name ); ?>" <?php disabled( $fixed ); ?>>
				<p class="description"><?php echo esc_html( $hint ); ?></p>
			</td>
		</tr>
		<?php
		return ob_get_clean();
	}

	public function validate_csfw_secret_field( $key, $value ) {
		$value    = is_string( $value ) ? trim( sanitize_text_field( wp_unslash( $value ) ) ) : '';
		$previous = $this->settings[ $key ] ?? '';
		return '' !== $value ? $value : $previous;
	}

	/** Guarda y comprueba las credenciales. */
	public function save() {
		$this->process_admin_options();
		delete_transient( Client::TOKEN );

		if ( ! Options::is_ready() ) {
			return;
		}
		if ( ! Options::methods() ) {
			\WC_Admin_Settings::add_error( __( 'ClearSale: elige al menos un medio de pago a analizar.', 'clearsale-woocommerce' ) );
		}
		try {
			( new Client() )->token();
			\WC_Admin_Settings::add_message( __( 'ClearSale: conexión correcta.', 'clearsale-woocommerce' ) );
		} catch ( ApiException $e ) {
			\WC_Admin_Settings::add_error( 'ClearSale: ' . $e->getMessage() );
		}
	}
}
