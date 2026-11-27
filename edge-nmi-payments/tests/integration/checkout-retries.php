<?php
require __DIR__ . '/checkout-ownership.php';

// Exercise core order creation, not repeated calls with an artificially fixed ID.
$unknown_responses = [
  'transport' => new WP_Error('fixture_timeout','Synthetic lost response'),
  'http500' => ['headers'=>[],'body'=>'','response'=>['code'=>500],'cookies'=>[]],
  'empty' => audit_response(''), 'unreadable' => audit_response('unreadable'),
  'array_response' => audit_response('response[]=1'), 'array_reference' => audit_response('response=1&transactionid[]=bad'),
];
foreach (['400','420','421','430'] as $code) $unknown_responses[$code]=audit_response('response=3&response_code='.$code);
foreach ($unknown_responses as $label=>$response) {
  WC()->cart->empty_cart();
  WC()->cart->add_to_cart($product->get_id(),1);
  WC()->cart->calculate_totals();
  WC()->session->set('order_awaiting_payment',0);
  $id=WC()->checkout()->create_order($data);
  WC()->session->set('order_awaiting_payment',$id);
  $before=count($GLOBALS['audit_requests']);
  $first=audit_submit(wc_get_order($id),$response);
  $retry_id=WC()->checkout()->create_order($data);
  $second=audit_submit(wc_get_order($retry_id),null);
  $current=wc_get_order($id);
  audit_require($first['result']==='failure' && $second['result']==='failure', "$label remains unresolved rather than guessed declined or approved.");
  audit_require($id===$retry_id && $current->has_status('pending'), "$label retry stays attached to the same WooCommerce order.");
  audit_require(count($GLOBALS['audit_requests'])===$before+1, "$label cannot send a second gateway request.");
  audit_require(!apply_filters('woocommerce_cancel_unpaid_order',true,$current), "$label is protected from core's unpaid-order cancellation.");
}

// A real documented failure permits a later customer attempt, without a new order.
foreach (['2','3'] as $response_code) {
  WC()->cart->empty_cart();WC()->cart->add_to_cart($product->get_id(),1);WC()->cart->calculate_totals();
  WC()->session->set('order_awaiting_payment',0);
  $id=WC()->checkout()->create_order($data);WC()->session->set('order_awaiting_payment',$id);
  $before=count($GLOBALS['audit_requests']);
  audit_submit(wc_get_order($id),audit_response('response='.$response_code.'&response_code='.($response_code==='2'?'200':'410').'&responsetext=Fixture%20gateway%20failure'));
  $retry_id=WC()->checkout()->create_order($data);
  $again=audit_submit(wc_get_order($retry_id),$approved);
  audit_require($retry_id===$id && $again['result']==='success' && count($GLOBALS['audit_requests'])===$before+2, 'A definite gateway failure permits a fresh customer attempt on the same order.');
}

// Unsupported and alias event shapes cannot confer payment status.
foreach (['transaction.credit.success','transaction.validate.success','payment_captured','sale_settled','merchant.custom.notice',''] as $type) {
  $o=audit_order($product);
  $before=$o->get_data();
  $outcome=$reconcile->invoke($gateway,$o,['event_type'=>$type,'response'=>'1','condition'=>'complete','transaction_id'=>'not-a-sale'],'EDGE-UNSUPPORTED');
  audit_require($outcome==='ignored_event_type' && !$o->is_paid() && $o->get_data()===$before, "Unsupported event $type cannot modify or pay the order.");
}

