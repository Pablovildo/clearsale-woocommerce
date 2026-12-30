<?php
/**
 * Pruebas contra un WordPress con WooCommerce reales. Solo se simulan las respuestas de ClearSale.
 *
 * Uso: WP_PATH=/ruta/al/wordpress php tests/integration.php
 * Usa un sitio de pruebas descartable: crea pedidos y cambia los ajustes del plugin.
 */

use CSFW\Analysis;
use CSFW\OrderMapper;
use CSFW\Phone;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}
error_reporting( E_ALL );
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require rtrim( getenv( 'WP_PATH' ), '/' ) . '/wp-load.php';

$failures = 0;
function check( $name, $actual, $expected = true ) {
	global $failures;
	$ok        = $actual === $expected;
	$failures += $ok ? 0 : 1;
	echo ( $ok ? '  ok    ' : '  FALLA ' ) . $name . ( $ok ? '' : ' => ' . wp_json_encode( $actual ) . ', se esperaba ' . wp_json_encode( $expected ) ) . "\n";
}

$mails = array();
add_filter(
	'pre_wp_mail',
	static function ( $null, $mail ) use ( &$mails ) {
		$mails[] = $mail['subject'];
		return true;
	},
	10,
	2
);

// API simulada: cada respuesta se toma de $replies; sin respuesta, NVO.
$requests = array();
$replies  = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$requests, &$replies ) {
		if ( false === strpos( $url, 'sandbox.clear.sale' ) ) {
			return $pre;
		}
		$path       = substr( $url, strpos( $url, '/api/' ) + 5 );
		$body       = json_decode( $args['body'], true );
		$requests[] = array( $path, $body );
		if ( 'auth/login' === $path ) {
			$reply = array( 200, array( 'Token' => array( 'Value' => 'TOKEN' . count( $requests ), 'ExpirationDate' => gmdate( 'c', time() + 86400 ) ) ) );
		} else {
			$reply = array_shift( $replies ) ?? 'NVO';
		}
		if ( $reply instanceof WP_Error ) {
			return $reply;
		}
		if ( is_string( $reply ) ) {
			$id    = $body['Orders'][0]['ID'] ?? $body['Orders'][0];
			$reply = array( 200, array( 'Orders' => array( array( 'ID' => $id, 'Status' => $reply, 'Score' => '12.5' ) ) ) );
		}
		return array( 'headers' => array(), 'body' => wp_json_encode( $reply[1] ), 'response' => array( 'code' => $reply[0], 'message' => '' ), 'cookies' => array(), 'filename' => null );
	},
	10,
	3
);

function settings( array $changes = array() ) {
	update_option(
		'woocommerce_csfw_settings',
		$changes + array(
			'enabled'          => 'yes',
			'environment'      => 'sandbox',
			'api_key'          => 'LLAVE-SECRETA',
			'client_id'        => 'CLIENTE1234567',
			'client_secret'    => 'SECRETO-CLIENTE',
			'location'         => 'USA',
			'methods'          => array( 'payway_gateway', 'spyr_firstdata_gateway', 'getnet_gateway' ),
			'card_methods'     => '',
			'send_statuses'    => array( 'processing', 'completed' ),
			'passive'          => 'no',
			'status_analyzing' => 'csfw-review',
			'status_approved'  => '',
			'status_rejected'  => 'csfw-rejected',
		)
	);
	delete_transient( 'csfw_token' );
}

