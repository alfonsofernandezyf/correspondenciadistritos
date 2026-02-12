#!/usr/bin/env bash
set -euo pipefail

# Migrates WooCommerce behavior to medevent-woocommerce-custom plugin using WP-CLI.
# Default mode is dry-run. Use --apply to execute changes.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
WP_PATH="${WP_PATH:-$SCRIPT_DIR}"
WP_PATH_ARG="$WP_PATH"
WP_CMD_OVERRIDE="${WP_CLI_BIN:-}"

APPLY=0
REPLACE_CHECKOUT_MANAGER=1
AUTOCOMPLETE_SCOPE="virtual_only"
FORCE_CHECKOUT="yes"

PLUGIN_SLUG="medevent-woocommerce-custom"
PLUGIN_FILE="medevent-woocommerce-custom/medevent-woocommerce-custom.php"
FEATURE_FLAGS_OPTION="lasid_wc_custom_feature_flags"

usage() {
  cat <<USAGE
Usage:
  $(basename "$0") [options]

Options:
  --apply                               Apply changes (default: dry-run)
  --dry-run                             Force dry-run mode
  --wp-path=<path>                      WordPress path (default: script directory)
  --wp-cmd="<command>"                  WP-CLI command override (example: "ddev wp")
  --autocomplete-scope=<scope>          legacy|all_paid|virtual_only (default: virtual_only)
  --force-checkout=<yes|no>             Set medevent_wc_force_checkout_redirect (default: yes)
  --replace-checkout-manager            Deactivate woocommerce-checkout-manager and -pro (default)
  --keep-checkout-manager               Keep checkout manager plugins active
  -h, --help                            Show this help

Examples:
  $(basename "$0")
  $(basename "$0") --apply
  $(basename "$0") --apply --autocomplete-scope=all_paid --force-checkout=yes
  $(basename "$0") --apply --keep-checkout-manager
USAGE
}

for arg in "$@"; do
  case "$arg" in
    --apply) APPLY=1 ;;
    --dry-run) APPLY=0 ;;
    --replace-checkout-manager) REPLACE_CHECKOUT_MANAGER=1 ;;
    --keep-checkout-manager) REPLACE_CHECKOUT_MANAGER=0 ;;
    --autocomplete-scope=*) AUTOCOMPLETE_SCOPE="${arg#*=}" ;;
    --force-checkout=*) FORCE_CHECKOUT="${arg#*=}" ;;
    --wp-path=*) WP_PATH="${arg#*=}" ;;
    --wp-cmd=*) WP_CMD_OVERRIDE="${arg#*=}" ;;
    -h|--help)
      usage
      exit 0
      ;;
    *)
      echo "Error: unknown option '$arg'" >&2
      usage
      exit 1
      ;;
  esac
done

if [[ ! -f "$WP_PATH/wp-config.php" ]]; then
  echo "Error: wp-config.php not found in WP path: $WP_PATH" >&2
  exit 1
fi

if [[ "$AUTOCOMPLETE_SCOPE" != "legacy" && "$AUTOCOMPLETE_SCOPE" != "all_paid" && "$AUTOCOMPLETE_SCOPE" != "virtual_only" ]]; then
  echo "Error: invalid --autocomplete-scope: $AUTOCOMPLETE_SCOPE" >&2
  exit 1
fi

if [[ "$FORCE_CHECKOUT" != "yes" && "$FORCE_CHECKOUT" != "no" ]]; then
  echo "Error: invalid --force-checkout: $FORCE_CHECKOUT (use yes|no)" >&2
  exit 1
fi

if [[ -n "$WP_CMD_OVERRIDE" ]]; then
  read -r -a WP_CMD <<<"$WP_CMD_OVERRIDE"
elif command -v wp >/dev/null 2>&1; then
  WP_CMD=(wp)
elif command -v ddev >/dev/null 2>&1; then
  WP_CMD=(ddev wp)
else
  echo "Error: WP-CLI not found. Install 'wp' or use --wp-cmd=\"ddev wp\" / WP_CLI_BIN." >&2
  exit 1
fi

find_ddev_project_root() {
  local dir="$1"
  while [[ "$dir" != "/" ]]; do
    if [[ -d "$dir/.ddev" ]]; then
      echo "$dir"
      return 0
    fi
    dir="$(dirname "$dir")"
  done
  return 1
}

if [[ "${WP_CMD[0]}" == "ddev" ]]; then
  DDEV_PROJECT_ROOT="$(find_ddev_project_root "$SCRIPT_DIR" || true)"
  if [[ -n "${DDEV_PROJECT_ROOT:-}" && "$WP_PATH" == "$DDEV_PROJECT_ROOT"* ]]; then
    RELATIVE_WP_PATH="${WP_PATH#"$DDEV_PROJECT_ROOT"}"
    RELATIVE_WP_PATH="${RELATIVE_WP_PATH#/}"
    if [[ -n "$RELATIVE_WP_PATH" ]]; then
      WP_PATH_ARG="/var/www/html/$RELATIVE_WP_PATH"
    else
      WP_PATH_ARG="/var/www/html"
    fi
  fi
fi

