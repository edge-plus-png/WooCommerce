<?php
if (!defined('ABSPATH')) {
  exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class Edge_NMI_Blocks extends AbstractPaymentMethodType {
  protected $name = 'edge_nmi';

  public function initialize() {
    $this->settings = get_option('woocommerce_edge_nmi_settings', []);
  }

  public function is_active() {
    $gateway = edge_nmi_get_gateway_instance();
    return $gateway && $gateway->is_available();
  }

  public function get_payment_method_script_handles() {
    $root = dirname(__DIR__) . '/';
    wp_register_script('edge-nmi-checkout', plugins_url('assets/dist/checkout.js', $root . 'edge-nmi-payments.php'), ['jquery'], EDGE_NMI_PLUGIN_VERSION, true);
    $gateway = edge_nmi_get_gateway_instance();
    if ($gateway) {
      wp_localize_script('edge-nmi-checkout', 'EdgeNmi', $gateway->get_checkout_config());
    }
    wp_register_script('edge-nmi-blocks', plugins_url('assets/js/blocks.js', $root . 'edge-nmi-payments.php'), ['edge-nmi-checkout', 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'], EDGE_NMI_PLUGIN_VERSION, true);
    return ['edge-nmi-blocks'];
  }

  public function get_payment_method_script_handles_for_admin() {
    return $this->get_payment_method_script_handles();
  }

  public function get_payment_method_data() {
    return [
      'title' => $this->get_setting('title', 'Card (edge+)'),
      'description' => wp_strip_all_tags($this->get_setting('description', 'Pay securely by card.')),
      'supports' => ['products'],
    ];
  }
}
