<?php
/**
 * Plugin Name: edge+ NMI Payments
 * Description: Edge NMI WooCommerce gateway
 * Version: 1.1.1-rc10
 * Author: edge+
 * Requires at least: 6.8
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * WC requires at least: 10.0
 * WC tested up to: 11.2.1
 * Text Domain: edge-nmi-payments
 * License: GPL-2.0-or-later
 */

if (!defined('ABSPATH')) {
  exit;
}

define('EDGE_NMI_PLUGIN_VERSION', '1.1.1-rc10');

add_action('before_woocommerce_init', function () {
  if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
  }
});

add_action('woocommerce_blocks_loaded', function () {
  if (!class_exists('Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')) {
    return;
  }
  require_once __DIR__ . '/includes/class-edge-nmi-blocks.php';
  add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
    $registry->register(new Edge_NMI_Blocks());
  });
});

register_deactivation_hook(__FILE__, function () {
  wp_clear_scheduled_hook('edge_nmi_reconcile_pending_orders');
});

function edge_nmi_get_gateway_instance() {
  static $gateway = null;

  if ($gateway instanceof WC_Gateway_Edge_NMI) {
    return $gateway;
  }

  if (!class_exists('WC_Gateway_Edge_NMI')) {
    return null;
  }

  $gateway = new WC_Gateway_Edge_NMI();
  return $gateway;
}

add_action('plugins_loaded', function () {

  if (!class_exists('WC_Payment_Gateway')) {
    return;
  }

  require_once __DIR__ . '/includes/class-wc-gateway-edge-nmi.php';
  Edge_NMI_Verification::register();

  add_filter('woocommerce_payment_gateways', function ($methods) {
    $methods[] = 'WC_Gateway_Edge_NMI';
    return $methods;
  });

  edge_nmi_get_gateway_instance();

});
