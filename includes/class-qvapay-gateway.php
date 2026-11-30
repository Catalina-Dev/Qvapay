<?php

defined( 'ABSPATH' ) || exit;

class QVAPAY_WC_Gateway extends WC_Payment_Gateway {
	const API_URL = 'https://api.qvapay.com/v2/create_invoice';
	const WEBHOOK_ROUTE = '/qvapay/v1/webhook';

	public function __construct() {
		$this->id                 = 'qvapay';
		$this->method_title       = __( 'QvaPay', 'qvapay-woocommerce' );
		$this->method_description = __( 'Acepta pagos seguros con QvaPay y confirma los pedidos automáticamente.', 'qvapay-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->icon               = QVAPAY_WC_URL . 'assets/images/qvapay-logo.png';

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled', 'no' );
		$this->title       = $this->get_option( 'title', __( 'Pagar con QvaPay', 'qvapay-woocommerce' ) );
		$this->description = $this->get_option( 'description', __( 'Serás redirigido a QvaPay para completar el pago de forma segura.', 'qvapay-woocommerce' ) );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_filter( 'woocommerce_settings_api_sanitized_fields_' . $this->id, array( $this, 'preserve_app_secret' ) );
	}

	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'Activar', 'qvapay-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Habilitar QvaPay como método de pago', 'qvapay-woocommerce' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'       => __( 'Título en el checkout', 'qvapay-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Nombre que verá el cliente al elegir el método de pago.', 'qvapay-woocommerce' ),
				'default'     => __( 'Pagar con QvaPay', 'qvapay-woocommerce' ),
				'desc_tip'    => true,
			),
			'description' => array(
				'title'       => __( 'Descripción', 'qvapay-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Texto breve que aparecerá debajo del método de pago.', 'qvapay-woocommerce' ),
				'default'     => __( 'Serás redirigido a QvaPay para completar el pago de forma segura.', 'qvapay-woocommerce' ),
				'desc_tip'    => true,
			),
			'show_logo'   => array(
				'title'       => __( 'Logo de QvaPay', 'qvapay-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Mostrar el logo oficial de QvaPay junto al método de pago en el checkout', 'qvapay-woocommerce' ),
				'description' => __( 'Desmarca esta opción si prefieres mostrar solo el nombre del método de pago. Se aplica al checkout clásico y a los bloques de WooCommerce.', 'qvapay-woocommerce' ),
				'default'     => 'yes',
				'desc_tip'    => false,
			),
			'credentials' => array(
				'title'       => __( 'Conexión con QvaPay', 'qvapay-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %s: QvaPay developer portal URL */
					__( 'Crea una aplicación en <a href="%s" target="_blank" rel="noopener noreferrer">QvaPay</a> y pega aquí sus credenciales. El secreto se usa para autenticar solicitudes y validar los webhooks.', 'qvapay-woocommerce' ),
					'https://www.qvapay.com/dev'
				),
			),
			'app_id'      => array(
				'title'       => __( 'App ID', 'qvapay-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Identificador UUID de tu aplicación QvaPay.', 'qvapay-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
				'css'         => 'min-width: 360px;',
			),
			'app_secret'  => array(
				'title'       => __( 'App Secret', 'qvapay-woocommerce' ),
				'type'        => 'password',
				'description' => __( 'Secreto privado de tu aplicación. Déjalo vacío para conservar el valor guardado o escribe uno nuevo para sustituirlo.', 'qvapay-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
				'css'         => 'min-width: 360px;',
			),
			'webhook_info' => array(
				'title'       => __( 'Confirmación automática', 'qvapay-woocommerce' ),
				'type'        => 'title',
				'description' => sprintf(
					/* translators: %s: webhook URL */
					__( 'Copia esta URL en el campo Callback URL de tu aplicación QvaPay: <code class="qvapay-wc-webhook-url">%s</code>. El sitio debe estar publicado con HTTPS.', 'qvapay-woocommerce' ),
					esc_html( self::get_webhook_url() )
				),
			),
			'debug'       => array(
				'title'       => __( 'Registro de eventos', 'qvapay-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Activar el registro de diagnóstico', 'qvapay-woocommerce' ),
				'description' => __( 'Los eventos se guardan en WooCommerce → Estado → Registros con el origen «qvapay». No se registran secretos.', 'qvapay-woocommerce' ),
				'default'     => 'no',
				'desc_tip'    => true,
			),
		);
	}

