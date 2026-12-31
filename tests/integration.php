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
			'methods'          => array( 'payway_gateway', 'spyr_firstdata_gateway', 'getnet_gateway', 'mobbex', 'mobbex_transparent' ),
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

/** El cambio lo hace una persona desde el panel. */
function by_person( callable $change ) {
	$GLOBALS['current_screen'] = new class() {
		public function in_admin() {
			return true;
		}
	};
	wp_set_current_user( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) )[0] );
	$change();
	wp_set_current_user( 0 );
	unset( $GLOBALS['current_screen'] );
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
check( 'sigue consultando', count( as_get_scheduled_actions( array( 'hook' => 'csfw_poll_order', 'status' => 'pending', 'args' => array( $id ) ) ) ), 1 );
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
by_person( static fn() => wc_get_order( $id )->update_status( 'completed' ) );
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
$exists  = array( 400, array( 'Message' => 'The request is invalid.', 'ModelState' => array( 'e' => array( 'Order already exists' ) ) ) );
$replies = array( new WP_Error( 'http', 'timeout' ), $exists );
run( 'csfw_submit_order', $id );
run( 'csfw_submit_order', $id );
check( 'duplicado: consulta en vez de fallar', meta( $id, '_csfw_state' ), 'sent' );
$id      = checkout();
$replies = array( $exists );
run( 'csfw_submit_order', $id );
check( 'duplicado de otra tienda: no toma su decisión', array( meta( $id, '_csfw_state' ), meta( $id, '_csfw_status' ) ), array( 'failed', '' ) );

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

echo "Mobbex\n";
/** Lo que guarda el plugin de Mobbex antes de confirmar el pago. */
function mobbex( $id, array $payment, array $childs = array() ) {
	$order = wc_get_order( $id );
	$order->update_meta_data( 'mobbex_webhook', array( 'payment' => $payment, 'childs' => $childs, 'customer' => array( 'identification' => '20.111.222' ) ) );
	$order->save();
	$order->payment_complete( 'MBX1' );
	run( 'csfw_submit_order', $id );
}
function last_order( $requests ) {
	$all = array_values( array_filter( $requests, static fn( $r ) => 'order/send' === $r[0] ) );
	return end( $all )[1]['Orders'][0];
}
$source = array(
	'type'        => 'card',
	'reference'   => 'visa.santanderrio',
	'number'      => '46600000****4601',
	'cardholder'  => array( 'identification' => '12123123', 'name' => 'Bruce Wayne' ),
	'expiration'  => array( 'month' => '06', 'year' => '34' ),
	'installment' => array( 'count' => 3 ),
	'transaction' => array( 'retrievalReferenceNo' => '410723133668', 'ticketNo' => '9' ),
);
$full   = array( 'CardBin' => '466000', 'CardEndNumber' => '4601', 'CardExpirationDate' => '06/2034', 'CardHolderName' => 'Bruce Wayne', 'CardType' => 3, 'Nsu' => '410723133668', 'QtyInstallments' => 3, 'Type' => 1 );
foreach ( array( 'mobbex', 'mobbex_transparent' ) as $method ) {
	$id = checkout( $method, $sid, false );
	mobbex( $id, array( 'source' => $source ) );
	check( "tarjeta completa ($method)", sent_card( $requests ), $full );
	check( 'DNI del titular', last_order( $requests )['BillingData']['LegalDocument'], '12123123' );
}

