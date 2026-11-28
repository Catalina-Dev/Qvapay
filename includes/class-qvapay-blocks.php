<?php

defined( 'ABSPATH' ) || exit;

class QVAPAY_WC_Blocks extends \Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType {
	protected $name = 'qvapay';

	public function initialize() {
		$this->settings = get_option( 'woocommerce_qvapay_settings', array() );
		if ( ! is_array( $this->settings ) ) {
			$this->settings = array();
		}
	}

	public function is_active() {
		return isset( $this->settings['enabled'] ) &&
			'yes' === $this->settings['enabled'] &&
			! empty( $this->settings['app_id'] ) &&
			! empty( $this->settings['app_secret'] ) &&
			'USD' === get_woocommerce_currency() &&
			QVAPAY_WC_Gateway::is_site_secure();
	}

	public function get_payment_method_script_handles() {
		$asset_path = QVAPAY_WC_PATH . 'assets/js/qvapay-blocks.asset.php';
		$asset      = file_exists( $asset_path ) ? require $asset_path : array(
			'dependencies' => array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			'version'      => QVAPAY_WC_VERSION,
		);

		wp_register_script(
			'qvapay-wc-blocks',
			QVAPAY_WC_URL . 'assets/js/qvapay-blocks.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		return array( 'qvapay-wc-blocks' );
	}

	public function get_payment_method_data() {
		return array(
			'title'       => isset( $this->settings['title'] ) ? $this->settings['title'] : __( 'Pagar con QvaPay', 'qvapay-woocommerce' ),
			'description' => isset( $this->settings['description'] ) ? $this->settings['description'] : __( 'Serás redirigido a QvaPay para completar el pago de forma segura.', 'qvapay-woocommerce' ),
			'icon'        => isset( $this->settings['show_logo'] ) && 'no' === $this->settings['show_logo'] ?
				'' :
				QVAPAY_WC_URL . 'assets/images/qvapay-logo.png',
			'supports'    => array( 'products' ),
		);
	}
}
