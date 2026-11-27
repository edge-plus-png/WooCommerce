<?php
/** Real WooCommerce refunds/storage and SQL locks; synthetic NMI, localhost only. */
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') throw new RuntimeException('Isolated localhost fixture only.');
$GLOBALS['rc7_checks'] = 0; $GLOBALS['rc7_requests'] = [];
function rc7_check($ok, $message) { if (!$ok) throw new RuntimeException($message); $GLOBALS['rc7_checks']++; echo "PASS: $message\n"; }
WC()->session = new WC_Session_Handler(); WC()->cart = new WC_Cart();
$gateway = edge_nmi_get_gateway_instance();
$gateway->settings = array_merge($gateway->settings, ['enabled'=>'yes','test_mode'=>'yes','api_key_test'=>'synthetic-local-key','transaction_type'=>'sale','debug'=>'no','webhook_secret'=>'local-rc7-secret']);
update_option('woocommerce_edge_nmi_settings', $gateway->settings);
foreach (WC()->payment_gateways()->payment_gateways() as $registered) if ($registered->id==='edge_nmi') $registered->settings=$gateway->settings;
add_filter('pre_wp_mail', '__return_true');
$GLOBALS['rc7_response'] = null;
add_filter('pre_http_request', function($pre, $args, $url) {
    if ($url !== 'https://secure.networkmerchants.com/api/transact.php') return new WP_Error('local_block','External requests blocked');
    $GLOBALS['rc7_requests'][] = $args['body'];
    $r = $GLOBALS['rc7_response'] ?? ('response=1&response_code=100&transactionid=local-refund-'.count($GLOBALS['rc7_requests']));
    return is_wp_error($r) ? $r : ['headers'=>[],'body'=>$r,'response'=>['code'=>200],'cookies'=>[]];
}, 2000, 3);
function rc7_fresh($order) { wp_cache_flush(); return (new ReflectionMethod(edge_nmi_get_gateway_instance(),'read_current_order'))->invoke(edge_nmi_get_gateway_instance(),$order->get_id()); }
function rc7_order($total=1) {
    $o=wc_create_order();$o->set_payment_method('edge_nmi');$o->set_currency('GBP');$o->set_total($total);$o->set_status('processing');$o->set_transaction_id('local-sale-'.$o->get_id());
    foreach (['_edge_nmi_captured_amount'=>wc_format_decimal($total,2),'_edge_nmi_captured_currency'=>'GBP','_edge_nmi_last_result'=>'approved_sale','_edge_nmi_last_idempotency_key'=>'EDGEI-LOCAL-'.$o->get_id(),'_edge_nmi_needs_review'=>'no','_edge_nmi_followup_state'=>'resolved'] as $k=>$v) $o->update_meta_data($k,$v);
    $o->save();return $o;
}
function rc7_refund($o,$amount) { $r=wc_create_refund(['order_id'=>$o->get_id(),'amount'=>$amount,'refund_payment'=>true]);rc7_check(!is_wp_error($r),'WooCommerce commits linked refund '.wc_format_decimal($amount,2).'.');return $r; }
function rc7_payload($o,$id,$receipt,$changes=[]) {
    return array_replace(['event_type'=>'transaction.refund.success','event_id'=>'local-event-'.wp_generate_uuid4(),'orderid'=>(string)$o->get_id(),'transactionid'=>(string)$id,'action_amount'=>'-'.(string)$receipt['amount'],'currency'=>$receipt['currency'],'merchant_defined_field_1'=>$receipt['trace_id'],'merchant_defined_field_2'=>$o->get_meta('_edge_nmi_last_idempotency_key')],$changes);
}
function rc7_snapshot($o) {
    $o=rc7_fresh($o);return ['status'=>$o->get_status(),'refunded'=>$o->get_total_refunded(),'refund_ids'=>array_map(fn($r)=>$r->get_id(),$o->get_refunds()),'last_refund'=>$o->get_meta('_edge_nmi_last_refund_transaction_id'),'followup'=>$o->get_meta('_edge_nmi_followup_state'),'followup_trace'=>$o->get_meta('_edge_nmi_followup_trace_id'),'review'=>$o->get_meta('_edge_nmi_needs_review'),'receipts'=>$o->get_meta('_edge_nmi_recorded_refunds')];
}
function rc7_deliver($o,$payload) {
    $g=edge_nmi_get_gateway_instance();$raw=wp_json_encode($payload);$t=(string)time();$_SERVER['HTTP_WEBHOOK_SIGNATURE']='t='.$t.',s='.hash_hmac('sha256',$t.'.'.$raw,'local-rc7-secret');
    rc7_check((new ReflectionMethod($g,'verify_webhook_signature'))->invoke($g,$raw,$payload),'Synthetic callback has a valid real HMAC signature.');
    return (new ReflectionMethod($g,'process_webhook_event'))->invoke($g,$o->get_id(),$payload,$payload['merchant_defined_field_1'] ?? 'EDGE-LOCAL-OMITTED');
}
function rc7_unchanged($o,$payload,$body,$message) {
    $before=rc7_snapshot($o);$requests=count($GLOBALS['rc7_requests']);$result=rc7_deliver($o,$payload);
    rc7_check($result['body']===$body,$message.' Response '.$body.'.');
    rc7_check(rc7_snapshot($o)===$before && count($GLOBALS['rc7_requests'])===$requests,$message.' Keeps receipts, latest result, review/follow-up, Woo refunds and financial request count unchanged.');
}
function rc7_pair($amounts) {
    $o=rc7_order();foreach ($amounts as $a) rc7_refund($o,$a);$o=rc7_fresh($o);$receipts=$o->get_meta('_edge_nmi_recorded_refunds');
    rc7_check(is_array($receipts) && count($receipts)===2,'Each of two approved linked refunds retains its own durable receipt.');
    rc7_check(array_column(array_values($receipts),'amount')===array_map(fn($a)=>wc_format_decimal($a,2),$amounts),'Receipt amounts survive fresh real-storage reads exactly.');
    return [$o,$receipts];
}

