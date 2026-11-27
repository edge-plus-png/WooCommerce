<?php
// Regression tests for checkout ownership. Isolated installation only.
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') {
  throw new RuntimeException('Only the isolated local fixture may run these probes.');
}
add_filter('pre_wp_mail', '__return_true');
$GLOBALS['audit_requests'] = [];
$GLOBALS['audit_response'] = null;
$GLOBALS['audit_before_response'] = null;
add_filter('pre_http_request', function ($pre, $args, $url) {
  if ($url !== 'https://secure.networkmerchants.com/api/transact.php') {
    return new WP_Error('audit_no_network', 'External HTTP blocked.');
  }
  $GLOBALS['audit_requests'][] = $args['body'];
  if (is_callable($GLOBALS['audit_before_response'])) {
    ($GLOBALS['audit_before_response'])($args['body']);
  }
  if ($GLOBALS['audit_response'] === null) throw new RuntimeException('Unexpected gateway request.');
  return $GLOBALS['audit_response'];
}, 2000, 3);
function audit_require($condition, $message) {
  if (!$condition) throw new RuntimeException($message);
  echo 'PASS: ' . $message . "\n";
}
function audit_response($text) {
  return ['headers'=>[], 'body'=>$text, 'response'=>['code'=>200,'message'=>'OK'], 'cookies'=>[]];
}
function audit_submit($order, $response) {
  $_SERVER['REQUEST_METHOD'] = 'POST';
  $_POST = [
    'edge_nmi_nonce'=>wp_create_nonce('edge_nmi_checkout'),
    'edge_nmi_payment_token'=>'local-audit-token-' . $order->get_id(),
    'edge_nmi_submit_id'=>'local-audit-submit-' . $order->get_id(),
    'edge_nmi_client_trace'=>'EDGE-AUDIT-' . $order->get_id(),
  ];
  $GLOBALS['audit_response'] = $response;
  wc_clear_notices();
  return edge_nmi_get_gateway_instance()->process_payment($order->get_id());
}
function audit_order($product) {
  $order = wc_create_order();
  $order->set_payment_method('edge_nmi');
  $order->set_currency('GBP');
  $order->set_billing_email('audit@example.invalid');
  $order->add_product($product, 1);
  $order->calculate_totals();
  $order->save();
  return $order;
}
$settings = array_merge(get_option('woocommerce_edge_nmi_settings', []), [
  'enabled'=>'yes','test_mode'=>'yes','api_key_test'=>'local-audit-key',
  'tokenization_key_test'=>'local-audit-public-key','transaction_type'=>'sale',
  'stock_check_mode'=>'no','success_order_status'=>'processing','debug'=>'no',
  'webhook_secret'=>'local-audit-webhook-secret',
]);
update_option('woocommerce_edge_nmi_settings', $settings);
$gateway = edge_nmi_get_gateway_instance();
$gateway->settings = $settings;
WC()->session = new WC_Session_Handler();
WC()->customer = new WC_Customer(0, true);
WC()->customer->set_billing_country('GB');
WC()->customer->set_shipping_country('GB');
WC()->cart = new WC_Cart();
update_option('woocommerce_currency','GBP');
$product = new WC_Product_Simple();
$product->set_name('Local overbuild probe digital item');
$product->set_status('publish');
$product->set_regular_price('10.00');
$product->set_virtual(true);
$product->set_downloadable(true);
$product->save();
$approved = audit_response('response=1&response_code=100&responsetext=SUCCESS&transactionid=local-audit-approved');
$result = ['plugin'=>EDGE_NMI_PLUGIN_VERSION,'wordpress'=>get_bloginfo('version'),'woocommerce'=>WC_VERSION,'php'=>PHP_VERSION,
  'storage'=>\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'HPOS':'legacy',
  'external_network'=>'blocked; synthetic gateway responses only'];

// Compare core's status decision against the plugin's decision for the same item.
$core = audit_order($product);
$core->payment_complete('local-core-reference');
$via_plugin = audit_order($product);
$gateway_result = audit_submit($via_plugin, $approved);
$result['status_override'] = ['core'=>wc_get_order($core->get_id())->get_status(),
  'plugin'=>wc_get_order($via_plugin->get_id())->get_status(),'checkout_result'=>$gateway_result['result']];
audit_require($result['status_override']['core']==='completed' && $result['status_override']['plugin']==='completed', 'WooCommerce must own the completed status.');

// Core's actual cart/order creation resumes Pending/Failed, but replaces On hold.
WC()->cart->add_to_cart($product->get_id(),1);
WC()->cart->calculate_totals();
$data = ['payment_method'=>'edge_nmi','billing_email'=>'audit@example.invalid',
  'billing_first_name'=>'Local','billing_last_name'=>'Audit','billing_country'=>'GB'];
WC()->session->set('order_awaiting_payment',0);
$first_id = WC()->checkout()->create_order($data);
audit_require(!is_wp_error($first_id), 'Core creates the first checkout order.');
WC()->session->set('order_awaiting_payment',$first_id);
$before = count($GLOBALS['audit_requests']);
$first_result = audit_submit(wc_get_order($first_id), audit_response('response=3&response_code=420&responsetext=Communication%20error'));
$first = wc_get_order($first_id);
$next_id = WC()->checkout()->create_order($data);
audit_require(!is_wp_error($next_id), 'Core processes the next checkout submit.');
$next_result = audit_submit(wc_get_order($next_id), $approved);
$result['unknown_then_retry'] = ['first_order'=>$first_id,'first_result'=>$first_result['result'],
  'first_status'=>$first->get_status(),'first_gateway_state'=>$first->get_meta('_edge_nmi_last_result',true),
  'replacement_order'=>$next_id,'replacement_result'=>$next_result['result'],
  'financial_requests'=>count($GLOBALS['audit_requests'])-$before,
  'request_order_ids'=>array_column(array_slice($GLOBALS['audit_requests'],$before),'orderid')];