/** Pedido como lo crea el checkout clásico con Payway. */
function checkout( $method = 'payway_gateway', $cookie = '0b6f1a52-8c1e-4d2a-9f00-1234567890ab', $pay = true ) {
	static $product;
	if ( ! $product ) {
		$product = new WC_Product_Simple();
		$product->set_name( 'Notebook' );
		$product->set_regular_price( '100' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 1000 );
		$product->save();
	}
	$_COOKIE['csfw_sid'] = $cookie;
	$_POST               = array(
		'payment_method'                => $method,
		'payway_gateway_cc_number'      => '4507990000004905',
		'payway_gateway_cc_cid'         => '123',
		'payway_gateway_cc_bin'         => '450799',
		'payway_gateway_cc_last_digits' => '4905',
		'payway_gateway_cc_holder_name' => 'ANA PAZ',
		'payway_gateway_cc_doc_number'  => '30.123.456',
		'payway_gateway_cc_exp_month'   => '8',
		'payway_gateway_cc_exp_year'    => '30',
	);
	$_POST += $GLOBALS['extra_post'] ?? array();
	$order  = new WC_Order();
	$order->set_created_via( 'checkout' );
	$order->add_product( $product, 3, array( 'subtotal' => 300, 'total' => 270 ) );
	$shipping = new WC_Order_Item_Shipping();
	$shipping->set_total( 10 );
	$order->add_item( $shipping );
	$order->set_address(
		array(
			'first_name' => 'Ana',
			'last_name'  => 'Paz',
			'email'      => 'ana@example.com',
			'phone'      => '+54 9 11 2345-6789',
			'address_1'  => 'Av. Siempreviva 742',
			'city'       => 'Buenos Aires',
			'state'      => 'C',
			'postcode'   => 'C1000',
			'country'    => 'AR',
		),
		'billing'
	);
	$order->set_currency( 'ARS' );
	$order->set_customer_ip_address( '190.1.2.3' );
	$order->set_payment_method( $method );
	$order->calculate_totals( false );
	do_action( 'woocommerce_checkout_create_order', $order, array() );
	$order->save();
	$_POST = array();
	if ( ! $pay ) {
		return $order->get_id();
	}

	// Igual que Payway: primero marca el pago y después guarda la respuesta.
	$order->payment_complete( '998877' );
	update_post_meta(
		$order->get_id(),
		'_payway_full_response',
		array( 'bin' => '450799', 'card_brand' => 'Visa', 'installments' => 13, 'status_details' => array( 'ticket' => '4588' ) )
	);
	update_post_meta( $order->get_id(), '_payway_promotion_applied', array( 'fee_period' => '3', 'fee_to_send' => '13' ) );
	return $order->get_id();
}
/** Confirmación de Fiserv: 'fdnotify' (entre servidores) o 'fdsuccess' (navegador). */
function fiserv( $id, $via, array $changes = array() ) {
	$_POST = $changes + array(
		'oid'              => (string) $id,
		'approval_code'    => 'Y:123456:0012345678:PPX:0012',
		'ipgTransactionId' => '84120276797',
		'ccbin'            => '542606',
		'cardnumber'       => '(MASTERCARD) ... 4979',
		'ccbrand'          => 'MASTERCARD',
		'expmonth'         => '12',
		'expyear'          => '2029',
		'bname'            => 'Ana Paz',
		'refnumber'        => '556677',
	);
	$pay = static function () use ( $id ) {
		( new WC_Order( $id ) )->payment_complete( '84120276797' );
	};
	remove_all_actions( 'woocommerce_api_' . $via );
	add_action( 'woocommerce_api_' . $via, $pay );
	do_action( 'woocommerce_api_' . $via );
	$_POST = array();
}
/** Datos de tarjeta del último envío. */
function sent_card( $requests ) {
	$all  = array_values( array_filter( $requests, static fn( $r ) => 'order/send' === $r[0] ) );
	$card = end( $all )[1]['Orders'][0]['Payments'][0];
	unset( $card['Date'], $card['Amount'] );
	ksort( $card );
	return $card;
}
function run( $hook, $id ) {
	$actions = as_get_scheduled_actions( array( 'hook' => $hook, 'status' => 'pending', 'group' => 'csfw', 'per_page' => -1 ) );
	foreach ( $actions as $action_id => $action ) {
		if ( $action->get_args()[0] === $id ) {
			ActionScheduler::runner()->process_action( $action_id );
			return true;
		}
	}
	return false;
}
function webhook( $body, $key = 'LLAVE-SECRETA' ) {
	$request = new WP_REST_Request( 'POST', '/csfw/v1/status' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'clearsale-apikey', $key );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request )->get_status();
}
function status( $id ) {
	return wc_get_order( $id )->get_status();
}
function meta( $id, $key ) {
	return wc_get_order( $id )->get_meta( $key );
}
function sends( $requests ) {
	return count( array_filter( $requests, static fn( $r ) => 'order/send' === $r[0] ) );
}

