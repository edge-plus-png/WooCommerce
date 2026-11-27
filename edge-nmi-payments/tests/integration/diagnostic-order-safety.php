<?php
/** Real WooCommerce storage checks; never run against a merchant site. */
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') {
  throw new RuntimeException('Diagnostic fixture is restricted to the isolated localhost release site.');
}
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', function () {
  throw new RuntimeException('Diagnostic storage tests must not contact an external service.');
}, 1000);
$GLOBALS['edge_diagnostic_checks'] = 0;
function diagnostic_check($ok, $message) {
  if (!$ok) throw new RuntimeException($message);
  $GLOBALS['edge_diagnostic_checks']++;
  echo "PASS: $message\n";
}
function diagnostic_order($trace, $method = 'edge_nmi') {
  $order = wc_create_order();
  $order->set_payment_method($method);
  $order->set_currency('GBP');
  $order->set_status('pending');
  $order->set_transaction_id('local-existing-reference');
  $order->update_meta_data('_edge_nmi_last_trace_id', $trace);
  foreach ([['Local item A', '7.50', 5], ['Local item B', '5.00', 10], ['Local item C', '10.00', 10]] as [$name, $total, $quantity]) {
    $item = new WC_Order_Item_Product();
    $item->set_name($name);
    $item->set_quantity($quantity);
    $item->set_subtotal($total);
    $item->set_total($total);
    $order->add_item($item);
  }
  $order->calculate_totals(false);
  $order->save();
  return $order;
}
$gateway = edge_nmi_get_gateway_instance();
$find = new ReflectionMethod($gateway, 'find_order_for_support_event');
$append = new ReflectionMethod($gateway, 'append_order_signal');
$trace = 'EDGE-LOCAL-DIAGNOSTIC-' . wp_generate_uuid4();
$target = diagnostic_order($trace);
$other = diagnostic_order('EDGE-LOCAL-OTHER-' . wp_generate_uuid4());
$wrong_gateway = diagnostic_order('EDGE-LOCAL-OTHER-METHOD-' . wp_generate_uuid4(), 'bacs');
$found = $find->invoke($gateway, $trace, []);
diagnostic_check($found instanceof WC_Order && $found->get_id() === $target->get_id(), 'trace lookup finds the intended older order, not the newest order');
diagnostic_check($find->invoke($gateway, 'EDGE-LOCAL-NO-MATCH-' . wp_generate_uuid4(), []) === null, 'unmatched trace never selects the newest edge+ order');
diagnostic_check($find->invoke($gateway, '', ['order_id' => $target->get_id()]) === null, 'an order ID without a trace is not enough to attach browser diagnostics');
diagnostic_check($find->invoke($gateway, 'EDGE-LOCAL-WRONG', ['order_id' => $target->get_id()]) === null, 'an explicit order ID with the wrong trace is rejected');
$found = $find->invoke($gateway, $trace, ['order_id' => $target->get_id()]);
diagnostic_check($found instanceof WC_Order && $found->get_id() === $target->get_id(), 'an explicit order ID with the matching trace is accepted');
$found = $find->invoke($gateway, $trace, ['context' => ['order_id' => $target->get_id()]]);
diagnostic_check($found instanceof WC_Order && $found->get_id() === $target->get_id(), 'a nested matching order ID retains support-event compatibility');
$found = $find->invoke($gateway, $trace, ['order_id' => $other->get_id()]);
diagnostic_check($found instanceof WC_Order && $found->get_id() === $target->get_id(), 'a conflicting candidate does not override the exact trace lookup');
diagnostic_check($find->invoke($gateway, $wrong_gateway->get_meta('_edge_nmi_last_trace_id'), ['order_id' => $wrong_gateway->get_id()]) === null, 'diagnostics never attach to a different payment gateway');

// A telemetry object must not persist dirty/stale financial properties.
$stale = wc_get_order($target->get_id());
$stale->set_total('0.00');
$stale->set_currency('USD');
$stale->set_status('completed');
$stale->set_transaction_id('local-stale-reference');
$stale->set_date_paid(time());
$append->invoke($gateway, $stale, 'frontend_local_fixture', ['trace_id' => $trace]);
$fresh = new WC_Order($target->get_id());
diagnostic_check($fresh->get_total() === '22.50', 'diagnostic writes preserve the saved GBP 22.50 total');
diagnostic_check($fresh->get_currency() === 'GBP', 'diagnostic writes preserve currency');
diagnostic_check($fresh->has_status('pending') && $fresh->get_date_paid() === null, 'diagnostic writes cannot mark an unpaid order completed or paid');
diagnostic_check($fresh->get_transaction_id() === 'local-existing-reference', 'diagnostic writes preserve the transaction reference');
diagnostic_check($fresh->needs_payment(), 'the order still requires payment after diagnostic writes');
diagnostic_check(count($fresh->get_items()) === 3 && array_sum(array_map(function ($item) { return (float) $item->get_total(); }, $fresh->get_items())) === 22.5, 'diagnostic writes preserve every line item and amount');
$signals = $fresh->get_meta('_edge_nmi_signals', true);
diagnostic_check(count($signals) === 1 && $signals[0]['type'] === 'frontend_local_fixture', 'the diagnostic signal is still persisted');
diagnostic_check($signals[0]['context']['trace_id'] === $trace, 'the persisted diagnostic keeps its original trace');
diagnostic_check($stale->get_total() === '0.00' && isset($stale->get_changes()['total']), 'saving telemetry does not consume the callers pending financial changes');
for ($i = 0; $i < 30; $i++) $append->invoke($gateway, $fresh, 'frontend_local_' . $i, ['trace_id' => $trace]);
$signals = (new WC_Order($target->get_id()))->get_meta('_edge_nmi_signals', true);
diagnostic_check(count($signals) === 25 && $signals[0]['type'] === 'frontend_local_5' && $signals[24]['type'] === 'frontend_local_29', 'bounded diagnostic retention remains intact');
diagnostic_check((new WC_Order($other->get_id()))->get_meta('_edge_nmi_signals', true) === '', 'an unrelated newer order receives no diagnostic signals');

// An incomplete legacy order snapshot must not fill missing financial fields.
if (!\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
  $id = wp_insert_post(['post_type' => 'shop_order', 'post_status' => 'wc-pending', 'post_title' => 'Local incomplete order']);
  update_post_meta($id, '_payment_method', 'edge_nmi');
  $incomplete = new WC_Order($id);
  $append->invoke($gateway, $incomplete, 'frontend_local_incomplete', []);
  diagnostic_check(!metadata_exists('post', $id, '_order_total'), 'diagnostics do not invent a zero total on an incomplete legacy order');
  diagnostic_check(!metadata_exists('post', $id, '_order_currency'), 'diagnostics do not invent financial properties on an incomplete legacy order');
  diagnostic_check(count((new WC_Order($id))->get_meta('_edge_nmi_signals', true)) === 1, 'incomplete-order diagnostics still persist as metadata');
}
$storage = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'legacy';
echo 'Diagnostic order safety complete: ' . $GLOBALS['edge_diagnostic_checks'] . " checks; $storage; WordPress " . get_bloginfo('version') . '; WooCommerce ' . WC_VERSION . '; PHP ' . PHP_VERSION . ".\n";
