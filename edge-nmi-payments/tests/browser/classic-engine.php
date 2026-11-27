<?php
// Local-only classic checkout regression. No real payment API or credentials.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit; }
if (isset($_GET['jquery'])) {
  header('Content-Type: text/javascript');
  readfile((getenv('EDGE_QA_WP_ROOT') ?: '/private/tmp/edge-rc4-qualification/wordpress') . '/wp-includes/js/jquery/jquery.min.js');
  exit;
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><title>Classic checkout regression</title>
<link rel="icon" href="data:,">
<body><h1>Classic checkout regression</h1><p>Simulated SDK and WooCommerce submission; no gateway traffic.</p><ol id="results"></ol>
<form class="checkout"><span id="edge-nmi-checkout-context" hidden data-amount="10.00" data-currency="GBP" data-decimals="2"></span>
 <div class="woocommerce-billing-fields">
  <div class="form-row validate-required"><label>First name</label><input id="billing_first_name" name="billing_first_name" value="Release"></div>
  <div class="form-row validate-required"><label>Last name</label><input id="billing_last_name" name="billing_last_name" value="QA"></div>
  <input id="billing_postcode" name="billing_postcode" value=""><input id="billing_country" name="billing_country" value="">
 </div>
 <table class="woocommerce-checkout-review-order-table"><tr class="order-total"><th>Total</th><td><span class="amount">£10.00</span></td></tr></table>
 <div id="payment" class="woocommerce-checkout-payment"><div class="payment_method_edge_nmi">
  <input name="payment_method" type="radio" value="edge_nmi" checked>
  <div id="edge-nmi-card-entry"><div id="edge-nmi-payment-component"></div></div><div id="edge-nmi-threeds"></div><p id="edge-nmi-customer-status"></p>
  <div id="edge-nmi-wallet-section"><div id="edge-nmi-wallet-component"></div></div>
 </div><div class="place-order"><button id="place_order" name="woocommerce_checkout_place_order">Place order</button></div></div>
</form>
<script src="?jquery=1"></script>
<script>
const fields=['nonce','payment_token','client_trace','eci','cavv','xid','cardholder_auth','ds_id','3ds_version','3ds_request_amount','3ds_request_currency','transaction_session_id','attempt_timeline'];
for(const field of fields){const input=document.createElement('input');input.type='hidden';input.name=input.id='edge_nmi_'+field;input.value=field==='nonce'?'fixture-nonce':'';document.querySelector('form').append(input);}
window.EdgeNmi={tokenizationKey:'fixture-key',processorId:'fixture-processor',applePayEnabled:true,threeDsEnabled:true,kountEnabled:false,currency:'GBP',amount:'10.00',stageBeaconEnabled:false};
window.fixtureMode='complete';window.fixtureRequests=[];window.fixtureUis=[];window.fixtureFastTimers=false;
const nativeTimeout=window.setTimeout.bind(window);
window.setTimeout=(fn,ms,...args)=>nativeTimeout(fn,window.fixtureFastTimers && ms>=15000?20:ms,...args);
window.fixtureMount=(element,options)=>{element.innerHTML='<iframe title="Simulated card fields" src="about:blank"></iframe>';if(options.onExpressCheckout)window.fixtureWallet=options.onExpressCheckout;const timer=setTimeout(()=>{options.onFieldsAvailable();options.onChange?.({complete:true,token:'fixture-card-token'});},0);return{destroy(){clearTimeout(timer);element.innerHTML='';},updateExpressCheckoutConfig(){}};};
window.Gateway={
 create(){
  const gatewayEvents={};
  return {
   on(event,fn){gatewayEvents[event]=fn;},
   get3DSecure(){
    return {
     createUI(payload){
      const events={};
      const ui={events,payload,on(event,fn){events[event]=fn;},unmount(){},start(){
       setTimeout(()=>{
        if(window.fixtureMode==='empty')events.complete({});
        else if(window.fixtureMode==='complete')events.complete({eci:'05',cavv:'fixture-cavv',cardHolderAuth:'verified'});
        else if(window.fixtureMode==='failure')events.failure({message:'Fixture bank failure'});
        else if(window.fixtureMode==='gateway-error')gatewayEvents.error({message:'Fixture SDK error'});
        else if(window.fixtureMode==='challenge')events.challenge();
       },0);
      }};
      window.fixtureUis.push(ui);return ui;
     }
    };
   }
  };
 }
};
// Simulate WooCommerce asking the gateway handler before serializing checkout.
jQuery('form.checkout').on('submit.fixture',function(event){event.preventDefault();if(jQuery(this).triggerHandler('checkout_place_order_edge_nmi')===true){window.fixtureRequests.push(Object.fromEntries(new FormData(this)));jQuery(document.body).trigger('checkout_error');}return false;});
</script>
<script src="blocks-engine.php?engine=1"></script>
<script>
window.addEventListener('load',()=>{(async()=>{
const pause=(ms=100)=>new Promise(resolve=>nativeTimeout(resolve,ms));
const until=async(test)=>{const end=Date.now()+3000;while(!test()){if(Date.now()>end)throw Error('Fixture did not reach expected state');await pause(10);}};
function check(ok,message){const li=document.createElement('li');li.textContent=(ok?'PASS: ':'FAIL: ')+message;document.querySelector('#results').append(li);if(!ok)throw Error(message);}
const submit=()=>jQuery('form.checkout').trigger('submit');
try{
 await until(()=>document.querySelector('#edge_nmi_payment_token').value);
 submit();await until(()=>window.fixtureRequests.length===1);
 check(window.fixtureRequests[0].edge_nmi_cavv==='fixture-cavv','classic completion submits the provider token and authentication results');
 check(window.fixtureUis[0].payload.postalCode==='' && window.fixtureUis[0].payload.country==='','optional postcode/country are passed to the SDK without a local veto');
 check(window.fixtureUis[0].payload.amount==='10.00' && window.fixtureRequests[0].edge_nmi_nonce==='fixture-nonce','classic order total and checkout nonce survive authentication');
 check(!('processor' in window.fixtureUis[0].payload) && window.EdgeNmi.processorId==='fixture-processor' && typeof window.fixtureUis[0].payload.browserJavaEnabled==='string','classic 3DS retains device evidence without injecting the configured financial processor');
 await until(()=>document.querySelector('#edge_nmi_payment_token').value);
 window.fixtureMode='empty';const beforeEmpty=window.fixtureRequests.length;submit();await until(()=>window.fixtureRequests.length===beforeEmpty+1);
 check(['cardholder_auth','cavv','eci','3ds_version','ds_id'].every(field=>window.fixtureRequests.at(-1)['edge_nmi_'+field]===''),'classic submits the token when all five callback fields are missing');
 for(const mode of ['silent','challenge']){
  await until(()=>document.querySelector('#edge_nmi_payment_token').value);
  window.fixtureMode=mode;window.fixtureFastTimers=true;
  const before=window.fixtureRequests.length;const uiCount=window.fixtureUis.length;
  submit();submit();await until(()=>window.fixtureUis.length>uiCount);await pause(100);
  check(window.fixtureRequests.length===before && window.fixtureUis.length===uiCount+1,'classic '+mode+' authentication survives local timers and duplicate clicks without a restart');
  window.fixtureUis.at(-1).events.complete({eci:'06',cardHolderAuth:'attempted'});
  await until(()=>window.fixtureRequests.length===before+1);
  check(window.fixtureRequests.at(-1).edge_nmi_eci==='06' && window.fixtureRequests.at(-1).edge_nmi_cavv==='','classic sparse completed callback submits exactly once');
  window.fixtureFastTimers=false;
 }
 for(const mode of ['failure','gateway-error']){
  await until(()=>document.querySelector('#edge_nmi_payment_token').value);
  window.fixtureMode=mode;const before=window.fixtureRequests.length;const uiCount=window.fixtureUis.length;
  submit();await until(()=>window.fixtureUis.length>uiCount);await pause(100);
  check(window.fixtureRequests.length===before,'classic '+mode+' callback prevents payment submission');
 }
 await until(()=>document.querySelector('#edge_nmi_payment_token').value);
 const walletMessages=[];const observer=new MutationObserver(records=>records.forEach(record=>record.addedNodes.forEach(node=>walletMessages.push(node.textContent))));
 observer.observe(document.querySelector('#edge-nmi-customer-status'),{childList:true});
 window.fixtureMode='silent';window.fixtureWallet({token:'fixture-wallet-token'});await pause(0);observer.disconnect();
 check(walletMessages.some(text=>text.includes('Wallet details received')) && walletMessages.every(text=>!text.includes('approved')),'wallet tokenization does not claim financial approval');
 await until(()=>window.fixtureUis.at(-1)?.payload.paymentToken==='fixture-wallet-token');
 window.fixtureUis.at(-1).events.complete({});await pause();
 await until(()=>document.querySelector('#edge_nmi_payment_token').value);
 document.querySelector('#billing_first_name').value='';window.fixtureMode='complete';const before=window.fixtureRequests.length;submit();await until(()=>window.fixtureRequests.length===before+1);
 check(window.fixtureRequests.at(-1).billing_first_name==='', 'billing-field validation is delegated to WooCommerce rather than a plugin preflight');
 const heading=document.createElement('h2');heading.textContent='All classic regression checks passed';document.body.append(heading);
}catch(error){const pre=document.createElement('pre');pre.textContent=error.stack;document.body.append(pre);}
})();});
</script></body></html>