settings();
Analysis::init(); // Los hooks de estado dependen de los ajustes, que aquí se guardan después del arranque.
echo 'HPOS: ' . ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'sí' : 'no' ) . "\n";

echo "Datos enviados\n";
$id = checkout();
check( 'se encola al pagar', meta( $id, '_csfw_state' ), 'queued' );
check( 'no guarda el número de tarjeta ni el CVV', (bool) preg_match( '/4507990000004905|"123"/', wp_json_encode( wc_get_order( $id )->get_meta_data() ) ), false );
$mails = array();
check( 'hay tarea de envío', run( 'csfw_submit_order', $id ) );
$sent = array_values( array_filter( $requests, static fn( $r ) => 'order/send' === $r[0] ) )[0][1];
$data = $sent['Orders'][0];
check( 'region', $sent['AnalysisLocation'], 'USA' );
check( 'total de productos con cantidades y descuento', (float) $data['TotalItems'], 270.0 );
check( 'precio cobrado', (float) $data['Items'][0]['Price'], 90.0 );
check( 'total del pedido', (float) $data['TotalOrder'], 280.0 );
check( 'envío', (float) $data['TotalShipping'], 10.0 );
check( 'SessionID del navegador', $data['SessionID'], '0b6f1a52-8c1e-4d2a-9f00-1234567890ab' );
$pay = $data['Payments'][0];
unset( $pay['Date'], $pay['Amount'] );
ksort( $pay );
check( 'datos de la tarjeta', $pay, array( 'CardBin' => '450799', 'CardEndNumber' => '4905', 'CardExpirationDate' => '08/2030', 'CardHolderName' => 'ANA PAZ', 'CardType' => 3, 'Nsu' => '4588', 'QtyInstallments' => 3, 'Type' => 1 ) );
check( 'DNI', $data['BillingData']['LegalDocument'], '30123456' );
check( 'teléfono', $data['BillingData']['Phones'][0], array( 'Type' => 0, 'AreaCode' => '11', 'Number' => '23456789', 'CountryCode' => '54' ) );
check( 'no inventa género ni nacimiento', isset( $data['BillingData']['Gender'] ) || isset( $data['BillingData']['BirthDate'] ), false );
check( 'solo campos personalizados que ClearSale conoce', array_column( $data['CustomFields'], 'Name' ), array( 'GATEWAY', 'TRANSACTION_ID' ) );
check( 'gateway y transacción', array_column( $data['CustomFields'], 'Value', 'Name' )['TRANSACTION_ID'], '998877' );
check( 'borra titular y DNI después de enviar', meta( $id, '_csfw_payway_card' ), '' );

echo "Decisiones\n";
check( 'retiene mientras analiza', status( $id ), 'csfw-review' );
$replies = array( 'AMA' );
run( 'csfw_poll_order', $id );
check( 'sigue consultando', count( as_get_scheduled_actions( array( 'hook' => 'csfw_poll_order', 'status' => 'pending', 'args' => array( $id, 1 ) ) ) ), 1 );
check( 'webhook con clave incorrecta', webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ), 'otra' ), 401 );
check( 'webhook sin clave', webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ), '' ), 401 );
check( 'webhook con estado desconocido', webhook( array( 'ID' => (string) $id, 'Status' => 'ZZZ' ) ), 400 );
check( 'webhook de pedido inexistente', webhook( array( 'ID' => '99999999', 'Status' => 'APA' ) ), 404 );
check( 'webhook aprobado', webhook( array( 'ID' => (string) $id, 'Status' => 'APA', 'Score' => '5' ) ), 200 );
check( 'vuelve al estado anterior', status( $id ), 'processing' );
check( 'no reenvía al volver', array( meta( $id, '_csfw_state' ), sends( $requests ) ), array( 'done', 1 ) );
check( 'no repite correos al cliente', $mails, array() );
check( 'stock sin cambios extra', wc_get_product( array_values( wc_get_order( $id )->get_items() )[0]->get_product_id() )->get_stock_quantity(), 997 );

