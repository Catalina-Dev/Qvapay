<?php
/**
 * Plugin Name: QvaPay Gateway para WooCommerce
 * Plugin URI: https://www.qvapay.com/docs/integrations/woocommerce
 * Description: Acepta pagos de QvaPay en WooCommerce con confirmación segura por webhook.
 * Version: 1.0.10
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 * Update URI: https://github.com/Catalina-Dev/Qvapay
 * Author: Catalina Dev
 * Text Domain: qvapay-woocommerce
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

define( 'QVAPAY_WC_VERSION', '1.0.10' );
define( 'QVAPAY_WC_FILE', __FILE__ );
define( 'QVAPAY_WC_PATH', plugin_dir_path( __FILE__ ) );
define( 'QVAPAY_WC_URL', plugin_dir_url( __FILE__ ) );

require_once QVAPAY_WC_PATH . 'includes/class-qvapay-updater.php';
QVAPAY_WC_Updater::init();

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', QVAPAY_WC_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		load_plugin_textdomain( 'qvapay-woocommerce', false, dirname( plugin_basename( QVAPAY_WC_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>' .
							esc_html__( 'QvaPay Gateway necesita WooCommerce activo para procesar pagos.', 'qvapay-woocommerce' ) .
							'</p></div>';
					}
				}
			);
			return;
		}

		add_filter(
			'plugin_action_links_' . plugin_basename( QVAPAY_WC_FILE ),
			static function ( $links ) {
				$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=qvapay' );
				$settings_link = '<a href="' . esc_url( $settings_url ) . '">' .
					esc_html__( 'Ajustes', 'qvapay-woocommerce' ) .
					'</a>';

				array_unshift( $links, $settings_link );
				return $links;
			}
		);

		require_once QVAPAY_WC_PATH . 'includes/class-qvapay-gateway.php';
		require_once QVAPAY_WC_PATH . 'includes/class-qvapay-webhook.php';

		add_filter(
			'woocommerce_payment_gateways',
			static function ( $gateways ) {
				$gateways[] = 'QVAPAY_WC_Gateway';
				return $gateways;
			}
		);

		QVAPAY_WC_Webhook::init();

		add_action(
			'woocommerce_blocks_loaded',
			static function () {
				if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
					return;
				}

				require_once QVAPAY_WC_PATH . 'includes/class-qvapay-blocks.php';

				add_action(
					'woocommerce_blocks_payment_method_type_registration',
					static function ( $registry ) {
						$registry->register( new QVAPAY_WC_Blocks() );
					}
				);
			}
		);

		add_action(
			'admin_enqueue_scripts',
			static function ( $hook_suffix ) {
				if ( 'woocommerce_page_wc-settings' !== $hook_suffix ) {
					return;
				}

				$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
				if ( 'qvapay' !== $section ) {
					return;
				}

				wp_enqueue_style( 'qvapay-wc-admin', QVAPAY_WC_URL . 'assets/css/admin.css', array(), QVAPAY_WC_VERSION );
				wp_enqueue_script( 'qvapay-wc-admin', QVAPAY_WC_URL . 'assets/js/admin.js', array(), QVAPAY_WC_VERSION, true );
			}
		);
	}
);
