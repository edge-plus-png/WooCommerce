<?php
// Actual gateway methods with in-memory WordPress fixtures. No network I/O.
require __DIR__ . '/webhook-reconciliation.test.php';
define('MINUTE_IN_SECONDS', 60);
define('DAY_IN_SECONDS', 86400);
$GLOBALS['edge_test_transients'] = [];
$GLOBALS['edge_test_http_requests'] = [];
$GLOBALS['edge_test_http_response'] = null;
function update_option($key, $value, $autoload = null) { $GLOBALS['edge_test_options'][$key] = $value; return true; }
function get_transient($key) { return $GLOBALS['edge_test_transients'][$key] ?? false; }
function set_transient($key, $value, $ttl) { $GLOBALS['edge_test_transients'][$key] = $value; return true; }
function wp_json_encode($value) { return json_encode($value); }
function wp_generate_uuid4() { return bin2hex(random_bytes(16)); }
class WP_Error {
  private $code, $message;
  function __construct($code, $message) { $this->code = $code; $this->message = $message; }
  function get_error_code() { return $this->code; }
  function get_error_message() { return $this->message; }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_remote_post($url, $args) {
  $GLOBALS['edge_test_http_requests'][] = $args;
  if ($GLOBALS['edge_test_http_response'] === null) throw new RuntimeException('Unexpected HTTP request');
  return $GLOBALS['edge_test_http_response'];
}
function wp_remote_retrieve_response_code($response) { return $response['response']['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
class EdgeResponsibilityGateway extends WC_Gateway_Edge_NMI {
  public function __construct() {}
  public function get_option($key, $default = '') {
    return ['api_key_live' => 'synthetic-key', 'processor_id' => 'fixture-processor'][$key] ?? $default;
  }
}
$gateway = new EdgeResponsibilityGateway();
$checks = 0;
function responsibility_check($ok, $message) {
  $GLOBALS['checks']++;
  edge_nmi_assert($ok, $message);
}
$correlates = $reflection->getMethod('webhook_correlates_checkout_attempt');
$definitive = $reflection->getMethod('is_definitive_gateway_failure');
$submit_followup = $reflection->getMethod('submit_followup_transaction');
$limited = $reflection->getMethod('invalid_webhook_rate_limited');

function pending_checkout($action, $state = 'outcome_unknown') {
  $order = new WC_Order(false, '10.00', 'GBP', 'on-hold', '');
  $order->meta = [
    '_edge_nmi_last_result' => $state, '_edge_nmi_needs_review' => 'yes',
    '_edge_nmi_last_trace_id' => 'EDGE-CURRENT-ATTEMPT',
    '_edge_nmi_last_idempotency_key' => 'fixture-current-key',
    '_edge_nmi_last_transaction_type' => $action,
  ];
  return $order;
}
function matching_failure($action) {
  return ['event_type' => "transaction.$action.failure", 'response' => '2',
    'merchant_defined_field_1' => 'EDGE-CURRENT-ATTEMPT',
    'merchant_defined_field_2' => 'fixture-current-key',
    'amount' => '10.00', 'currency' => 'GBP', 'responsetext' => 'DECLINED'];
}
foreach (['sale', 'auth'] as $action) {
  foreach (['in_flight', 'outcome_unknown', 'auth_unknown'] as $state) {
    $order = pending_checkout($action, $state);
    $payload = matching_failure($action);
    responsibility_check($matches_order->invoke($gateway, $order, $payload), 'Exact failure must match the current order.');
    responsibility_check($reconcile->invoke($gateway, $order, $payload, 'EDGE-CURRENT-ATTEMPT') === 'failed', 'Exact failure must resolve the unknown attempt.');
    responsibility_check($order->get_status() === 'failed' && $order->get_meta('_edge_nmi_needs_review') === 'no', 'Resolved failure clears review without marking paid.');
    responsibility_check(!$reflection->getMethod('has_unresolved_payment_result')->invoke($gateway, $order), 'Definitive failure must allow a later checkout attempt.');
  }
  foreach ([['merchant_defined_field_1' => 'EDGE-OLDER-ATTEMPT'], ['merchant_defined_field_2' => 'older-key'],
    ['amount' => '11.00'], ['currency' => 'USD'], ['response' => '1'],
    ['event_type' => 'transaction.' . ($action === 'sale' ? 'auth' : 'sale') . '.failure']] as $change) {
    $order = pending_checkout($action);
    responsibility_check(!$correlates->invoke($gateway, $order, array_merge(matching_failure($action), $change), $action), 'Conflicting identity, amount, currency, action or approval must not resolve the current attempt.');
  }
  foreach (['approved_auth', 'capture_unknown', 'void_unknown'] as $state) {
    responsibility_check(!$correlates->invoke($gateway, pending_checkout($action, $state), matching_failure($action), $action), 'Checkout failure cannot erase an authorization or a later operation.');
  }
  $order = pending_checkout($action);
  $payload = matching_failure($action);
  unset($payload['merchant_defined_field_2']);
  responsibility_check($matches_order->invoke($gateway, $order, $payload), 'A matching trace can identify the current failure without an idempotency echo.');
  unset($payload['merchant_defined_field_1']);
  responsibility_check(!$correlates->invoke($gateway, $order, $payload, $action), 'Order ID or amount alone cannot retire an unresolved attempt.');
}

foreach (['300','301','410','411','440','441','460','461'] as $code) {
  responsibility_check($definitive->invoke($gateway, ['response' => '3', 'response_code' => $code]), 'Documented rejection/configuration/format/rate-limit result is a failure.');
}
foreach (['400','420','421','430','999',''] as $code) {
  responsibility_check(!$definitive->invoke($gateway, ['response' => '3', 'response_code' => $code]), 'Unknown/communication/duplicate result is not proof of a safely failed operation.');
}
foreach (['capture', 'void', 'refund'] as $action) {
  foreach (['300','301','410','411','440','441','460','461','420'] as $code) {
    $order = new WC_Order(true, '10.00', 'GBP', 'processing', 'original-transaction');
    $GLOBALS['edge_test_http_response'] = ['response' => ['code' => 200], 'body' => "response=3&response_code=$code&responsetext=Gateway%20error%20$code"];
    $before = count($GLOBALS['edge_test_http_requests']);
    $error = $submit_followup->invoke($gateway, $order, $action, $action === 'void' ? null : '1.00');
    $unknown = $code === '420';
    responsibility_check(is_wp_error($error) && $error->get_error_code() === ($unknown ? 'edge_nmi_outcome_unknown' : ($code === '301' ? 'edge_nmi_rate_limited' : 'edge_nmi_gateway_error')), 'Follow-up reports the correct error category.');
    responsibility_check($order->get_meta('_edge_nmi_followup_state') === ($unknown ? 'outcome_unknown' : 'resolved'), 'Only ambiguous follow-ups retain an unresolved operation.');
    responsibility_check(count($GLOBALS['edge_test_http_requests']) === $before + 1, 'No follow-up response automatically resubmits the operation.');
    if (!$unknown && $code !== '301') responsibility_check(str_contains($error->get_error_message(), "Gateway error $code"), 'Known errors preserve the gateway response text.');
  }
  $order = new WC_Order(true, '10.00', 'GBP', 'processing', 'original-transaction');
  $GLOBALS['edge_test_http_response'] = ['response' => ['code' => 429], 'body' => ''];
  $error = $submit_followup->invoke($gateway, $order, $action, '1.00');
  responsibility_check($error->get_error_code() === 'edge_nmi_rate_limited' && $order->get_meta('_edge_nmi_followup_state') === 'resolved', 'HTTP 429 is a documented rate-limit result and requires waiting.');
}
foreach (['301','410','420'] as $code) {
  $order = new WC_Order(false, '10.00', 'GBP', 'on-hold', 'authorized-transaction');
  $order->meta = ['_edge_nmi_last_result'=>'approved_auth', '_edge_nmi_authorized_amount'=>'10.00', '_edge_nmi_authorized_currency'=>'GBP', '_edge_nmi_needs_review'=>'no'];
  $GLOBALS['edge_test_orders'][$order->get_id()] = $order;
  $GLOBALS['edge_test_http_response'] = ['response'=>['code'=>200], 'body'=>"response=3&response_code=$code&responsetext=Gateway%20error"];
  $error = $reflection->getMethod('capture_authorized_order')->invoke($gateway, $order);
  responsibility_check(is_wp_error($error) && $order->get_meta('_edge_nmi_capture_in_flight') === ($code === '420' ? 'unknown' : 'no'), 'Capture wrapper uses the classified outcome.');
  responsibility_check($order->get_meta('_edge_nmi_needs_review') === ($code === '420' ? 'yes' : 'no'), 'Capture does not add review for a documented definite failure.');
}
for ($i = 0; $i < 120; $i++) responsibility_check(!$limited->invoke($gateway, '192.0.2.10'), 'Invalid-signature allowance accepts its first 120 attempts.');
responsibility_check($limited->invoke($gateway, '192.0.2.10'), 'Further invalid signatures are limited.');
responsibility_check(!$limited->invoke($gateway, '192.0.2.11'), 'Another source has an independent invalid-signature bucket.');

echo "Responsibility regression checks passed ($checks assertions; no external requests).\n";
