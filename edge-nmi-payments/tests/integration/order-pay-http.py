#!/usr/bin/env python3
"""Native Woo pay-form GET/POST on localhost; synthetic NMI, no external traffic."""
from pathlib import Path
import subprocess,json,urllib.request,urllib.parse,urllib.error,http.cookiejar,re,html
root=Path('/private/tmp/edge-rc5-qualification');site=root/'baseline/wordpress'
wp=['/opt/homebrew/opt/php@8.3/bin/php','-d','error_reporting=22527',str(root/'downloads/wp-cli.phar'),'--path='+str(site)]
mu=site/'wp-content/mu-plugins/rc8-order-pay-http.php'
assert not mu.exists()
def ev(code):
 r=subprocess.run(wp+['eval',code],capture_output=True,text=True,timeout=90)
 assert r.returncode==0 and not r.stderr,r.stdout+r.stderr
 return json.loads(r.stdout)
def check(ok,msg):
 assert ok,msg
 print('PASS:',msg,flush=True)
mu.write_text('''<?php
// Local integration-test seam; never included in a release ZIP.
if (home_url() !== 'http://127.0.0.1:8899') return;
add_filter('pre_http_request',function($pre,$args,$url){
 if($url!=='https://secure.networkmerchants.com/api/transact.php')return $pre;
 $body=$args['body'];$id=(int)($body['orderid']??0);$o=wc_get_order($id);
 if(!$o || $o->get_meta('_rc8_http_fixture')!=='yes')return $pre;
 $requests=get_option('rc8_http_requests',[]);$requests[]=$body;update_option('rc8_http_requests',$requests);
 $decline=$o->get_meta('_rc8_http_decline')==='yes';
 return ['headers'=>[],'body'=>$decline?'response=2&response_code=200&responsetext=DECLINE':'response=1&response_code=100&responsetext=SUCCESS&transactionid=local-pay-'.$id,'response'=>['code'=>200,'message'=>'OK'],'cookies'=>[]];
},2500,3);
''')
orders=[]
try:
 ev('$s=get_option("woocommerce_edge_nmi_settings",[]);$s=array_merge($s,["enabled"=>"yes","test_mode"=>"yes","api_key_test"=>"local-private","tokenization_key_test"=>"local-public","transaction_type"=>"sale","three_ds_enabled"=>"yes","stock_check_mode"=>"no"]);update_option("woocommerce_edge_nmi_settings",$s);update_option("rc8_http_requests",[]);echo "true";')
 def order(decline=False):
  d=ev('$o=wc_create_order();$o->set_payment_method("edge_nmi");$o->set_currency("USD");$o->set_total("12.34");$o->set_address(["first_name"=>"Saved","last_name"=>"HTTP","email"=>"saved@example.invalid","country"=>"US","postcode"=>"02110"],"billing");$o->update_meta_data("_rc8_http_fixture","yes");$o->update_meta_data("_rc8_http_decline",'+json.dumps('yes' if decline else 'no')+');$o->save();echo wp_json_encode(["id"=>$o->get_id(),"url"=>$o->get_checkout_payment_url()]);')
  orders.append(d['id']);return d
 def request_count():return len(ev('echo wp_json_encode(get_option("rc8_http_requests",[]));'))
 def state(d):return ev('$o=wc_get_order('+str(d['id'])+');echo wp_json_encode(["paid"=>$o->is_paid(),"status"=>$o->get_status(),"total"=>$o->get_total(),"currency"=>$o->get_currency(),"tx"=>$o->get_transaction_id(),"result"=>$o->get_meta("_edge_nmi_last_result")]);')
 def form(d):
  browser=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
  with browser.open(d['url'],timeout=30) as r:markup=r.read().decode()
  inputs=dict((html.unescape(name),html.unescape(value)) for name,value in re.findall(r'name="([^"]+)"[^>]*value="([^"]*)"',markup))
  check('woocommerce-pay-nonce' in inputs and 'edge_nmi_nonce' in inputs,'Real saved-order page renders both core and gateway nonces')
  check('data-amount="12.34"' in markup and 'data-currency="USD"' in markup,'Rendered SDK context matches saved order, with an empty cart')
  inputs.update({'woocommerce_pay':'1','payment_method':'edge_nmi','edge_nmi_payment_token':'local-http-token','edge_nmi_client_trace':'EDGE-LOCAL-HTTP-'+str(d['id']),'edge_nmi_cavv':'local-cavv','edge_nmi_eci':'05','edge_nmi_cardholder_auth':'verified','edge_nmi_3ds_request_amount':'12.34','edge_nmi_3ds_request_currency':'USD','terms':'on'})
  return browser,inputs
 def post(browser,d,inputs,url=None):
  with browser.open(urllib.request.Request(url or d['url'],urllib.parse.urlencode(inputs).encode()),timeout=30) as r:return r.read().decode()
 approved=order();client,fields=form(approved);before=request_count();post(client,approved,fields);s=state(approved)
 check(request_count()==before+1 and s['paid'] and s['tx']=='local-pay-'+str(approved['id']) and s['result']=='approved_sale','Native core pay POST persists only a synthetic NMI approval as paid')
 req=ev('echo wp_json_encode(array_slice(get_option("rc8_http_requests"),-1)[0]);')
 check(req['amount']=='12.34' and req['currency']=='USD' and req['payment_token']=='local-http-token' and req['cavv']=='local-cavv' and req['eci']=='05','Financial request uses saved-order total/currency and serialized token/3DS')
 post(client,approved,fields);check(request_count()==before+1,'Reposting an already-paid order sends no second financial request')
 declined=order(True);client,fields=form(declined);before=request_count();post(client,declined,fields);s=state(declined)
 check(request_count()==before+1 and not s['paid'] and s['status']=='failed' and not s['tx'],'Definitive NMI decline stays unpaid/failed without an invented transaction')
 check(s['total']=='12.34' and s['currency']=='USD','Decline retains original saved-order total and currency')
 # Woo and existing gateway security boundaries still apply on actual native POST.
 for label in ['core-nonce','gateway-nonce','terms','key','missing-token']:
  d=order();client,fields=form(d);url=d['url'];before=request_count()
  if label=='core-nonce':fields['woocommerce-pay-nonce']='invalid';fields.pop('_wpnonce',None)
  elif label=='gateway-nonce':fields['edge_nmi_nonce']='invalid'
  elif label=='terms':fields['terms-field']='1';fields.pop('terms')
  elif label=='key':url=re.sub(r'key=[^&]+','key=invalid',url)
  elif label=='missing-token':fields['edge_nmi_payment_token']=''
  post(client,d,fields,url)
  check(request_count()==before and not state(d)['paid'],label+' cannot cause a financial request or mark the saved order paid')
 d=order();client,fields=form(d);before=request_count();fields['edge_nmi_3ds_request_currency']='GBP';fields['edge_nmi_3ds_request_amount']='0.01';post(client,d,fields)
 req=ev('echo wp_json_encode(array_slice(get_option("rc8_http_requests"),-1)[0]);')
 check(request_count()==before+1 and req['amount']=='12.34' and req['currency']=='USD' and state(d)['paid'],'Browser amount/currency diagnostics cannot alter server total or veto provider approval')
 print('RC8 native pay-form HTTP fixture complete.')
finally:
 mu.unlink(missing_ok=True)
 for ident in orders:ev('$o=wc_get_order('+str(ident)+');if($o)$o->delete(true);echo "true";')
 ev('delete_option("rc8_http_requests");echo "true";')
