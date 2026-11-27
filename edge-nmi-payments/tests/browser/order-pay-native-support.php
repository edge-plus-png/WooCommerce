<?php
// Local-only native WooCommerce/browser integration seam; never shipped at runtime.
if (!defined('ABSPATH') || home_url() !== 'http://127.0.0.1:8899') return;
add_action('init',function(){
 if (!isset($_GET['rc8_local_engine'])) return;
 header('Content-Type: text/javascript');
 readfile(__DIR__.'/order-pay-native-sdk.js');
 echo str_replace('import { mountNmiPayments } from "@nmipayments/nmi-pay";','const mountNmiPayments = window.fixtureMount;',file_get_contents(__DIR__.'/../../assets/src/checkout/index.js'));
 exit;
});
add_filter('script_loader_src',function($src,$handle){return $handle==='edge-nmi-checkout'?home_url('/?rc8_local_engine=1'):$src;},100,2);
add_action('before_woocommerce_pay_form',function($order){
 echo '<p style="padding:16px;background:#fff4cc" role="status">LOCAL QA: simulated NMI SDK and financial response. No provider traffic or real money.</p>';
});
add_filter('pre_http_request',function($pre,$args,$url){
 if ($url!=='https://secure.networkmerchants.com/api/transact.php') return $pre;
 $body=$args['body'];$order=wc_get_order((int)($body['orderid']??0));
 if(!$order || $order->get_meta('_rc8_native_fixture')!=='yes')return $pre;
 $records=get_option('rc8_native_requests',[]);$records[]=$body;update_option('rc8_native_requests',$records);
 return ['headers'=>[],'body'=>$order->get_meta('_rc8_native_decline')==='yes'?'response=2&response_code=200&responsetext=DECLINE':'response=1&response_code=100&responsetext=SUCCESS&transactionid=local-native-'.$order->get_id(),'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[]];
},2500,3);
