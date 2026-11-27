<?php
// Real WooCommerce shortcode/access checks. No external network or real data.
if (!defined('WP_CLI') || !WP_CLI || home_url() !== 'http://127.0.0.1:8899') throw new RuntimeException('Local fixture only.');
add_filter('pre_wp_mail', '__return_true');
if(!defined('WOOCOMMERCE_CHECKOUT'))define('WOOCOMMERCE_CHECKOUT',true);
function pay_check($ok,$message) { if (!$ok) throw new RuntimeException($message); echo 'PASS: '.$message."\n"; }
$settings=array_merge(get_option('woocommerce_edge_nmi_settings',[]),['enabled'=>'yes','test_mode'=>'yes','tokenization_key_test'=>'local-public','api_key_test'=>'local-private','three_ds_enabled'=>'yes','transaction_type'=>'sale']);
update_option('woocommerce_edge_nmi_settings',$settings);
$gateway=edge_nmi_get_gateway_instance();$gateway->settings=$settings;$gateway->enabled='yes';
WC()->session=new WC_Session_Handler();WC()->customer=new WC_Customer(0,true);WC()->cart=new WC_Cart();
update_option('woocommerce_currency','GBP');
// Gateway registry owns a separate instance; the hook context must reach it too.
$registered=WC()->payment_gateways()->payment_gateways()['edge_nmi'];$registered->settings=$settings;$registered->enabled='yes';
$user=wp_insert_user(['user_login'=>'rc8-owner-'.wp_generate_password(10,false),'user_pass'=>wp_generate_password(),'user_email'=>'rc8-owner-'.wp_generate_password(8,false).'@example.invalid','role'=>'customer']);
$other=wp_insert_user(['user_login'=>'rc8-other-'.wp_generate_password(10,false),'user_pass'=>wp_generate_password(),'user_email'=>'rc8-other-'.wp_generate_password(8,false).'@example.invalid','role'=>'customer']);
$orders=[];
function pay_order($user=0) {
 global $orders;
 $o=wc_create_order(['customer_id'=>$user]);$o->set_payment_method('edge_nmi');$o->set_currency('USD');$o->set_total('12.34');
 $o->set_address(['first_name'=>'A "quoted"','last_name'=>'O\'Brien <saved>','email'=>'saved@example.invalid','phone'=>'+15550100','address_1'=>'12 Order Street','address_2'=>'Suite 3','city'=>'Boston','postcode'=>'02110','country'=>'US'],'billing');$o->save();$orders[]=$o;return $o;
}
function pay_render($o,$key=null,$user=0) {
 global $wp,$wp_query;
 wp_set_current_user($user);WC()->customer=new WC_Customer($user,true);
 $wp->query_vars['order-pay']=$o->get_id();$wp_query->query_vars['order-pay']=$o->get_id();
 $_GET=['pay_for_order'=>'true','key'=>$key ?? $o->get_order_key()];$_POST=[];wc_clear_notices();
 ob_start();WC_Shortcode_Checkout::output([]);return ob_get_clean();
}
function pay_context($html) {
 preg_match('/<span id="edge-nmi-checkout-context"[^>]*>/', $html,$m);$out=[];
 if (!$m) return $out;
 preg_match_all('/data-([a-z]+)="([^"]*)"/',$m[0],$pairs,PREG_SET_ORDER);
 foreach($pairs as $p) $out[$p[1]]=html_entity_decode($p[2],ENT_QUOTES,'UTF-8');return $out;
}
try {
 $guest=pay_order();
 foreach(['empty','different'] as $cart) {
  WC()->cart->total=$cart==='empty'?0:88.88;
  $html=pay_render($guest);$context=pay_context($html);$billing=json_decode($context['billing']??'',true);
  pay_check(strpos($html,'id="order_review"')!==false && ($context['amount']??'')==='12.34' && ($context['currency']??'')==='USD',"$cart cart cannot replace saved-order total/currency in real pay form.");
  pay_check($billing && $billing['firstName']==='A "quoted"' && $billing['lastName']==="O'Brien <saved>" && $billing['postalCode']==='02110' && $billing['country']==='US' && $billing['email']==='saved@example.invalid','Validated saved-order billing survives escaped markup exactly.');
  pay_check($gateway->get_checkout_config()['billing']===$registered->get_checkout_config()['billing'],'Hook context reaches both gateway instances.');
  pay_check(strpos($html,'name="woocommerce-pay-nonce"')!==false && strpos($html,'name="edge_nmi_nonce"')!==false,'Woo pay nonce and existing gateway nonce render together.');
 }
 foreach(['incorrect',''] as $key) {
  $html=pay_render($guest,$key);
  pay_check(!pay_context($html) && !str_contains($html,'id="order_review"'),'Invalid/missing key cannot render payment fields after a previously valid render.');
  pay_check($gateway->get_checkout_config()['billing']===[],'Invalid render clears previous order billing from request context.');
 }
 $owned=pay_order($user);
 $html=pay_render($owned,null,$other);pay_check(!pay_context($html),'A different logged-in customer cannot load owned order payment fields.');
 $html=pay_render($owned);pay_check(!pay_context($html) && str_contains($html,'woocommerce-form-login'),'Logged-out customer must sign in for an owned order.');
 $html=pay_render($owned,null,$user);pay_check((pay_context($html)['amount']??'')==='12.34','The owning customer can pay their saved order.');
 foreach(['processing','completed','cancelled','refunded'] as $status) {
  $o=pay_order();$o->set_status($status);$o->save();$html=pay_render($o);
  pay_check(!pay_context($html),"$status order cannot render payment fields.");
 }
 $old=pay_order();$old->set_date_created(time()-3600);$old->save();WC()->session->set('customer',[]);
 $html=pay_render($old);pay_check(!pay_context($html) && str_contains($html,'check_submission'),'Core guest email verification still blocks old guest links.');
 WC()->session->set('customer',['email'=>'saved@example.invalid']);$html=pay_render($old);
 pay_check((pay_context($html)['amount']??'')==='12.34','Core session-verified guest can use the same pay form.');
 global $wp,$wp_query;unset($wp->query_vars['order-pay'],$wp_query->query_vars['order-pay']);WC()->cart->total=88.88;
 $normal=$gateway->get_checkout_config();pay_check($normal['amount']==='88.88' && $normal['currency']==='GBP' && $normal['billing']===[],'Normal checkout keeps cart context after a saved-order render.');
 echo 'RC8 order-pay fixture complete.\n';
} finally {wp_set_current_user(0);foreach($orders as $o)$o->delete(true);require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($user);wp_delete_user($other);}
