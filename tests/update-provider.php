<?php

$GLOBALS['qvapay_test_filters'] = array();
$GLOBALS['qvapay_test_http_response'] = null;
$GLOBALS['qvapay_test_transients'] = array();
$GLOBALS['qvapay_test_http_calls'] = 0;
$GLOBALS['qvapay_test_http_url'] = '';
$GLOBALS['qvapay_test_http_args'] = array();
$GLOBALS['qvapay_test_errors'] = array();

class WP_Error {
	private $code;

	public function __construct( $code ) {
		$this->code = $code;
	}

	public function get_error_code() {
		return $this->code;
	}
}

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['qvapay_test_filters'][ $hook ] = array(
		'callback'      => $callback,
		'accepted_args' => $accepted_args,
	);
}

function plugin_basename( $file ) {
	return 'qvapay-woocommerce/' . basename( $file );
}

function get_transient( $key ) {
	return isset( $GLOBALS['qvapay_test_transients'][ $key ] )
		? $GLOBALS['qvapay_test_transients'][ $key ]
		: false;
}

function set_transient( $key, $value, $expiration ) {
	$GLOBALS['qvapay_test_transients'][ $key ] = $value;
}

function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['qvapay_test_http_calls']++;
	$GLOBALS['qvapay_test_http_url']  = $url;
	$GLOBALS['qvapay_test_http_args'] = $args;
	return $GLOBALS['qvapay_test_http_response'];
}

function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}

function wp_remote_retrieve_response_code( $response ) {
	return isset( $response['response']['code'] ) ? $response['response']['code'] : 0;
}

function wp_remote_retrieve_body( $response ) {
	return isset( $response['body'] ) ? $response['body'] : '';
}

function do_action( $hook, ...$args ) {
	if ( 'qvapay_wc_update_check_failed' === $hook ) {
		$GLOBALS['qvapay_test_errors'][] = $args[0];
	}
}

function sanitize_key( $key ) {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) );
}

function qvapay_test_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
}

function qvapay_test_release_response( $tag, $asset_url = null ) {
	$version    = preg_replace( '/^v/', '', $tag );
	$asset_name = 'qvapay-woocommerce-' . $version . '.zip';
	if ( null === $asset_url ) {
		$asset_url = 'https://github.com/Catalina-Dev/Qvapay/releases/download/' . $tag . '/' . $asset_name;
	}

	$release = array(
		'tag_name'   => $tag,
		'draft'      => false,
		'prerelease' => false,
		'html_url'   => 'https://github.com/Catalina-Dev/Qvapay/releases/tag/' . $tag,
		'assets'     => array(
			array(
				'name'                 => $asset_name,
				'state'                => 'uploaded',
				'size'                 => 1024,
				'browser_download_url' => $asset_url,
			),
		),
	);

	return array(
		'response' => array( 'code' => 200 ),
		'body'     => json_encode( $release ),
	);
}

define( 'ABSPATH', dirname( __DIR__ ) . '/' );
define( 'QVAPAY_WC_FILE', dirname( __DIR__ ) . '/qvapay-woocommerce.php' );
define( 'QVAPAY_WC_VERSION', '1.0.5' );
require dirname( __DIR__ ) . '/includes/class-qvapay-updater.php';

QVAPAY_WC_Updater::init();
qvapay_test_assert(
	isset( $GLOBALS['qvapay_test_filters']['update_plugins_github.com'] ),
	'Updater did not register the GitHub host filter.'
);
qvapay_test_assert(
	4 === $GLOBALS['qvapay_test_filters']['update_plugins_github.com']['accepted_args'],
	'Updater registered an unexpected filter argument count.'
);

$callback    = $GLOBALS['qvapay_test_filters']['update_plugins_github.com']['callback'];
$plugin_file = 'qvapay-woocommerce/qvapay-woocommerce.php';
$GLOBALS['qvapay_test_http_response'] = qvapay_test_release_response( 'v1.0.6' );
$update = call_user_func(
	$callback,
	false,
	array( 'Version' => '1.0.5' ),
	$plugin_file,
	array()
);
qvapay_test_assert( is_array( $update ), 'A newer stable GitHub release was not offered.' );
qvapay_test_assert( '1.0.6' === $update['version'], 'Updater returned an unexpected release version.' );
qvapay_test_assert(
	'https://github.com/Catalina-Dev/Qvapay/releases/download/v1.0.6/qvapay-woocommerce-1.0.6.zip' === $update['package'],
	'Updater returned an unexpected package URL.'
);
qvapay_test_assert(
	'https://api.github.com/repos/Catalina-Dev/Qvapay/releases/latest' === $GLOBALS['qvapay_test_http_url'],
	'Updater queried an unexpected GitHub API endpoint.'
);
qvapay_test_assert(
	0 === $GLOBALS['qvapay_test_http_args']['redirection'] &&
	262144 === $GLOBALS['qvapay_test_http_args']['limit_response_size'],
	'Updater did not constrain redirects and response size.'
);
qvapay_test_assert( false === $update['autoupdate'], 'Updater must leave installation manual.' );

$update = call_user_func(
	$callback,
	false,
	array( 'Version' => '1.0.6' ),
	$plugin_file,
	array()
);
qvapay_test_assert( false === $update, 'An already-current plugin should not be offered as an update.' );
qvapay_test_assert( 1 === $GLOBALS['qvapay_test_http_calls'], 'Release metadata was not cached between checks.' );

$sentinel = array( 'keep' => 'existing update' );
qvapay_test_assert(
	$sentinel === call_user_func( $callback, $sentinel, array(), 'another-plugin/main.php', array() ),
	'Updater changed the response for an unrelated plugin.'
);

$GLOBALS['qvapay_test_transients'] = array();
$GLOBALS['qvapay_test_http_response'] = qvapay_test_release_response(
	'v1.0.7',
	'https://attacker.example/download.zip'
);
$invalid_update = call_user_func(
	$callback,
	false,
	array( 'Version' => '1.0.5' ),
	$plugin_file,
	array()
);
qvapay_test_assert( false === $invalid_update, 'Updater accepted a package URL outside the approved GitHub repository.' );
qvapay_test_assert(
	! empty( $GLOBALS['qvapay_test_errors'] ),
	'Invalid release metadata was not reported through the updater error action.'
);

echo "Updater tests passed.\n";
