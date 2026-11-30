=== QvaPay Gateway for WooCommerce ===
Contributors: catalina-dev
Tags: woocommerce, qvapay, payments, payment-gateway
Requires at least: 6.5
Requires PHP: 7.4
WC requires at least: 8.0
Stable tag: 1.0.10
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Acepta pagos de QvaPay en tiendas WooCommerce con redirección segura y confirmación automática por webhook firmado.

== Descripción ==

QvaPay Gateway añade QvaPay como método de pago en el checkout clásico y en los bloques de Cart y Checkout de WooCommerce.

Equipo de desarrollo: Catalina Dev.

El plugin crea facturas en USD a través de la API de comerciantes de QvaPay. El cliente completa el pago en QvaPay y la tienda recibe una notificación firmada que confirma el pedido.

Características:

* Compatible con checkout clásico, Checkout Block y Cart Block.
* Verificación de webhook HMAC-SHA256, control de timestamp y procesamiento idempotente ante solicitudes simultáneas.
* Validación del pedido y de la factura, protección frente a referencias incorrectas y notificaciones duplicadas.
* Los pedidos sin pago confirmado permanecen pendientes; al recibir un pago verificado pasan a «Procesando».
* Evita crear facturas duplicadas al reintentar un pago y limita las solicitudes simultáneas para el mismo pedido.
* Incluye el logo oficial de QvaPay y permite mostrarlo u ocultarlo en el checkout clásico y en bloques.
* Compatibilidad declarada con HPOS.
* Registro de diagnóstico opcional sin guardar credenciales ni cuerpos de webhook.
* Indicaciones de configuración desde los ajustes del método de pago.

== Requisitos ==

* WordPress 6.5 o posterior.
* WooCommerce 8.0 o posterior.
* PHP 7.4 o posterior.
* Moneda de la tienda: USD.
* Sitio público con HTTPS para procesar pagos y recibir webhooks.

== Instalación y configuración ==

1. En WordPress, abre Plugins → Añadir nuevo → Subir plugin y selecciona el ZIP del plugin.
2. Activa QvaPay Gateway for WooCommerce.
3. En WooCommerce → Ajustes → Pagos → QvaPay, abre la guía del formulario de registro de App.
4. En QvaPay, rellena todos los campos obligatorios con los valores sugeridos por la guía (nombre, URL de la tienda, descripción, Callback, éxito y cancelación) y sube tu logo JPG o PNG de máximo 1 MB.
5. Crea la aplicación en QvaPay y guarda el App ID y el App Secret que te entregue. El secreto es privado y puede mostrarse una sola vez.
6. Vuelve a los ajustes de QvaPay en WooCommerce, pega el App ID y el App Secret, activa el método de pago y guarda.
7. Comprueba que las URLs públicas de la tienda usan HTTPS y que la moneda de WooCommerce es USD.

En Plugins → Plugins instalados, utiliza el enlace «Ajustes» debajo del nombre del plugin para volver a la configuración.

== Actualizaciones automáticas ==

WordPress consulta las versiones estables publicadas en GitHub Releases y muestra las actualizaciones disponibles en Plugins. La instalación sigue siendo manual: revisa la versión y pulsa «Actualizar ahora» cuando quieras instalarla.

Las instalaciones de la versión 1.0.5 o anterior deben instalar manualmente una vez la primera versión publicada que incluya el actualizador (1.0.6 o posterior). Después, WordPress podrá ofrecer las siguientes versiones desde Plugins.

La URL callback tiene este formato:

https://TU-DOMINIO/wp-json/qvapay/v1/webhook

No compartas tu App Secret. El plugin lo utiliza para autenticar las solicitudes a QvaPay y comprobar la firma del webhook.

La URL de éxito solo devuelve el navegador del cliente a la tienda; no confirma que se haya pagado el pedido. WooCommerce confirma el pedido únicamente cuando recibe y valida el webhook firmado de QvaPay.

== Flujo de pago ==

1. El cliente selecciona QvaPay en el checkout.
2. La tienda crea una factura mediante POST https://api.qvapay.com/v2/create_invoice.
3. El cliente es redirigido a https://www.qvapay.com/pay/{transaction_uuid}.
4. El plugin valida la firma HMAC-SHA256 del cuerpo, la marca de tiempo, la referencia del pedido y la factura; serializa las notificaciones concurrentes por pedido y vuelve a comprobar si ya se pagó.
5. Si el pago aún no se confirma, el pedido queda «Pendiente de pago». Una confirmación válida de QvaPay lo mueve a «Procesando», incluso para pedidos que WooCommerce normalmente marcaría como completados automáticamente.

La firma HMAC del proveedor cubre el cuerpo crudo; el timestamp es una cabecera independiente que se valida dentro de ±300 segundos. La protección contra efectos duplicados se apoya en el estado pagado del pedido y en un bloqueo atómico durante su procesamiento.

== Preguntas frecuentes ==

= ¿Qué monedas admite el plugin? =

El plugin solo está disponible cuando la moneda base de WooCommerce es USD.

= ¿El plugin reembolsa automáticamente en QvaPay? =

No. El plugin acepta pagos y confirma pedidos; no realiza reembolsos automáticos.

= ¿Dónde encuentro los registros de diagnóstico? =

Activa «Registro de diagnóstico» en los ajustes y consulta WooCommerce → Estado → Registros. Elige el registro cuyo origen sea «qvapay».

= ¿Dónde se informa un problema de configuración? =

Comprueba primero las credenciales, la moneda USD, HTTPS y que la Callback URL de la App de QvaPay coincida con la mostrada en WooCommerce.

== Changelog ==

= 1.0.6 =
* Añade actualizaciones desde las releases estables de GitHub y prepara el ZIP instalable al publicar cambios en main.

= 1.0.5 =
* Serializa la confirmación de webhooks por pedido para evitar procesamientos de pago concurrentes duplicados.
* Aclara el alcance de la firma del webhook y del control de timestamp.

= 1.0.3 =
* Añade un enlace directo a los ajustes desde la lista de plugins y asigna Catalina Dev como equipo de desarrollo.
* Refuerza la validación del webhook y evita facturas duplicadas en reintentos o solicitudes simultáneas.
* Mantiene los pedidos sin confirmar pendientes y cambia los pagos validados a «Procesando».
* Documenta los requisitos de un proveedor para activar actualizaciones automáticas de instalaciones ZIP.

= 1.0.4 =
* Sustituye el icono anterior por el logo oficial de QvaPay proporcionado por Catalina Dev.
* Añade una opción para mostrar u ocultar el logo en el checkout clásico y en los bloques.

= 1.0.2 =
* Añade una guía de registro de aplicación de QvaPay, campo por campo, con valores sugeridos y controles para copiarlos.

= 1.0.1 =
* Fix ZIP entry paths so WordPress can find the plugin file during activation.

= 1.0.0 =
* Primera versión del gateway QvaPay para WooCommerce.