// A signed, matching callback can confirm a follow-up before its HTTP response.
function audit_confirm_followup($body) {
  $gateway=edge_nmi_get_gateway_instance();
  $r=new ReflectionClass($gateway);
  $o=wc_get_order((int)$body['orderid']);
  $payload=['event_type'=>'transaction.'.$body['type'].'.success','transaction_id'=>'local-confirmed-'.$body['type'],
    'order_id'=>$body['orderid'],'merchant_defined_field_1'=>$body['merchant_defined_field_1'],'currency'=>'GBP',
    'action_amount'=>$body['type']==='refund'?'-'.$body['amount']:($body['amount']??'10.00')];
  $raw=wp_json_encode($payload);$t=(string)time();
  $_SERVER['HTTP_WEBHOOK_SIGNATURE']='t='.$t.',s='.hash_hmac('sha256',$t.'.'.$raw,'local-audit-webhook-secret');
  audit_require($r->getMethod('verify_webhook_signature')->invoke($gateway,$raw,$payload)
    && $r->getMethod('webhook_payload_matches_order')->invoke($gateway,$o,$payload,true), 'Follow-up webhook signature and operation identity are valid.');
  $r->getMethod('apply_webhook_reconciliation')->invoke($gateway,$o,$payload,$body['merchant_defined_field_1']);
}
function audit_authorized_order($product) {
  $o=audit_order($product);$o->set_status('on-hold');$o->set_transaction_id('local-authorization-'.$o->get_id());
  $o->update_meta_data('_edge_nmi_last_result','approved_auth');
  $o->update_meta_data('_edge_nmi_authorized_amount','10.00');$o->update_meta_data('_edge_nmi_authorized_currency','GBP');$o->save();
  return $o;
}
$GLOBALS['audit_before_response']='audit_confirm_followup';
$GLOBALS['audit_response']=new WP_Error('fixture_lost_followup','Synthetic lost response after confirmed operation');
$authorization=audit_authorized_order($product);
$before=count($GLOBALS['audit_requests']);
$capture_result=$r->getMethod('capture_authorized_order')->invoke($gateway,$authorization,'fixture');
$fresh=wc_get_order($authorization->get_id());
audit_require(!is_wp_error($capture_result) && $fresh->is_paid() && $fresh->get_meta('_edge_nmi_followup_state',true)==='resolved', 'Confirmed capture survives a lost HTTP response without overwriting paid state.');
$r->getMethod('capture_authorized_order')->invoke($gateway,$fresh,'fixture');
audit_require(count($GLOBALS['audit_requests'])===$before+1,'Confirmed capture cannot be submitted twice.');
$void_order=audit_authorized_order($product);
$gateway->handle_void_order_action($void_order);
$fresh=wc_get_order($void_order->get_id());
audit_require($fresh->has_status('cancelled') && $fresh->get_meta('_edge_nmi_followup_state',true)==='resolved','Confirmed void survives a lost HTTP response.');
$GLOBALS['audit_before_response']=null;
foreach ([3,10] as $refund_amount) {
  $sale=audit_order($product);audit_submit($sale,$approved);
  $GLOBALS['audit_before_response']='audit_confirm_followup';
  $GLOBALS['audit_response']=new WP_Error('fixture_lost_refund','Synthetic lost reversal response');
  $before=count($GLOBALS['audit_requests']);
  $refund=wc_create_refund(['order_id'=>$sale->get_id(),'amount'=>$refund_amount,'refund_payment'=>true]);
  $fresh=wc_get_order($sale->get_id());
  audit_require(!is_wp_error($refund) && (float)$fresh->get_total_refunded()===$refund_amount+0.0,'A confirmed partial/full reversal is committed once through WooCommerce despite a lost response.');
  audit_require(count($GLOBALS['audit_requests'])===$before+1 && $fresh->get_meta('_edge_nmi_followup_state',true)==='resolved','A confirmed reversal does not trigger a fallback or another financial request.');
  $GLOBALS['audit_before_response']=null;
}

// Detailed diagnostics may not become a second order writer or remain always on.
$o=audit_order($product);$o->set_total(0);
$gateway->settings['debug']='yes';
$r->getMethod('persist_attempt')->invoke($gateway,$o,['trace_id'=>'EDGE-DIRTY-SNAPSHOT','status'=>'support-only']);
$fresh=wc_get_order($o->get_id());
audit_require($fresh->get_total()==='10.00' && count((array)$fresh->get_meta('_edge_nmi_attempts',true))===1,'Attempt diagnostics persist metadata without saving a dirty financial snapshot.');
$gateway->settings['debug']='no';
$before=get_option('edge_nmi_server_debug_log',[]);
$r->getMethod('record_server_debug_event')->invoke($gateway,'should_not_record',[], $fresh);
audit_require(get_option('edge_nmi_server_debug_log',[])===$before,'Detailed server debug logging is disabled when debug is off.');
audit_require(!wp_next_scheduled('edge_nmi_reconcile_pending_orders'),'The speculative reconciliation job is not scheduled.');
echo "Checkout retry and follow-up regression fixture complete.\n";