$second = array( 'number' => '603522******0000', 'reference' => 'cabal', 'installment' => array( 'count' => 1 ), 'transaction' => array( 'ticketNo' => '77' ) ) + $source;
$id     = checkout( 'mobbex', $sid, false );
mobbex(
	$id,
	array( 'source' => array( 'type' => 'card', 'number' => '', 'reference' => 'multicard', 'cardholder' => array() ) ),
	array(
		array( 'payment' => array( 'total' => 200, 'status' => array( 'code' => '200' ), 'source' => $source ) ),
		array( 'payment' => array( 'total' => 80, 'status' => array( 'code' => '400' ), 'source' => $source ) ),
		array( 'payment' => array( 'total' => 80, 'status' => array( 'code' => '200' ), 'source' => $second ) ),
	)
);
$cards = array_map( static fn( $p ) => array( $p['Amount'], $p['CardBin'], $p['CardType'], $p['QtyInstallments'], $p['Nsu'] ), last_order( $requests )['Payments'] );
check( 'dos tarjetas, sin la rechazada', $cards, array( array( 200, '466000', 3, 3, '410723133668' ), array( 80, '603522', 4, 1, '77' ) ) );
check( 'varias tarjetas: DNI del comprador', last_order( $requests )['BillingData']['LegalDocument'], '20111222' );

$id = checkout( 'mobbex', $sid, false );
mobbex( $id, array( 'source' => array( 'type' => 'cash', 'reference' => 'arg.rapipago' ) ) );
check( 'efectivo sin tarjeta', sent_card( $requests ), array( 'Type' => 14 ) );

$order = wc_get_order( checkout( 'mobbex', $sid ) );
$order->update_meta_data( '_csfw_managed_status', 'csfw-review' );
$order->set_status( 'csfw-review' );
$order->save();
$_GET['mobbex_order_id'] = $order->get_id();
apply_filters( 'mobbex_order_webhook', array() );
check( 'aviso repetido: el pedido retenido cuenta como pagado', $order->is_paid() );
remove_all_filters( 'woocommerce_order_is_paid_statuses' );
unset( $_GET['mobbex_order_id'] );

echo "Pagos repetidos y cambios durante el análisis\n";
function pay( $id, $transaction ) {
	$order = wc_get_order( $id );
	$order->set_status( 'pending' );
	$order->save();
	wc_get_order( $id )->payment_complete( $transaction );
}
/** Ejecuta un cambio en el pedido mientras ClearSale responde. */
function during_request( callable $change ) {
	$hook = static function ( $pre, $args, $url ) use ( $change, &$hook ) {
		if ( false !== strpos( $url, '/order/' ) ) {
			remove_filter( 'pre_http_request', $hook, 5 );
			$change();
		}
		return $pre;
	};
	add_filter( 'pre_http_request', $hook, 5, 3 );
}

$id      = checkout();
$replies = array( 'RPA' );
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'failed' );
pay( $id, '998877' );
check( 'rechazado: el mismo pago no lo libera', status( $id ), 'csfw-rejected' );
wc_get_order( $id )->update_status( 'processing' );
check( 'rechazado: la pasarela no lo libera', status( $id ), 'csfw-rejected' );
by_person( static fn() => wc_get_order( $id )->update_status( 'processing' ) );
check( 'rechazado: una persona sí', status( $id ), 'processing' );
wc_get_order( $id )->update_status( 'completed' );
check( 'liberado: sigue su curso', status( $id ), 'completed' );

$id = checkout();
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'failed' );
$before = sends( $requests );
pay( $id, 'OTRA' );
check( 'otro pago se vuelve a encolar', meta( $id, '_csfw_state' ), 'queued' );
$replies = array( 'RPA' );
run( 'csfw_submit_order', $id );
check( 'se analiza como reanálisis y se rechaza', array( sends( $requests ) - $before, last_order( $requests )['Reanalysis'], status( $id ) ), array( 1, true, 'csfw-rejected' ) );

$id      = checkout();
$replies = array( new WP_Error( 'http', 'timeout' ) );
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'cancelled' );
run( 'csfw_submit_order', $id );
pay( $id, 'OTRA' );
$replies = array( 'NVO' );
run( 'csfw_submit_order', $id );
check( 'cancelado durante los reintentos y pagado: se retiene', status( $id ), 'csfw-review' );

