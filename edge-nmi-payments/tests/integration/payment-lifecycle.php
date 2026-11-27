<?php
/** Run only in an isolated WordPress fixture: wp eval-file this-file.php. */
if (!defined('WP_CLI') || !WP_CLI || strpos(home_url(), '127.0.0.1:8899') === false) {
  throw new RuntimeException('This fixture is restricted to the isolated local release test site.');
}
function edge_qa_assert($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
  echo "PASS: $message\n";
}
// WooCommerce 10's unlimited MySQL LIMIT exceeds SQLite's signed integer range.
// Adapt only this local SQLite fixture; retain the same unlimited query semantics.
if (defined('DB_ENGINE') && DB_ENGINE === 'sqlite') {
  add_filter('query', function ($query) {
    return str_replace('18446744073709551615', '9223372036854775807', $query);
  });
}
// No fixture may send mail or contact a real gateway.
add_filter('pre_wp_mail', '__return_true');
$GLOBALS['edge_qa_requests'] = [];
$GLOBALS['edge_qa_responses'] = [];
add_filter('pre_http_request', function ($pre, $args, $url) {
  if (strpos($url, 'networkmerchants.com/api/transact.php') === false) {
    return new WP_Error('fixture_network_disabled', 'External requests disabled in QA fixture.');
  }
  $GLOBALS['edge_qa_requests'][] = $args['body'];
  $response = array_shift($GLOBALS['edge_qa_responses']);
  if ($response === null) throw new RuntimeException('Unexpected extra gateway request.');
  if (is_array($response) && isset($response['fixture_webhook_failure'])) {
    $order = wc_get_order($args['body']['orderid']);
    $payload = ['event_type'=>'transaction.' . $args['body']['type'] . '.failure', 'response'=>'2',
      'merchant_defined_field_1'=>$args['body']['merchant_defined_field_1'],
      'merchant_defined_field_2'=>$args['body']['merchant_defined_field_2'],
      'amount'=>$args['body']['amount'], 'currency'=>$args['body']['currency']];
    (new ReflectionMethod(edge_nmi_get_gateway_instance(), 'apply_webhook_reconciliation'))->invoke(edge_nmi_get_gateway_instance(), $order, $payload, $payload['merchant_defined_field_1']);
    return $response['fixture_webhook_failure'];
  }
  if (is_wp_error($response)) return $response;
  if (is_array($response)) return $response;
  return ['headers'=>[], 'body'=>$response, 'response'=>['code'=>200, 'message'=>'OK'], 'cookies'=>[]];
}, 1000, 3);
function edge_qa_order() {
  $order = wc_create_order();
  $order->set_payment_method('edge_nmi');
  $order->set_currency('GBP');
  $order->set_billing_first_name('Release');
  $order->set_billing_last_name('QA');
  $order->set_billing_email('qa@example.test');
  $order->set_billing_country('GB');
  $order->set_billing_postcode('SW1A 1AA');
  $order->set_total('10.00');
  $order->save();
  return $order;
}
function edge_qa_submit($order, $response, $mode = 'sale', $post = []) {
  $gateway = edge_nmi_get_gateway_instance();
  $gateway->settings['transaction_type'] = $mode;
  $_SERVER['REQUEST_METHOD'] = 'POST';
  $_POST = array_merge([
    'edge_nmi_nonce'=>wp_create_nonce('edge_nmi_checkout'),
    'edge_nmi_payment_token'=>'fixture-token-' . $order->get_id(),
    'edge_nmi_submit_id'=>'fixture-submit-' . $order->get_id(),
    'edge_nmi_client_trace'=>'EDGE-QA-' . $order->get_id(),
    'edge_nmi_eci'=>'05', 'edge_nmi_cavv'=>base64_encode('fixture-cavv'),
    'edge_nmi_cardholder_auth'=>'verified', 'edge_nmi_3ds_version'=>'2.2.0',
    'edge_nmi_ds_id'=>'19304dc2-58e0-497f-8508-f434c45a7a05',
    'edge_nmi_3ds_request_amount'=>'10.00', 'edge_nmi_3ds_request_currency'=>'GBP',
  ], $post);
  if ($response !== null) $GLOBALS['edge_qa_responses'][] = $response;
  wc_clear_notices();
  return $gateway->process_payment($order->get_id());
}
WC()->session = new WC_Session_Handler();
WC()->cart = new WC_Cart();
$qa_settings = array_merge(get_option('woocommerce_edge_nmi_settings', []), ['enabled'=>'yes','tokenization_key_test'=>'qa-public-token-key','api_key_test'=>'local-test-key','test_mode'=>'yes','three_ds_enabled'=>'yes','debug'=>'no','webhook_secret'=>'local-webhook-fixture-secret']);
update_option('woocommerce_edge_nmi_settings', $qa_settings);
$gateway = edge_nmi_get_gateway_instance();
$gateway->settings = $qa_settings;
foreach (WC()->payment_gateways()->payment_gateways() as $registered) {
  if ($registered->id === 'edge_nmi') $registered->settings = $qa_settings;
}
$storage = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'legacy';
echo "Payment lifecycle on $storage; WordPress " . get_bloginfo('version') . '; WooCommerce ' . WC_VERSION . '; PHP ' . PHP_VERSION . "\n";
$approved = 'response=1&responsetext=SUCCESS&authcode=123456&transactionid=fixture-approved&response_code=100';
$sale = edge_qa_order();
$result = edge_qa_submit($sale, $approved);
$sale = wc_get_order($sale->get_id());
edge_qa_assert($result['result'] === 'success' && $sale->is_paid(), 'approved sale persists paid order');
edge_qa_assert(end($GLOBALS['edge_qa_requests'])['cavv'] === base64_encode('fixture-cavv'), '3DS evidence is sent with the sale');
$count = count($GLOBALS['edge_qa_requests']);
edge_qa_submit($sale, null);
edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count, 'duplicate paid checkout makes no additional charge');
$auth = edge_qa_order();
edge_qa_submit($auth, $approved, 'auth');
$auth = wc_get_order($auth->get_id());
edge_qa_assert($auth->has_status('on-hold') && !$auth->is_paid(), 'authorization remains on hold');
$GLOBALS['edge_qa_responses'][] = $approved;
$capture = new ReflectionMethod($gateway, 'capture_authorized_order');
$captured = $capture->invoke($gateway, $auth, 'fixture');
edge_qa_assert(!is_wp_error($captured) && wc_get_order($auth->get_id())->is_paid(), 'capture marks authorization paid');
$count = count($GLOBALS['edge_qa_requests']);
$capture->invoke($gateway, wc_get_order($auth->get_id()), 'fixture');
edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count, 'second capture is blocked');
$void = edge_qa_order();
edge_qa_submit($void, $approved, 'auth');
$GLOBALS['edge_qa_responses'][] = $approved;
$gateway->handle_void_order_action(wc_get_order($void->get_id()));
edge_qa_assert(wc_get_order($void->get_id())->has_status('cancelled'), 'void cancels authorization');
// Exercise WooCommerce's actual refund-object-before-gateway lifecycle.
$GLOBALS['edge_qa_responses'][] = $approved;
$partial = wc_create_refund(['order_id'=>$sale->get_id(), 'amount'=>3, 'reason'=>'QA partial', 'refund_payment'=>true]);
if (is_wp_error($partial)) echo 'REFUND ERROR: ' . $partial->get_error_message() . "\n";
edge_qa_assert(!is_wp_error($partial) && (float) wc_get_order($sale->get_id())->get_total_refunded() === 3.0, 'partial refund records gateway reversal');
edge_qa_assert(end($GLOBALS['edge_qa_requests'])['type'] === 'refund', 'partial refund never voids full sale');
$GLOBALS['edge_qa_responses'][] = $approved;
$remaining = wc_create_refund(['order_id'=>$sale->get_id(), 'amount'=>7, 'reason'=>'QA remainder', 'refund_payment'=>true]);
edge_qa_assert(!is_wp_error($remaining) && wc_get_order($sale->get_id())->get_total_refunded() == 10.0, 'remaining refund respects earlier partial refund');
edge_qa_assert(end($GLOBALS['edge_qa_requests'])['type'] === 'refund', 'remaining refund after partial never voids original payment');
$full = edge_qa_order(); edge_qa_submit($full, $approved);
$GLOBALS['edge_qa_responses'][] = $approved;
$full_refund = wc_create_refund(['order_id'=>$full->get_id(), 'amount'=>10, 'refund_payment'=>true]);
edge_qa_assert(!is_wp_error($full_refund) && end($GLOBALS['edge_qa_requests'])['type'] === 'void', 'full unsettled refund can void sale');
$declined = edge_qa_order();
$result = edge_qa_submit($declined, 'response=2&responsetext=DECLINED&response_code=200');
edge_qa_assert($result['result'] === 'failure' && !wc_get_order($declined->get_id())->is_paid(), 'explicit decline never marks order paid');
foreach ([
  'response=3&responsetext=Rate%20limit%20exceeded&response_code=301',
  ['headers'=>[], 'body'=>'', 'response'=>['code'=>429,'message'=>'Too Many Requests'], 'cookies'=>[]],
] as $limited_response) {
  $limited_order = edge_qa_order();
  $count = count($GLOBALS['edge_qa_requests']);
  $result = edge_qa_submit($limited_order, $limited_response);
  $limited_order = wc_get_order($limited_order->get_id());
  edge_qa_assert($result['result'] === 'failure' && $limited_order->get_meta('_edge_nmi_last_result') === 'rate_limited' && $limited_order->get_meta('_edge_nmi_needs_review') === 'no', 'documented rate limit is recorded without an unknown-outcome lock');
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count + 1 && str_contains(wc_print_notices(true), 'wait before trying again'), 'rate limit asks the customer to wait and never automatically submits again');
  $first_trace = $limited_order->get_meta('_edge_nmi_last_trace_id');
  edge_qa_submit($limited_order, $approved);
  edge_qa_assert(wc_get_order($limited_order->get_id())->is_paid(), 'a later customer attempt can succeed after rate limiting');
  edge_qa_assert(wc_get_order($limited_order->get_id())->get_meta('_edge_nmi_last_trace_id') !== $first_trace, 'new financial attempt has a distinct reference even when the browser reuses its trace');
}
foreach (['sale', 'auth'] as $failed_action) {
  $failed_order = edge_qa_order();
  edge_qa_submit($failed_order, new WP_Error('http_request_failed', 'fixture timeout'), $failed_action);
  $failed_order = wc_get_order($failed_order->get_id());
  $payload = [
    'event_type'=>"transaction.$failed_action.failure", 'response'=>'2',
    'merchant_defined_field_1'=>$failed_order->get_meta('_edge_nmi_last_trace_id'),
    'merchant_defined_field_2'=>$failed_order->get_meta('_edge_nmi_last_idempotency_key'),
    'amount'=>'10.00', 'currency'=>'GBP',
  ];
  (new ReflectionMethod($gateway, 'apply_webhook_reconciliation'))->invoke($gateway, $failed_order, $payload, $payload['merchant_defined_field_1']);
  $failed_order = wc_get_order($failed_order->get_id());
  edge_qa_assert($failed_order->has_status('failed') && $failed_order->get_meta('_edge_nmi_needs_review') === 'no', 'exact terminal failure resolves an unknown checkout in real WooCommerce storage');
  edge_qa_submit($failed_order, $approved, $failed_action);
  edge_qa_assert(wc_get_order($failed_order->get_id())->get_meta('_edge_nmi_last_result') === ($failed_action === 'auth' ? 'approved_auth' : 'approved_sale'), 'a fresh attempt reaches the gateway after exact failure reconciliation');
}
foreach ([new WP_Error('http_request_failed','fixture timeout'), 'unreadable-response'] as $response) {
  $unknown = edge_qa_order();
  edge_qa_submit($unknown, $response);
  $unknown = wc_get_order($unknown->get_id());
  edge_qa_assert($unknown->get_meta('_edge_nmi_needs_review') === 'yes' && $unknown->get_meta('_edge_nmi_last_result') === 'outcome_unknown', 'uncertain gateway outcome requires review');
  $count = count($GLOBALS['edge_qa_requests']);
  edge_qa_submit($unknown, null);
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count, 'uncertain checkout cannot be charged again');
}
foreach ([
  new WP_Error('http_request_failed','timeout after webhook'),
  ['response'=>['code'=>500], 'body'=>'server error', 'headers'=>[], 'cookies'=>[]],
  ['response'=>['code'=>200], 'body'=>'&&', 'headers'=>[], 'cookies'=>[]],
  ['response'=>['code'=>200], 'body'=>'response=3&response_code=420', 'headers'=>[], 'cookies'=>[]],
] as $late_response) {
  $webhook_first = edge_qa_order();
  $count = count($GLOBALS['edge_qa_requests']);
  $result = edge_qa_submit($webhook_first, ['fixture_webhook_failure'=>$late_response]);
  $webhook_first = wc_get_order($webhook_first->get_id());
  edge_qa_assert($result['result'] === 'failure' && $webhook_first->has_status('failed') && $webhook_first->get_meta('_edge_nmi_needs_review') === 'no', 'definitive failure delivered before an ambiguous HTTP result remains resolved');
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count + 1, 'webhook-first failure never triggers an automatic replacement payment');
}
// Missing or mismatched browser diagnostics must never veto a payment request.
foreach ([
  ['edge_nmi_3ds_request_amount'=>'', 'edge_nmi_3ds_request_currency'=>''],
  ['edge_nmi_3ds_request_amount'=>'9.00'],
  ['edge_nmi_3ds_request_currency'=>'USD'],
  ['edge_nmi_3ds_request_amount'=>'not-a-diagnostic'],
  ['edge_nmi_cavv'=>'', 'edge_nmi_xid'=>'', 'edge_nmi_cardholder_auth'=>'attempted', 'edge_nmi_eci'=>'06'],
  ['edge_nmi_cavv'=>'', 'edge_nmi_xid'=>'', 'edge_nmi_cardholder_auth'=>'', 'edge_nmi_eci'=>''],
  ['edge_nmi_payment_token'=>'opaque:+/=', 'edge_nmi_cavv'=>'short:', 'edge_nmi_ds_id'=>'provider/opaque+id'],
  ['edge_nmi_company'=>'Autofilled company'],
] as $post) {
  $forwarded = edge_qa_order();
  $count = count($GLOBALS['edge_qa_requests']);
  $result = edge_qa_submit($forwarded, $approved, 'sale', $post);
  $request = end($GLOBALS['edge_qa_requests']);
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count + 1 && $result['result'] === 'success', 'provider callback reaches gateway despite optional fields/diagnostics/legacy trap field');
  edge_qa_assert($request['amount'] === '10.00' && $request['currency'] === 'GBP', 'gateway receives server-calculated order amount and currency');
  if (isset($post['edge_nmi_payment_token'])) edge_qa_assert($request['payment_token'] === $post['edge_nmi_payment_token'] && $request['cavv'] === $post['edge_nmi_cavv'] && $request['directory_server_id'] === $post['edge_nmi_ds_id'], 'opaque provider token and authentication values are forwarded without invented format restrictions');
}
// Definitive gateway errors must not create a permanent local retry prohibition.
foreach (['300','410','411','440','441','460','461'] as $code) {
  $rejected = edge_qa_order();
  $result = edge_qa_submit($rejected, 'response=3&response_code='.$code.'&responsetext=Fixture+gateway+rejection');
  $rejected = wc_get_order($rejected->get_id());
  edge_qa_assert($result['result'] === 'failure' && $rejected->get_meta('_edge_nmi_last_result') === 'declined_or_failed' && $rejected->get_meta('_edge_nmi_needs_review') === 'no', 'documented rejection '.$code.' remains a failure without an unknown flag');
  $count = count($GLOBALS['edge_qa_requests']);
  $result = edge_qa_submit($rejected, $approved, 'sale', ['edge_nmi_payment_token'=>'fresh-token-'.$rejected->get_id()]);
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count+1 && $result['result'] === 'success', 'fresh attempt after definitive rejection '.$code.' reaches gateway');
}
foreach (['400','420','421','430',''] as $code) {
  $unconfirmed = edge_qa_order();
  edge_qa_submit($unconfirmed, 'response=3&response_code='.$code.'&responsetext=Fixture+ambiguous+error');
  $count = count($GLOBALS['edge_qa_requests']);
  edge_qa_submit(wc_get_order($unconfirmed->get_id()), null);
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count && wc_get_order($unconfirmed->get_id())->get_meta('_edge_nmi_needs_review') === 'yes', 'communication/duplicate/unspecified error '.$code.' cannot cause a second charge');
}
foreach ([['edge_nmi_nonce'=>'invalid'], ['edge_nmi_payment_token'=>'']] as $post) {
  $invalid = edge_qa_order(); $count = count($GLOBALS['edge_qa_requests']);
  edge_qa_submit($invalid, null, 'sale', $post);
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count, 'invalid session or absent token is still rejected without a gateway request');
}
$unknown_capture = edge_qa_order();
edge_qa_submit($unknown_capture, $approved, 'auth');
$GLOBALS['edge_qa_responses'][] = new WP_Error('http_request_failed', 'fixture capture timeout');
$capture_result = $capture->invoke($gateway, wc_get_order($unknown_capture->get_id()), 'fixture');
edge_qa_assert(is_wp_error($capture_result) && wc_get_order($unknown_capture->get_id())->get_meta('_edge_nmi_followup_state') === 'outcome_unknown', 'capture timeout retains unresolved follow-up');
$count = count($GLOBALS['edge_qa_requests']);
$capture->invoke($gateway, wc_get_order($unknown_capture->get_id()), 'fixture');
edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count, 'capture timeout cannot cause a duplicate capture');
$unknown_refund = edge_qa_order(); edge_qa_submit($unknown_refund, $approved);
$GLOBALS['edge_qa_responses'][] = new WP_Error('http_request_failed', 'fixture refund timeout');
$refund_result = wc_create_refund(['order_id'=>$unknown_refund->get_id(), 'amount'=>3, 'refund_payment'=>true]);
edge_qa_assert(is_wp_error($refund_result) && wc_get_order($unknown_refund->get_id())->get_meta('_edge_nmi_followup_state') === 'outcome_unknown', 'refund timeout retains unresolved follow-up after Woo rollback');
$count = count($GLOBALS['edge_qa_requests']);
wc_create_refund(['order_id'=>$unknown_refund->get_id(), 'amount'=>3, 'refund_payment'=>true]);
edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $count, 'refund timeout cannot cause a duplicate reversal');
// Validate native transaction lookup in either datastore without mirrored metadata.
// Test the data query directly; reconciliation correlation is covered separately.
$orders = wc_get_orders(['transaction_id'=>'fixture-approved','payment_method'=>'edge_nmi','return'=>'ids','limit'=>100]);
edge_qa_assert(in_array($auth->get_id(), $orders, true), 'native transaction ID query finds captured order');
$review = wc_get_orders(['payment_method'=>'edge_nmi','meta_key'=>'_edge_nmi_needs_review','meta_value'=>'yes','return'=>'ids','limit'=>100]);
edge_qa_assert(in_array($unknown->get_id(), $review, true) && !in_array($auth->get_id(), $review, true), 'diagnostics metadata query finds only review orders');
edge_qa_assert(count($GLOBALS['edge_qa_responses']) === 0, 'all expected gateway responses consumed exactly once');
$summary_order = edge_qa_order();
$previous_title = $gateway->title;
$gateway->title = 'Customer-facing card title';
ob_start();
$gateway->render_order_support_summary($summary_order);
$summary_html = ob_get_clean();
$gateway->title = $previous_title;
edge_qa_assert(strpos($summary_html, 'via ' . esc_html($gateway->get_method_title()) . '</em>') !== false, 'refund instructions name the actual WooCommerce gateway refund button');
edge_qa_assert((bool) preg_match('/Wallet type<\/th>\s*<td>Not recorded<\/td>/', $summary_html), 'missing wallet attribution is shown as not recorded');
// A 3DS request correction must not remove the merchant's financial route.
$previous_processor = $gateway->settings['processor_id'] ?? '';
foreach (['cashflows', 'worldpayecom', 'ecom'] as $processor) {
  $gateway->settings['processor_id'] = $processor;
  foreach (WC()->payment_gateways()->payment_gateways() as $registered) {
    if ($registered->id === 'edge_nmi') $registered->settings['processor_id'] = $processor;
  }
  foreach (['sale', 'auth'] as $mode) {
    $routed = edge_qa_order();
    $before = count($GLOBALS['edge_qa_requests']);
    $result = edge_qa_submit($routed, $approved, $mode);
    $request = end($GLOBALS['edge_qa_requests']);
    edge_qa_assert($result['result'] === 'success' && count($GLOBALS['edge_qa_requests']) === $before + 1 && $request['processor_id'] === $processor && $request['type'] === $mode, "$processor $mode retains the configured financial route and submits once");
    edge_qa_assert($request['amount'] === '10.00' && $request['currency'] === 'GBP' && $request['cardholder_auth'] === 'verified' && $request['cavv'] === base64_encode('fixture-cavv'), "$processor $mode retains server totals and completed 3DS evidence");
    if ($mode === 'auth') {
      $GLOBALS['edge_qa_responses'][] = $approved;
      $result = $capture->invoke($gateway, wc_get_order($routed->get_id()), 'fixture');
      $request = end($GLOBALS['edge_qa_requests']);
      edge_qa_assert(!is_wp_error($result) && $request['type'] === 'capture' && $request['processor_id'] === $processor, "$processor capture retains the configured financial route");
    } else {
      $GLOBALS['edge_qa_responses'][] = 'response=1&response_code=100&transactionid=fixture-refund-' . $processor;
      $result = wc_create_refund(['order_id'=>$routed->get_id(), 'amount'=>2, 'refund_payment'=>true]);
      $request = end($GLOBALS['edge_qa_requests']);
      edge_qa_assert(!is_wp_error($result) && $request['type'] === 'refund' && $request['amount'] === '2.00' && $request['processor_id'] === $processor, "$processor partial refund retains the configured financial route and amount");
    }
  }
  $routed_void = edge_qa_order();
  edge_qa_submit($routed_void, $approved, 'auth');
  $GLOBALS['edge_qa_responses'][] = $approved;
  $gateway->handle_void_order_action(wc_get_order($routed_void->get_id()));
  $request = end($GLOBALS['edge_qa_requests']);
  edge_qa_assert($request['type'] === 'void' && $request['processor_id'] === $processor && wc_get_order($routed_void->get_id())->has_status('cancelled'), "$processor void retains the financial route and confirmed outcome");
}
$gateway->settings['processor_id'] = '';
$default_route = edge_qa_order();
edge_qa_submit($default_route, $approved);
edge_qa_assert(!array_key_exists('processor_id', end($GLOBALS['edge_qa_requests'])), 'an unconfigured financial route retains documented default selection');
$gateway->settings['processor_id'] = $previous_processor;
foreach (WC()->payment_gateways()->payment_gateways() as $registered) {
  if ($registered->id === 'edge_nmi') $registered->settings['processor_id'] = $previous_processor;
}
edge_qa_assert(count($GLOBALS['edge_qa_responses']) === 0, 'routed financial operations consume each expected response exactly once');
echo "Payment lifecycle fixture complete.\n";