print_cmd() {
  printf '%q ' "$@"
  echo
}

run_wp() {
  "${WP_CMD[@]}" --path="$WP_PATH_ARG" "$@"
}

run_or_echo_wp() {
  if [[ "$APPLY" -eq 1 ]]; then
    run_wp "$@"
  else
    echo "[dry-run] $(print_cmd "${WP_CMD[@]}" --path="$WP_PATH_ARG" "$@")"
  fi
}

plugin_is_installed() {
  run_wp plugin is-installed "$1" >/dev/null 2>&1
}

plugin_is_active() {
  run_wp plugin is-active "$1" >/dev/null 2>&1
}

deactivate_plugin_if_active() {
  local slug="$1"

  if ! plugin_is_installed "$slug"; then
    echo "[skip] $slug (not installed)"
    return 0
  fi

  if ! plugin_is_active "$slug"; then
    echo "[skip] $slug (already inactive)"
    return 0
  fi

  run_or_echo_wp plugin deactivate "$slug"
}

echo "== Medevent WooCommerce migration =="
echo "WP path (host): $WP_PATH"
echo "WP path (--path): $WP_PATH_ARG"
echo "WP command: ${WP_CMD[*]}"
echo "Mode: $([[ "$APPLY" -eq 1 ]] && echo APPLY || echo DRY-RUN)"
echo "Autocomplete scope: $AUTOCOMPLETE_SCOPE"
echo "Force checkout redirect: $FORCE_CHECKOUT"
echo "Replace checkout manager: $([[ "$REPLACE_CHECKOUT_MANAGER" -eq 1 ]] && echo YES || echo NO)"
echo

# Sanity check WP access
run_wp core is-installed >/dev/null

if [[ ! -f "$WP_PATH/wp-content/plugins/$PLUGIN_FILE" ]]; then
  echo "Error: plugin file not found: wp-content/plugins/$PLUGIN_FILE" >&2
  exit 1
fi

# 1) Activate custom plugin
if plugin_is_installed "$PLUGIN_SLUG"; then
  if plugin_is_active "$PLUGIN_SLUG"; then
    echo "[ok] $PLUGIN_SLUG already active"
  else
    run_or_echo_wp plugin activate "$PLUGIN_SLUG"
  fi
else
  echo "Error: plugin '$PLUGIN_SLUG' is not installed." >&2
  exit 1
fi

# 2) Set scalar options
run_or_echo_wp option update medevent_wc_autocomplete_scope "$AUTOCOMPLETE_SCOPE"
run_or_echo_wp option update medevent_wc_force_checkout_redirect "$FORCE_CHECKOUT"

# 3) Merge/force feature flags with requested migration defaults
if [[ "$APPLY" -eq 1 ]]; then
  WOOCCM_COMPAT="$([[ "$REPLACE_CHECKOUT_MANAGER" -eq 1 ]] && echo 1 || echo 0)" \
  run_wp eval '
    $flags = get_option("lasid_wc_custom_feature_flags", []);
    if (!is_array($flags)) {
      $flags = [];
    }

    $compat = getenv("WOOCCM_COMPAT") === "1";

    $flags = array_merge($flags, [
      "add_to_cart_redirect" => true,
      "remove_coupon_form" => true,
      "remove_order_comments" => true,
      "remove_shipping_address" => true,
      "order_autocomplete" => true,
      "disable_product_zoom" => true,
      "wooccm_compatibility" => $compat,
      "pdf_invoices" => false,
    ]);

    update_option("lasid_wc_custom_feature_flags", $flags);
    echo "Feature flags updated\n";
  '
else
  echo "[dry-run] update option $FEATURE_FLAGS_OPTION with migration defaults + wooccm_compatibility=$([[ "$REPLACE_CHECKOUT_MANAGER" -eq 1 ]] && echo true || echo false)"
fi

# 4) Deactivate legacy plugins replaced by custom plugin
LEGACY_PLUGINS=(
  "woocommerce-direct-checkout"
  "woocommerce-direct-checkout-pro"
  "autocomplete-woocommerce-orders"
  "disable-woocommerce-zoom.php"
  "woocommerce-order-status-control"
  "woocommerce-pdf-invoice"
)

for slug in "${LEGACY_PLUGINS[@]}"; do
  deactivate_plugin_if_active "$slug"
done

if [[ "$REPLACE_CHECKOUT_MANAGER" -eq 1 ]]; then
  deactivate_plugin_if_active "woocommerce-checkout-manager"
  deactivate_plugin_if_active "woocommerce-checkout-manager-pro"
fi

# 5) Summary
echo
echo "== Active plugin summary (relevant) =="
run_wp plugin list --status=active --field=name | grep -E 'medevent-woocommerce-custom|woocommerce-direct-checkout|autocomplete-woocommerce-orders|disable-woocommerce-zoom.php|woocommerce-checkout-manager|woocommerce-checkout-manager-pro|woocommerce-order-status-control|woocommerce-pdf-invoice' || true

echo
echo "Done."
if [[ "$APPLY" -eq 0 ]]; then
  echo "Dry-run finished. Re-run with --apply to execute changes."
fi