$id = checkout();
run( 'csfw_submit_order', $id );
during_request( static fn() => wc_get_order( $id )->update_status( 'refunded' ) );
$replies = array( 'APA' );
run( 'csfw_poll_order', $id );
check( 'reembolso durante la consulta', status( $id ), 'refunded' );
$id = checkout();
during_request( static fn() => by_person( static fn() => wc_get_order( $id )->update_status( 'completed' ) ) );
$replies = array( 'RPA' );
Analysis::submit( $id );
check( 'completado a mano durante el envío', status( $id ), 'completed' );

settings( array( 'send_statuses' => array( 'on-hold', 'processing' ) ) );
$id = checkout( 'payway_gateway', $sid, false );
wc_get_order( $id )->update_status( 'on-hold' );
run( 'csfw_submit_order', $id );
wc_get_order( $id )->payment_complete( 'CAPTURA' );
$order = wc_get_order( $id );
check( 'cobro durante el análisis: se registra y sigue retenido', array( $order->get_status(), $order->get_transaction_id(), (bool) $order->get_date_paid() ), array( 'csfw-review', 'CAPTURA', true ) );
webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ) );
check( 'al aprobar queda pagado', status( $id ), 'processing' );
settings();

$id = checkout();
as_unschedule_all_actions( '', array(), 'csfw' );
do_action( 'csfw_daily' );
check( 'la tarea diaria retoma un envío perdido', run( 'csfw_submit_order', $id ) );
as_unschedule_all_actions( '', array(), 'csfw' );
do_action( 'csfw_daily' );
check( 'y una consulta perdida', run( 'csfw_poll_order', $id ) );

settings( array( 'passive' => 'yes' ) );
$replies = array( 'APA' );
run( 'csfw_poll_order', $id );
check( 'modo pasivo: libera lo que ya estaba retenido', status( $id ), 'processing' );
settings();
check( 'un aviso atrasado no reabre la decisión', array( webhook( array( 'ID' => (string) $id, 'Status' => 'AMA' ) ), meta( $id, '_csfw_status' ), meta( $id, '_csfw_state' ) ), array( 200, 'APA', 'done' ) );

$id    = checkout();
$order = wc_get_order( $id );
$order->update_status( 'completed' );
run( 'csfw_submit_order', $id );
$mails   = array();
$replies = array( 'APA' );
run( 'csfw_poll_order', $id );
check( 'completado: vuelve sin repetir el correo', array( status( $id ), $mails ), array( 'completed', array() ) );

$id      = checkout();
$replies = array( array( 400, array( 'Message' => 'ana@example.com no es válido' ) ) );
run( 'csfw_submit_order', $id );
check( 'las notas no repiten correos', false === strpos( wc_get_order_notes( array( 'order_id' => $id ) )[0]->content, 'ana@' ) );

$id = checkout();
wc_get_order( $id )->update_status( 'refunded' );
check( 'reembolsado: borra los datos de tarjeta', meta( $id, '_csfw_payway_card' ), '' );
$old   = checkout( 'payway_gateway', $sid, false );
$order = wc_get_order( $old );
$order->set_date_created( time() - 8 * DAY_IN_SECONDS );
$order->save();
$trashed = checkout( 'payway_gateway', $sid, false );
$order   = wc_get_order( $trashed );
$order->set_date_created( time() - 8 * DAY_IN_SECONDS );
$order->save();
$order->delete();
$recent = checkout( 'payway_gateway', $sid, false );
do_action( 'csfw_daily' );
check( 'también en la papelera', array( status( $trashed ), meta( $trashed, '_csfw_payway_card' ) ), array( 'trash', '' ) );
check( 'abandonado: borra los datos a los siete días', array( meta( $old, '_csfw_payway_card' ), is_array( meta( $recent, '_csfw_payway_card' ) ) ), array( '', true ) );