foreach ( array( 'RPM', 'RPA', 'RPP', 'SUS', 'FRD', 'CAN' ) as $code ) {
	$id      = checkout();
	$replies = array( $code );
	run( 'csfw_submit_order', $id );
	check( "$code rechaza", array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'csfw-rejected', 'done' ) );
}

$id = checkout();
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'completed' );
$replies = array( 'AMA', 'APA' );
run( 'csfw_poll_order', $id );
check( 'AMA no pisa un cambio manual', status( $id ), 'completed' );
run( 'csfw_poll_order', $id );
check( 'APA no pisa un cambio manual', array( status( $id ), meta( $id, '_csfw_status' ) ), array( 'completed', 'APA' ) );

echo "Fallas\n";
$id      = checkout();
$replies = array( new WP_Error( 'http', 'timeout' ), array( 500, array( 'Message' => 'x' ) ), 'APA' );
run( 'csfw_submit_order', $id );
check( 'retiene y reintenta sin respuesta', array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'csfw-review', 'queued' ) );
run( 'csfw_submit_order', $id );
run( 'csfw_submit_order', $id );
check( 'se recupera', array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'processing', 'done' ) );

$id      = checkout();
$replies = array( array( 400, array( 'Message' => 'The request is invalid.', 'ModelState' => array( 'e' => array( 'Order already exists' ) ) ) ) );
run( 'csfw_submit_order', $id );
check( 'duplicado: consulta en vez de fallar', meta( $id, '_csfw_state' ), 'sent' );

$id      = checkout();
$replies = array( array( 400, array( 'Message' => 'The request is invalid.' ) ) );
run( 'csfw_submit_order', $id );
check( 'dato inválido: queda retenido y avisa', array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'csfw-review', 'failed' ) );
check( 'conserva la tarjeta para reenviar', meta( $id, '_csfw_payway_card' )['last4'] ?? null, '4905' );
$replies = array( 'APA' );
do_action( 'woocommerce_order_action_csfw_refresh', wc_get_order( $id ) );
run( 'csfw_submit_order', $id );
check( 'reenvío manual', status( $id ), 'processing' );

$id      = checkout();
$replies = array( array( 403, array( 'Message' => 'expired' ) ), 'APA' );
run( 'csfw_submit_order', $id );
check( 'token vencido: pide otro', status( $id ), 'processing' );

$id = checkout();
wc_get_order( $id )->update_status( 'cancelled' );
check( 'cancelado: borra titular y DNI', meta( $id, '_csfw_payway_card' ), '' );
$before = sends( $requests );
run( 'csfw_submit_order', $id );
check( 'cancelado: no se envía', sends( $requests ), $before );

echo "Fiserv\n";
$fiserv = 'spyr_firstdata_gateway';
$sid    = '0b6f1a52-8c1e-4d2a-9f00-1234567890ab';
update_option( 'woocommerce_multiple_paymet_gateway', array( array( 'multipayment_id' => 1, 'multipayment_count' => '3' ), array( 'multipayment_id' => 2, 'multipayment_count' => '6' ) ) );
$extra_post = array( '_fullpaymet' => 'multiplepayment', '_multiplepayment' => '2', $fiserv . '-card-number' => '5426064000424979', $fiserv . '-card-cvc' => '987' );
$full       = array( 'CardBin' => '542606', 'CardEndNumber' => '4979', 'CardExpirationDate' => '12/2029', 'CardType' => 2, 'Nsu' => '556677', 'QtyInstallments' => 6, 'Type' => 1 );

