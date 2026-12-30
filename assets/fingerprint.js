( function ( window, document ) {
	'use strict';

	var config = window.csfwConfig;
	if ( ! config ) {
		return;
	}

	function newId() {
		if ( window.crypto.randomUUID ) {
			return window.crypto.randomUUID();
		}
		// randomUUID no existe en sitios sin HTTPS.
		var b = window.crypto.getRandomValues( new Uint8Array( 16 ) );
		b[ 6 ] = ( b[ 6 ] & 0x0f ) | 0x40;
		b[ 8 ] = ( b[ 8 ] & 0x3f ) | 0x80;
		var hex = Array.prototype.map
			.call( b, function ( n ) {
				return ( '0' + n.toString( 16 ) ).slice( -2 );
			} )
			.join( '' );
		return hex.replace( /^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5' );
	}

	function setCookie( value, extra ) {
		document.cookie =
			config.cookie + '=' + value + '; path=/; SameSite=Lax' +
			( 'https:' === window.location.protocol ? '; Secure' : '' ) +
			( extra || '' );
	}

	// Encola las órdenes hasta que el script de ClearSale termina de cargar.
	function load( objectKey, name, url ) {
		window[ objectKey ] = name;
		window[ name ] = window[ name ] || function () {
			( window[ name ].q = window[ name ].q || [] ).push( arguments );
		};
		window[ name ].l = 1 * new Date();
		var script = document.createElement( 'script' );
		script.async = true;
		script.src = url;
		document.head.appendChild( script );
	}

	var match = document.cookie.match(
		new RegExp( '(?:^|; )' + config.cookie + '=([a-f0-9-]{36})(?:;|$)' )
	);
	var sessionId = match && ! config.fresh ? match[ 1 ] : newId();
	setCookie( sessionId );

	load( 'CsdpObject', 'csdp', 'https://device.clearsale.com.br/p/fp.js' );
	window.csdp( 'app', config.appId );
	window.csdp( 'sessionid', sessionId );

	load( 'CsdmObject', 'csdm', 'https://device.clearsale.com.br/m/cs.js' );
	window.csdm( 'app', config.appId );

	// Compra terminada: la próxima empieza con otro identificador.
	if ( config.rotate ) {
		setCookie( '', '; Max-Age=0' );
	}
} )( window, document );
