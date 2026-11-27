<?php
/** Real WooCommerce CRUD, MariaDB lock SQL; synthetic NMI responses only. */
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') throw new RuntimeException('Isolated localhost fixture only.');
global $gateway, $checks;
$checks = 0;
function rc5_check($ok, $message) {
  if (!$ok) throw new RuntimeException($message);
  $GLOBALS['checks']++; echo "PASS: $message\n";
}
WC()->session = new WC_Session_Handler(); WC()->cart = new WC_Cart();
$gateway = edge_nmi_get_gateway_instance();
$gateway->settings = array_merge($gateway->settings, ['enabled'=>'yes','test_mode'=>'yes','api_key_test'=>'synthetic-local-key','transaction_type'=>'auth','stock_check_mode'=>'no','debug'=>'no','webhook_secret'=>'local-rc5-secret']);
update_option('woocommerce_edge_nmi_settings', $gateway->settings);
foreach (WC()->payment_gateways()->payment_gateways() as $registered) if ($registered->id==='edge_nmi') $registered->settings=$gateway->settings;
$GLOBALS['rc5_requests'] = []; $GLOBALS['rc5_response'] = 'response=1&response_code=100&transactionid=local-rc5-approved';
$GLOBALS['rc5_before_response'] = null;
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', function($pre, $args, $url) {
  if ($url !== 'https://secure.networkmerchants.com/api/transact.php') return new WP_Error('local_block', 'External requests blocked');
  $GLOBALS['rc5_requests'][] = $args['body'];
  if ($GLOBALS['rc5_before_response']) ($GLOBALS['rc5_before_response'])($args['body']);
  $response = $GLOBALS['rc5_response'];
  if (is_wp_error($response)) return $response;
  return ['headers'=>[], 'body'=>$response, 'response'=>['code'=>200], 'cookies'=>[]];
}, 2000, 3);
function rc5_auth() {
  $order = wc_create_order(); $order->set_payment_method('edge_nmi'); $order->set_currency('GBP');
  foreach ([80,20] as $amount) {
    $item = new WC_Order_Item_Product(); $item->set_name('Local fixture item'); $item->set_quantity(1);
    $item->set_subtotal($amount); $item->set_total($amount); $order->add_item($item);
  }
  $order->calculate_totals(false); $order->save();
  $_SERVER['REQUEST_METHOD'] = 'POST';
  $_POST = ['edge_nmi_nonce'=>wp_create_nonce('edge_nmi_checkout'),'edge_nmi_payment_token'=>'local-rc5-token-'.$order->get_id()];
  $GLOBALS['rc5_response'] = 'response=1&response_code=100&transactionid=local-auth-'.$order->get_id();
  $result = $GLOBALS['gateway']->process_payment($order->get_id());
  $current = wc_get_order($order->get_id());
  rc5_check($result['result']==='success' && $current->has_status('on-hold') && !$current->is_paid(), 'Real checkout authorizes 100.00 and remains On hold.');
  return $current;
}
function rc5_capture($order, $response='response=1&response_code=100&transactionid=local-capture') {
  $GLOBALS['rc5_response']=$response;
  return (new ReflectionMethod($GLOBALS['gateway'], 'capture_authorized_order'))->invoke($GLOBALS['gateway'],$order,'fixture');
}
function rc5_fresh($order) { return (new ReflectionMethod($GLOBALS['gateway'],'read_current_order'))->invoke($GLOBALS['gateway'],$order->get_id()); }
function rc5_last() { return end($GLOBALS['rc5_requests']); }
function rc5_no_lock($order) { return get_option('edge_nmi_lock_'.$order->get_id(),false)===false; }

