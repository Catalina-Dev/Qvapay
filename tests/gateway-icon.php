<?php

define( 'ABSPATH', __DIR__ . '/' );
define( 'QVAPAY_WC_URL', 'https://store.example/wp-content/plugins/qvapay-woocommerce/' );

function esc_url( $url ) {
	return $url;
}

function esc_attr__( $text, $domain ) {
	return $text;
}

class WC_Payment_Gateway {
	public $icon;

	public function get_option( $key, $default = '' ) {
		return 'yes';
	}
}

require dirname( __DIR__ ) . '/includes/class-qvapay-gateway.php';

$gateway = ( new ReflectionClass( 'QVAPAY_WC_Gateway' ) )->newInstanceWithoutConstructor();
$gateway->icon = QVAPAY_WC_URL . 'assets/images/qvapay-logo.png';
$icon          = $gateway->get_icon();

if ( false === strpos( $icon, 'width="22"' ) || false === strpos( $icon, 'height="22"' ) ) {
	fwrite( STDERR, "Checkout logo should be constrained to 22 by 22 pixels.\n" );
	exit( 1 );
}

echo "Gateway icon tests passed.\n";