$order = wc_get_order( checkout() );
$order->set_address( array( 'first_name' => 'Luis', 'last_name' => 'Gómez', 'address_1' => 'Otra 1', 'city' => 'Salta', 'state' => 'A', 'postcode' => 'A4400', 'country' => 'AR' ), 'shipping' );
$data = OrderMapper::map( $order );
check( 'otra persona recibe: sin el DNI del comprador', array( $data['BillingData']['LegalDocument'], $data['ShippingData']['LegalDocument'] ?? null ), array( '30123456', null ) );
check( 'fecha de pago con zona horaria', (bool) preg_match( '/[+-]\d\d:\d\d$/', $data['Payments'][0]['Date'] ) );

// El envío del primer pago llegó, pero se perdió la respuesta. Después paga con otra tarjeta.
$id      = checkout();
$replies = array( new WP_Error( 'http', 'timeout' ) );
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'failed' );
pay( $id, 'OTRA' );
$before  = sends( $requests );
$replies = array( $exists, 'NVO' );
run( 'csfw_submit_order', $id );
$first = last_order( $requests );
run( 'csfw_submit_order', $id );
$last = last_order( $requests );
check( 'segunda tarjeta con el primer envío sin respuesta: va como reanálisis', array( $first['Reanalysis'], $last['Reanalysis'], sends( $requests ) - $before, meta( $id, '_csfw_state' ) ), array( false, true, 2, 'sent' ) );

$id      = checkout();
$replies = array( 'ERR', 'NVO' );
run( 'csfw_submit_order', $id );
$before = is_array( meta( $id, '_csfw_payway_card' ) );
Analysis::enqueue( wc_get_order( $id ) );
run( 'csfw_submit_order', $id );
check( 'error de ClearSale: el reenvío conserva los datos de la tarjeta', array( $before, last_order( $requests )['Payments'][0]['CardHolderName'] ?? '', meta( $id, '_csfw_payway_card' ) ), array( true, 'ANA PAZ', '' ) );

// Con los correos diferidos de WooCommerce, el correo sale en otro proceso.
$id = checkout();
wc_get_order( $id )->update_status( 'completed' );
run( 'csfw_submit_order', $id );
$queue  = array( 'WC_Emails', 'queue_transactional_email' );
$is_new = false === has_action( 'woocommerce_order_status_completed', $queue );
add_action( 'woocommerce_order_status_completed', $queue, 10, 10 );
$queued = null;
$look   = static function () use ( &$queued, $queue ) {
	$queued = has_action( 'woocommerce_order_status_completed', $queue );
};
add_action( 'woocommerce_order_status_completed', $look, 1 );
$replies = array( 'APA' );
run( 'csfw_poll_order', $id );
remove_action( 'woocommerce_order_status_completed', $look, 1 );
check( 'correos diferidos: tampoco se repite, y siguen activos', array( status( $id ), $queued, has_action( 'woocommerce_order_status_completed', $queue ) ), array( 'completed', false, 10 ) );
if ( $is_new ) {
	remove_action( 'woocommerce_order_status_completed', $queue, 10 );
}

echo "Retención y decisiones ajenas\n";
$id = checkout();
check( 'los avisos a otros sistemas salen después de retener', has_action( 'shutdown', array( Analysis::class, 'hold_new' ) ), 0 );
Analysis::hold_new();
check( 'se retiene al terminar la petición, sin esperar a la cola', array( status( $id ), meta( $id, '_csfw_state' ), wc_get_order( $id )->is_download_permitted() ), array( 'csfw-review', 'queued', false ) );
$replies = array( 'APA' );
run( 'csfw_submit_order', $id );
check( 'y vuelve al estado del pago', status( $id ), 'processing' );
$id = checkout();
wc_get_order( $id )->update_status( 'failed' );
Analysis::hold_new();
check( 'si el pago se cae en la misma petición, no se retiene', status( $id ), 'failed' );