// Original reproduction: edit an actual On-hold order by removing its £20 item.
$original=rc5_auth(); rc5_check($original->is_editable(), 'WooCommerce permits editing the authorized On-hold order.');
$edited=wc_get_order($original->get_id()); $items=array_values($edited->get_items()); $edited->remove_item($items[1]->get_id());
$edited->calculate_totals(false); $edited->save();
rc5_check((float)$original->get_total()===100.0 && (float)$edited->get_total()===80.0, 'Staff edit persists 80.00 while the caller still holds the old 100.00 snapshot.');
$result=rc5_capture($original); $fresh=rc5_fresh($original);
rc5_check(!is_wp_error($result) && rc5_last()['type']==='capture' && rc5_last()['amount']==='80.00', 'Capture reloads edited order and submits exactly 80.00 to NMI.');
rc5_check($fresh->is_paid() && $fresh->get_meta('_edge_nmi_captured_amount')==='80.00' && $fresh->get_meta('_edge_nmi_captured_currency')==='GBP', 'Approved capture records 80.00 GBP and completes payment through WooCommerce.');
$before=count($GLOBALS['rc5_requests']); rc5_capture($fresh);
rc5_check(count($GLOBALS['rc5_requests'])===$before && rc5_no_lock($fresh), 'Duplicate capture sends no request and releases its own lock.');
$GLOBALS['rc5_response']='response=1&response_code=100&transactionid=local-refund';
$refund=wc_create_refund(['order_id'=>$fresh->get_id(),'amount'=>80,'refund_payment'=>true]);
rc5_check(!is_wp_error($refund) && (float)rc5_fresh($fresh)->get_total_refunded()===80.0, 'WooCommerce can fully reverse the edited 80.00 capture.'.(is_wp_error($refund)?' '.$refund->get_error_message():''));
$before=count($GLOBALS['rc5_requests']); $extra=wc_create_refund(['order_id'=>$fresh->get_id(),'amount'=>1,'refund_payment'=>true]);
rc5_check(is_wp_error($extra) && count($GLOBALS['rc5_requests'])===$before && rc5_no_lock($fresh), 'Refund cannot exceed the actual captured balance.');

foreach ([100,80.25,120] as $amount) {
  $order=rc5_auth(); $order->set_total($amount); $order->save();
  $result=rc5_capture($order); $fresh=rc5_fresh($order);
  rc5_check(!is_wp_error($result) && rc5_last()['amount']===wc_format_decimal($amount,2) && $fresh->get_meta('_edge_nmi_captured_amount')===wc_format_decimal($amount,2), 'Unchanged, fractional or increased total is sent exactly and NMI approval is honored: '.$amount);
  rc5_check(rc5_no_lock($fresh), 'Successful capture releases its exact lock.');
}
$order=rc5_auth(); $order->set_total(80); $order->delete_meta_data('_edge_nmi_authorized_amount'); $order->save(); rc5_capture($order);
rc5_check(rc5_last()['amount']==='80.00', 'Older authorization without original amount metadata captures the current total.');

$order=rc5_auth(); $order->set_total(120); $order->save();
$result=rc5_capture($order,'response=2&response_code=200&responsetext=DECLINED'); $fresh=rc5_fresh($order);
rc5_check(is_wp_error($result) && rc5_last()['amount']==='120.00' && !$fresh->is_paid() && $fresh->get_meta('_edge_nmi_needs_review')==='no', 'NMI can decline an increased amount; plugin does not decide the outcome locally.');
$fresh->set_total(80); $fresh->save(); $before=count($GLOBALS['rc5_requests']); $result=rc5_capture($fresh);
rc5_check(!is_wp_error($result) && rc5_last()['amount']==='80.00' && count($GLOBALS['rc5_requests'])===$before+1, 'After definite decline, staff correction can capture the newly edited amount once.');
foreach (['zero','currency'] as $case) {
  $order=rc5_auth(); if($case==='zero') $order->set_total(0); else $order->set_currency('USD'); $order->save();
  $before=count($GLOBALS['rc5_requests']); $result=rc5_capture($order);
  rc5_check(is_wp_error($result) && !$order->is_paid() && count($GLOBALS['rc5_requests'])===$before && rc5_no_lock($order), 'Existing '.$case.' safeguard makes no capture and releases its lock.');
}
foreach ([100,80] as $total) {
  $order=rc5_auth(); $order->set_total($total); $order->save();
  $refund=wc_create_refund(['order_id'=>$order->get_id(),'amount'=>10,'refund_payment'=>false]);
  rc5_check(!is_wp_error($refund), 'Real manual refund records a pre-capture order adjustment.');
  $result=rc5_capture(rc5_fresh($order));
  rc5_check(!is_wp_error($result) && rc5_last()['amount']===wc_format_decimal($total-10,2), 'Existing refunds reduce current payable amount once: '.$total.' less 10.');
}

