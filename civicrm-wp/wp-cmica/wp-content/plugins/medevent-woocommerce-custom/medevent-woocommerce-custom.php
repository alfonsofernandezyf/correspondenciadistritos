<?php
/**
 * Plugin Name: Medevent WooCommerce Customizations
 * Description: Replaces legacy WooCommerce direct-checkout, order-status, checkout manager, zoom and PDF invoice plugins with modular custom code.
 * Version: 1.5.0
 * Author: Medevent Dev Team
 * Requires Plugins: woocommerce
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('MEDEVENT_WC_Customizations')) {
    /**
     * Custom WooCommerce behavior layer.
     *
     * This plugin is intentionally small and focused. It replaces a subset of
     * legacy behavior previously provided by:
     * - woocommerce-direct-checkout / woocommerce-direct-checkout-pro
     * - woocommerce-order-status-control
     *
     * Important: this plugin reads existing legacy option keys so the current
     * storefront behavior is preserved during migration.
     */
    final class MEDEVENT_WC_Customizations {
        /**
         * Legacy option keys used by the direct checkout plugins.
         */
        private const OPTION_ADD_TO_CART_MODE = 'qlwcdc_add_to_cart';
        private const OPTION_REDIRECT_PAGE = 'qlwcdc_add_to_cart_redirect_page';
        private const OPTION_REDIRECT_URL = 'qlwcdc_add_to_cart_redirect_url';
        private const OPTION_REMOVE_COUPON_FORM = 'qlwcdc_remove_checkout_coupon_form';
        private const OPTION_REMOVE_ORDER_COMMENTS = 'qlwcdc_remove_checkout_order_comments';
        private const OPTION_REMOVE_SHIPPING_ADDRESS = 'qlwcdc_remove_checkout_shipping_address';

        /**
         * Legacy option keys used by WooCommerce Order Status Control.
         */
        private const OPTION_STATUS_CONTROL_ACTIVE = 'wc_order_status_control_is_active';
        private const OPTION_STATUS_CONTROL_AUTOCOMPLETE_MODE = 'wc_order_status_control_auto_complete_orders';
        private const OPTION_AUTOCOMPLETE_SCOPE = 'medevent_wc_autocomplete_scope';
        private const OPTION_FORCE_CHECKOUT_REDIRECT = 'medevent_wc_force_checkout_redirect';
        private const OPTION_PDF_INVOICE_SETTINGS = 'woocommerce_pdf_invoice_settings';
        private const OPTION_PDF_CURRENT_INVOICE = 'woocommerce_pdf_invoice_current_invoice';
        private const OPTION_PDF_CURRENT_YEAR = 'woocommerce_pdf_invoice_current_year';
        private const OPTION_FEATURE_FLAGS = 'lasid_wc_custom_feature_flags';

        /**
         * Settings page identifiers.
         */
        private const SETTINGS_GROUP = 'lasid_wc_custom_settings_group';
        private const SETTINGS_PAGE_SLUG = 'lasid-wc-custom-settings';

        /**
         * Feature flag keys.
         */
        private const FEATURE_ADD_TO_CART_REDIRECT = 'add_to_cart_redirect';
        private const FEATURE_REMOVE_COUPON_FORM = 'remove_coupon_form';
        private const FEATURE_REMOVE_ORDER_COMMENTS = 'remove_order_comments';
        private const FEATURE_REMOVE_SHIPPING_ADDRESS = 'remove_shipping_address';
        private const FEATURE_ORDER_AUTOCOMPLETE = 'order_autocomplete';
        private const FEATURE_DISABLE_PRODUCT_ZOOM = 'disable_product_zoom';
        private const FEATURE_WOOCCM_COMPAT = 'wooccm_compatibility';
        private const FEATURE_PDF_INVOICES = 'pdf_invoices';

        /**
         * Legacy invoice metadata keys.
         */
        private const META_INVOICE_NUMBER = '_invoice_number';
        private const META_INVOICE_NUMBER_DISPLAY = '_invoice_number_display';
        private const META_INVOICE_DATE = '_invoice_date';
        private const META_INVOICE_META = '_invoice_meta';

        /**
         * Autoloaders for supported PDF engines.
         */
        private const MODERN_DOMPDF_AUTOLOAD = __DIR__ . '/vendor/autoload.php';
        private const LEGACY_DOMPDF_AUTOLOAD = __DIR__ . '/lib/dompdf/autoload.inc.php';
        private const WOOCCM_COMPAT_FILE = __DIR__ . '/includes/wooccm-compat.php';

        /**
         * Register plugin bootstrap on plugins_loaded.
         *
         * Hooking after plugins load guarantees WooCommerce classes/functions
         * are available when we attach filters and actions.
         */
        public static function init(): void {
            add_action('plugins_loaded', [__CLASS__, 'bootstrap'], 20);
        }

        /**
         * Attach WooCommerce hooks if WooCommerce is active.
         */
        public static function bootstrap(): void {
            if (!class_exists('WooCommerce')) {
                return;
            }

            self::bootstrap_wooccm_compatibility();

            add_filter('woocommerce_add_to_cart_redirect', [__CLASS__, 'maybe_redirect_after_add_to_cart'], 50, 1);
            add_action('woocommerce_before_checkout_form', [__CLASS__, 'maybe_remove_coupon_form'], 1);
            add_filter('woocommerce_checkout_fields', [__CLASS__, 'filter_checkout_fields'], 50, 1);
            add_filter('woocommerce_checkout_fields', [__CLASS__, 'maybe_apply_wooccm_checkout_fields'], 60, 1);
            add_filter('woocommerce_cart_needs_shipping_address', [__CLASS__, 'maybe_disable_shipping_address'], 50, 1);
            add_filter('woocommerce_ship_to_different_address_checked', [__CLASS__, 'maybe_force_shipping_address_from_wooccm'], 50, 1);
            add_filter('woocommerce_cart_needs_shipping_address', [__CLASS__, 'maybe_force_shipping_address_from_wooccm'], 60, 1);
            add_filter('woocommerce_order_needs_shipping_address', [__CLASS__, 'maybe_force_shipping_address_from_wooccm'], 60, 1);
            add_action('woocommerce_checkout_process', [__CLASS__, 'maybe_validate_wooccm_checkout_fields'], 20);
            add_action('woocommerce_checkout_create_order', [__CLASS__, 'maybe_save_wooccm_checkout_fields'], 20, 2);
            add_action('after_setup_theme', [__CLASS__, 'maybe_disable_product_gallery_features'], 100);

            add_action('woocommerce_payment_complete', [__CLASS__, 'maybe_autocomplete_order'], 20, 1);
            add_action('woocommerce_order_status_processing', [__CLASS__, 'maybe_autocomplete_order_from_processing'], 20, 2);

            add_action('woocommerce_order_status_changed', [__CLASS__, 'maybe_create_invoice_on_status_change'], 20, 4);
            add_action('woocommerce_payment_complete', [__CLASS__, 'maybe_create_invoice_on_payment_complete'], 30, 1);
            add_filter('woocommerce_email_attachments', [__CLASS__, 'maybe_attach_invoice_pdf'], 20, 4);
            add_filter('woocommerce_my_account_my_orders_actions', [__CLASS__, 'add_my_account_invoice_action'], 20, 2);
            add_action('woocommerce_thankyou', [__CLASS__, 'maybe_render_thankyou_invoice_link'], 20, 1);
            add_action('init', [__CLASS__, 'maybe_stream_invoice_from_request'], 20);

            if (is_admin()) {
                add_action('admin_init', [__CLASS__, 'register_settings']);
                add_action('admin_menu', [__CLASS__, 'register_settings_page']);
            }
        }

        /**
         * Read option value as trimmed string.
         */
        private static function get_option_string(string $key, string $default = ''): string {
            $value = get_option($key, null);
            if ($value === null) {
                return $default;
            }

            return is_scalar($value) ? trim((string) $value) : $default;
        }

        /**
         * Normalize yes/true-ish values used by legacy settings.
         */
        private static function is_yes(string $value): bool {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        /**
         * Return default feature flag values.
         *
         * @return array<string, bool>
         */
        private static function feature_flag_defaults(): array {
            return [
                self::FEATURE_ADD_TO_CART_REDIRECT => true,
                self::FEATURE_REMOVE_COUPON_FORM => true,
                self::FEATURE_REMOVE_ORDER_COMMENTS => true,
                self::FEATURE_REMOVE_SHIPPING_ADDRESS => true,
                self::FEATURE_ORDER_AUTOCOMPLETE => true,
                self::FEATURE_DISABLE_PRODUCT_ZOOM => true,
                self::FEATURE_WOOCCM_COMPAT => false,
                self::FEATURE_PDF_INVOICES => false,
            ];
        }

        /**
         * Normalize mixed values to a strict boolean.
         *
         * @param mixed $value
         */
        private static function normalize_bool($value): bool {
            if (is_bool($value)) {
                return $value;
            }

            if (is_int($value) || is_float($value)) {
                return (int) $value === 1;
            }

            if (is_string($value)) {
                return self::is_yes(trim($value));
            }

            return false;
        }

        /**
         * Return stored feature flags merged with defaults.
         *
         * @return array<string, bool>
         */
        private static function get_feature_flags(): array {
            static $cached = null;
            if (is_array($cached)) {
                return $cached;
            }

            $defaults = self::feature_flag_defaults();
            $raw = get_option(self::OPTION_FEATURE_FLAGS, []);
            if (!is_array($raw)) {
                $cached = $defaults;
                return $cached;
            }

            $normalized = $defaults;
            foreach ($defaults as $feature => $defaultValue) {
                if (array_key_exists($feature, $raw)) {
                    $normalized[$feature] = self::normalize_bool($raw[$feature]);
                } else {
                    $normalized[$feature] = $defaultValue;
                }
            }

            $cached = $normalized;
            return $cached;
        }

        /**
         * Return true when a feature is enabled in plugin settings.
         */
        private static function is_feature_enabled(string $feature): bool {
            $flags = self::get_feature_flags();
            if (!array_key_exists($feature, $flags)) {
                return true;
            }

            return (bool) $flags[$feature];
        }

        /**
         * Capability used to access plugin settings screen.
         */
        private static function settings_page_capability(): string {
            return current_user_can('manage_woocommerce') ? 'manage_woocommerce' : 'manage_options';
        }

        /**
         * Check if current user can manage plugin settings.
         */
        private static function current_user_can_manage_settings(): bool {
            return current_user_can('manage_woocommerce') || current_user_can('manage_options');
        }

        /**
         * Register plugin settings in WordPress Settings API.
         */
        public static function register_settings(): void {
            register_setting(
                self::SETTINGS_GROUP,
                self::OPTION_FEATURE_FLAGS,
                [
                    'type' => 'array',
                    'sanitize_callback' => [__CLASS__, 'sanitize_feature_flags'],
                    'default' => self::feature_flag_defaults(),
                ]
            );

            register_setting(
                self::SETTINGS_GROUP,
                self::OPTION_AUTOCOMPLETE_SCOPE,
                [
                    'type' => 'string',
                    'sanitize_callback' => [__CLASS__, 'sanitize_autocomplete_scope'],
                    'default' => 'legacy',
                ]
            );

            register_setting(
                self::SETTINGS_GROUP,
                self::OPTION_FORCE_CHECKOUT_REDIRECT,
                [
                    'type' => 'string',
                    'sanitize_callback' => [__CLASS__, 'sanitize_yes_no'],
                    'default' => 'no',
                ]
            );
        }

        /**
         * Sanitize auto-complete scope option.
         */
        public static function sanitize_autocomplete_scope($value): string {
            $scope = strtolower(trim((string) $value));
            if (!in_array($scope, ['legacy', 'all_paid', 'virtual_only'], true)) {
                return 'legacy';
            }

            return $scope;
        }

        /**
         * Sanitize yes/no option values.
         */
        public static function sanitize_yes_no($value): string {
            return self::is_yes((string) $value) ? 'yes' : 'no';
        }

        /**
         * Sanitize feature flags submitted from settings page.
         *
         * @param mixed $input
         * @return array<string, bool>
         */
        public static function sanitize_feature_flags($input): array {
            $defaults = self::feature_flag_defaults();
            if (!is_array($input)) {
                return $defaults;
            }

            $sanitized = [];
            foreach ($defaults as $feature => $defaultValue) {
                $sanitized[$feature] = array_key_exists($feature, $input)
                    ? self::normalize_bool($input[$feature])
                    : false;
            }

            return $sanitized;
        }

        /**
         * Register submenu page under WooCommerce.
         */
        public static function register_settings_page(): void {
            if (!self::current_user_can_manage_settings()) {
                return;
            }

            add_submenu_page(
                'woocommerce',
                'Medevent WooCommerce Customizations',
                'Medevent WC Custom',
                self::settings_page_capability(),
                self::SETTINGS_PAGE_SLUG,
                [__CLASS__, 'render_settings_page']
            );
        }

        /**
         * Render plugin settings page.
         */
        public static function render_settings_page(): void {
            if (!self::current_user_can_manage_settings()) {
                wp_die('No tienes permisos para administrar esta configuracion.', 'Forbidden', ['response' => 403]);
            }

            $flags = self::get_feature_flags();
            $autocompleteScope = self::sanitize_autocomplete_scope(self::get_option_string(self::OPTION_AUTOCOMPLETE_SCOPE, 'legacy'));
            $forceCheckoutRedirect = self::sanitize_yes_no(self::get_option_string(self::OPTION_FORCE_CHECKOUT_REDIRECT, 'no'));
            echo '<div class="wrap">';
            echo '<h1>Medevent WooCommerce Customizations</h1>';
            echo '<p>Activa o desactiva cada modulo del plugin. Se conservan las opciones legacy y se agregan opciones nuevas para despliegues multi-sitio.</p>';
            echo '<form method="post" action="options.php">';
            settings_fields(self::SETTINGS_GROUP);
            echo '<input type="hidden" name="' . esc_attr(self::OPTION_FEATURE_FLAGS) . '[_present]" value="1" />';
            echo '<table class="form-table" role="presentation"><tbody>';
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_ADD_TO_CART_REDIRECT,
                'Redirect despues de Add to Cart',
                'Controla la redireccion segun qlwcdc_add_to_cart y opciones relacionadas.'
            );
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_REMOVE_COUPON_FORM,
                'Ocultar cupon en checkout',
                'Permite remover el formulario de cupon cuando la opcion legacy asi lo indica.'
            );
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_REMOVE_ORDER_COMMENTS,
                'Ocultar comentarios de orden',
                'Permite remover el campo order_comments cuando la opcion legacy esta habilitada.'
            );
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_REMOVE_SHIPPING_ADDRESS,
                'Ocultar direccion de envio',
                'Permite remover campos shipping y desactivar su requerimiento cuando aplica.'
            );
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_ORDER_AUTOCOMPLETE,
                'Auto-completar ordenes pagadas',
                'Activa o desactiva la logica de auto-completar ordenes al pagar. El alcance se define en la siguiente opcion.'
            );
            self::render_select_row(
                self::OPTION_AUTOCOMPLETE_SCOPE,
                'Alcance de auto-complete',
                $autocompleteScope,
                [
                    'legacy' => 'Legacy (wc_order_status_control_*)',
                    'all_paid' => 'Todas las ordenes pagadas',
                    'virtual_only' => 'Solo ordenes con productos virtuales',
                ],
                'Permite conservar modo legacy o aplicar auto-complete directo para todos o solo virtuales.'
            );
            self::render_select_row(
                self::OPTION_FORCE_CHECKOUT_REDIRECT,
                'Forzar checkout directo',
                $forceCheckoutRedirect,
                [
                    'no' => 'No',
                    'yes' => 'Si',
                ],
                'Si esta en "Si", redirige a checkout despues de Add to Cart aunque no exista qlwcdc_add_to_cart=redirect.'
            );
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_DISABLE_PRODUCT_ZOOM,
                'Deshabilitar zoom/slider/lightbox',
                'Elimina zoom, slider y lightbox de galeria de productos de WooCommerce.'
            );
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_WOOCCM_COMPAT,
                'Compatibilidad Checkout Manager',
                'Carga capa compatible con clases/opciones WOOCCM para reemplazar progresivamente WooCommerce Checkout Manager.'
            );
            self::render_feature_toggle_row(
                $flags,
                self::FEATURE_PDF_INVOICES,
                'Facturacion PDF',
                'Controla creacion de factura, descarga en Mi Cuenta y adjuntos PDF en emails.'
            );
            echo '</tbody></table>';
            submit_button('Guardar cambios');
            echo '</form>';
            echo '</div>';
        }

        /**
         * Render a checkbox row for one feature flag.
         *
         * @param array<string, bool> $flags
         */
        private static function render_feature_toggle_row(
            array $flags,
            string $feature,
            string $label,
            string $description
        ): void {
            $fieldName = self::OPTION_FEATURE_FLAGS . '[' . $feature . ']';
            $enabled = !empty($flags[$feature]);

            echo '<tr>';
            echo '<th scope="row">' . esc_html($label) . '</th>';
            echo '<td>';
            echo '<label>';
            echo '<input type="checkbox" name="' . esc_attr($fieldName) . '" value="1" ' . checked($enabled, true, false) . ' />';
            echo ' Activado';
            echo '</label>';
            echo '<p class="description">' . esc_html($description) . '</p>';
            echo '</td>';
            echo '</tr>';
        }

        /**
         * Render a select row.
         *
         * @param array<string, string> $options
         */
        private static function render_select_row(
            string $optionName,
            string $label,
            string $currentValue,
            array $options,
            string $description
        ): void {
            echo '<tr>';
            echo '<th scope="row">' . esc_html($label) . '</th>';
            echo '<td>';
            echo '<select name="' . esc_attr($optionName) . '">';
            foreach ($options as $value => $text) {
                echo '<option value="' . esc_attr($value) . '" ' . selected($currentValue, (string) $value, false) . '>' . esc_html($text) . '</option>';
            }
            echo '</select>';
            echo '<p class="description">' . esc_html($description) . '</p>';
            echo '</td>';
            echo '</tr>';
        }

        /**
         * Return legacy direct-checkout mode value.
         */
        private static function direct_checkout_mode(): string {
            return self::get_option_string(self::OPTION_ADD_TO_CART_MODE, '');
        }

        /**
         * Resolve final redirect URL after add-to-cart.
         *
         * Behavior follows the legacy plugin options:
         * - page=custom + valid URL -> custom URL
         * - page=cart -> cart URL
         * - default -> checkout URL
         */
        private static function direct_checkout_target_url(): string {
            $page = self::get_option_string(self::OPTION_REDIRECT_PAGE, 'checkout');
            $customUrl = self::get_option_string(self::OPTION_REDIRECT_URL, '');

            if ($page === 'custom' && $customUrl !== '') {
                $validated = wp_validate_redirect($customUrl, '');
                if ($validated !== '') {
                    return $validated;
                }
            }

            if ($page === 'cart' && function_exists('wc_get_cart_url')) {
                return wc_get_cart_url();
            }

            return function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : home_url('/');
        }

        /**
         * Override add-to-cart redirect when legacy mode is "redirect".
         */
        public static function maybe_redirect_after_add_to_cart(string $url): string {
            if (!self::is_feature_enabled(self::FEATURE_ADD_TO_CART_REDIRECT)) {
                return $url;
            }

            if (is_admin() && !wp_doing_ajax()) {
                return $url;
            }

            if (self::direct_checkout_mode() !== 'redirect') {
                $forceCheckout = self::is_yes(self::get_option_string(self::OPTION_FORCE_CHECKOUT_REDIRECT, 'no'));
                if (!$forceCheckout) {
                    return $url;
                }

                return function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : $url;
            }

            return self::direct_checkout_target_url();
        }

        /**
         * Remove coupon form from checkout if legacy setting requires it.
         */
        public static function maybe_remove_coupon_form(): void {
            if (!self::is_feature_enabled(self::FEATURE_REMOVE_COUPON_FORM)) {
                return;
            }

            $removeMode = self::get_option_string(self::OPTION_REMOVE_COUPON_FORM, '');
            if ($removeMode === 'checkout') {
                remove_action('woocommerce_before_checkout_form', 'woocommerce_checkout_coupon_form', 10);
            }
        }

        /**
         * Remove checkout fields based on legacy direct-checkout settings.
         */
        public static function filter_checkout_fields(array $fields): array {
            $removeOrderComments = self::is_feature_enabled(self::FEATURE_REMOVE_ORDER_COMMENTS)
                && self::is_yes(self::get_option_string(self::OPTION_REMOVE_ORDER_COMMENTS, 'no'));
            $removeShippingAddress = self::is_feature_enabled(self::FEATURE_REMOVE_SHIPPING_ADDRESS)
                && self::is_yes(self::get_option_string(self::OPTION_REMOVE_SHIPPING_ADDRESS, 'no'));

            if ($removeOrderComments && isset($fields['order']['order_comments'])) {
                unset($fields['order']['order_comments']);
            }

            if ($removeShippingAddress && isset($fields['shipping'])) {
                unset($fields['shipping']);
            }

            return $fields;
        }

        /**
         * Disable shipping address requirement when that option is enabled.
         */
        public static function maybe_disable_shipping_address(bool $needsShippingAddress): bool {
            if (!self::is_feature_enabled(self::FEATURE_REMOVE_SHIPPING_ADDRESS)) {
                return $needsShippingAddress;
            }

            $removeShippingAddress = self::is_yes(self::get_option_string(self::OPTION_REMOVE_SHIPPING_ADDRESS, 'no'));
            if ($removeShippingAddress) {
                return false;
            }

            return $needsShippingAddress;
        }

        /**
         * Determine if legacy auto-complete is enabled by prior plugin settings.
         */
        private static function should_autocomplete_orders_legacy(): bool {
            $isActive = self::is_yes(self::get_option_string(self::OPTION_STATUS_CONTROL_ACTIVE, 'no'));
            if (!$isActive) {
                return false;
            }

            $mode = strtolower(self::get_option_string(self::OPTION_STATUS_CONTROL_AUTOCOMPLETE_MODE, ''));
            return in_array($mode, ['all', 'yes', '1', 'enabled'], true);
        }

        /**
         * Return current auto-complete scope.
         */
        private static function get_autocomplete_scope(): string {
            return self::sanitize_autocomplete_scope(self::get_option_string(self::OPTION_AUTOCOMPLETE_SCOPE, 'legacy'));
        }

        /**
         * Return true when order contains only virtual products.
         */
        private static function order_has_only_virtual_products(WC_Order $order): bool {
            $hasItems = false;

            foreach ($order->get_items('line_item') as $item) {
                if (!$item instanceof WC_Order_Item_Product) {
                    continue;
                }

                $product = $item->get_product();
                if (!$product instanceof WC_Product) {
                    return false;
                }

                $hasItems = true;
                if (!$product->is_virtual()) {
                    return false;
                }
            }

            return $hasItems;
        }

        /**
         * Determine if a concrete order should be auto-completed.
         */
        private static function should_autocomplete_order(WC_Order $order): bool {
            if (!self::is_feature_enabled(self::FEATURE_ORDER_AUTOCOMPLETE)) {
                return false;
            }

            $scope = self::get_autocomplete_scope();
            if ($scope === 'all_paid') {
                return true;
            }

            if ($scope === 'virtual_only') {
                return self::order_has_only_virtual_products($order);
            }

            return self::should_autocomplete_orders_legacy();
        }

        /**
         * Handle payment-complete event and auto-complete order when enabled.
         */
        public static function maybe_autocomplete_order(int $orderId): void {
            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                return;
            }

            if (!self::should_autocomplete_order($order)) {
                return;
            }

            self::set_completed_if_possible($order);
        }

        /**
         * Handle processing-status event and auto-complete order when enabled.
         *
         * @param int $orderId WooCommerce order ID.
         * @param mixed $order Order object from hook callback when available.
         */
        public static function maybe_autocomplete_order_from_processing(int $orderId, $order): void {
            if (!$order instanceof WC_Order) {
                $order = wc_get_order($orderId);
                if (!$order instanceof WC_Order) {
                    return;
                }
            }

            if (!self::should_autocomplete_order($order)) {
                return;
            }

            self::set_completed_if_possible($order);
        }

        /**
         * Complete order only when current status is not final.
         *
         * This avoids overriding cancelled/failed/refunded or already completed
         * orders while still preserving the legacy auto-complete behavior.
         */
        private static function set_completed_if_possible(WC_Order $order): void {
            if ($order->has_status(['completed', 'cancelled', 'failed', 'refunded'])) {
                return;
            }

            $order->update_status(
                'completed',
                'Order auto-completed by Medevent WooCommerce Customizations.',
                true
            );
        }

        /**
         * Disable product gallery zoom/slider/lightbox when enabled.
         */
        public static function maybe_disable_product_gallery_features(): void {
            if (!self::is_feature_enabled(self::FEATURE_DISABLE_PRODUCT_ZOOM)) {
                return;
            }

            remove_theme_support('wc-product-gallery-zoom');
            remove_theme_support('wc-product-gallery-slider');
            remove_theme_support('wc-product-gallery-lightbox');
        }

        /**
         * Load compatibility layer for WooCommerce Checkout Manager replacement.
         */
        private static function bootstrap_wooccm_compatibility(): void {
            if (!self::is_feature_enabled(self::FEATURE_WOOCCM_COMPAT)) {
                return;
            }

            if (class_exists('\QuadLayers\WOOCCM\Plugin', false)) {
                return;
            }

            if (is_readable(self::WOOCCM_COMPAT_FILE)) {
                require_once self::WOOCCM_COMPAT_FILE;
            }

            if (!defined('WOOCCM_PLUGIN_NAME')) {
                define('WOOCCM_PLUGIN_NAME', 'WooCommerce Checkout Manager');
            }
            if (!defined('WOOCCM_PLUGIN_VERSION')) {
                define('WOOCCM_PLUGIN_VERSION', 'compat');
            }
            if (!defined('WOOCCM_PLUGIN_FILE')) {
                define('WOOCCM_PLUGIN_FILE', __FILE__);
            }
            if (!defined('WOOCCM_PLUGIN_DIR')) {
                define('WOOCCM_PLUGIN_DIR', __DIR__ . DIRECTORY_SEPARATOR);
            }
            if (!defined('WOOCCM_PLUGIN_BASENAME')) {
                define('WOOCCM_PLUGIN_BASENAME', plugin_basename(__FILE__));
            }
            if (!defined('WOOCCM_PREFIX')) {
                define('WOOCCM_PREFIX', 'wooccm');
            }
            if (!defined('WOOCCM_DEVELOPER')) {
                define('WOOCCM_DEVELOPER', false);
            }
        }

        /**
         * Return true if WOOCCM compatibility is available and enabled.
         */
        private static function should_use_wooccm_compatibility(): bool {
            if (!self::is_feature_enabled(self::FEATURE_WOOCCM_COMPAT)) {
                return false;
            }

            // If original Checkout Manager is active, avoid duplicate hooks.
            if (class_exists('\QuadLayers\WOOCCM\Controller\Field')) {
                return false;
            }

            self::bootstrap_wooccm_compatibility();

            return class_exists('\QuadLayers\WOOCCM\Plugin') && method_exists('\QuadLayers\WOOCCM\Plugin', 'instance');
        }

        /**
         * Return true when WOOCCM option requires forcing shipping address.
         */
        public static function maybe_force_shipping_address_from_wooccm(bool $value): bool {
            if (!self::should_use_wooccm_compatibility()) {
                return $value;
            }

            if (self::is_yes((string) get_option('wooccm_checkout_force_shipping_address', 'no'))) {
                return true;
            }

            return $value;
        }

        /**
         * Apply WOOCCM compatible checkout fields from stored options.
         *
         * @param array<string, mixed> $fields
         * @return array<string, mixed>
         */
        public static function maybe_apply_wooccm_checkout_fields(array $fields): array {
            if (!self::should_use_wooccm_compatibility()) {
                return $fields;
            }

            $models = self::get_wooccm_models();
            if (empty($models)) {
                return $fields;
            }

            if (isset($models['billing'])) {
                if (!isset($fields['billing']) || !is_array($fields['billing'])) {
                    $fields['billing'] = [];
                }
                $fields['billing'] = self::merge_wooccm_fields($fields['billing'], (array) $models['billing']->get_fields());
            }

            if (isset($models['shipping'])) {
                if (!isset($fields['shipping']) || !is_array($fields['shipping'])) {
                    $fields['shipping'] = [];
                }
                $fields['shipping'] = self::merge_wooccm_fields($fields['shipping'], (array) $models['shipping']->get_fields());
            }

            if (isset($models['additional'])) {
                if (!isset($fields['order']) || !is_array($fields['order'])) {
                    $fields['order'] = [];
                }
                $fields['order'] = self::merge_wooccm_fields($fields['order'], (array) $models['additional']->get_fields());
            }

            if (isset($fields['order']['order_comments'])) {
                $notesLabel = (string) get_option('wooccm_checkout_order_notes_label', '');
                $notesPlaceholder = (string) get_option('wooccm_checkout_order_notes_placeholder', '');

                if ($notesLabel !== '') {
                    $fields['order']['order_comments']['label'] = $notesLabel;
                }

                if ($notesPlaceholder !== '') {
                    $fields['order']['order_comments']['placeholder'] = $notesPlaceholder;
                }
            }

            if (self::is_yes((string) get_option('wooccm_checkout_remove_order_notes', 'no'))) {
                unset($fields['order']['order_comments']);
            }

            return $fields;
        }

        /**
         * Validate compatible WOOCCM text/textarea minlength rules.
         */
        public static function maybe_validate_wooccm_checkout_fields(): void {
            if (!self::should_use_wooccm_compatibility()) {
                return;
            }

            if (
                !isset($_POST['woocommerce-process-checkout-nonce']) ||
                !wp_verify_nonce(wc_clean(wp_unslash($_POST['woocommerce-process-checkout-nonce'])), 'woocommerce-process_checkout')
            ) {
                return;
            }

            $models = self::get_wooccm_models();
            if (empty($models)) {
                return;
            }

            $validateShipping = self::is_yes((string) get_option('wooccm_checkout_force_shipping_address', 'no'))
                || !empty($_POST['ship_to_different_address']);

            if (isset($models['billing'])) {
                foreach ((array) $models['billing']->get_fields() as $field) {
                    self::validate_wooccm_field($field);
                }
            }

            if ($validateShipping && isset($models['shipping'])) {
                foreach ((array) $models['shipping']->get_fields() as $field) {
                    self::validate_wooccm_field($field);
                }
            }

            if (isset($models['additional'])) {
                foreach ((array) $models['additional']->get_fields() as $field) {
                    self::validate_wooccm_field($field);
                }
            }
        }

        /**
         * Save WOOCCM-compatible custom checkout fields to order meta.
         *
         * @param array<string, mixed> $data
         */
        public static function maybe_save_wooccm_checkout_fields(WC_Order $order, array $data): void {
            if (!self::should_use_wooccm_compatibility()) {
                return;
            }

            $models = self::get_wooccm_models();
            if (empty($models)) {
                return;
            }

            foreach ($models as $group => $model) {
                foreach ((array) $model->get_fields() as $field) {
                    if (!is_array($field)) {
                        continue;
                    }

                    if (!empty($field['disabled'])) {
                        continue;
                    }

                    $fieldKey = isset($field['key']) ? (string) $field['key'] : '';
                    if ($fieldKey === '' || !array_key_exists($fieldKey, $data)) {
                        continue;
                    }

                    if (($group === 'billing' || $group === 'shipping') && self::is_core_billing_shipping_field($fieldKey)) {
                        continue;
                    }

                    $value = self::sanitize_wooccm_field_value($field, $data[$fieldKey]);
                    if ($value === '') {
                        continue;
                    }

                    $order->update_meta_data('_' . $fieldKey, $value);
                }
            }
        }

        /**
         * Return WOOCCM models from active plugin or compatibility shim.
         *
         * @return array<string, object>
         */
        private static function get_wooccm_models(): array {
            if (!self::should_use_wooccm_compatibility()) {
                return [];
            }

            $plugin = \QuadLayers\WOOCCM\Plugin::instance();
            if (!is_object($plugin)) {
                return [];
            }

            $models = [];
            foreach (['billing', 'shipping', 'additional'] as $group) {
                if (isset($plugin->{$group}) && is_object($plugin->{$group}) && method_exists($plugin->{$group}, 'get_fields')) {
                    $models[$group] = $plugin->{$group};
                }
            }

            return $models;
        }

        /**
         * Merge compatible WOOCCM fields into a WooCommerce checkout field set.
         *
         * @param array<string, mixed> $baseFields
         * @param array<string, mixed> $wooccmFields
         * @return array<string, mixed>
         */
        private static function merge_wooccm_fields(array $baseFields, array $wooccmFields): array {
            foreach ($wooccmFields as $field) {
                if (!is_array($field)) {
                    continue;
                }

                $fieldKey = isset($field['key']) ? (string) $field['key'] : '';
                if ($fieldKey === '') {
                    continue;
                }

                if (!empty($field['disabled'])) {
                    unset($baseFields[$fieldKey]);
                    continue;
                }

                $existing = isset($baseFields[$fieldKey]) && is_array($baseFields[$fieldKey]) ? $baseFields[$fieldKey] : [];
                $mapped = self::map_wooccm_field($field, $existing);
                if ($mapped === null) {
                    continue;
                }

                $baseFields[$fieldKey] = $mapped;
            }

            return $baseFields;
        }

        /**
         * Map a WOOCCM field array to WooCommerce checkout field format.
         *
         * @param array<string, mixed> $field
         * @param array<string, mixed> $existing
         * @return array<string, mixed>|null
         */
        private static function map_wooccm_field(array $field, array $existing): ?array {
            $key = isset($field['key']) ? trim((string) $field['key']) : '';
            if ($key === '') {
                return null;
            }

            $type = strtolower((string) ($field['type'] ?? 'text'));
            if (in_array($type, ['heading', 'button', 'message', 'file', 'colorpicker'], true)) {
                return null;
            }

            if (in_array($type, ['multiselect', 'multicheckbox'], true)) {
                $type = 'select';
            }

            if (!in_array($type, ['text', 'textarea', 'email', 'tel', 'password', 'select', 'radio', 'checkbox', 'number', 'date', 'time', 'country', 'state'], true)) {
                $type = 'text';
            }

            $options = self::normalize_wooccm_field_options($field);
            if (in_array($type, ['select', 'radio'], true) && empty($options)) {
                return null;
            }

            $classes = [];
            if (isset($field['class']) && is_array($field['class'])) {
                foreach ($field['class'] as $className) {
                    if (!is_scalar($className)) {
                        continue;
                    }

                    $cleanClass = sanitize_html_class((string) $className);
                    if ($cleanClass !== '') {
                        $classes[] = $cleanClass;
                    }
                }
            }

            $position = isset($field['position']) ? trim((string) $field['position']) : '';
            if ($position !== '' && !in_array($position, $classes, true)) {
                $classes[] = $position;
            }

            if (empty($classes)) {
                $classes[] = 'form-row-wide';
            }

            $priority = isset($field['order']) ? ((int) $field['order']) * 10 : 0;
            if ($priority <= 0) {
                $priority = isset($existing['priority']) ? (int) $existing['priority'] : 999;
            }

            $customAttributes = isset($existing['custom_attributes']) && is_array($existing['custom_attributes'])
                ? $existing['custom_attributes']
                : [];

            $maxlength = isset($field['maxlength']) ? (int) $field['maxlength'] : 0;
            $minlength = isset($field['minlength']) ? (int) $field['minlength'] : 0;
            if ($maxlength > 0) {
                $customAttributes['maxlength'] = $maxlength;
            }
            if ($minlength > 0) {
                $customAttributes['minlength'] = $minlength;
            }

            $autocomplete = isset($field['autocomplete']) ? trim((string) $field['autocomplete']) : '';
            if ($autocomplete !== '') {
                $customAttributes['autocomplete'] = $autocomplete;
            }

            $mapped = $existing;
            $mapped['type'] = $type;
            $mapped['key'] = $key;
            $mapped['label'] = isset($field['label']) && trim((string) $field['label']) !== ''
                ? (string) $field['label']
                : (string) ($existing['label'] ?? '');
            $mapped['placeholder'] = isset($field['placeholder']) ? (string) $field['placeholder'] : (string) ($existing['placeholder'] ?? '');
            $mapped['description'] = isset($field['description']) ? (string) $field['description'] : (string) ($existing['description'] ?? '');
            $mapped['required'] = !empty($field['required']);
            $mapped['class'] = $classes;
            $mapped['priority'] = $priority;
            $mapped['default'] = isset($field['default']) ? $field['default'] : ($existing['default'] ?? '');
            $mapped['custom_attributes'] = $customAttributes;
            $mapped['validate'] = isset($existing['validate']) && is_array($existing['validate']) ? $existing['validate'] : [];
            $mapped['input_class'] = isset($existing['input_class']) && is_array($existing['input_class']) ? $existing['input_class'] : [];
            $mapped['label_class'] = isset($existing['label_class']) && is_array($existing['label_class']) ? $existing['label_class'] : [];
            $mapped['maxlength'] = $maxlength > 0 ? $maxlength : null;
            $mapped['minlength'] = $minlength > 0 ? $minlength : null;

            if (!empty($options)) {
                $mapped['options'] = $options;
            }

            return $mapped;
        }

        /**
         * Normalize WOOCCM field options array.
         *
         * @param array<string, mixed> $field
         * @return array<string, string>
         */
        private static function normalize_wooccm_field_options(array $field): array {
            $normalized = [];
            if (!isset($field['options']) || !is_array($field['options'])) {
                return $normalized;
            }

            foreach ($field['options'] as $option) {
                if (is_array($option)) {
                    $label = isset($option['label']) ? trim((string) $option['label']) : '';
                    if ($label === '') {
                        continue;
                    }
                    $normalized[$label] = $label;
                    continue;
                }

                if (!is_scalar($option)) {
                    continue;
                }

                $label = trim((string) $option);
                if ($label === '') {
                    continue;
                }

                $normalized[$label] = $label;
            }

            return $normalized;
        }

        /**
         * Validate one WOOCCM field against posted data.
         *
         * @param array<string, mixed> $field
         */
        private static function validate_wooccm_field(array $field): void {
            if (!empty($field['disabled'])) {
                return;
            }

            $type = isset($field['type']) ? (string) $field['type'] : '';
            if (!in_array($type, ['text', 'textarea'], true)) {
                return;
            }

            $fieldKey = isset($field['key']) ? (string) $field['key'] : '';
            if ($fieldKey === '' || !isset($_POST[$fieldKey])) {
                return;
            }

            $rawValue = wc_clean(wp_unslash($_POST[$fieldKey]));
            if (is_array($rawValue)) {
                $rawValue = implode('', array_map('strval', $rawValue));
            }

            $value = trim((string) $rawValue);
            $minlength = isset($field['minlength']) ? (int) $field['minlength'] : 0;
            if ($minlength > 0 && $value !== '' && strlen($value) < $minlength) {
                $label = isset($field['label']) && $field['label'] !== '' ? (string) $field['label'] : $fieldKey;
                wc_add_notice(sprintf('%s requires at least %d characters', $label, $minlength), 'error');
            }
        }

        /**
         * Sanitize field value before saving to order meta.
         *
         * @param array<string, mixed> $field
         * @param mixed $value
         */
        private static function sanitize_wooccm_field_value(array $field, $value): string {
            $type = isset($field['type']) ? (string) $field['type'] : 'text';

            if (is_array($value)) {
                $clean = array_map(
                    static function ($item): string {
                        return sanitize_text_field((string) $item);
                    },
                    $value
                );
                return trim(implode(', ', $clean));
            }

            if (!is_scalar($value)) {
                return '';
            }

            $value = (string) $value;
            if ($type === 'textarea') {
                return trim((string) wp_kses_post($value));
            }

            return trim(sanitize_text_field($value));
        }

        /**
         * Return true if key belongs to native WooCommerce billing/shipping fields.
         */
        private static function is_core_billing_shipping_field(string $key): bool {
            static $coreKeys = [
                'billing_first_name',
                'billing_last_name',
                'billing_company',
                'billing_address_1',
                'billing_address_2',
                'billing_city',
                'billing_state',
                'billing_postcode',
                'billing_country',
                'billing_email',
                'billing_phone',
                'shipping_first_name',
                'shipping_last_name',
                'shipping_company',
                'shipping_address_1',
                'shipping_address_2',
                'shipping_city',
                'shipping_state',
                'shipping_postcode',
                'shipping_country',
            ];

            return in_array($key, $coreKeys, true);
        }

        /**
         * Read and normalize legacy PDF invoice settings.
         *
         * @return array<string, mixed>
         */
        private static function get_pdf_invoice_settings(): array {
            $defaults = [
                'create_invoice' => 'completed',
                'link_thanks' => 'false',
                'sequential' => 'true',
                'start_number' => '1',
                'annual_restart' => 'FALSE',
                'padding' => '',
                'pdf_prefix' => '',
                'pdf_sufix' => '',
                'pdf_date' => 'completed',
                'pdf_date_format' => (string) get_option('date_format', 'Y-m-d'),
                'paper_size' => 'A4',
                'paper_orientation' => 'portrait',
                'enable_remote' => 'false',
                'enable_subsetting' => 'true',
                'attach_multiple' => [],
                'pdf_company_name' => (string) get_bloginfo('name'),
                'pdf_company_details' => '',
                'pdf_registered_name' => '',
                'pdf_registered_address' => '',
                'pdf_company_number' => '',
                'pdf_tax_number' => '',
                'logo_file' => '',
                'pdf_filename' => '',
            ];

            $raw = get_option(self::OPTION_PDF_INVOICE_SETTINGS, []);
            $settings = is_array($raw) ? array_merge($defaults, $raw) : $defaults;

            if (!is_array($settings['attach_multiple'])) {
                $settings['attach_multiple'] = [];
            }

            return $settings;
        }

        /**
         * Determine status values that should trigger invoice creation.
         *
         * @param array<string, mixed> $settings
         * @return array<int, string>
         */
        private static function invoice_creation_statuses(array $settings): array {
            $createInvoice = strtolower((string) ($settings['create_invoice'] ?? 'completed'));

            if ($createInvoice === 'on-hold') {
                $statuses = ['on-hold', 'pending', 'processing', 'completed'];
            } elseif ($createInvoice === 'pending') {
                $statuses = ['pending', 'processing', 'completed'];
            } elseif ($createInvoice === 'processing') {
                $statuses = ['processing', 'completed'];
            } else {
                $statuses = ['completed'];
            }

            $statuses = apply_filters('pdf_invoice_order_status_array', $statuses);
            $normalized = [];
            foreach ((array) $statuses as $status) {
                $status = strtolower(trim((string) $status));
                if ($status !== '') {
                    $normalized[] = $status;
                }
            }

            return array_values(array_unique($normalized));
        }

        /**
         * Return true if invoice creation should happen for status.
         *
         * @param array<string, mixed> $settings
         */
        private static function should_create_invoice_for_status(string $status, array $settings): bool {
            return in_array(strtolower($status), self::invoice_creation_statuses($settings), true);
        }

        /**
         * Handle invoice creation when order status changes.
         *
         * @param mixed $order Order object provided by the hook when available.
         */
        public static function maybe_create_invoice_on_status_change(int $orderId, string $fromStatus, string $toStatus, $order): void {
            if (!self::is_feature_enabled(self::FEATURE_PDF_INVOICES)) {
                return;
            }

            $settings = self::get_pdf_invoice_settings();
            if (!self::should_create_invoice_for_status($toStatus, $settings)) {
                return;
            }

            if (!$order instanceof WC_Order) {
                $order = wc_get_order($orderId);
                if (!$order instanceof WC_Order) {
                    return;
                }
            }

            self::ensure_invoice_meta($order, $settings);
        }

        /**
         * Handle payment complete event for orders that do not trigger status hook.
         */
        public static function maybe_create_invoice_on_payment_complete(int $orderId): void {
            if (!self::is_feature_enabled(self::FEATURE_PDF_INVOICES)) {
                return;
            }

            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                return;
            }

            $settings = self::get_pdf_invoice_settings();
            $status = strtolower((string) $order->get_status());
            if (!self::should_create_invoice_for_status($status, $settings)) {
                return;
            }

            self::ensure_invoice_meta($order, $settings);
        }

        /**
         * Ensure invoice metadata exists for the order.
         *
         * @param array<string, mixed> $settings
         */
        private static function ensure_invoice_meta(WC_Order $order, array $settings): void {
            $orderId = (int) $order->get_id();
            if ($orderId <= 0) {
                return;
            }

            $invoiceDate = self::ensure_invoice_date($order, $settings);
            $existingInvoiceNumber = get_post_meta($orderId, self::META_INVOICE_NUMBER, true);
            if ($existingInvoiceNumber !== '' && $existingInvoiceNumber !== null) {
                return;
            }

            $nextInvoice = self::next_invoice_number($settings, $orderId);
            $displayNumber = self::format_invoice_display_number($nextInvoice, $settings, $invoiceDate);

            update_post_meta($orderId, self::META_INVOICE_NUMBER, $nextInvoice);
            update_post_meta($orderId, self::META_INVOICE_NUMBER_DISPLAY, $displayNumber);

            $invoiceMeta = [
                'invoice_created' => current_time('mysql'),
                'invoice_date' => get_post_meta($orderId, self::META_INVOICE_DATE, true),
                'invoice_number' => get_post_meta($orderId, self::META_INVOICE_NUMBER, true),
                'invoice_number_display' => get_post_meta($orderId, self::META_INVOICE_NUMBER_DISPLAY, true),
                'pdf_company_name' => (string) ($settings['pdf_company_name'] ?? ''),
                'pdf_company_information' => (string) ($settings['pdf_company_details'] ?? ''),
                'pdf_registered_name' => (string) ($settings['pdf_registered_name'] ?? ''),
                'pdf_registered_office' => (string) ($settings['pdf_registered_address'] ?? ''),
                'pdf_company_number' => (string) ($settings['pdf_company_number'] ?? ''),
                'pdf_tax_number' => (string) ($settings['pdf_tax_number'] ?? ''),
            ];
            update_post_meta($orderId, self::META_INVOICE_META, $invoiceMeta);

            $order->add_order_note(
                sprintf('Invoice number %s created by Medevent WooCommerce Customizations.', $displayNumber),
                false,
                false
            );
        }

        /**
         * Ensure invoice date exists and return it in mysql datetime format.
         *
         * @param array<string, mixed> $settings
         */
        private static function ensure_invoice_date(WC_Order $order, array $settings): string {
            $orderId = (int) $order->get_id();
            $invoiceDate = (string) get_post_meta($orderId, self::META_INVOICE_DATE, true);
            if ($invoiceDate !== '') {
                return $invoiceDate;
            }

            $mode = strtolower((string) ($settings['pdf_date'] ?? 'completed'));
            if ($mode === 'completed') {
                $invoiceDate = current_time('mysql');
            } else {
                $createdDate = $order->get_date_created();
                if ($createdDate instanceof WC_DateTime) {
                    $invoiceDate = $createdDate->date('Y-m-d H:i:s');
                } else {
                    $invoiceDate = current_time('mysql');
                }
            }

            update_post_meta($orderId, self::META_INVOICE_DATE, $invoiceDate);
            return $invoiceDate;
        }

        /**
         * Compute next invoice number according to legacy sequential settings.
         *
         * @param array<string, mixed> $settings
         */
        private static function next_invoice_number(array $settings, int $orderId): int {
            if (!self::is_yes((string) ($settings['sequential'] ?? 'true'))) {
                return max(1, $orderId);
            }

            $startNumber = absint((string) ($settings['start_number'] ?? '1'));
            if ($startNumber <= 0) {
                $startNumber = 1;
            }

            $nextInvoice = absint((string) get_option(self::OPTION_PDF_CURRENT_INVOICE, '0'));
            if ($nextInvoice > 0) {
                $nextInvoice++;
            } else {
                global $wpdb;
                $maxInvoice = (int) $wpdb->get_var(
                    $wpdb->prepare(
                        "SELECT MAX(CAST(meta_value AS UNSIGNED)) FROM {$wpdb->postmeta} WHERE meta_key = %s",
                        self::META_INVOICE_NUMBER
                    )
                );

                if ($maxInvoice > 0) {
                    $nextInvoice = $maxInvoice + 1;
                } else {
                    $nextInvoice = $startNumber;
                }
            }

            $annualRestartEnabled = strtoupper((string) ($settings['annual_restart'] ?? 'FALSE')) === 'TRUE';
            if ($annualRestartEnabled) {
                $currentYear = (string) get_option(self::OPTION_PDF_CURRENT_YEAR, '');
                $thisYear = wp_date('Y');
                if ($currentYear !== '' && $currentYear !== $thisYear) {
                    $nextInvoice = 1;
                }
            }

            update_option(self::OPTION_PDF_CURRENT_INVOICE, $nextInvoice);
            update_option(self::OPTION_PDF_CURRENT_YEAR, wp_date('Y'));

            return max(1, $nextInvoice);
        }

        /**
         * Build formatted invoice number display value.
         *
         * @param array<string, mixed> $settings
         */
        private static function format_invoice_display_number(
            int $nextInvoice,
            array $settings,
            string $invoiceDate
        ): string {
            $invoiceTimestamp = strtotime($invoiceDate);
            if ($invoiceTimestamp === false) {
                $invoiceTimestamp = time();
            }

            $invoiceDateToken = wp_date('Y-m-d', $invoiceTimestamp, wp_timezone());
            $replacements = [
                '{{D}}' => wp_date('j', $invoiceTimestamp, wp_timezone()),
                '{{DD}}' => wp_date('d', $invoiceTimestamp, wp_timezone()),
                '{{M}}' => wp_date('n', $invoiceTimestamp, wp_timezone()),
                '{{MM}}' => wp_date('m', $invoiceTimestamp, wp_timezone()),
                '{{YY}}' => wp_date('y', $invoiceTimestamp, wp_timezone()),
                '{{yy}}' => wp_date('y', $invoiceTimestamp, wp_timezone()),
                '{{YYYY}}' => wp_date('Y', $invoiceTimestamp, wp_timezone()),
                '{{H}}' => wp_date('G', $invoiceTimestamp, wp_timezone()),
                '{{HH}}' => wp_date('H', $invoiceTimestamp, wp_timezone()),
                '{{N}}' => wp_date('i', $invoiceTimestamp, wp_timezone()),
                '{{S}}' => wp_date('s', $invoiceTimestamp, wp_timezone()),
                '{{year}}' => wp_date('Y', $invoiceTimestamp, wp_timezone()),
                '{{YEAR}}' => wp_date('Y', $invoiceTimestamp, wp_timezone()),
                '{{invoicedate}}' => $invoiceDateToken,
                '{{INVOICEDATE}}' => $invoiceDateToken,
                '{D}' => wp_date('j', $invoiceTimestamp, wp_timezone()),
                '{DD}' => wp_date('d', $invoiceTimestamp, wp_timezone()),
                '{M}' => wp_date('n', $invoiceTimestamp, wp_timezone()),
                '{MM}' => wp_date('m', $invoiceTimestamp, wp_timezone()),
                '{YY}' => wp_date('y', $invoiceTimestamp, wp_timezone()),
                '{yy}' => wp_date('y', $invoiceTimestamp, wp_timezone()),
                '{YYYY}' => wp_date('Y', $invoiceTimestamp, wp_timezone()),
                '{H}' => wp_date('G', $invoiceTimestamp, wp_timezone()),
                '{HH}' => wp_date('H', $invoiceTimestamp, wp_timezone()),
                '{N}' => wp_date('i', $invoiceTimestamp, wp_timezone()),
                '{S}' => wp_date('s', $invoiceTimestamp, wp_timezone()),
                '{year}' => wp_date('Y', $invoiceTimestamp, wp_timezone()),
                '{YEAR}' => wp_date('Y', $invoiceTimestamp, wp_timezone()),
                '{invoicedate}' => $invoiceDateToken,
                '{INVOICEDATE}' => $invoiceDateToken,
            ];

            $prefix = str_replace(array_keys($replacements), $replacements, (string) ($settings['pdf_prefix'] ?? ''));
            $suffix = str_replace(array_keys($replacements), $replacements, (string) ($settings['pdf_sufix'] ?? ''));

            $padding = (string) ($settings['padding'] ?? '');
            $numberPart = (string) $nextInvoice;
            if ($padding !== '') {
                $numberPart = str_pad($numberPart, strlen($padding), '0', STR_PAD_LEFT);
            }

            $display = $prefix . $numberPart . $suffix;
            return $display;
        }

        /**
         * Add invoice download action to My Account orders table.
         *
         * @param array<string, mixed> $actions
         * @param mixed $order
         * @return array<string, mixed>
         */
        public static function add_my_account_invoice_action(array $actions, $order): array {
            if (!self::is_feature_enabled(self::FEATURE_PDF_INVOICES)) {
                return $actions;
            }

            if (!$order instanceof WC_Order) {
                return $actions;
            }

            $settings = self::get_pdf_invoice_settings();
            if (self::should_create_invoice_for_status((string) $order->get_status(), $settings)) {
                self::ensure_invoice_meta($order, $settings);
            }

            $orderId = (int) $order->get_id();
            $invoiceNumber = (string) get_post_meta($orderId, self::META_INVOICE_NUMBER, true);
            if ($invoiceNumber === '') {
                return $actions;
            }

            $url = add_query_arg('pdfid', $orderId, $order->get_view_order_url());
            $actions['pdf'] = [
                'url' => $url,
                'name' => (string) apply_filters('woocommerce_pdf_my_account_button_label', 'PDF Invoice'),
            ];

            return $actions;
        }

        /**
         * Render Thank You page invoice link if enabled in legacy settings.
         */
        public static function maybe_render_thankyou_invoice_link(int $orderId): void {
            if (!self::is_feature_enabled(self::FEATURE_PDF_INVOICES)) {
                return;
            }

            $settings = self::get_pdf_invoice_settings();
            if (!self::is_yes((string) ($settings['link_thanks'] ?? 'false'))) {
                return;
            }

            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                return;
            }

            if (self::should_create_invoice_for_status((string) $order->get_status(), $settings)) {
                self::ensure_invoice_meta($order, $settings);
            }

            $displayNumber = (string) get_post_meta($orderId, self::META_INVOICE_NUMBER_DISPLAY, true);
            if ($displayNumber === '') {
                return;
            }

            $url = esc_url(add_query_arg('pdfid', $orderId, $order->get_view_order_url()));
            $html = '<p class="pdf-download">Download your invoice : <a href="' . $url . '">' . esc_html($displayNumber) . '</a></p>';
            echo apply_filters('pdf_invoice_invoice_link_thanks', $html, $orderId);
        }

        /**
         * Check URL query and stream invoice for allowed users.
         */
        public static function maybe_stream_invoice_from_request(): void {
            if (!self::is_feature_enabled(self::FEATURE_PDF_INVOICES)) {
                return;
            }

            $requestId = 0;
            if (isset($_GET['pdfid'])) {
                $requestId = absint((string) $_GET['pdfid']);
            } elseif (isset($_GET['lasid_pdf_invoice'])) {
                $requestId = absint((string) $_GET['lasid_pdf_invoice']);
            }

            if ($requestId <= 0) {
                return;
            }

            $order = wc_get_order($requestId);
            if (!$order instanceof WC_Order) {
                return;
            }

            if (!self::current_user_can_download_invoice($order)) {
                wp_die('You are not allowed to download this invoice.', 'Forbidden', ['response' => 403]);
            }

            $settings = self::get_pdf_invoice_settings();
            self::ensure_invoice_meta($order, $settings);

            $pdfBinary = self::render_invoice_pdf_binary($order);
            if ($pdfBinary !== '') {
                $filename = self::build_invoice_filename($order, $settings);
                nocache_headers();
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="' . basename($filename) . '"');
                header('Content-Length: ' . strlen($pdfBinary));
                echo $pdfBinary;
                exit;
            }

            self::log_pdf_invoice_warning(
                'Invoice download request failed because PDF output was empty.',
                ['order_id' => $order->get_id()]
            );
            wp_die('No se pudo generar el PDF de la factura. Revisa el log de WooCommerce.', 'PDF Error', ['response' => 500]);
        }

        /**
         * Verify current user can download requested invoice.
         */
        private static function current_user_can_download_invoice(WC_Order $order): bool {
            if (current_user_can('manage_woocommerce') || current_user_can('edit_shop_orders')) {
                return true;
            }

            if (is_admin()) {
                return false;
            }

            $currentUserId = get_current_user_id();
            if ($currentUserId <= 0) {
                return false;
            }

            $orderUserId = (int) $order->get_user_id();
            $orderUserId = (int) apply_filters(
                'pdf_invoice_download_user_id',
                $orderUserId,
                wp_get_current_user(),
                $order->get_id()
            );

            return $orderUserId > 0 && $currentUserId === $orderUserId;
        }

        /**
         * Attach generated invoice PDF to configured WooCommerce emails.
         *
         * @param mixed $attachments
         * @param mixed $emailId
         * @param mixed $order
         * @param mixed $email
         * @return array<int, string>
         */
        public static function maybe_attach_invoice_pdf($attachments, $emailId, $order, $email = null): array {
            $attachments = is_array($attachments) ? $attachments : [];
            if (!self::is_feature_enabled(self::FEATURE_PDF_INVOICES)) {
                return $attachments;
            }

            $emailId = is_scalar($emailId) ? (string) $emailId : '';
            if ($emailId === '') {
                return $attachments;
            }

            $resolvedOrder = self::resolve_order_from_email_attachment_hook($order, $email);
            if (!$resolvedOrder instanceof WC_Order) {
                return $attachments;
            }

            if (!extension_loaded('iconv') || !extension_loaded('mbstring')) {
                self::log_pdf_invoice_warning(
                    'Skipping invoice attachment because iconv or mbstring is not available.',
                    [
                        'order_id' => $resolvedOrder->get_id(),
                        'email_id' => $emailId,
                    ]
                );
                return $attachments;
            }

            $settings = self::get_pdf_invoice_settings();
            $emailIds = ['customer_completed_order', 'customer_completed_renewal_order'];
            foreach ((array) $settings['attach_multiple'] as $configuredEmailId) {
                $configuredEmailId = trim((string) $configuredEmailId);
                if ($configuredEmailId !== '') {
                    $emailIds[] = $configuredEmailId;
                }
            }

            $emailIds = array_values(array_unique($emailIds));
            $emailIds = apply_filters('pdf_invoice_email_ids', $emailIds, $resolvedOrder);

            // Extra fallback: attach for common customer/admin order emails if an invoice exists.
            if (get_post_meta($resolvedOrder->get_id(), self::META_INVOICE_NUMBER, true) !== '') {
                $emailIds = array_merge(
                    $emailIds,
                    ['customer_processing_order', 'customer_on_hold_order', 'customer_invoice', 'new_order']
                );
                $emailIds = array_values(array_unique($emailIds));
            }

            if (!in_array($emailId, (array) $emailIds, true)) {
                return $attachments;
            }

            self::ensure_invoice_meta($resolvedOrder, $settings);

            $pdfPath = self::generate_invoice_pdf($resolvedOrder);

            $pdfPath = apply_filters('pdf_invoice_modify_attachment', $pdfPath, $emailId, $resolvedOrder);

            if (is_string($pdfPath) && $pdfPath !== '' && is_file($pdfPath)) {
                $attachments[] = $pdfPath;
            } else {
                self::log_pdf_invoice_warning(
                    'Could not generate invoice PDF attachment for WooCommerce email.',
                    [
                        'order_id' => $resolvedOrder->get_id(),
                        'email_id' => $emailId,
                    ]
                );
            }

            return array_values(array_unique($attachments));
        }

        /**
         * Resolve order object from the variations used by email hooks.
         *
         * @param mixed $order
         * @param mixed $email
         */
        private static function resolve_order_from_email_attachment_hook($order, $email): ?WC_Order {
            if ($order instanceof WC_Order) {
                return $order;
            }

            if (is_numeric($order)) {
                $resolved = wc_get_order((int) $order);
                if ($resolved instanceof WC_Order) {
                    return $resolved;
                }
            }

            if (is_object($order) && method_exists($order, 'get_id')) {
                $resolved = wc_get_order((int) $order->get_id());
                if ($resolved instanceof WC_Order) {
                    return $resolved;
                }
            }

            if (is_object($email) && property_exists($email, 'object')) {
                $emailObject = $email->object;
                if ($emailObject instanceof WC_Order) {
                    return $emailObject;
                }

                if (is_numeric($emailObject)) {
                    $resolved = wc_get_order((int) $emailObject);
                    if ($resolved instanceof WC_Order) {
                        return $resolved;
                    }
                }

                if (is_object($emailObject) && method_exists($emailObject, 'get_id')) {
                    $resolved = wc_get_order((int) $emailObject->get_id());
                    if ($resolved instanceof WC_Order) {
                        return $resolved;
                    }
                }
            }

            return null;
        }

        /**
         * Generate invoice PDF binary.
         *
         * @return string Empty string when PDF generation is unavailable.
         */
        private static function render_invoice_pdf_binary(WC_Order $order): string {
            if (!extension_loaded('iconv') || !extension_loaded('mbstring')) {
                self::log_pdf_invoice_warning(
                    'PDF generation skipped because iconv or mbstring is not available.',
                    ['order_id' => $order->get_id()]
                );
                return '';
            }

            if (!self::load_bundled_dompdf()) {
                self::log_pdf_invoice_warning(
                    'PDF generation skipped because bundled Dompdf could not be loaded.',
                    ['order_id' => $order->get_id()]
                );
                return '';
            }

            $dompdfEngine = 'unknown';
            try {
                $dompdfClasses = self::resolve_dompdf_classes();
                if ($dompdfClasses === null) {
                    self::log_pdf_invoice_warning(
                        'PDF generation skipped because no compatible Dompdf classes are loaded.',
                        ['order_id' => $order->get_id()]
                    );
                    return '';
                }

                $settings = self::get_pdf_invoice_settings();
                $tempDir = self::ensure_runtime_pdf_temp_dir();
                if ($tempDir === '') {
                    self::log_pdf_invoice_warning(
                        'No writable runtime temp directory was found for Dompdf.',
                        ['order_id' => $order->get_id()]
                    );
                    return '';
                }

                $isRemoteEnabled = self::is_yes((string) ($settings['enable_remote'] ?? 'false'));
                $enableSubsetting = self::is_yes((string) ($settings['enable_subsetting'] ?? 'true'));

                $optionsClass = $dompdfClasses['options'];
                $dompdfClass = $dompdfClasses['dompdf'];
                $dompdfEngine = (string) $dompdfClasses['engine'];

                $options = new $optionsClass();
                $options->set([
                    'isRemoteEnabled' => $isRemoteEnabled,
                    'isHtml5ParserEnabled' => true,
                    'isFontSubsettingEnabled' => $enableSubsetting,
                    'enable_font_subsetting' => $enableSubsetting,
                    'tempDir' => $tempDir,
                    'logOutputFile' => $tempDir . DIRECTORY_SEPARATOR . 'log.htm',
                ]);

                $dompdf = new $dompdfClass();
                $dompdf->setOptions($options);

                $html = self::build_invoice_html($order, $settings);
                if (method_exists($dompdf, 'loadHtml')) {
                    $dompdf->loadHtml($html);
                } else {
                    $dompdf->load_html($html);
                }

                $paperSize = self::sanitize_paper_size((string) ($settings['paper_size'] ?? 'A4'));
                $orientation = self::sanitize_paper_orientation((string) ($settings['paper_orientation'] ?? 'portrait'));
                if (method_exists($dompdf, 'setPaper')) {
                    $dompdf->setPaper($paperSize, $orientation);
                } else {
                    $dompdf->set_paper($paperSize, $orientation);
                }

                $dompdf->render();
                $output = $dompdf->output();
                return is_string($output) ? $output : '';
            } catch (\Throwable $e) {
                self::log_pdf_invoice_warning(
                    'Primary PDF generation failed.',
                    [
                        'order_id' => $order->get_id(),
                        'engine' => $dompdfEngine,
                        'error' => $e->getMessage(),
                        'error_type' => get_class($e),
                        'error_file' => $e->getFile(),
                        'error_line' => $e->getLine(),
                        'trace_top' => self::summarize_exception_trace_top($e),
                    ]
                );
                return '';
            }
        }

        /**
         * Generate invoice PDF and return local path for email attachments.
         *
         * @return string Empty string when PDF generation is unavailable.
         */
        private static function generate_invoice_pdf(WC_Order $order): string {
            $pdfBinary = self::render_invoice_pdf_binary($order);
            if ($pdfBinary === '') {
                return '';
            }

            $settings = self::get_pdf_invoice_settings();
            $filename = self::build_invoice_filename($order, $settings);

            $tempDir = self::ensure_pdf_temp_dir();
            if ($tempDir !== '') {
                $filePath = $tempDir . DIRECTORY_SEPARATOR . $filename;
                $result = @file_put_contents($filePath, $pdfBinary);
                if ($result !== false && is_file($filePath)) {
                    return $filePath;
                }
            }

            $tmpFile = function_exists('wp_tempnam') ? wp_tempnam($filename) : tempnam(sys_get_temp_dir(), 'lasid_pdf_');
            if (is_string($tmpFile) && $tmpFile !== '') {
                $result = @file_put_contents($tmpFile, $pdfBinary);
                if ($result !== false && is_file($tmpFile)) {
                    return $tmpFile;
                }
            }

            self::log_pdf_invoice_warning(
                'Failed to persist generated PDF to a temporary file.',
                ['order_id' => $order->get_id()]
            );
            return '';
        }

        /**
         * Create temp directory used for invoice files.
         */
        private static function ensure_pdf_temp_dir(): string {
            $uploadDir = wp_upload_dir();
            if (!isset($uploadDir['basedir'])) {
                return '';
            }

            $dir = trailingslashit((string) $uploadDir['basedir']) . 'woocommerce_pdf_invoice';
            if (!wp_mkdir_p($dir)) {
                return '';
            }

            $indexFile = $dir . DIRECTORY_SEPARATOR . 'index.html';
            if (!is_file($indexFile)) {
                file_put_contents($indexFile, '');
            }

            $htaccessFile = $dir . DIRECTORY_SEPARATOR . '.htaccess';
            if (!is_file($htaccessFile)) {
                file_put_contents(
                    $htaccessFile,
                    "order allow,deny\n<Files ~ \"\\.(zip)$\">\n    allow from all\n</Files>"
                );
            }

            return $dir;
        }

        /**
         * Resolve a writable temp directory for Dompdf runtime files.
         */
        private static function ensure_runtime_pdf_temp_dir(): string {
            $uploadTemp = self::ensure_pdf_temp_dir();
            if ($uploadTemp !== '' && is_writable($uploadTemp)) {
                return $uploadTemp;
            }

            $baseTemp = function_exists('get_temp_dir') ? get_temp_dir() : sys_get_temp_dir();
            if (!is_string($baseTemp) || $baseTemp === '') {
                return '';
            }

            $runtimeDir = trailingslashit($baseTemp) . 'lasid_wc_pdf_runtime';
            if (!wp_mkdir_p($runtimeDir)) {
                return '';
            }

            return is_writable($runtimeDir) ? $runtimeDir : '';
        }

        /**
         * Build invoice filename according to legacy setting tokens.
         *
         * @param array<string, mixed> $settings
         */
        private static function build_invoice_filename(WC_Order $order, array $settings): string {
            $orderId = (int) $order->get_id();
            $template = trim((string) ($settings['pdf_filename'] ?? ''));
            if ($template === '') {
                $template = (string) get_bloginfo('name') . '-' . $orderId;
            }

            $invoiceDateRaw = (string) get_post_meta($orderId, self::META_INVOICE_DATE, true);
            $invoiceTimestamp = strtotime($invoiceDateRaw);
            if ($invoiceTimestamp === false) {
                $invoiceTimestamp = time();
            }

            $invoiceNumber = (string) get_post_meta($orderId, self::META_INVOICE_NUMBER_DISPLAY, true);
            if ($invoiceNumber === '') {
                $invoiceNumber = (string) $orderId;
            }

            $replacements = [
                '{{company}}' => (string) ($settings['pdf_company_name'] ?? get_bloginfo('name')),
                '{{invoicedate}}' => wp_date('Y-m-d', $invoiceTimestamp, wp_timezone()),
                '{{invoicenumber}}' => $invoiceNumber,
                '{{month}}' => wp_date('F', $invoiceTimestamp, wp_timezone()),
                '{{mon}}' => wp_date('M', $invoiceTimestamp, wp_timezone()),
                '{{year}}' => wp_date('Y', $invoiceTimestamp, wp_timezone()),
            ];

            $filename = str_replace(array_keys($replacements), array_values($replacements), $template);
            $filename = str_replace([' ', '/', "'", '"', '--', ','], ['-', '-', '', '', '-', ''], $filename);
            $filename = sanitize_file_name($filename);
            if ($filename === '') {
                $filename = 'invoice-' . $orderId;
            }
            if (substr($filename, -4) !== '.pdf') {
                $filename .= '.pdf';
            }

            return $filename;
        }

        /**
         * Render invoice HTML consumed by Dompdf.
         *
         * @param array<string, mixed> $settings
         */
        private static function build_invoice_html(WC_Order $order, array $settings): string {
            $orderId = (int) $order->get_id();
            $invoiceNumber = (string) get_post_meta($orderId, self::META_INVOICE_NUMBER_DISPLAY, true);
            if ($invoiceNumber === '') {
                $invoiceNumber = '#' . $orderId;
            }

            $invoiceDateRaw = (string) get_post_meta($orderId, self::META_INVOICE_DATE, true);
            $invoiceTimestamp = strtotime($invoiceDateRaw);
            if ($invoiceTimestamp === false) {
                $invoiceTimestamp = time();
            }

            $dateFormat = trim((string) ($settings['pdf_date_format'] ?? ''));
            if ($dateFormat === '') {
                $dateFormat = (string) get_option('date_format', 'Y-m-d');
            }
            $invoiceDate = wp_date($dateFormat, $invoiceTimestamp, wp_timezone());

            $companyName = trim((string) ($settings['pdf_company_name'] ?? ''));
            if ($companyName === '') {
                $companyName = (string) get_bloginfo('name');
            }

            $companyDetails = nl2br(esc_html((string) ($settings['pdf_company_details'] ?? '')));
            $registeredName = esc_html((string) ($settings['pdf_registered_name'] ?? ''));
            $registeredAddress = nl2br(esc_html((string) ($settings['pdf_registered_address'] ?? '')));
            $companyNumber = esc_html((string) ($settings['pdf_company_number'] ?? ''));
            $taxNumber = esc_html((string) ($settings['pdf_tax_number'] ?? ''));

            $logoUrl = esc_url((string) ($settings['logo_file'] ?? ''));
            $logoHtml = $logoUrl !== '' ? '<img class="logo" src="' . $logoUrl . '" alt="Logo" />' : '';

            $billingAddress = wp_kses_post($order->get_formatted_billing_address());
            if ($billingAddress === '') {
                $billingFallback = method_exists($order, 'get_formatted_billing_full_name')
                    ? (string) $order->get_formatted_billing_full_name()
                    : trim((string) $order->get_billing_first_name() . ' ' . (string) $order->get_billing_last_name());
                $billingAddress = esc_html($billingFallback);
            }

            $shippingAddress = wp_kses_post($order->get_formatted_shipping_address());
            if ($shippingAddress === '') {
                $shippingAddress = '-';
            }

            $itemRows = '';
            foreach ($order->get_items() as $item) {
                $name = esc_html($item->get_name());
                $qty = esc_html((string) $item->get_quantity());
                $subtotal = wp_kses_post($order->get_formatted_line_subtotal($item));
                $itemRows .= '<tr>'
                    . '<td>' . $name . '</td>'
                    . '<td class="qty">' . $qty . '</td>'
                    . '<td class="amount">' . $subtotal . '</td>'
                    . '</tr>';
            }
            if ($itemRows === '') {
                $itemRows = '<tr><td colspan="3">No line items.</td></tr>';
            }

            $totalsRows = '';
            foreach ($order->get_order_item_totals() as $total) {
                $label = esc_html((string) wp_strip_all_tags((string) ($total['label'] ?? '')));
                $value = wp_kses_post((string) ($total['value'] ?? ''));
                $totalsRows .= '<tr><th>' . $label . '</th><td>' . $value . '</td></tr>';
            }

            $registeredBlock = '';
            if ($registeredName !== '' || $registeredAddress !== '' || $companyNumber !== '' || $taxNumber !== '') {
                $registeredBlock = '<div class="registered">'
                    . '<h3>Registered Details</h3>'
                    . ($registeredName !== '' ? '<p><strong>Name:</strong> ' . $registeredName . '</p>' : '')
                    . ($registeredAddress !== '' ? '<p><strong>Office:</strong><br>' . $registeredAddress . '</p>' : '')
                    . ($companyNumber !== '' ? '<p><strong>Company Number:</strong> ' . $companyNumber . '</p>' : '')
                    . ($taxNumber !== '' ? '<p><strong>Tax Number:</strong> ' . $taxNumber . '</p>' : '')
                    . '</div>';
            }

            return '<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #222; }
h1, h2, h3 { margin: 0 0 8px; }
.header { border-bottom: 1px solid #ddd; padding-bottom: 10px; margin-bottom: 16px; }
.header .logo { max-height: 70px; margin-bottom: 8px; }
.meta { margin: 8px 0 0; }
.meta td { padding: 2px 8px 2px 0; }
.columns { width: 100%; margin-bottom: 14px; border-collapse: collapse; }
.columns td { width: 50%; vertical-align: top; padding-right: 10px; }
.items { width: 100%; border-collapse: collapse; margin-top: 8px; }
.items th, .items td { border: 1px solid #ddd; padding: 6px; }
.items th { background: #f8f8f8; text-align: left; }
.items td.qty { text-align: center; width: 70px; }
.items td.amount { text-align: right; width: 140px; }
.totals { width: 42%; margin-left: 58%; border-collapse: collapse; margin-top: 10px; }
.totals th, .totals td { border: 1px solid #ddd; padding: 6px; }
.totals th { text-align: left; background: #f8f8f8; }
.totals td { text-align: right; }
.registered { margin-top: 16px; padding-top: 10px; border-top: 1px solid #eee; }
</style>
</head>
<body>
    <div class="header">'
        . $logoHtml
        . '<h1>' . esc_html($companyName) . '</h1>'
        . ($companyDetails !== '' ? '<div>' . $companyDetails . '</div>' : '')
        . '<table class="meta">
            <tr><td><strong>Invoice #</strong></td><td>' . esc_html($invoiceNumber) . '</td></tr>
            <tr><td><strong>Invoice Date</strong></td><td>' . esc_html($invoiceDate) . '</td></tr>
            <tr><td><strong>Order #</strong></td><td>' . esc_html((string) $orderId) . '</td></tr>
        </table>
    </div>

    <table class="columns">
        <tr>
            <td>
                <h3>Bill To</h3>
                <div>' . $billingAddress . '</div>
            </td>
            <td>
                <h3>Ship To</h3>
                <div>' . $shippingAddress . '</div>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr><th>Item</th><th>Qty</th><th>Total</th></tr>
        </thead>
        <tbody>' . $itemRows . '</tbody>
    </table>

    <table class="totals">' . $totalsRows . '</table>
    ' . $registeredBlock . '
</body>
</html>';
        }

        /**
         * Load bundled Dompdf classes from this plugin.
         */
        private static function load_bundled_dompdf(): bool {
            if (self::has_modern_dompdf_classes()) {
                return true;
            }

            if (is_file(self::MODERN_DOMPDF_AUTOLOAD)) {
                require_once self::MODERN_DOMPDF_AUTOLOAD;
            }

            if (self::has_modern_dompdf_classes()) {
                return true;
            }

            if (self::has_legacy_dompdf_classes()) {
                return true;
            }

            if (is_file(self::LEGACY_DOMPDF_AUTOLOAD)) {
                require_once self::LEGACY_DOMPDF_AUTOLOAD;
            }

            return self::resolve_dompdf_classes() !== null;
        }

        /**
         * Resolve Dompdf classes for either modern or legacy namespace.
         *
         * @return array{dompdf: class-string, options: class-string, engine: string}|null
         */
        private static function resolve_dompdf_classes(): ?array {
            if (self::has_modern_dompdf_classes()) {
                return [
                    'dompdf' => '\Dompdf\Dompdf',
                    'options' => '\Dompdf\Options',
                    'engine' => 'dompdf-v3',
                ];
            }

            if (self::has_legacy_dompdf_classes()) {
                return [
                    'dompdf' => '\WooCommercePDFInvoice\Dompdf',
                    'options' => '\WooCommercePDFInvoice\Options',
                    'engine' => 'dompdf-legacy',
                ];
            }

            return null;
        }

        /**
         * Check if modern Dompdf classes are available.
         */
        private static function has_modern_dompdf_classes(): bool {
            return class_exists('\Dompdf\Dompdf') && class_exists('\Dompdf\Options');
        }

        /**
         * Check if legacy, namespaced Dompdf classes are available.
         */
        private static function has_legacy_dompdf_classes(): bool {
            return class_exists('\WooCommercePDFInvoice\Dompdf') && class_exists('\WooCommercePDFInvoice\Options');
        }

        /**
         * Return a compact top-of-trace marker for PDF exceptions.
         */
        private static function summarize_exception_trace_top(\Throwable $exception): string {
            $trace = $exception->getTrace();
            $top = isset($trace[0]) && is_array($trace[0]) ? $trace[0] : [];

            $file = isset($top['file']) && is_string($top['file']) ? $top['file'] : '';
            $line = isset($top['line']) ? (string) $top['line'] : '';
            $function = isset($top['function']) && is_string($top['function']) ? $top['function'] : '';

            $location = $file;
            if ($location !== '' && $line !== '') {
                $location .= ':' . $line;
            }

            if ($location !== '' && $function !== '') {
                return $location . ' ' . $function;
            }

            if ($location !== '') {
                return $location;
            }

            return $function;
        }

        /**
         * Write diagnostic warnings for PDF invoice generation/attachment.
         *
         * @param array<string, mixed> $context
         */
        private static function log_pdf_invoice_warning(string $message, array $context = []): void {
            if (!function_exists('wc_get_logger')) {
                return;
            }

            $logger = wc_get_logger();
            $logger->warning($message, array_merge(['source' => 'medevent-woocommerce-custom'], $context));
        }

        /**
         * Sanitize supported paper sizes.
         */
        private static function sanitize_paper_size(string $value): string {
            $normalized = strtoupper(trim($value));
            $allowed = ['A4', 'LETTER', 'LEGAL'];
            if (!in_array($normalized, $allowed, true)) {
                $normalized = 'A4';
            }

            if ($normalized === 'LETTER') {
                return 'letter';
            }

            if ($normalized === 'LEGAL') {
                return 'legal';
            }

            return 'A4';
        }

        /**
         * Sanitize supported paper orientations.
         */
        private static function sanitize_paper_orientation(string $value): string {
            $normalized = strtolower(trim($value));
            if (!in_array($normalized, ['portrait', 'landscape'], true)) {
                return 'portrait';
            }

            return $normalized;
        }
    }
}

if (!class_exists('LASID_WC_Customizations')) {
    class_alias('MEDEVENT_WC_Customizations', 'LASID_WC_Customizations');
}

MEDEVENT_WC_Customizations::init();