audit_require($first->has_status('pending') && $first->get_meta('_edge_nmi_last_result',true)==='outcome_unknown'
  && $next_id===$first_id && count($GLOBALS['audit_requests'])-$before===1 && $next_result['result']==='failure', 'Unknown checkout must reuse the original order without another request.');

// A verified and exactly correlated positive webhook wins before HTTP timeout.
$r = new ReflectionClass($gateway);
$reconcile = $r->getMethod('apply_webhook_reconciliation');
$matches = $r->getMethod('webhook_payload_matches_order');
$verify = $r->getMethod('verify_webhook_signature');
$read_payload = $r->getMethod('read_webhook_payload');
$webhook_observed = [];
$GLOBALS['audit_before_response'] = function ($body) use ($gateway,$reconcile,$matches,$verify,$read_payload,&$webhook_observed) {
  $order = wc_get_order((int)$body['orderid']);
  $raw = wp_json_encode(['event_type'=>'transaction.sale.success','event_body'=>[
    'transaction_id'=>'local-webhook-approved','condition'=>'pendingsettlement',
    'order_id'=>$body['orderid'],'merchant_defined_field_1'=>$body['merchant_defined_field_1'],
    'merchant_defined_field_2'=>$body['merchant_defined_field_2'],'currency'=>$body['currency'],
    'action'=>['amount'=>$body['amount'],'action_type'=>'sale','success'=>'1','response_code'=>'100'],
  ]]);
  $_SERVER['CONTENT_TYPE'] = 'application/json';
  $payload = $read_payload->invoke($gateway,$raw);
  $timestamp = (string)time();
  $_SERVER['HTTP_WEBHOOK_SIGNATURE'] = 't='.$timestamp.',s=' . hash_hmac('sha256',$timestamp.'.'.$raw,'local-audit-webhook-secret');
  audit_require($verify->invoke($gateway,$raw,$payload) && $matches->invoke($gateway,$order,$payload,true), 'The positive webhook signature and attempt match are valid.');
  $webhook_observed = ['reconciliation'=>$reconcile->invoke($gateway,$order,$payload,$body['merchant_defined_field_1'])];
  $fresh = wc_get_order($order->get_id());
  $webhook_observed['paid_before_timeout'] = $fresh->is_paid();
  $webhook_observed['result_before_timeout'] = $fresh->get_meta('_edge_nmi_last_result',true);
};
$early_webhook_order = audit_order($product);
$returned = audit_submit($early_webhook_order,new WP_Error('local_timeout','Synthetic response lost after verified webhook.'));
$fresh = wc_get_order($early_webhook_order->get_id());
$result['positive_webhook_then_timeout'] = array_merge($webhook_observed, ['checkout_result'=>$returned['result'],
  'paid_after_timeout'=>$fresh->is_paid(),'result_after_timeout'=>$fresh->get_meta('_edge_nmi_last_result',true),
  'review_after_timeout'=>$fresh->get_meta('_edge_nmi_needs_review',true)]);
audit_require($fresh->is_paid() && $returned['result']==='success' && $fresh->get_meta('_edge_nmi_last_result',true)==='approved_sale', 'A confirmed positive webhook must survive an HTTP timeout.');
$GLOBALS['audit_before_response'] = null;

// A credit is money returned to a card, not a successful checkout sale.
$credit_order = audit_order($product);
$raw = wp_json_encode(['event_type'=>'transaction.credit.success','event_body'=>[
  'condition'=>'pendingsettlement','order_id'=>$credit_order->get_id(),
  'transaction_id'=>'local-credit-reference','currency'=>'GBP',
  'action'=>['amount'=>'10.00','action_type'=>'credit','success'=>'1','response_code'=>'100'],
]]);
$_SERVER['CONTENT_TYPE'] = 'application/json';
$payload = $read_payload->invoke($gateway,$raw);
$timestamp = (string)time();
$_SERVER['HTTP_WEBHOOK_SIGNATURE'] = 't='.$timestamp.',s=' . hash_hmac('sha256',$timestamp.'.'.$raw,'local-audit-webhook-secret');
$signature_valid = $verify->invoke($gateway,$raw,$payload);
$matched = $matches->invoke($gateway,$credit_order,$payload,true);
audit_require($signature_valid && $matched, 'The test credit is genuinely signed and references the intended order.');
$credit_result = $reconcile->invoke($gateway,$credit_order,$payload,'EDGE-LOCAL-CREDIT');
$credit_order = wc_get_order($credit_order->get_id());
$result['credit_event_as_payment'] = ['signature_valid'=>$signature_valid,'order_matched'=>$matched,
  'reconciliation'=>$credit_result,'order_paid'=>$credit_order->is_paid(),'status'=>$credit_order->get_status()];
audit_require(!$credit_order->is_paid() && $credit_result==='ignored_event_type', 'A credit must never complete an unpaid sale.');

echo 'AUDIT_RESULT=' . wp_json_encode($result,JSON_UNESCAPED_SLASHES) . "\n";
