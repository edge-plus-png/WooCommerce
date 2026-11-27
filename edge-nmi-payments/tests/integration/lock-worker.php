<?php
// Two independent WP processes coordinated at SQL/HTTP boundaries; no real NMI I/O.
if (!defined('WP_CLI') || !WP_CLI || home_url()!=='http://127.0.0.1:8899') throw new RuntimeException('Local fixture only.');
$root=getenv('EDGE_RC5_RACE_DIR'); $role=getenv('EDGE_RC5_RACE_ROLE'); $case=getenv('EDGE_RC5_RACE_CASE');
if (!$root || !str_starts_with($root,'/private/tmp/edge-rc5-qualification/') || !is_dir($root)) throw new RuntimeException('Private local race directory required.');
function rc5_wait($path) { $end=microtime(true)+30; while(!is_file($path)) { if(microtime(true)>$end) throw new RuntimeException('Barrier timeout: '.basename($path)); usleep(10000); } }
$key=trim(file_get_contents($root.'/key')); $gateway=edge_nmi_get_gateway_instance();
$gateway->settings=array_merge($gateway->settings,['enabled'=>'yes','test_mode'=>'yes','api_key_test'=>'local-only','transaction_type'=>'sale','stock_check_mode'=>'no','debug'=>'no']);
$acquire=new ReflectionMethod($gateway,'acquire_attempt_lock'); $release=new ReflectionMethod($gateway,'release_attempt_locks');
if ($case==='financial') {
  WC()->session=new WC_Session_Handler(); WC()->cart=new WC_Cart();
  $id=(int)file_get_contents($root.'/order-id');
  add_filter('pre_http_request',function($pre,$args,$url)use($root,$role) {
    if ($url!=='https://secure.networkmerchants.com/api/transact.php') return new WP_Error('blocked','External requests blocked.');
    file_put_contents($root.'/requests.jsonl',wp_json_encode($args['body'])."\n",FILE_APPEND|LOCK_EX);
    if($role==='primary'){file_put_contents($root.'/paused','request persisted');rc5_wait($root.'/resume');}
    return ['headers'=>[],'body'=>'response=1&response_code=100&transactionid=local-concurrent-capture','response'=>['code'=>200],'cookies'=>[]];
  },2000,3);
  if($role==='primary') {
    $result=(new ReflectionMethod($gateway,'capture_authorized_order'))->invoke($gateway,wc_get_order($id),'fixture');
    echo wp_json_encode(['error'=>is_wp_error($result),'paid'=>wc_get_order($id)->is_paid()]);
  } else {
    $capture=(new ReflectionMethod($gateway,'capture_authorized_order'))->invoke($gateway,wc_get_order($id));
    $refund=$gateway->process_refund($id,1);
    $gateway->handle_void_order_action(wc_get_order($id));
    $_SERVER['REQUEST_METHOD']='POST'; $_POST=['edge_nmi_nonce'=>wp_create_nonce('edge_nmi_checkout'),'edge_nmi_payment_token'=>'local-contender'];
    $checkout=$gateway->process_payment($id);
    $callback=(new ReflectionMethod($gateway,'process_webhook_event'))->invoke($gateway,$id,[],'EDGE-LOCAL-CONTENDER');
    echo wp_json_encode(['capture'=>is_wp_error($capture)?$capture->get_error_code():'unexpected','refund'=>is_wp_error($refund)?$refund->get_error_code():'unexpected','checkout'=>$checkout['result'],'callback_status'=>$callback['status']]);
  }
  return;
}
if ($role==='paused') {
  // Populate this process's own options cache before the other process changes DB.
  get_option($key,false);
  $prefix=['insert'=>'INSERT IGNORE','reclaim'=>'UPDATE','release'=>'DELETE'][$case];
  $once=false;
  add_filter('query',function($sql)use($key,$root,$prefix,&$once) {
    if(!$once && str_starts_with($sql,$prefix) && str_contains($sql,"'".$key."'")) {
      $once=true; file_put_contents($root.'/paused','SQL ready'); rc5_wait($root.'/resume');
    }
    return $sql;
  });
}
if ($case==='release' && $role==='paused') {
  $old=file_get_contents($root.'/old-handle'); $release->invoke($gateway,$key,$old); $result='released-old';
} else {
  $result=$acquire->invoke($gateway,$key,'same-trace');
}
if($role==='winner' && is_string($result)) file_put_contents($root.'/winner-handle',$result);
echo wp_json_encode(['result'=>$result]);