$id      = checkout();
$replies = array( $exists );
run( 'csfw_submit_order', $id );
check( 'aviso sobre un pedido de otra tienda', array( webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ) ), status( $id ) ), array( 409, 'csfw-review' ) );
$id      = checkout();
$replies = array( 'ERR' );
run( 'csfw_submit_order', $id );
check( 'tras un error de ClearSale, su aviso sí vale', array( webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ) ), status( $id ) ), array( 200, 'processing' ) );

$no_login = static fn( $pre, $args, $url ) => strpos( $url, 'auth/login' ) ? new WP_Error( 'http', 'timeout' ) : $pre;
delete_transient( 'csfw_token' );
add_filter( 'pre_http_request', $no_login, 99, 3 );
$id = checkout();
run( 'csfw_submit_order', $id );
remove_filter( 'pre_http_request', $no_login, 99 );
$replies = array( $exists );
run( 'csfw_submit_order', $id );
check( 'sin login no hubo envío: el duplicado es de otra tienda', meta( $id, '_csfw_state' ), 'failed' );
$id      = checkout();
$replies = array( array( 429, array( 'Message' => 'x' ) ), $exists );
run( 'csfw_submit_order', $id );
run( 'csfw_submit_order', $id );
check( 'envío no aceptado: el duplicado es de otra tienda', meta( $id, '_csfw_state' ), 'failed' );

$id = checkout();
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'on-hold' );
wc_get_order( $id )->update_status( 'processing' );
check( 'la pasarela lo saca pasando por otro estado: vuelve a la retención', status( $id ), 'csfw-review' );
by_person( static fn() => wc_get_order( $id )->update_status( 'processing' ) );
wc_get_order( $id )->update_status( 'completed' );
check( 'liberado por una persona: sigue su curso', status( $id ), 'completed' );

$id      = checkout();
$replies = array( 'APA' );
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'completed' );
check( 'aprobado: completar no lo vuelve a analizar', array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'completed', 'done' ) );
wc_get_order( $id )->update_status( 'failed' );
wc_get_order( $id )->update_status( 'on-hold' );
wc_get_order( $id )->payment_complete( 'OTRA' );
Analysis::hold_new();
check( 'otro pago después de uno aprobado se analiza', array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'csfw-review', 'queued' ) );

$id = checkout( 'payway_gateway', $sid, false );
wc_get_order( $id )->payment_complete();
$replies = array( 'APA' );
run( 'csfw_submit_order', $id );
by_person( static fn() => wc_get_order( $id )->update_status( 'pending' ) );
wc_get_order( $id )->payment_complete();
check( 'segundo pago sin número de transacción se analiza', meta( $id, '_csfw_state' ), 'queued' );

settings( array( 'send_statuses' => array( 'on-hold', 'processing' ) ) );
$confirm = static fn( $id ) => wc_get_order( $id )->payment_complete( 'COBRO' );
add_action( 'csfw_test_confirm', $confirm );
$id = checkout( 'payway_gateway', $sid, false );
wc_get_order( $id )->update_status( 'on-hold' );
run( 'csfw_submit_order', $id );
$action = as_schedule_single_action( time(), 'csfw_test_confirm', array( $id ), 'csfw-test' );
by_person( static fn() => ActionScheduler::runner()->process_action( $action ) );
check( 'una tarea que corre con la sesión de un administrador no libera', status( $id ), 'csfw-review' );
settings( array( 'send_statuses' => array( 'on-hold', 'processing' ), 'status_approved' => 'processing' ) );
$id = checkout( 'payway_gateway', $sid, false );
wc_get_order( $id )->update_status( 'on-hold' );
$replies = array( 'RPA' );
run( 'csfw_submit_order', $id );
webhook( array( 'ID' => (string) $id, 'Status' => 'APM' ) );
check( 'aprobado después de un rechazo: no se da por pagado', status( $id ), 'on-hold' );
webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ) );
check( 'ni con una segunda aprobación', status( $id ), 'on-hold' );
settings();