// Lost capture response: exact smaller amount must remain bound to reconciliation.
foreach ([80,120] as $capture_total) {
$order=rc5_auth(); $order->set_total($capture_total); $order->save();
$result=rc5_capture($order,new WP_Error('local_timeout','Synthetic lost response')); $fresh=rc5_fresh($order); $body=rc5_last();
rc5_check(is_wp_error($result) && !$fresh->is_paid() && $fresh->get_meta('_edge_nmi_followup_amount')===wc_format_decimal($capture_total,2) && $fresh->get_meta('_edge_nmi_capture_in_flight')==='unknown', 'Lost response preserves unresolved capture for the exact edited amount.');
$before=count($GLOBALS['rc5_requests']); rc5_capture($fresh);
rc5_check(count($GLOBALS['rc5_requests'])===$before && rc5_no_lock($fresh), 'Unknown capture cannot be submitted again.');
$payload=['event_type'=>'transaction.capture.success','order_id'=>(string)$order->get_id(),'transaction_id'=>'local-reconciled-capture','merchant_defined_field_1'=>$body['merchant_defined_field_1'],'currency'=>'GBP','action_amount'=>wc_format_decimal($capture_total,2)];
$matches=new ReflectionMethod($gateway,'webhook_payload_matches_order');
rc5_check(!$matches->invoke($gateway,$fresh,array_merge($payload,['action_amount'=>wc_format_decimal($capture_total+20,2)]),true), 'Callback for a different amount cannot confirm the edited operation.');
$raw=wp_json_encode($payload); $t=(string)time(); $_SERVER['HTTP_WEBHOOK_SIGNATURE']='t='.$t.',s='.hash_hmac('sha256',$t.'.'.$raw,'local-rc5-secret');
rc5_check((new ReflectionMethod($gateway,'verify_webhook_signature'))->invoke($gateway,$raw,$payload) && $matches->invoke($gateway,$fresh,$payload,true), 'Signed callback matches the exact pending edited capture.');
$result=(new ReflectionMethod($gateway,'process_webhook_event'))->invoke($gateway,$order->get_id(),$payload,'EDGE-LOCAL-RECONCILE'); $fresh=rc5_fresh($order);
rc5_check($result['status']===200 && $fresh->is_paid() && $fresh->get_meta('_edge_nmi_captured_amount')===wc_format_decimal($capture_total,2) && rc5_no_lock($fresh), 'Webhook resolves exact edited capture without another financial request.');

}

// Real options-table ownership and compatibility with old RC4 leases.
$acquire=new ReflectionMethod($gateway,'acquire_attempt_lock'); $release=new ReflectionMethod($gateway,'release_attempt_locks');
$key='edge_nmi_lock_rc5_native'; delete_option($key);
$a=$acquire->invoke($gateway,$key,'same-trace'); rc5_check(is_string($a) && $a!=='', 'First lease is acquired in MariaDB.');
rc5_check($acquire->invoke($gateway,$key,'other')===false, 'Active lease excludes another worker.');
$release->invoke($gateway,$key,'incorrect-handle'); rc5_check(get_option($key,false)!==false, 'Wrong handle cannot release a lease.');
$release->invoke($gateway,$key,$a); $b=$acquire->invoke($gateway,$key,'same-trace');
rc5_check($a!==$b, 'Reused trace still receives a distinct lease handle.');
$release->invoke($gateway,$key,$a); rc5_check(maybe_serialize(get_option($key))===$b, 'Old handle cannot delete newer lease with the same trace.');
$release->invoke($gateway,$key,$b); rc5_check(get_option($key,false)===false, 'Current owner can release its lease.');
add_option($key,['owner'=>'rc4-worker','expires_at'=>time()-1],'',false);
$old=get_option($key); $new=$acquire->invoke($gateway,$key,'new-worker');
rc5_check(is_string($new) && maybe_serialize(get_option($key))===$new, 'Expired RC4-format lease upgrades atomically without migration.');
$release->invoke($gateway,$key,maybe_serialize($old)); rc5_check(maybe_serialize(get_option($key))===$new, 'Expired legacy owner cannot delete replacement.');
global $wpdb; rc5_check($wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name=%s",$key))==='no', 'Lock stays outside autoloaded settings.');
// Force a stale options cache; acquisition must trust durable ownership.
wp_cache_set($key,maybe_serialize(['owner'=>'stale','expires_at'=>time()-1]),'options');
rc5_check($acquire->invoke($gateway,$key,'cache-contender')===false, 'Stale expired object-cache value cannot replace an active database lease.');
$release->invoke($gateway,$key,$new); rc5_check(get_option($key,false)===false, 'Owner release invalidates cached option state.');
echo 'RC5 targeted fixture complete: '.$checks.' checks; WP '.get_bloginfo('version').'; Woo '.WC_VERSION.'; PHP '.PHP_VERSION.'; '.(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'HPOS':'legacy')."\n";
