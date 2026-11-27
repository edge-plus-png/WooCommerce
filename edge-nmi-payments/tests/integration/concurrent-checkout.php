<?php
// Controlled scheduling between distinct PHP/WordPress workers. No network I/O.
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') throw new RuntimeException('Local fixture only.');
$root=getenv('EDGE_RC4_RACE_DIR');$role=getenv('EDGE_RC4_RACE_ROLE');
if(!$root || !str_starts_with($root,'/private/tmp/edge-rc4-qualification/') || !is_dir($root))throw new RuntimeException('Private local race directory required.');
function race_wait($file){$end=microtime(true)+30;while(!file_exists($file)){if(microtime(true)>$end)throw new RuntimeException('Race barrier timed out: '.basename($file));usleep(10000);}}
add_filter('pre_wp_mail','__return_true');
WC()->session=new WC_Session_Handler();WC()->cart=new WC_Cart();
$gateway=edge_nmi_get_gateway_instance();
$gateway->settings=array_merge($gateway->settings,['enabled'=>'yes','test_mode'=>'yes','api_key_test'=>'local-race-only','transaction_type'=>'sale','stock_check_mode'=>'no','debug'=>'no']);
$id=(int)file_get_contents($root.'/order-id');
add_filter('pre_http_request',function($pre,$args,$url)use($root){
 if($url!=='https://secure.networkmerchants.com/api/transact.php')throw new RuntimeException('External requests blocked.');
 file_put_contents($root.'/requests.jsonl',wp_json_encode($args['body'])."\n",FILE_APPEND|LOCK_EX);
 if(getenv('EDGE_RC4_RACE_MODE')==='webhook'){
  file_put_contents($root.'/request-started',wp_json_encode($args['body']));
  race_wait($root.'/release-http');
  return new WP_Error('race_timeout','Synthetic lost response.');
 }
 return ['headers'=>[],'body'=>'response=1&response_code=100&transactionid=local-race-approved','response'=>['code'=>200],'cookies'=>[]];
},2000,3);
if($role==='contender'){
 $wait_once=false;
 add_filter('pre_option_edge_nmi_lock_'.$id,function($pre)use(&$wait_once,$root){
  if(!$wait_once){$wait_once=true;file_put_contents($root.'/contender-ready','snapshot loaded');race_wait($root.'/finisher-done');}
  return $pre;
 });
} elseif($role==='finisher')race_wait($root.'/contender-ready');
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['edge_nmi_nonce'=>wp_create_nonce('edge_nmi_checkout'),'edge_nmi_payment_token'=>'local-race-token-'.$role,'edge_nmi_client_trace'=>'EDGE-RACE-'.$role];
$result=$gateway->process_payment($id);
$current=(new ReflectionMethod($gateway,'read_current_order'))->invoke($gateway,$id);
file_put_contents($root.'/'.$role.'.json',wp_json_encode(['result'=>$result['result'],'status'=>$current->get_status(),'state'=>$current->get_meta('_edge_nmi_last_result',true)]));
if($role==='finisher')file_put_contents($root.'/finisher-done','committed');
echo wp_json_encode(['role'=>$role,'result'=>$result['result'],'status'=>$current->get_status()])."\n";