$id = checkout( $fiserv, $sid, false );
fiserv( $id, 'fdnotify' );
check( 'no guarda el número de tarjeta ni el CVV', (bool) preg_match( '/5426064000424979|"987"/', wp_json_encode( wc_get_order( $id )->get_meta_data() ) ), false );
check( 'se encola al confirmar', meta( $id, '_csfw_state' ), 'queued' );
fiserv( $id, 'fdsuccess', array( 'ccbin' => '411111', 'bname' => 'OTRO' ) );
run( 'csfw_submit_order', $id );
check( 'datos de la tarjeta; el navegador no pisa la notificación', sent_card( $requests ), $full );
check( 'borra los datos después de enviar', meta( $id, '_csfw_fiserv_card' ), '' );
fiserv( $id, 'fdnotify' );
check( 'una confirmación tardía no los vuelve a guardar', array( meta( $id, '_csfw_fiserv_card' ), meta( $id, '_csfw_state' ) ), array( '', 'sent' ) );

$id = checkout( $fiserv, $sid, false );
fiserv( $id, 'fdsuccess', array( 'ccbin' => '411111' ) );
fiserv( $id, 'fdnotify', array( 'bname' => 'LUIS GOMEZ', 'number_of_installments' => '12', 'ccbrand' => 'MC' ) );
run( 'csfw_submit_order', $id );
check( 'la notificación corrige al navegador; titular y cuotas informados', sent_card( $requests ), array( 'CardBin' => '542606', 'CardEndNumber' => '4979', 'CardExpirationDate' => '12/2029', 'CardHolderName' => 'LUIS GOMEZ', 'CardType' => 2, 'Nsu' => '556677', 'QtyInstallments' => 12, 'Type' => 1 ) );

$extra_post = array( '_fullpaymet' => 'fullpayment' );
$id         = checkout( $fiserv, $sid, false );
fiserv( $id, 'fdsuccess' );
run( 'csfw_submit_order', $id );
check( 'solo navegador y un pago', sent_card( $requests ), array_merge( $full, array( 'QtyInstallments' => 1 ) ) );

$extra_post = array();
$id         = checkout( $fiserv, $sid, false );
fiserv( $id, 'fdnotify', array( 'ccbin' => '', 'cardnumber' => '', 'ccbrand' => 'N/A', 'expmonth' => '', 'expyear' => '' ) );
run( 'csfw_submit_order', $id );
check( 'medio local sin tarjeta', sent_card( $requests ), array( 'Type' => 14 ) );

$id = checkout( $fiserv, $sid, false );
fiserv( $id, 'fdnotify', array( 'oid' => '1' ) );
check( 'ignora datos de otro pedido', meta( $id, '_csfw_fiserv_card' ), '' );

$extra_post = array( '_fullpaymet' => 'fullpayment' );
$id         = checkout( $fiserv, $sid, false );
wc_get_order( $id )->update_status( 'failed' );
check( 'pago fallido: no se envía y se borran los datos', array( meta( $id, '_csfw_state' ), meta( $id, '_csfw_fiserv_card' ) ), array( '', '' ) );
$extra_post = array();
delete_option( 'woocommerce_multiple_paymet_gateway' );

echo "Getnet\n";
/** Notificación de Getnet: su plugin consulta el pago antes de confirmarlo. */
function getnet( $id, array $reply, $url = 'https://api.globalgetnet.com.ar/api/v2/orders/abc' ) {
	remove_all_actions( 'woocommerce_api_getnet' );
	add_action(
		'woocommerce_api_getnet',
		static function () use ( $id, $reply, $url ) {
			apply_filters( 'http_response', array( 'body' => wp_json_encode( $reply ), 'response' => array( 'code' => 200 ) ), array(), $url );
			( new WC_Order( $id ) )->payment_complete();
		}
	);
	do_action( 'woocommerce_api_getnet' );
}
$getnet   = 'getnet_gateway';
$denied   = array( 'reference_number' => 'NO', 'status' => 'DENIED' );
$approved = array( 'reference_number' => '62d6c4784212b', 'status' => 'APPROVED' );
$expected = array( 'Nsu' => '62d6c4784212b', 'Type' => 1 );