$id      = checkout( $fiserv, $sid, false );
$replies = array( 'RPA' );
fiserv( $id, 'fdnotify' );
run( 'csfw_submit_order', $id );
wc_get_order( $id )->update_status( 'failed' );
wc_get_order( $id )->payment_complete( 'OTRA' );
check( 'Fiserv: otra transacción no levanta un rechazo', array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'csfw-rejected', 'done' ) );

$id = checkout();
run( 'csfw_submit_order', $id );
$first  = wc_get_order( $id );
wp_cache_flush_runtime();
$second = wc_get_order( $id );
$count  = 0;
$hits   = static function () use ( &$count ) {
	++$count;
};
add_action( 'woocommerce_order_status_processing', $hits );
Analysis::apply( $first, 'APA', '1' );
Analysis::apply( $second, 'APA', '1' );
remove_action( 'woocommerce_order_status_processing', $hits );
check( 'la misma decisión en dos procesos se aplica una vez', $count, 1 );

echo "Procesos cortados\n";
/** Ejecuta algo y lo corta en ese punto, como si el servidor terminara el proceso. */
function cut_at( $hook, callable $change ) {
	$cut = static function () {
		throw new Error( 'corte' );
	};
	add_action( $hook, $cut, 0 );
	try {
		$change();
	} catch ( Error $e ) {
		unset( $e );
	}
	remove_action( $hook, $cut, 0 );
}
$id = checkout( 'payway_gateway', $sid, false );
cut_at( 'woocommerce_order_status_changed', static fn() => wc_get_order( $id )->payment_complete( 'PAGO' ) );
check( 'corte al registrar el pago: hay una tarea', array( status( $id ), meta( $id, '_csfw_state' ), as_has_scheduled_action( 'csfw_submit_order', array( $id ) ) ), array( 'processing', '', true ) );
run( 'csfw_submit_order', $id );
Analysis::hold_new();
check( 'y esa tarea inicia el análisis', array( status( $id ), meta( $id, '_csfw_state' ) ), array( 'csfw-review', 'queued' ) );
$id = checkout( 'payway_gateway', $sid, false );
cut_at( 'woocommerce_order_status_changed', static fn() => wc_get_order( $id )->payment_complete( 'PAGO' ) );
wc_get_order( $id )->update_status( 'failed' );
$sent = sends( $requests );
run( 'csfw_submit_order', $id );
run( 'csfw_submit_order', $id );
check( 'si el pago falló después, esa tarea no lo envía', array( status( $id ), sends( $requests ) - $sent ), array( 'failed', 0 ) );

$id = checkout();
run( 'csfw_submit_order', $id );
$replies = array( 'APA' );
cut_at( 'woocommerce_before_order_object_save', static fn() => Analysis::apply( wc_get_order( $id ), 'APA', '1' ) );
$before = array( status( $id ), meta( $id, '_csfw_status' ), meta( $id, '_csfw_state' ) );
run( 'csfw_poll_order', $id );
check( 'corte al aplicar la decisión: la consulta la termina', array( $before, status( $id ), meta( $id, '_csfw_state' ) ), array( array( 'csfw-review', 'NVO', 'sent' ), 'processing', 'done' ) );

