<?php
/** Real WooCommerce CRUD, MariaDB lock SQL; synthetic NMI responses only. */
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') throw new RuntimeException('Isolated localhost fixture only.');
global $gateway, $checks;
$checks = 0;
function rc6_check($ok, $message) {
  if (!$ok) throw new RuntimeException($message);
  $GLOBALS['checks']++; echo "PASS: $message\n";
}
WC()->session = new WC_Session_Handler(); WC()->cart = new WC_Cart();
$gateway = edge_nmi_get_gateway_instance();
$gateway->settings = array_merge($gateway->settings, ['enabled'=>'yes','test_mode'=>'yes','api_key_test'=>'synthetic-local-key','transaction_type'=>'auth','stock_check_mode'=>'no','debug'=>'no','webhook_secret'=>'local-rc6-secret']);
update_option('woocommerce_edge_nmi_settings', $gateway->settings);
foreach (WC()->payment_gateways()->payment_gateways() as $registered) if ($registered->id==='edge_nmi') $registered->settings=$gateway->settings;
$GLOBALS['rc6_requests'] = []; $GLOBALS['rc6_response'] = 'response=1&response_code=100&transactionid=local-rc6-approved';
$GLOBALS['rc6_before_response'] = null;
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', function($pre, $args, $url) {
  if ($url !== 'https://secure.networkmerchants.com/api/transact.php') return new WP_Error('local_block', 'External requests blocked');
  $GLOBALS['rc6_requests'][] = $args['body'];
  if ($GLOBALS['rc6_before_response']) ($GLOBALS['rc6_before_response'])($args['body']);
  $response = $GLOBALS['rc6_response'];
  if (is_wp_error($response)) return $response;
  return ['headers'=>[], 'body'=>$response, 'response'=>['code'=>200], 'cookies'=>[]];
}, 2000, 3);
function rc6_auth() {
  $order = wc_create_order(); $order->set_payment_method('edge_nmi'); $order->set_currency('GBP');
  foreach ([80,20] as $amount) {
    $item = new WC_Order_Item_Product(); $item->set_name('Local fixture item'); $item->set_quantity(1);
    $item->set_subtotal($amount); $item->set_total($amount); $order->add_item($item);
  }
  $order->calculate_totals(false); $order->save();
  $_SERVER['REQUEST_METHOD'] = 'POST';
  $_POST = ['edge_nmi_nonce'=>wp_create_nonce('edge_nmi_checkout'),'edge_nmi_payment_token'=>'local-rc6-token-'.$order->get_id()];
  $GLOBALS['rc6_response'] = 'response=1&response_code=100&transactionid=local-auth-'.$order->get_id();
  $result = $GLOBALS['gateway']->process_payment($order->get_id());
  $current = wc_get_order($order->get_id());
  rc6_check($result['result']==='success' && $current->has_status('on-hold') && !$current->is_paid(), 'Real checkout authorizes 100.00 and remains On hold.');
  return $current;
}
function rc6_capture($order, $response='response=1&response_code=100&transactionid=local-capture') {
  $GLOBALS['rc6_response']=$response;
  return (new ReflectionMethod($GLOBALS['gateway'], 'capture_authorized_order'))->invoke($GLOBALS['gateway'],$order,'fixture');
}
function rc6_fresh($order) { return (new ReflectionMethod($GLOBALS['gateway'],'read_current_order'))->invoke($GLOBALS['gateway'],$order->get_id()); }
function rc6_last() { return end($GLOBALS['rc6_requests']); }
function rc6_no_lock($order) { return get_option('edge_nmi_lock_'.$order->get_id(),false)===false; }

