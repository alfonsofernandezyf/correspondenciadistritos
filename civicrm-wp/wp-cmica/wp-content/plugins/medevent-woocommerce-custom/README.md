# Medevent WooCommerce Customizations

Plugin custom para reemplazar funciones criticas de plugins legacy de WooCommerce
con codigo mantenible, documentado y versionable.

## Objetivo

Este plugin conserva el comportamiento actual de checkout y auto-completado de
ordenes, pero sin depender de plugins desactualizados.

En lugar de crear nuevas opciones, reutiliza las opciones legacy que ya existen
en base de datos para evitar cambios de comportamiento al migrar.

## Plugins reemplazados / consolidados

- `woocommerce-direct-checkout`
- `woocommerce-direct-checkout-pro`
- `woocommerce-order-status-control`
- `disable-woocommerce-zoom.php`
- `woocommerce-checkout-manager` (modo compatibilidad)
- `woocommerce-checkout-manager-pro` (modo compatibilidad parcial)
- `woocommerce-pdf-invoice` (reemplazo opcional, requiere Dompdf para PDF)

Nota: `woocommerce-order-status-manager` no se reemplaza automaticamente en todos
los escenarios. Si existen estados custom de orden, primero se debe revisar su
uso antes de desactivarlo.

## Comportamientos implementados

1. Redireccion despues de `add_to_cart`
- Si `qlwcdc_add_to_cart = redirect`, redirige al destino configurado.
- Destino soportado: checkout, cart o URL custom validada.

2. Ocultar cupon en checkout
- Si `qlwcdc_remove_checkout_coupon_form = checkout`, remueve el formulario de cupon.

3. Limpiar campos de checkout
- Si `qlwcdc_remove_checkout_order_comments = yes/true/1/on`, elimina comentarios de orden.
- Si `qlwcdc_remove_checkout_shipping_address = yes/true/1/on`, elimina direccion de envio.
- Tambien desactiva `woocommerce_cart_needs_shipping_address` cuando aplica.

4. Auto-completar ordenes pagadas
- Si `wc_order_status_control_is_active = yes/true/1/on` y
  `wc_order_status_control_auto_complete_orders` esta en modo habilitado
  (`all`, `yes`, `1`, `enabled`), cambia la orden a `completed`.
- No sobreescribe ordenes en estados finales: `completed`, `cancelled`,
  `failed`, `refunded`.
- Nuevo: alcance configurable desde admin:
  - `legacy` (usa reglas anteriores)
  - `all_paid` (todas las ordenes pagadas)
  - `virtual_only` (solo ordenes con productos virtuales)

5. Checkout directo forzado (opcion nueva)
- Nuevo: `medevent_wc_force_checkout_redirect = yes/no`.
- Si esta en `yes`, redirige a checkout aunque no exista
  `qlwcdc_add_to_cart=redirect`.

6. Deshabilitar Zoom/Slider/Lightbox en WooCommerce
- Nuevo modulo para remover:
  - `wc-product-gallery-zoom`
  - `wc-product-gallery-slider`
  - `wc-product-gallery-lightbox`

7. Compatibilidad con WooCommerce Checkout Manager (WOOCCM)
- Nuevo modulo para cargar clases/nombres compatibles (`QuadLayers\WOOCCM\Plugin`,
  `WOOCCM()` y opciones `wooccm_*`).
- Permite seguir usando la data guardada en:
  - `wooccm_billing`
  - `wooccm_shipping`
  - `wooccm_additional`
- Incluye aplicacion de campos en checkout y guardado basico en meta de orden.

8. Facturas PDF (reemplazo de plugin legacy)
- Crea metadatos de factura (`_invoice_number`, `_invoice_number_display`, `_invoice_date`) cuando la orden entra al estado configurado en opciones legacy.
- Agrega accion `PDF Invoice` en `Mi cuenta > Pedidos`.
- Soporta descarga por `?pdfid=<order_id>` con validacion de permisos.
- Adjunta PDF en emails de WooCommerce usando `attach_multiple` legacy y siempre en `customer_completed_order`.
- Reutiliza las opciones legacy de `woocommerce_pdf_invoice_settings` para numeracion, prefijo/sufijo, formato de fecha, empresa y layout base.
- Este modulo queda apagado por default en esta version ligera (`pdf_invoices = false`).

9. Feature flags desde Admin
- Agrega una pagina de ajustes en `WooCommerce > Medevent WC Custom`.
- Permite activar/desactivar por separado:
  redirect post add-to-cart, ocultar cupon, ocultar comentarios, ocultar shipping,
  auto-complete, zoom, compatibilidad WOOCCM y facturas PDF (opcional).
- Cuando un feature esta activo, sigue respetando las opciones legacy ya guardadas.

## Mapeo de opciones legacy