// El proceso se corta al guardar el estado, con el cambio ya anotado.
$between = static function ( $id, $code, callable $change ) {
	$cut = static function ( $query ) use ( $code ) {
		if ( false !== strpos( $query, $code ) && preg_match( '/^\s*(INSERT|UPDATE)/', $query ) ) {
			throw new Error( 'corte' );
		}
		return $query;
	};
	add_filter( 'query', $cut );
	try {
		$change();
	} catch ( Error $e ) {
		unset( $e );
	}
	remove_filter( 'query', $cut );
	wp_cache_flush();
};
$replies = array();
$id = checkout();
$between( $id, "'wc-csfw-review'", array( Analysis::class, 'hold_new' ) );
$before = array( status( $id ), meta( $id, '_csfw_managed_status' ), meta( $id, '_csfw_move' ) );
run( 'csfw_submit_order', $id );
check( 'corte al retener: el envío termina de retenerlo', array( $before[0], $before[2]['to'], status( $id ), meta( $id, '_csfw_move' ) ), array( 'processing', 'csfw-review', 'csfw-review', '' ) );
$between( $id, "'wc-csfw-rejected'", static fn() => Analysis::apply( wc_get_order( $id ), 'RPA', '90' ) );
$before = array( status( $id ), meta( $id, '_csfw_state' ) );
run( 'csfw_poll_order', $id );
check( 'corte al rechazar: la consulta lo termina', array( $before[0], status( $id ), meta( $id, '_csfw_state' ), meta( $id, '_csfw_move' ) ), array( 'csfw-review', 'csfw-rejected', 'done', '' ) );

$told   = array();
$listen = static function ( $order, $code ) use ( &$told ) {
	$told[] = $code;
};
add_action( 'csfw_status_received', $listen, 10, 2 );
$id = checkout();
Analysis::hold_new();
run( 'csfw_submit_order', $id );
$told = array();
$between( $id, "'wc-processing'", static fn() => Analysis::apply( wc_get_order( $id ), 'APA', '5' ) );
webhook( array( 'ID' => (string) $id, 'Status' => 'APA' ) );
run( 'csfw_poll_order', $id );
check( 'corte al aprobar y ClearSale repite: la pasarela recibe un solo aviso', array( $told, status( $id ) ), array( array( 'APA' ), 'processing' ) );
$told = array();
as_unschedule_all_actions( 'csfw_poll_order', array( $id ), 'csfw' );
$between( $id, "'wc-csfw-rejected'", static fn() => Analysis::apply( wc_get_order( $id ), 'FRD', '99' ) );
check( 'corte ante un fraude posterior: queda una tarea', array( status( $id ), as_has_scheduled_action( 'csfw_poll_order', array( $id ) ) ), array( 'processing', true ) );
as_unschedule_all_actions( 'csfw_poll_order', array( $id ), 'csfw' );
Analysis::recover();
check( 'y si se pierde, la revisión diaria la repone', as_has_scheduled_action( 'csfw_poll_order', array( $id ) ) );
run( 'csfw_poll_order', $id );
check( 'y el fraude se aplica y se avisa', array( status( $id ), $told ), array( 'csfw-rejected', array( 'FRD' ) ) );
$id = checkout();
$between( $id, "'wc-csfw-review'", array( Analysis::class, 'hold_new' ) );
by_person( static fn() => wc_get_order( $id )->update_status( 'completed' ) );
check( 'corte al retener y una persona lo completa: se respeta', array( status( $id ), meta( $id, '_csfw_move' ) ), array( 'completed', '' ) );
remove_action( 'csfw_status_received', $listen, 10 );
$mails = array();
$id    = checkout();
Analysis::hold_new();
run( 'csfw_submit_order', $id );
cut_at( 'woocommerce_order_status_processing', static fn() => Analysis::apply( wc_get_order( $id ), 'APA', '5' ) );
check( 'un error de otro plugin no apaga los correos siguientes', has_filter( 'woocommerce_email_enabled_customer_processing_order', '__return_false' ), false );

settings( array( 'send_statuses' => array( 'on-hold', 'processing' ) ) );
$id = checkout( 'payway_gateway', $sid, false );
$order = wc_get_order( $id );
$order->set_transaction_id( 'PAGO' );
$order->update_status( 'on-hold' );
$replies = array( 'APA' );
run( 'csfw_submit_order', $id );
$capture = static fn( $order ) => wc_get_order( $order->get_id() )->payment_complete( 'PAGO' );
check( 'autorización aprobada: vuelve a espera', status( $id ), 'on-hold' );
$capture( wc_get_order( $id ) );
$before = status( $id );
webhook( array( 'ID' => (string) $id, 'Status' => 'FRD' ) );
check( 'cobrada por la pasarela: un fraude posterior la retiene', array( $before, status( $id ) ), array( 'processing', 'csfw-rejected' ) );
webhook( array( 'ID' => (string) $id, 'Status' => 'APM' ) );
check( 'y si un analista la aprueba, vuelve a pagada', status( $id ), 'processing' );
settings();