// Reproduce the reviewed defect through actual WooCommerce CRUD and gateway dispatch.
function rc6_adjust($order, $amount) {
  $before=count($GLOBALS['rc6_requests']);
  $refund=wc_create_refund(['order_id'=>$order->get_id(),'amount'=>$amount,'refund_payment'=>false]);
  rc6_check(!is_wp_error($refund) && count($GLOBALS['rc6_requests'])===$before, 'Manual adjustment records '.$amount.' without a gateway request.');
  wp_cache_flush(); return rc6_fresh($order);
}
function rc6_refund($order, $amount, $response='response=1&response_code=100&transactionid=local-refund') {
  $GLOBALS['rc6_response']=$response;
  $result=wc_create_refund(['order_id'=>$order->get_id(),'amount'=>$amount,'refund_payment'=>true]);
  wp_cache_flush(); return $result;
}
function rc6_captured($total=100, $adjustments=[10]) {
  $order=rc6_auth(); $order->set_total($total); $order->save();
  foreach($adjustments as $a) $order=rc6_adjust($order,$a);
  $result=rc6_capture($order);$order=rc6_fresh($order);$net=$total-array_sum($adjustments);
  rc6_check(!is_wp_error($result) && rc6_last()['amount']===wc_format_decimal($net,2) && $order->get_meta('_edge_nmi_captured_amount')===wc_format_decimal($net,2), 'Capture submits and records the exact adjusted balance '.$net.'.');
  rc6_check(is_array($order->get_meta('_edge_nmi_capture_refund_adjustments')) && count($order->get_meta('_edge_nmi_capture_refund_adjustments'))===count($adjustments) && wc_format_decimal(array_sum($order->get_meta('_edge_nmi_capture_refund_adjustments')),2)===wc_format_decimal(array_sum($adjustments),2),'Captured balance retains only the adjustment snapshot already deducted before capture.');
  return $order;
}
// Full reversal must reach NMI, despite the earlier non-financial adjustment.
foreach([[100,[10]],[80,[10]],[100,[3.25,6.75]],[80.25,[.25]],[100,[]]] as [$total,$adjustments]) {
  $order=rc6_captured($total,$adjustments);$amount=$total-array_sum($adjustments);$before=count($GLOBALS['rc6_requests']);
  $refund=rc6_refund($order,$amount);$body=rc6_last();$fresh=rc6_fresh($order);
  rc6_check(!is_wp_error($refund) && count($GLOBALS['rc6_requests'])===$before+1 && $body['type']==='void','Full remaining capture uses one approved NMI void, including after pre-capture adjustments.');
  rc6_check((float)$fresh->get_total_refunded()===(float)$total && $fresh->has_status('refunded') && $fresh->get_meta('_edge_nmi_needs_review')==='no','Full reversal leaves WooCommerce fully refunded without a review flag.');
}
// A settled full reversal may use linked refund only after a definitive void decline.
$order=rc6_captured();$seen=[];
$GLOBALS['rc6_before_response']=function($body) use (&$seen) { $seen[]=$body; $GLOBALS['rc6_response']=$body['type']==='void'?'response=2&response_code=200&responsetext=Settled':'response=1&response_code=100&transactionid=local-settled-refund'; };
$refund=rc6_refund($order,90);$GLOBALS['rc6_before_response']=null;
rc6_check(!is_wp_error($refund) && array_column($seen,'type')===['void','refund'] && $seen[1]['amount']==='90.00','Only definitive void decline permits the existing linked-refund fallback for the complete 90.00 capture.');
// Subsequent partial refunds must count each post-capture refund once.
foreach([[40,50],[89.99,.01]] as $amounts) {
  $order=rc6_captured();
  foreach($amounts as $amount) {
    $before=count($GLOBALS['rc6_requests']);$refund=rc6_refund($order,$amount);$body=rc6_last();
    rc6_check(!is_wp_error($refund) && count($GLOBALS['rc6_requests'])===$before+1 && $body['type']==='refund' && $body['amount']===wc_format_decimal($amount,2),'Partial/refund remainder submits exactly '.$amount.' once; never voids the original after a partial refund.');
  }
  $before=count($GLOBALS['rc6_requests']);$extra=rc6_refund($order,.01);
  rc6_check(is_wp_error($extra) && count($GLOBALS['rc6_requests'])===$before,'Over-refund is rejected after the adjusted capture has been fully reversed.');
}
// Explicit NMI decline does not consume the refund balance. A corrected retry is allowed.
$order=rc6_captured();$before=count($GLOBALS['rc6_requests']);
$declined=rc6_refund($order,40,'response=2&response_code=200&responsetext=DECLINED');
$fresh=rc6_fresh($order);
rc6_check(is_wp_error($declined) && count($GLOBALS['rc6_requests'])===$before+1 && (float)$fresh->get_total_refunded()===10.0 && $fresh->get_meta('_edge_nmi_followup_state')==='resolved','Explicit refund decline rolls back the in-flight Woo refund and keeps the original balance.');
$refund=rc6_refund($fresh,40);rc6_check(!is_wp_error($refund) && rc6_last()['amount']==='40.00','A fresh explicit attempt after definite decline refunds the exact requested amount.');
// No fallback or additional gateway request after transport loss/unknown result.
foreach(['void','refund'] as $action) {
  $order=rc6_captured();$before=count($GLOBALS['rc6_requests']);
  $result=rc6_refund($order,$action==='void'?90:40,new WP_Error('local_timeout','Synthetic lost response'));
  $fresh=rc6_fresh($order);
  rc6_check(is_wp_error($result) && count($GLOBALS['rc6_requests'])===$before+1 && rc6_last()['type']===$action && $fresh->get_meta('_edge_nmi_followup_state')==='outcome_unknown','Lost '.$action.' response remains unknown and never falls back automatically.');
  $before=count($GLOBALS['rc6_requests']);$retry=rc6_refund($fresh,$action==='void'?90:40);
  rc6_check(is_wp_error($retry) && count($GLOBALS['rc6_requests'])===$before,'Unknown '.$action.' blocks another financial request.');
}
// Capture snapshot survives a lost response followed by exact signed NMI reconciliation.
$order=rc6_auth();$order=rc6_adjust($order,10);
$unknown=rc6_capture($order,new WP_Error('local_timeout','Synthetic lost capture response'));$body=rc6_last();$fresh=rc6_fresh($order);
rc6_check(is_wp_error($unknown) && wc_format_decimal(array_sum($fresh->get_meta('_edge_nmi_capture_refund_adjustments')),2)==='10.00' && $body['amount']==='90.00','Capture adjustment snapshot is durable before the response can be lost.');
$payload=['event_type'=>'transaction.capture.success','order_id'=>(string)$order->get_id(),'transaction_id'=>'local-reconciled-capture','merchant_defined_field_1'=>$body['merchant_defined_field_1'],'currency'=>'GBP','action_amount'=>'90.00'];
$raw=wp_json_encode($payload);$t=(string)time();$_SERVER['HTTP_WEBHOOK_SIGNATURE']='t='.$t.',s='.hash_hmac('sha256',$t.'.'.$raw,'local-rc6-secret');
rc6_check((new ReflectionMethod($gateway,'verify_webhook_signature'))->invoke($gateway,$raw,$payload) && (new ReflectionMethod($gateway,'webhook_payload_matches_order'))->invoke($gateway,$fresh,$payload,true),'Exact capture reconciliation retains the existing signature and amount binding.');
$result=(new ReflectionMethod($gateway,'process_webhook_event'))->invoke($gateway,$order->get_id(),$payload,'EDGE-LOCAL-RC6');$fresh=rc6_fresh($order);
rc6_check($result['status']===200 && $fresh->get_meta('_edge_nmi_captured_amount')==='90.00' && wc_format_decimal(array_sum($fresh->get_meta('_edge_nmi_capture_refund_adjustments')),2)==='10.00','Signed capture success preserves the original adjustment snapshot.');
$refund=rc6_refund($fresh,90);rc6_check(!is_wp_error($refund) && rc6_last()['type']==='void','Reconciled 90.00 capture can be fully reversed once.');
// Definite failed capture followed by staff adjustment must refresh its snapshot.
$order=rc6_auth();$order=rc6_adjust($order,10);$declined=rc6_capture($order,'response=2&response_code=200&responsetext=DECLINED');
rc6_check(is_wp_error($declined) && rc6_fresh($order)->get_meta('_edge_nmi_captured_amount')==='','Definite capture decline does not create a captured balance.');
$order=rc6_adjust(rc6_fresh($order),10);$result=rc6_capture($order);$fresh=rc6_fresh($order);
rc6_check(!is_wp_error($result) && rc6_last()['amount']==='80.00' && wc_format_decimal(array_sum($fresh->get_meta('_edge_nmi_capture_refund_adjustments')),2)==='20.00','New capture attempt refreshes the adjustment snapshot after staff edits.');
$refund=rc6_refund($fresh,80);rc6_check(!is_wp_error($refund) && rc6_last()['type']==='void','Corrected capture after explicit decline can be fully reversed.');
// Historical captures have no reliable adjustment-time snapshot: preserve prior behavior.
$order=rc6_captured(100,[]);$order->delete_meta_data('_edge_nmi_capture_refund_adjustments');$order->save();
$refund=rc6_refund($order,40);rc6_check(!is_wp_error($refund) && rc6_last()['type']==='refund' && rc6_last()['amount']==='40.00','Older capture without snapshot retains existing partial-refund support.');
$refund=rc6_refund(rc6_fresh($order),60);rc6_check(!is_wp_error($refund) && rc6_last()['type']==='refund' && rc6_last()['amount']==='60.00','Older capture remainder remains a linked refund after a prior partial refund.');
// Manual refunds entered after capture are not part of its earlier adjustment snapshot.
$order=rc6_captured();$order=rc6_adjust($order,10);$refund=rc6_refund($order,80);
rc6_check(!is_wp_error($refund) && rc6_last()['type']==='refund' && rc6_last()['amount']==='80.00','Later manual bookkeeping still reduces Woo remaining balance and cannot trigger a whole-transaction void.');
// Removing an old adjustment must not erase a later partial gateway refund.
foreach([[10],[6,4]] as $adjustments) {
  $order=rc6_captured(100,$adjustments);$partial=rc6_refund($order,40);
  rc6_check(!is_wp_error($partial) && rc6_last()['type']==='refund','First 40.00 partial refund is recorded before the old adjustment is deleted.');
  $fresh=rc6_fresh($order);$snapshot=$fresh->get_meta('_edge_nmi_capture_refund_adjustments');$id=array_key_first($snapshot);$deleted=(float)$snapshot[$id];
  wc_get_order($id)->delete(true);wp_cache_flush();$fresh=rc6_fresh($order);
  $before=count($GLOBALS['rc6_requests']);$too_much=rc6_refund($fresh,50+$deleted);
  rc6_check(is_wp_error($too_much) && count($GLOBALS['rc6_requests'])===$before,'Deleted pre-capture adjustment cannot reopen the gateway refund allowance.');
  $remaining=rc6_refund(rc6_fresh($order),50);
  rc6_check(!is_wp_error($remaining) && rc6_last()['type']==='refund' && rc6_last()['amount']==='50.00','Only the actual remaining 50.00 is refunded after adjustment deletion; never voids a partly refunded capture.');
}
// Increasing a manual adjustment after capture is not part of the old snapshot.
$order=rc6_captured();$snapshot=$order->get_meta('_edge_nmi_capture_refund_adjustments');$manual=wc_get_order(array_key_first($snapshot));$manual->set_amount(20);$manual->set_total(-20);$manual->save();wp_cache_flush();
$refund=rc6_refund(rc6_fresh($order),80);
rc6_check(!is_wp_error($refund) && rc6_last()['type']==='refund' && rc6_last()['amount']==='80.00','An increased manual adjustment excludes only its original 10.00 snapshot, preserving subsequent bookkeeping and preventing a whole-capture void.');
echo 'RC6 refund balance fixture complete: '.$checks.' checks; WP '.get_bloginfo('version').'; Woo '.WC_VERSION.'; PHP '.PHP_VERSION.'; '.(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'HPOS':'legacy')."\n";
