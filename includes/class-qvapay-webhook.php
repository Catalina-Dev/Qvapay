<?php

defined( 'ABSPATH' ) || exit;

class QVAPAY_WC_Webhook {
	const SIGNATURE_WINDOW = 300;
	const MAX_BODY_SIZE = 65536;
	const PROCESSING_LOCK_TIMEOUT = 300;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
		add_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'get_completed_order_status' ), 10, 3 );
	}

	public static function get_completed_order_status( $status, $order_id, $order ) {
		if ( $order instanceof WC_Order && 'qvapay' === $order->get_payment_method() ) {
			return 'processing';
		}

		return $status;
	}

	public static function register_route() {
		register_rest_route(
			'qvapay/v1',
			'/webhook',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function handle( WP_REST_Request $request ) {
		$settings   = get_option( 'woocommerce_qvapay_settings', array() );
		$settings   = is_array( $settings ) ? $settings : array();
		$app_secret = isset( $settings['app_secret'] ) && is_string( $settings['app_secret'] ) ? trim( $settings['app_secret'] ) : '';
		if ( '' === $app_secret ) {
			return new WP_Error( 'qvapay_not_configured', __( 'QvaPay no está configurado.', 'qvapay-woocommerce' ), array( 'status' => 503 ) );
		}

		$raw_body  = $request->get_body();
		$signature = trim( (string) $request->get_header( 'x-qvapay-signature' ) );
		$timestamp = trim( (string) $request->get_header( 'x-qvapay-timestamp' ) );
		if ( strlen( $raw_body ) > self::MAX_BODY_SIZE ) {
			return new WP_Error( 'qvapay_payload_too_large', __( 'La notificación supera el tamaño permitido.', 'qvapay-woocommerce' ), array( 'status' => 413 ) );
		}

		if ( '' === $signature || '' === $timestamp || ! ctype_digit( $timestamp ) ) {
			return new WP_Error( 'qvapay_missing_signature', __( 'Faltan las cabeceras de firma requeridas.', 'qvapay-woocommerce' ), array( 'status' => 401 ) );
		}

		$timestamp_value = (int) $timestamp;
		if ( abs( time() - $timestamp_value ) > self::SIGNATURE_WINDOW ) {
			return new WP_Error( 'qvapay_expired_signature', __( 'La notificación está fuera de la ventana de tiempo permitida.', 'qvapay-woocommerce' ), array( 'status' => 401 ) );
		}

		$provided_signature = preg_replace( '/^sha256=/i', '', $signature );
		$expected_signature = hash_hmac( 'sha256', $raw_body, $app_secret );
		if ( ! preg_match( '/^[a-f0-9]{64}$/i', $provided_signature ) || ! hash_equals( strtolower( $expected_signature ), strtolower( $provided_signature ) ) ) {
			return new WP_Error( 'qvapay_invalid_signature', __( 'La firma de la notificación no es válida.', 'qvapay-woocommerce' ), array( 'status' => 401 ) );
		}

		$payload = json_decode( $raw_body, true );
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'qvapay_invalid_payload', __( 'El cuerpo de la notificación no es JSON válido.', 'qvapay-woocommerce' ), array( 'status' => 400 ) );
		}

		$transaction_uuid = isset( $payload['transaction_uuid'] ) && is_string( $payload['transaction_uuid'] ) ?
			sanitize_text_field( $payload['transaction_uuid'] ) :
			'';
		$remote_id        = isset( $payload['remote_id'] ) && is_string( $payload['remote_id'] ) ?
			sanitize_text_field( $payload['remote_id'] ) :
			'';
		$status           = isset( $payload['status'] ) && is_string( $payload['status'] ) ? sanitize_key( $payload['status'] ) : '';
		if ( ! preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i', $transaction_uuid ) ||
			'' === $remote_id ||
			strlen( $remote_id ) > 255 ||
			'' === $status
		) {
			return new WP_Error( 'qvapay_missing_fields', __( 'Faltan datos requeridos en la notificación.', 'qvapay-woocommerce' ), array( 'status' => 400 ) );
		}

		$order_id = wc_get_order_id_by_order_key( $remote_id );
		$order    = $order_id ? wc_get_order( $order_id ) : false;
		if ( ! $order || 'qvapay' !== $order->get_payment_method() ) {
			return new WP_Error( 'qvapay_order_not_found', __( 'No se encontró un pedido de QvaPay asociado.', 'qvapay-woocommerce' ), array( 'status' => 404 ) );
		}

		$stored_remote_id = (string) $order->get_meta( '_qvapay_remote_id', true );
		if ( '' === $stored_remote_id ||
			! hash_equals( $order->get_order_key(), $remote_id ) ||
			! hash_equals( $stored_remote_id, $remote_id )
		) {
			return new WP_Error( 'qvapay_order_reference_mismatch', __( 'La referencia del pedido no coincide con la notificación.', 'qvapay-woocommerce' ), array( 'status' => 400 ) );
		}

		$stored_uuid = (string) $order->get_meta( '_qvapay_transaction_uuid', true );
		if ( '' === $stored_uuid || ! hash_equals( $stored_uuid, $transaction_uuid ) ) {
			return new WP_Error( 'qvapay_transaction_mismatch', __( 'La referencia de transacción no coincide con el pedido.', 'qvapay-woocommerce' ), array( 'status' => 400 ) );
		}

		if ( $order->is_paid() ) {
			return rest_ensure_response( array( 'success' => true, 'already_processed' => true ) );
		}

		if ( 'paid' !== $status ) {
			self::log( 'Notificación recibida para el pedido ' . $order->get_id() . ' con estado «' . $status . '».' );
			return rest_ensure_response( array( 'success' => true, 'processed' => false ) );
		}

		$lock_value = self::acquire_processing_lock( $order->get_id() );
		if ( false === $lock_value ) {
			return new WP_Error( 'qvapay_webhook_in_progress', __( 'La notificación ya se está procesando. Inténtalo de nuevo más tarde.', 'qvapay-woocommerce' ), array( 'status' => 503 ) );
		}

		try {
			$order = wc_get_order( $order_id );
			if ( ! $order || 'qvapay' !== $order->get_payment_method() ) {
				return new WP_Error( 'qvapay_order_not_found', __( 'No se encontró un pedido de QvaPay asociado.', 'qvapay-woocommerce' ), array( 'status' => 404 ) );
			}

			if ( $order->is_paid() ) {
				return rest_ensure_response( array( 'success' => true, 'already_processed' => true ) );
			}

			$invoice_amount = $order->get_meta( '_qvapay_invoice_amount', true );
			if ( '' !== $invoice_amount &&
				( 'USD' !== $order->get_currency() ||
					! is_numeric( $invoice_amount ) ||
					abs( (float) $invoice_amount - (float) $order->get_total() ) > 0.00001
				)
			) {
				$order->add_order_note( __( 'QvaPay notificó un pago, pero el total o la moneda del pedido ya no coincide con la factura. Revisa el pedido antes de cambiar su estado.', 'qvapay-woocommerce' ) );
				self::log( 'El importe o moneda del pedido ' . $order->get_id() . ' ya no coincide con la factura QvaPay.' );
				return new WP_Error( 'qvapay_order_total_mismatch', __( 'El importe o la moneda del pedido no coincide con la factura registrada.', 'qvapay-woocommerce' ), array( 'status' => 409 ) );
			}

			$order->payment_complete( $transaction_uuid );
			$order->add_order_note(
				sprintf(
					/* translators: %s: QvaPay transaction identifier */
					__( 'Pago confirmado por QvaPay. Referencia: %s', 'qvapay-woocommerce' ),
					$transaction_uuid
				)
			);
			self::log( 'Pago confirmado para el pedido ' . $order->get_id() . '.' );

			return rest_ensure_response( array( 'success' => true, 'processed' => true ) );
		} finally {
			self::release_processing_lock( $order_id, $lock_value );
		}
	}

	private static function acquire_processing_lock( $order_id ) {
		global $wpdb;

		$lock_key      = '_qvapay_webhook_lock_' . absint( $order_id );
		$existing_lock = get_option( $lock_key, false );
		if ( false !== $existing_lock ) {
			$lock_parts     = explode( ':', (string) $existing_lock, 2 );
			$lock_timestamp = isset( $lock_parts[0] ) && ctype_digit( $lock_parts[0] ) ? (int) $lock_parts[0] : 0;
			if ( time() - $lock_timestamp < self::PROCESSING_LOCK_TIMEOUT ) {
				return false;
			}

			$deleted = $wpdb->delete(
				$wpdb->options,
				array(
					'option_name'  => $lock_key,
					'option_value' => (string) $existing_lock,
				),
				array( '%s', '%s' )
			);
			if ( 1 !== $deleted ) {
				return false;
			}
			wp_cache_delete( $lock_key, 'options' );
		}

		$lock_value = time() . ':' . wp_generate_uuid4();
		return add_option( $lock_key, $lock_value, '', false ) ? $lock_value : false;
	}

	private static function release_processing_lock( $order_id, $lock_value ) {
		global $wpdb;

		$lock_key = '_qvapay_webhook_lock_' . absint( $order_id );
		$deleted  = $wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $lock_key,
				'option_value' => $lock_value,
			),
			array( '%s', '%s' )
		);

		if ( false === $deleted ) {
			self::log( 'No se pudo liberar el bloqueo del webhook para el pedido ' . absint( $order_id ) . '.' );
			return;
		}

		if ( $deleted > 0 ) {
			wp_cache_delete( $lock_key, 'options' );
		}
	}

	private static function log( $message ) {
		$settings = get_option( 'woocommerce_qvapay_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();
		if ( isset( $settings['debug'] ) && 'yes' === $settings['debug'] && function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->info( $message, array( 'source' => 'qvapay' ) );
		}
	}
}