echo "Datos del comprador\n";
$server = $_SERVER;
$ips    = array(
	'conexión directa: ignora las cabeceras del comprador' => array( '181.30.1.2', '200.45.10.20', '200.45.10.20', '181.30.1.2' ),
	'proxy interno: vale la última de la cadena'           => array( '10.0.0.4', '200.45.10.20, 181.30.1.2', '', '181.30.1.2' ),
	'Cloudflare'                                            => array( '172.70.1.1', '200.45.10.20, 181.30.1.2', '', '181.30.1.2' ),
	'Cloudflare y proxy interno, con IPv6'                  => array( '127.0.0.1', '2800:810:1::5, 2606:4700:10::1', '', '2800:810:1::5' ),
	'proxy interno que solo informa X-Real-IP'              => array( '127.0.0.1', '', '181.30.1.2', '181.30.1.2' ),
	'sin una IP pública: la de WooCommerce'                 => array( '127.0.0.1', '', '', '190.1.2.3' ),
);
foreach ( $ips as $name => $ip ) {
	list( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'] ) = $ip;
	check( $name, OrderMapper::map( wc_get_order( checkout() ) )['IP'], $ip[3] );
}
$_SERVER = $server;
$order   = wc_get_order( checkout() );
$order->set_billing_postcode( 'C1000ABC-LARGO' );
check( 'código postal largo: se recorta', OrderMapper::map( $order )['BillingData']['Address']['ZipCode'], 'C1000ABC-L' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) )[0] );
$shown = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/orders/' . $order->get_id() ) )->get_data();
wp_set_current_user( 0 );
$keys = array_map( static fn( $meta ) => $meta->key, $shown['meta_data'] );
check( 'la API de WooCommerce no muestra la tarjeta', array( in_array( '_csfw_payway_card', $keys, true ), in_array( '_csfw_state', $keys, true ), meta( $order->get_id(), '_csfw_payway_card' )['last4'] ), array( false, true, '4905' ) );
do_action( 'wp' );
check( 'fuera del panel, el estado no habla de fraude', array( wc_get_order_status_name( 'csfw-rejected' ), wc_get_order_status_name( 'csfw-review' ) ), array( 'No aprobado', 'En revisión' ) );

echo "Alcance\n";
check( 'otro medio de pago no se analiza', meta( checkout( 'bacs' ), '_csfw_state' ), '' );
$id = checkout( 'getnet_gateway' );
check( 'Getnet está excluido aunque figure en los ajustes', meta( $id, '_csfw_state' ), '' );
check( 'Getnet no se puede enviar a mano; los demás sí', array( isset( \CSFW\OrderAdmin::add_action( array(), wc_get_order( $id ) )['csfw_refresh'] ), isset( \CSFW\OrderAdmin::add_action( array(), wc_get_order( checkout() ) )['csfw_refresh'] ) ), array( false, true ) );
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
	'02983 15 412345'    => array( '', '2983412345' ),
	'2942 412345'        => array( '', '2942412345' ),
	'294 4412345'        => array( '294', '4412345' ),
	'264 4212345'        => array( '264', '4212345' ),
	'+598 99 123 456'    => array( '', '59899123456' ),
);
foreach ( $phones as $input => $expected ) {
	$phone = Phone::parse( $input, 'AR' )[0];
	check( $input, array( $phone['AreaCode'], $phone['Number'] ), $expected );
}

echo $failures ? "\n$failures fallas\n" : "\nTodo correcto\n";
exit( $failures ? 1 : 0 );
