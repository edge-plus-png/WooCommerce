<?php
/** Two-process, deterministically scheduled reproduction of the legacy race. */
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') {
  throw new RuntimeException('Race fixture is restricted to the isolated localhost release site.');
}
if (\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
  throw new RuntimeException('The partial-post creation race requires legacy storage.');
}
$root = getenv('EDGE_DIAGNOSTIC_RACE_DIR');
if (!$root || !str_starts_with($root, '/private/tmp/edge-rc4-qualification/') || !is_dir($root)) {
  throw new RuntimeException('Race markers must be in the dedicated local fixture.');
}
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', function () { throw new RuntimeException('Race tests cannot send external requests.'); }, 1000);
$role = getenv('EDGE_DIAGNOSTIC_RACE_ROLE');
$mode = getenv('EDGE_DIAGNOSTIC_RACE_MODE');
function diagnostic_race_wait($file) {
  $deadline = microtime(true) + 30;
  while (!file_exists($file)) {
    if (microtime(true) > $deadline) throw new RuntimeException('Timed out waiting for ' . basename($file));
    usleep(10000);
  }
}
$gateway = edge_nmi_get_gateway_instance();
if ($role === 'beacon') {
  diagnostic_race_wait($root . '/published');
  $id = (int) file_get_contents($root . '/published');
  if ($mode === 'lookup') {
    $order = (new ReflectionMethod($gateway, 'find_order_for_support_event'))->invoke($gateway, 'EDGE-LOCAL-UNMATCHED-RACE', []);
  } else {
    // Independently test the metadata-only writer on a stale order object,
    // even though the corrected lookup no longer selects a partial order.
    $order = new WC_Order($id);
  }
  $snapshot = ['version' => EDGE_NMI_PLUGIN_VERSION, 'mode' => $mode, 'matched_order_id' => $order instanceof WC_Order ? $order->get_id() : null];
  if ($order instanceof WC_Order) {
    $snapshot['loaded_total'] = $order->get_total();
    $snapshot['total_meta_existed'] = metadata_exists('post', $id, '_order_total');
    add_filter('update_post_metadata', function ($check, $object_id, $key, $value) use ($id, $root) {
      if ($object_id === $id && $key === '_order_total' && (float) $value === 0.0) {
        // Let checkout finish its correct write after this stale writer has
        // selected its missing financial properties, but before it writes.
        file_put_contents($root . '/stale-total-write', json_encode(['key' => $key, 'value' => $value]));
        file_put_contents($root . '/beacon-ready', 'stale writer paused');
        diagnostic_race_wait($root . '/checkout-saved');
      }
      return $check;
    }, 10, 4);
    (new ReflectionMethod($gateway, 'append_order_signal'))->invoke($gateway, $order, 'frontend_local_race', ['trace_id' => 'EDGE-LOCAL-UNMATCHED-RACE']);
  }
  if (!file_exists($root . '/beacon-ready')) file_put_contents($root . '/beacon-ready', 'no financial write');
  diagnostic_race_wait($root . '/checkout-saved');
  file_put_contents($root . '/beacon.json', json_encode($snapshot, JSON_PRETTY_PRINT));
  file_put_contents($root . '/beacon-done', 'done');
  echo json_encode($snapshot) . "\n";
  return;
}
if ($role !== 'checkout') throw new RuntimeException('Unknown race role.');
WC()->initialize_session();
WC()->initialize_cart();
WC()->cart->empty_cart();
foreach ([['Local race A', '1.50', 5], ['Local race B', '0.50', 10], ['Local race C', '1.00', 10]] as [$name, $price, $quantity]) {
  $product = new WC_Product_Simple();
  $product->set_name($name);
  $product->set_regular_price($price);
  $product->set_virtual(true);
  $product->set_status('publish');
  $product->save();
  WC()->cart->add_to_cart($product->get_id(), $quantity);
}
WC()->cart->calculate_totals();
add_action('added_post_meta', function ($meta_id, $id, $key, $value) use ($root) {
  if ($key === '_payment_method' && $value === 'edge_nmi') {
    file_put_contents($root . '/published', (string) $id);
    diagnostic_race_wait($root . '/beacon-ready');
  }
}, 10, 4);
$id = WC()->checkout()->create_order(['payment_method' => 'edge_nmi', 'billing_email' => 'fixture@example.invalid', 'billing_country' => 'GB']);
if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
$before = get_post_meta($id, '_order_total', true);
file_put_contents($root . '/checkout-saved', (string) $id);
diagnostic_race_wait($root . '/beacon-done');
clean_post_cache($id);
wp_cache_delete($id, 'post_meta');
$fresh = new WC_Order($id);
$result = [
  'version' => EDGE_NMI_PLUGIN_VERSION, 'mode' => $mode,
  'wordpress' => get_bloginfo('version'), 'woocommerce' => WC_VERSION, 'php' => PHP_VERSION,
  'order_id' => $id, 'total_before_callback' => $before, 'total_after_callback' => $fresh->get_total(),
  'line_items_total' => array_sum(array_map(function ($item) { return (float) $item->get_total(); }, $fresh->get_items())),
  'needs_payment' => $fresh->needs_payment(), 'transaction_id' => $fresh->get_transaction_id(),
  'callback_attempted_financial_write' => file_exists($root . '/stale-total-write'),
];
if (!$fresh->needs_payment()) {
  $fresh->payment_complete();
  $result['status_after_core_payment_complete'] = $fresh->get_status();
}
file_put_contents($root . '/result.json', json_encode($result, JSON_PRETTY_PRINT));
echo json_encode($result) . "\n";