	public function admin_options() {
		echo '<div class="qvapay-wc-admin">';
		echo '<div class="qvapay-wc-admin__hero">';
		echo '<img src="' . esc_url( $this->icon ) . '" alt="" width="42" height="42" />';
		echo '<div><h2>' . esc_html__( 'QvaPay para WooCommerce', 'qvapay-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'Sigue esta guía para registrar tu aplicación en QvaPay y después conectar sus credenciales con WooCommerce.', 'qvapay-woocommerce' ) . '</p></div>';
		echo '</div>';
		echo '<div class="qvapay-wc-admin__steps">';
		echo '<span><b>1</b>' . esc_html__( 'Copia estos datos al formulario de QvaPay', 'qvapay-woocommerce' ) . '</span>';
		echo '<span><b>2</b>' . esc_html__( 'Crea la aplicación y guarda sus credenciales', 'qvapay-woocommerce' ) . '</span>';
		echo '<span><b>3</b>' . esc_html__( 'Pega el App ID y el secreto aquí', 'qvapay-woocommerce' ) . '</span>';
		echo '</div>';
		echo '</div>';

		$this->render_app_registration_guide();

		if ( 'USD' !== get_woocommerce_currency() ) {
			echo '<div class="notice notice-error inline"><p>' .
				esc_html__( 'QvaPay solo está disponible cuando la moneda de la tienda está configurada como USD.', 'qvapay-woocommerce' ) .
				'</p></div>';
		}

		if ( ! self::is_site_secure() ) {
			echo '<div class="notice notice-error inline"><p>' .
				esc_html__( 'QvaPay requiere HTTPS para procesar pagos y recibir confirmaciones.', 'qvapay-woocommerce' ) .
				'</p></div>';
		}

		if ( '' === trim( (string) $this->get_option( 'app_id' ) ) || '' === trim( (string) $this->get_option( 'app_secret' ) ) ) {
			echo '<div class="notice notice-warning inline"><p>' .
				esc_html__( 'Añade el App ID y el App Secret de tu aplicación QvaPay para activar este método de pago.', 'qvapay-woocommerce' ) .
				'</p></div>';
		}

		parent::admin_options();
	}

	private function render_app_registration_guide() {
		$shop_url = wc_get_page_permalink( 'shop' );
		if ( ! $shop_url ) {
			$shop_url = home_url( '/' );
		}

		$cart_url = wc_get_page_permalink( 'cart' );
		if ( ! $cart_url ) {
			$cart_url = wc_get_page_permalink( 'checkout' );
		}
		if ( ! $cart_url ) {
			$cart_url = home_url( '/' );
		}

		$store_name = wp_strip_all_tags( get_bloginfo( 'name' ) );
		if ( '' === $store_name ) {
			$store_name = __( 'Mi tienda', 'qvapay-woocommerce' );
		}

		$registration_fields = array(
			array(
				'label'       => __( 'Nombre de la aplicación', 'qvapay-woocommerce' ),
				'value'       => sprintf(
					/* translators: %s: store name */
					__( 'QvaPay - %s', 'qvapay-woocommerce' ),
					$store_name
				),
				'description' => __( 'Es el nombre para identificar tu integración en QvaPay. Puedes cambiarlo por otro que te ayude a reconocer la tienda.', 'qvapay-woocommerce' ),
			),
			array(
				'label'       => __( 'URL de la aplicación', 'qvapay-woocommerce' ),
				'value'       => home_url( '/' ),
				'description' => __( 'Usa la dirección pública de tu tienda. Debe abrir sin iniciar sesión y, para cobrar, comenzar con https://.', 'qvapay-woocommerce' ),
			),
			array(
				'label'       => __( 'Descripción', 'qvapay-woocommerce' ),
				'value'       => sprintf(
					/* translators: %s: store name */
					__( 'Pasarela de pagos QvaPay para %s, integrada con WooCommerce. Pagos en USD con confirmación automática.', 'qvapay-woocommerce' ),
					$store_name
				),
				'description' => __( 'Describe brevemente para qué se usará la aplicación. Esta es una sugerencia que puedes personalizar.', 'qvapay-woocommerce' ),
			),
			array(
				'label'       => __( 'URL Callback (Webhook)', 'qvapay-woocommerce' ),
				'value'       => self::get_webhook_url(),
				'description' => __( 'Este es el campo más importante: QvaPay envía aquí la confirmación del pago. Copia la URL exactamente como aparece; el plugin usa la firma para validar la notificación.', 'qvapay-woocommerce' ),
			),
			array(
				'label'       => __( 'URL de Éxito', 'qvapay-woocommerce' ),
				'value'       => $shop_url,
				'description' => __( 'Adónde vuelve el navegador del cliente después de terminar el flujo de pago. La sugerencia es la tienda. Volver a esta página, por sí solo, NO confirma el pago: WooCommerce solo confirma el pedido al recibir y verificar el webhook.', 'qvapay-woocommerce' ),
			),
			array(
				'label'       => __( 'URL de Cancelación', 'qvapay-woocommerce' ),
				'value'       => $cart_url,
				'description' => __( 'Adónde vuelve el cliente si cancela el pago. La sugerencia es el carrito para que pueda revisar su compra e intentarlo de nuevo.', 'qvapay-woocommerce' ),
			),
		);

		echo '<section class="qvapay-wc-registration" aria-labelledby="qvapay-wc-registration-title">';
		echo '<div class="qvapay-wc-registration__heading">';
		echo '<div><p class="qvapay-wc-registration__eyebrow">' . esc_html__( 'PRIMERO: REGISTRA TU APP', 'qvapay-woocommerce' ) . '</p>';
		echo '<h3 id="qvapay-wc-registration-title">' . esc_html__( 'Qué poner en cada campo de QvaPay', 'qvapay-woocommerce' ) . '</h3></div>';
		echo '<a class="button" href="' . esc_url( 'https://www.qvapay.com/dev/app' ) . '" target="_blank" rel="noopener noreferrer">' .
			esc_html__( 'Abrir Mis Aplicaciones en QvaPay', 'qvapay-woocommerce' ) .
			'</a>';
		echo '</div>';
		echo '<p class="qvapay-wc-registration__intro">' .
			esc_html__( 'Abre Mis Aplicaciones en QvaPay y crea una aplicación. Para cada campo, copia la sugerencia que aparece aquí; los valores se generan con las direcciones de tu propia tienda. Todos los campos de este formulario, excepto el logo, son obligatorios en el registro de QvaPay.', 'qvapay-woocommerce' ) .
			'</p>';

		echo '<div class="qvapay-wc-registration__fields">';
		foreach ( $registration_fields as $field ) {
			echo '<article class="qvapay-wc-registration__field">';
			echo '<div class="qvapay-wc-registration__field-heading">';
			echo '<h4>' . esc_html( $field['label'] ) . '</h4>';
			echo '<button type="button" class="button qvapay-wc-copy" data-copy-text="' . esc_attr( $field['value'] ) . '">' .
				esc_html__( 'Copiar', 'qvapay-woocommerce' ) .
				'</button>';
			echo '</div>';
			echo '<code class="qvapay-wc-registration__value">' . esc_html( $field['value'] ) . '</code>';
			echo '<p>' . esc_html( $field['description'] ) . '</p>';
			echo '</article>';
		}
		echo '<article class="qvapay-wc-registration__field">';
		echo '<div class="qvapay-wc-registration__field-heading">';
		echo '<h4>' . esc_html__( 'Logo', 'qvapay-woocommerce' ) . '</h4>';
		echo '<span class="qvapay-wc-registration__tag">' . esc_html__( 'Se sube en QvaPay', 'qvapay-woocommerce' ) . '</span>';
		echo '</div>';
		echo '<p>' . esc_html__( 'Selecciona el logo de tu tienda en formato JPG o PNG. El formulario de QvaPay indica un tamaño máximo de 1 MB. Este logo identifica tu App en QvaPay; no es necesario subirlo en WooCommerce.', 'qvapay-woocommerce' ) . '</p>';
		echo '</article>';
		echo '</div>';

		echo '<p class="qvapay-wc-registration__note">' .
			esc_html__( 'Estos valores se introducen y guardan en el formulario de QvaPay; no tienes que volver a introducirlos como ajustes de WooCommerce. Después de crear la App, WooCommerce solo necesita el App ID y el App Secret para conectarse.', 'qvapay-woocommerce' ) .
			'</p>';

		echo '<p class="qvapay-wc-registration__status" aria-live="polite"></p>';
		echo '<div class="qvapay-wc-registration__notice">';
		echo '<strong>' . esc_html__( 'Cuando pulses “Crear Aplicación” en QvaPay:', 'qvapay-woocommerce' ) . '</strong>';
		echo '<ol>';
		echo '<li>' . esc_html__( 'Copia el App ID y el App Secret que te muestre QvaPay. El secreto es privado y puede mostrarse una sola vez: guárdalo de forma segura.', 'qvapay-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Regresa a esta misma página y pégalos abajo, en los campos App ID y App Secret.', 'qvapay-woocommerce' ) . '</li>';
		echo '<li>' . esc_html__( 'Si QvaPay te pide confirmar una URL Callback, comprueba que sea idéntica a la indicada arriba.', 'qvapay-woocommerce' ) . '</li>';
		echo '</ol>';
		echo '<p>' . esc_html__( 'No escribas el App Secret en la descripción, en ninguna URL ni en un mensaje público. Si lo pierdes o lo sustituyes en QvaPay, actualízalo también en WooCommerce.', 'qvapay-woocommerce' ) . '</p>';
		echo '</div>';
		echo '</section>';
	}

	public function is_available() {
		if ( ! parent::is_available() || 'USD' !== get_woocommerce_currency() || ! self::is_site_secure() ) {
			return false;
		}

		return '' !== trim( (string) $this->get_option( 'app_id' ) ) &&
			'' !== trim( (string) $this->get_option( 'app_secret' ) );
	}

	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'qvapay' !== $order->get_payment_method() ) {
			wc_add_notice( __( 'No se pudo encontrar el pedido. Inténtalo de nuevo o contacta con la tienda.', 'qvapay-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		if ( $order->is_paid() ) {
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}

		if ( 'USD' !== $order->get_currency() || ! self::is_site_secure() ) {
			wc_add_notice( __( 'QvaPay requiere que la tienda cobre en USD y use HTTPS. Contacta con la tienda para completar el pago.', 'qvapay-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$app_id     = trim( (string) $this->get_option( 'app_id' ) );
		$app_secret = trim( (string) $this->get_option( 'app_secret' ) );
		if ( '' === $app_id || '' === $app_secret ) {
			wc_add_notice( __( 'El método QvaPay no está configurado correctamente. Contacta con la tienda.', 'qvapay-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$remote_id = $order->get_order_key();
		if ( '' === $remote_id ) {
			wc_add_notice( __( 'No se pudo preparar el pedido para el pago. Inténtalo de nuevo.', 'qvapay-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$existing_uuid      = $order->get_meta( '_qvapay_transaction_uuid', true );
		$existing_remote_id = $order->get_meta( '_qvapay_remote_id', true );
		if ( '' !== $existing_uuid || '' !== $existing_remote_id ) {
			if ( is_string( $existing_uuid ) &&
				preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i', $existing_uuid ) &&
				is_string( $existing_remote_id ) &&
				hash_equals( $remote_id, $existing_remote_id )
			) {
				$invoice_amount = $order->get_meta( '_qvapay_invoice_amount', true );
				if ( '' !== $invoice_amount &&
					( ! is_numeric( $invoice_amount ) ||
						abs( (float) $invoice_amount - (float) wc_format_decimal( $order->get_total(), 2 ) ) > 0.00001
					)
				) {
					$this->log( 'El total del pedido ' . $order->get_id() . ' cambió después de crear su factura QvaPay.', 'error' );
					wc_add_notice( __( 'El importe de este pedido ha cambiado desde que se creó su factura. Contacta con la tienda antes de volver a pagar.', 'qvapay-woocommerce' ), 'error' );
					return array( 'result' => 'failure' );
				}

				return array(
					'result'   => 'success',
					'redirect' => 'https://www.qvapay.com/pay/' . rawurlencode( $existing_uuid ),
				);
			}

			$this->log( 'El pedido ' . $order->get_id() . ' contiene una referencia de factura incompleta; no se creó otra factura.', 'error' );
			wc_add_notice( __( 'Este pedido ya tiene una referencia de pago y no se puede generar otra de forma segura. Contacta con la tienda para recibir ayuda.', 'qvapay-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$amount = (float) wc_format_decimal( $order->get_total(), 2 );
		if ( $amount <= 0 || $amount > 100000 ) {
			wc_add_notice( __( 'El importe del pedido debe ser mayor que cero y no superar los 100.000 USD para pagar con QvaPay.', 'qvapay-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$description = sprintf(
			/* translators: %s: order number */
			__( 'Pedido %s en %s', 'qvapay-woocommerce' ),
			$order->get_order_number(),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$description = wp_html_excerpt( $description, 255, '' );

		$request_body = array(
			'amount'      => $amount,
			'description' => $description,
			'remote_id'   => $remote_id,
			'webhook'     => self::get_webhook_url(),
		);

		$lock_key       = '_qvapay_invoice_lock_' . absint( $order->get_id() );
		$lock_timestamp = get_option( $lock_key, false );
		if ( false !== $lock_timestamp ) {
			if ( time() - absint( $lock_timestamp ) < 120 ) {
				wc_add_notice( __( 'Ya se está preparando el pago de este pedido. Espera un momento y vuelve a intentarlo.', 'qvapay-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}

			delete_option( $lock_key );
		}

		if ( ! add_option( $lock_key, time(), '', false ) ) {
			wc_add_notice( __( 'Ya se está preparando el pago de este pedido. Espera un momento y vuelve a intentarlo.', 'qvapay-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			$response = wp_remote_post(
				self::API_URL,
				array(
					'timeout'     => 30,
					'redirection' => 0,
					'headers'     => array(
						'Content-Type' => 'application/json',
						'Accept'       => 'application/json',
						'app-id'       => $app_id,
						'app-secret'   => $app_secret,
					),
					'body'        => wp_json_encode( $request_body ),
				)
			);

			if ( is_wp_error( $response ) ) {
				$this->log( 'No se pudo conectar con la API de QvaPay: ' . $response->get_error_message(), 'error' );
				wc_add_notice( __( 'No fue posible conectar con QvaPay. Inténtalo de nuevo en unos minutos.', 'qvapay-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}

			$status_code   = (int) wp_remote_retrieve_response_code( $response );
			$response_body = wp_remote_retrieve_body( $response );
			$decoded       = json_decode( $response_body, true );
			if ( $status_code < 200 || $status_code >= 300 || ! is_array( $decoded ) ) {
				$error = is_array( $decoded ) && isset( $decoded['error'] ) && is_string( $decoded['error'] ) ?
					' ' . sanitize_text_field( $decoded['error'] ) :
					'';
				$this->log( 'La API de QvaPay devolvió una respuesta inválida (HTTP ' . $status_code . ').' . $error, 'error' );
				wc_add_notice( __( 'QvaPay no pudo crear el pago. Verifica la configuración de la tienda o inténtalo más tarde.', 'qvapay-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}

			if ( isset( $decoded['data'] ) && is_array( $decoded['data'] ) ) {
				$decoded = $decoded['data'];
			}

			$transaction_uuid = isset( $decoded['transaction_uuid'] ) && is_string( $decoded['transaction_uuid'] ) ?
				sanitize_text_field( $decoded['transaction_uuid'] ) :
				'';
			if ( ! preg_match( '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i', $transaction_uuid ) ) {
				$this->log( 'La respuesta de QvaPay no contiene un identificador de transacción válido.', 'error' );
				wc_add_notice( __( 'QvaPay devolvió una respuesta incompleta. Inténtalo de nuevo más tarde.', 'qvapay-woocommerce' ), 'error' );
				return array( 'result' => 'failure' );
			}

			$payment_url = 'https://www.qvapay.com/pay/' . rawurlencode( $transaction_uuid );
			$order->update_meta_data( '_qvapay_transaction_uuid', $transaction_uuid );
			$order->update_meta_data( '_qvapay_remote_id', $remote_id );
			$order->update_meta_data( '_qvapay_invoice_amount', wc_format_decimal( $amount, 2 ) );
			$order->save();
			$order->add_order_note(
				sprintf(
					/* translators: %s: QvaPay transaction identifier */
					__( 'Factura de QvaPay creada. Referencia: %s', 'qvapay-woocommerce' ),
					$transaction_uuid
				)
			);

			if ( ! $order->has_status( 'pending' ) ) {
				$order->update_status( 'pending', __( 'Esperando que el cliente complete el pago en QvaPay.', 'qvapay-woocommerce' ) );
			}

			$this->log( 'Factura creada para el pedido ' . $order->get_id() . '.', 'info' );

			return array(
				'result'   => 'success',
				'redirect' => $payment_url,
			);
		} finally {
			delete_option( $lock_key );
		}
	}

	public function get_icon() {
		if ( 'yes' !== $this->get_option( 'show_logo', 'yes' ) ) {
			return '';
		}

		return '<img src="' . esc_url( $this->icon ) . '" alt="' . esc_attr__( 'QvaPay', 'qvapay-woocommerce' ) . '" class="qvapay-wc-icon" width="22" height="22" />';
	}

	public function log( $message, $level = 'info' ) {
		if ( 'yes' !== $this->get_option( 'debug', 'no' ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		wc_get_logger()->log( $level, $message, array( 'source' => 'qvapay' ) );
	}

	public function preserve_app_secret( $settings ) {
		if ( ! is_array( $settings ) ) {
			return $settings;
		}

		$current_settings = get_option( $this->get_option_key(), array() );
		if ( is_array( $current_settings ) && ! empty( $current_settings['app_secret'] ) && empty( $settings['app_secret'] ) ) {
			$settings['app_secret'] = $current_settings['app_secret'];
		}

		return $settings;
	}

	public static function get_webhook_url() {
		return rest_url( self::WEBHOOK_ROUTE );
	}

	public static function is_site_secure() {
		return ( function_exists( 'wc_site_is_https' ) && wc_site_is_https() ) || is_ssl();
	}
}