// HTTP setup returns actual persisted receipt identities, without applying callbacks.
if (!empty($GLOBALS['edge_rc7_prepare_http'])) {
    [$o,$receipts]=rc7_pair([.20,.30]);echo 'RC7_HTTP_FIXTURE_JSON:'.wp_json_encode(['order'=>$o->get_id(),'receipts'=>$receipts,'key'=>$o->get_meta('_edge_nmi_last_idempotency_key'),'before'=>rc7_snapshot($o)])."\n";return;
}

foreach ([[.20,.20],[.20,.30]] as $amounts) {
    [$o,$receipts]=rc7_pair($amounts);$ids=array_keys($receipts);$first=rc7_payload($o,$ids[0],$receipts[$ids[0]]);$second=rc7_payload($o,$ids[1],$receipts[$ids[1]]);
    rc7_unchanged($o,$second,'ok','Latest callback acknowledges its own receipt');
    rc7_unchanged($o,$first,'ok','Delayed first callback after second refund acknowledges the older receipt');
    rc7_unchanged($o,$first,'duplicate_event','Exact duplicate event is skipped');
    rc7_unchanged($o,array_replace($first,['event_id'=>'repeat-'.wp_generate_uuid4()]),'ok','Same receipt with another event ID is harmless');
    rc7_unchanged($o,array_replace($first,['event_id'=>'positive-'.wp_generate_uuid4(),'action_amount'=>$receipts[$ids[0]]['amount']]),'ok','Positive refund magnitude also matches');
    foreach ([['action_amount'=>'-0.21'],['action_amount'=>'bogus'],['currency'=>'USD'],['currency'=>''],['merchant_defined_field_1'=>'EDGE-WRONG'],['merchant_defined_field_2'=>'EDGEI-WRONG']] as $bad) {
        rc7_unchanged($o,array_replace($first,$bad,['event_id'=>'bad-'.wp_generate_uuid4()]),'accepted_no_order','Mismatched recorded receipt is rejected');
    }
    $omitted=$first;unset($omitted['action_amount'],$omitted['currency'],$omitted['merchant_defined_field_1'],$omitted['merchant_defined_field_2']);$omitted['event_id']='omitted-'.wp_generate_uuid4();
    rc7_unchanged($o,$omitted,'ok','Signed known receipt ID remains authoritative when optional context is absent');
    // Verify native order discovery as well as the per-order processing path.
    $found=(new ReflectionMethod($gateway,'find_order_for_webhook'))->invoke($gateway,$first);
    rc7_check($found instanceof WC_Order && $found->get_id()===$o->get_id(),'Original order is discovered by its recorded older receipt.');
    // Diagnostic retention must not determine payment receipt retention.
    for ($i=0;$i<30;$i++) (new ReflectionMethod($gateway,'append_order_signal'))->invoke($gateway,$o,'fixture_signal',[]);
    rc7_check(count(rc7_fresh($o)->get_meta('_edge_nmi_signals'))===25,'Diagnostic signals are capped independently of refund receipts.');
    rc7_unchanged($o,array_replace($first,['event_id'=>'after-signal-rollover-'.wp_generate_uuid4()]),'ok','Old refund receipt survives diagnostic rollover');
    foreach (['in_flight','outcome_unknown','manual_review'] as $state) {
        $o=rc7_fresh($o);$o->update_meta_data('_edge_nmi_followup_state',$state);$o->update_meta_data('_edge_nmi_followup_action','refund');$o->update_meta_data('_edge_nmi_followup_trace_id','EDGE-NEW-UNRESOLVED');$o->update_meta_data('_edge_nmi_needs_review','yes');$o->save();
        rc7_unchanged($o,array_replace($first,['event_id'=>'pending-'.$state.wp_generate_uuid4()]),'ok','Recorded old callback cannot resolve a newer '.$state.' operation or clear review');
    }
}
// No successful receipt is invented for an explicit failure or unknown response.
foreach (['response=2&response_code=200&responsetext=DECLINED',new WP_Error('local_timeout','Synthetic lost response')] as $response) {
    $o=rc7_order();$GLOBALS['rc7_response']=$response;$result=wc_create_refund(['order_id'=>$o->get_id(),'amount'=>.20,'refund_payment'=>true]);$GLOBALS['rc7_response']=null;
    rc7_check(is_wp_error($result) && !rc7_fresh($o)->get_meta('_edge_nmi_recorded_refunds'),'Declined or unknown refund creates no approved receipt.');
}
// An unrecorded external refund must still surface for staff reconciliation.
[$o,$receipts]=rc7_pair([.20,.30]);$first=reset($receipts);$before=rc7_snapshot($o);$requests=count($GLOBALS['rc7_requests']);$payload=rc7_payload($o,'local-unrecorded-refund',$first,['action_amount'=>'-0.30']);
$result=rc7_deliver($o,$payload);$after=rc7_snapshot($o);
rc7_check($result['body']==='ok' && $after['review']==='yes' && $after['followup']==='manual_review','Unknown external refund still requires manual reconciliation.');
rc7_check($after['refund_ids']===$before['refund_ids'] && $after['receipts']===$before['receipts'] && count($GLOBALS['rc7_requests'])===$requests,'Unknown callback creates no Woo refund, receipt or NMI request.');
// Receipt identity is scoped to its order; matching amount alone is not proof.
$other=rc7_order();$wrong=rc7_payload($other,array_key_first($receipts),$first,['merchant_defined_field_2'=>'EDGEI-WRONG']);
rc7_unchanged($other,$wrong,'accepted_no_order','A different order cannot claim this recorded refund');
echo 'RC7 refund callback fixture complete: '.$GLOBALS['rc7_checks'].' checks; WP '.get_bloginfo('version').'; Woo '.WC_VERSION.'; PHP '.PHP_VERSION.'; '.(\Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()?'HPOS':'legacy')."\n";