| Opcion legacy | Uso en plugin custom | Efecto |
| --- | --- | --- |
| `qlwcdc_add_to_cart` | modo de redirect | activa redirect post add-to-cart |
| `qlwcdc_add_to_cart_redirect_page` | destino (`checkout`, `cart`, `custom`) | define target |
| `qlwcdc_add_to_cart_redirect_url` | URL custom | usado cuando destino es `custom` |
| `qlwcdc_remove_checkout_coupon_form` | control de cupon | oculta cupon en checkout |
| `qlwcdc_remove_checkout_order_comments` | control de comentarios | elimina `order_comments` |
| `qlwcdc_remove_checkout_shipping_address` | control de direccion | elimina bloque shipping |
| `wc_order_status_control_is_active` | switch global de auto-complete | habilita logica |
| `wc_order_status_control_auto_complete_orders` | modo de auto-complete | completa ordenes |
| `medevent_wc_autocomplete_scope` | alcance de auto-complete | `legacy`, `all_paid`, `virtual_only` |
| `medevent_wc_force_checkout_redirect` | fuerza checkout directo | `yes/no` |
| `wooccm_billing` / `wooccm_shipping` / `wooccm_additional` | compatibilidad WOOCCM | aplica campos guardados de checkout manager |
| `woocommerce_pdf_invoice_settings` | configuracion de factura legacy | controla creacion, numeracion, formato y adjuntos |
| `woocommerce_pdf_invoice_current_invoice` | contador legacy | siguiente numero secuencial de factura |
| `woocommerce_pdf_invoice_current_year` | control anual legacy | reinicio anual opcional de numeracion |

## Archivos relevantes

- Plugin:
  `/Users/alfonso/CODE/civicrm-wp/wp-cmica/wp-content/plugins/medevent-woocommerce-custom/medevent-woocommerce-custom.php`
- Script WP-CLI portable:
  `/Users/alfonso/CODE/civicrm-wp/wp-cmica/wp-content/plugins/medevent-woocommerce-custom/scripts/wpcli-migrate.sh`
- Script WP-CLI local del sitio:
  `/Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh`

## Script WP-CLI (migracion)

Dry-run (recomendado primero):

```bash
bash /Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh
```

Aplicar cambios:

```bash
bash /Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh --apply
```

Aplicar sin reemplazar Checkout Manager:

```bash
bash /Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh --apply --keep-checkout-manager
```

Si `wp` no esta en PATH, usar override:

```bash
bash /Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh --wp-cmd="ddev wp"
```

## Despliegue recomendado (produccion)

1. Respaldar archivos y base de datos.
2. Subir este plugin custom al servidor.
3. Ejecutar script WP-CLI en dry-run:
```bash
bash /Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh
```
4. Si todo es correcto, aplicar cambios:
```bash
bash /Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh --apply
```
5. (Opcional) mantener Checkout Manager temporalmente durante pruebas:
```bash
bash /Users/alfonso/CODE/civicrm-wp/wp-cmica/wpcli-migrate-medevent-woocommerce.sh --apply --keep-checkout-manager
```

## Checklist de validacion post-migracion

- Add to cart redirige al destino esperado.
- Checkout muestra/oculta cupon segun configuracion legacy.
- Checkout muestra/oculta comentarios y direccion de envio segun configuracion.
- Orden pagada pasa a `completed` cuando auto-complete esta habilitado.
- Descarga de factura PDF funciona en `Mi cuenta` para usuarios dueños de la orden.
- Email `customer_completed_order` incluye adjunto PDF cuando aplica.
- No hay errores PHP ni warnings en logs.

## Rollback rapido

1. Reactivar plugins legacy desactivados.
2. Desactivar `Medevent WooCommerce Customizations`.
3. Si se borraron carpetas, restaurarlas desde backup.

## Limitaciones actuales

- No replica UI de configuracion de plugins legacy.
- No migra automaticamente estados custom avanzados de
  `woocommerce-order-status-manager`.
- El modulo PDF queda desactivado por default para despliegue ligero.
- Si quieres facturas PDF, habilita `pdf_invoices` y prepara Dompdf con:
  `composer install --no-dev --optimize-autoloader` dentro del plugin.
- Si en el futuro se requieren reglas nuevas, agregarlas en este plugin con
  pruebas de regresion antes de remover mas plugins.

## Historial

- `1.5.0`: Se agregan: auto-complete por alcance (`legacy/all_paid/virtual_only`), zoom off, checkout directo forzado y capa de compatibilidad WOOCCM para reemplazo progresivo de Checkout Manager.
- `1.4.0`: Pagina de settings del plugin con feature flags para activar/desactivar cada modulo sin perder compatibilidad con opciones legacy.
- `1.3.1`: Dompdf moderno (`vendor/dompdf`) integrado y priorizado para compatibilidad con PHP 8.4; fallback legacy y mejor logging de errores PDF.
- `1.3.0`: Dompdf integrado dentro del plugin custom (sin dependencia de `woocommerce-pdf-invoice`).
- `1.2.0`: Reemplazo funcional de WooCommerce PDF Invoice (creacion de metadatos, descarga y adjuntos PDF) usando opciones legacy.
- `1.1.0`: Documentacion completa, docblocks y trazabilidad de opciones legacy.
- `1.0.0`: Primera version funcional de reemplazo (checkout + auto-complete).