$id = checkout( $getnet, $sid, false );
getnet( $id, array( 'status' => 'SUCCESS', 'payment' => null, 'payments' => array( $approved, $denied ) ) );
check( 'se encola al confirmar', meta( $id, '_csfw_state' ), 'queued' );
run( 'csfw_submit_order', $id );
check( 'tarjeta y referencia del pago aprobado', sent_card( $requests ), $expected );
getnet( $id, array( 'status' => 'SUCCESS', 'payment' => $approved ) );
check( 'borra la referencia; un aviso repetido no la guarda', meta( $id, '_csfw_getnet_payment' ), '' );

$id = checkout( $getnet, $sid, false );
getnet( $id, array( 'data' => array( 'attributes' => array( 'status' => 'SUCCESS', 'payment' => $approved ) ) ) );
run( 'csfw_submit_order', $id );
check( 'formato JSON:API', sent_card( $requests ), $expected );

$id = checkout( $getnet, $sid, false );
getnet( $id, array( 'payment' => $approved ), 'https://otro.example/api/v2/orders/abc' );
run( 'csfw_submit_order', $id );
check( 'sin respuesta de Getnet: solo tarjeta', sent_card( $requests ), array( 'Type' => 1 ) );

echo "Alcance\n";
check( 'otro medio de pago no se analiza', meta( checkout( 'bacs' ), '_csfw_state' ), '' );
$old = new WC_Order();
$old->set_payment_method( 'payway_gateway' );
$old->save();
$old->update_status( 'processing' );
check( 'pedido sin checkout no se analiza', meta( $old->get_id(), '_csfw_state' ), '' );
$id = checkout( 'payway_gateway', '<script>' );
check( 'cookie inválida: UUID propio y aviso', array( (bool) wp_is_uuid( meta( $id, '_csfw_session_id' ) ), meta( $id, '_csfw_without_fingerprint' ) ), array( true, 'yes' ) );

settings( array( 'passive' => 'yes', 'reference_prefix' => 'AR-' ) );
$id      = checkout();
$replies = array( 'RPA' );
run( 'csfw_submit_order', $id );
check( 'modo pasivo no cambia el estado', array( status( $id ), meta( $id, '_csfw_status' ) ), array( 'processing', 'RPA' ) );
check( 'prefijo', OrderMapper::find( 'AR-' . $id )->get_id(), $id );
check( 'prefijo en otra capitalización', OrderMapper::find( 'ar-' . $id )->get_id(), $id );
check( 'sin prefijo no encuentra', OrderMapper::find( (string) $id ), null );

settings( array( 'enabled' => 'no', 'api_key' => '' ) );
check( 'sin configurar, el webhook rechaza una clave vacía', webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ), '' ), 401 );
settings();

echo "Teléfonos argentinos\n";
$phones = array(
	'011 15 2345-6789'   => array( '11', '23456789' ),
	'1123456789'         => array( '11', '23456789' ),
	'5491123456789'      => array( '11', '23456789' ),
	'0351 15 234-5678'   => array( '351', '2345678' ),
	'+54 9 351 234 5678' => array( '351', '2345678' ),
	'0294 15 441-2345'   => array( '294', '4412345' ),
	'02954 15 412345'    => array( '', '2954412345' ),
	'+598 99 123 456'    => array( '', '59899123456' ),
);
foreach ( $phones as $input => $expected ) {
	$phone = Phone::parse( $input, 'AR' )[0];
	check( $input, array( $phone['AreaCode'], $phone['Number'] ), $expected );
}

echo $failures ? "\n$failures fallas\n" : "\nTodo correcto\n";
exit( $failures ? 1 : 0 );
