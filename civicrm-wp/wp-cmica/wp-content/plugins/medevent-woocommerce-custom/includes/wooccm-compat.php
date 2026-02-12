<?php
declare(strict_types=1);

namespace QuadLayers\WOOCCM;

use QuadLayers\WOOCCM\Model\Field_Additional;
use QuadLayers\WOOCCM\Model\Field_Billing;
use QuadLayers\WOOCCM\Model\Field_Shipping;

if (!class_exists(__NAMESPACE__ . '\Plugin')) {
    /**
     * Minimal compatibility shim for WooCommerce Checkout Manager class names.
     */
    final class Plugin {
        /** @var self|null */
        protected static $_instance = null;

        /** @var Field_Billing */
        public $billing;

        /** @var Field_Shipping */
        public $shipping;

        /** @var Field_Additional */
        public $additional;

        private function __construct() {
            $this->billing = Field_Billing::instance();
            $this->shipping = Field_Shipping::instance();
            $this->additional = Field_Additional::instance();
        }

        /**
         * @return self
         */
        public static function instance(): self {
            if (self::$_instance === null) {
                self::$_instance = new self();
            }

            return self::$_instance;
        }
    }
}

if (!function_exists(__NAMESPACE__ . '\WOOCCM')) {
    /**
     * Compatibility helper function used by third-party integrations.
     */
    function WOOCCM(): Plugin {
        return Plugin::instance();
    }
}

namespace QuadLayers\WOOCCM\Model;

if (!class_exists(__NAMESPACE__ . '\Field_Base')) {
    /**
     * Lightweight WOOCCM-compatible model reader for stored field options.
     */
    abstract class Field_Base {
        /** @var string */
        protected $prefix = '';

        /** @var string */
        protected $table = '';

        /** @var self|null */
        protected static $_instance = null;

        /**
         * @return array<string, array<string, mixed>>
         */
        public function get_fields(): array {
            $stored = get_option($this->table, []);
            if (!is_array($stored)) {
                return [];
            }

            $normalized = [];
            foreach ($stored as $fieldId => $field) {
                if (!is_array($field)) {
                    continue;
                }

                $field = $this->normalize_field($field, (int) $fieldId);
                if ($field === null) {
                    continue;
                }

                $normalized[$field['key']] = $field;
            }

            uasort(
                $normalized,
                static function (array $a, array $b): int {
                    $orderA = isset($a['order']) ? (int) $a['order'] : 999;
                    $orderB = isset($b['order']) ? (int) $b['order'] : 999;
                    if ($orderA === $orderB) {
                        return 0;
                    }

                    return $orderA < $orderB ? -1 : 1;
                }
            );

            return $normalized;
        }

        /**
         * @return array<int, string>
         */
        public function get_defaults(): array {
            return [];
        }

        /**
         * @param array<string, mixed> $field
         * @return array<string, mixed>|null
         */
        protected function normalize_field(array $field, int $fieldId): ?array {
            $name = isset($field['name']) ? trim((string) $field['name']) : '';
            $key = isset($field['key']) ? trim((string) $field['key']) : '';
            if ($key === '') {
                if ($name === '') {
                    $name = 'field_' . $fieldId;
                }
                $key = $this->prefix . '_' . $name;
            }

            if ($key === '') {
                return null;
            }

            $type = strtolower((string) ($field['type'] ?? 'text'));
            $order = isset($field['order']) ? (int) $field['order'] : ($fieldId + 1);
            if ($order <= 0) {
                $order = $fieldId + 1;
            }

            $classList = [];
            if (isset($field['class']) && is_array($field['class'])) {
                foreach ($field['class'] as $className) {
                    if (!is_scalar($className)) {
                        continue;
                    }
                    $cleanClass = sanitize_html_class((string) $className);
                    if ($cleanClass !== '') {
                        $classList[] = $cleanClass;
                    }
                }
            }

            $position = isset($field['position']) ? trim((string) $field['position']) : '';
            if ($position !== '' && !in_array($position, $classList, true)) {
                $classList[] = $position;
            }

            return [
                'id' => $fieldId,
                'name' => $name,
                'key' => $key,
                'type' => $type,
                'label' => isset($field['label']) ? (string) $field['label'] : '',
                'placeholder' => isset($field['placeholder']) ? (string) $field['placeholder'] : '',
                'description' => isset($field['description']) ? (string) $field['description'] : '',
                'default' => $field['default'] ?? '',
                'required' => !empty($field['required']),
                'disabled' => !empty($field['disabled']) || !empty($field['hide_checkout']),
                'order' => $order,
                'class' => $classList,
                'position' => $position,
                'autocomplete' => isset($field['autocomplete']) ? (string) $field['autocomplete'] : '',
                'maxlength' => isset($field['maxlength']) ? (int) $field['maxlength'] : 0,
                'minlength' => isset($field['minlength']) ? (int) $field['minlength'] : 0,
                'options' => isset($field['options']) && is_array($field['options']) ? $field['options'] : [],
            ];
        }
    }
}

if (!class_exists(__NAMESPACE__ . '\Field_Billing')) {
    final class Field_Billing extends Field_Base {
        /** @var self|null */
        protected static $_instance = null;

        protected $prefix = 'billing';
        protected $table = 'wooccm_billing';

        /**
         * @return self
         */
        public static function instance(): self {
            if (self::$_instance === null) {
                self::$_instance = new self();
            }

            return self::$_instance;
        }
    }
}

if (!class_exists(__NAMESPACE__ . '\Field_Shipping')) {
    final class Field_Shipping extends Field_Base {
        /** @var self|null */
        protected static $_instance = null;

        protected $prefix = 'shipping';
        protected $table = 'wooccm_shipping';

        /**
         * @return self
         */
        public static function instance(): self {
            if (self::$_instance === null) {
                self::$_instance = new self();
            }

            return self::$_instance;
        }
    }
}

if (!class_exists(__NAMESPACE__ . '\Field_Additional')) {
    final class Field_Additional extends Field_Base {
        /** @var self|null */
        protected static $_instance = null;

        protected $prefix = 'additional';
        protected $table = 'wooccm_additional';

        /**
         * @return self
         */
        public static function instance(): self {
            if (self::$_instance === null) {
                self::$_instance = new self();
            }

            return self::$_instance;
        }
    }
}
