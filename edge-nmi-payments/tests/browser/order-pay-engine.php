<?php
// Local-only saved-order payment regression. No real payment API or credentials.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit; }
if (isset($_GET['jquery'])) {
  header('Content-Type: text/javascript');
  readfile((getenv('EDGE_QA_WP_ROOT') ?: '/private/tmp/edge-rc4-qualification/wordpress') . '/wp-includes/js/jquery/jquery.min.js');
  exit;
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><title>Saved-order payment regression</title>
<link rel="icon" href="data:,">
<body><h1>Saved-order payment regression</h1><p>Simulated SDK and WooCommerce submission; no gateway traffic.</p><ol id="results"></ol>
<form id="order_review"><span id="edge-nmi-checkout-context" hidden data-amount="12.34" data-currency="USD" data-decimals="2" data-billing='{"firstName":"Saved","lastName":"Order","email":"saved@example.invalid","postalCode":"02110","country":"US"}'></span>
 <table class="woocommerce-checkout-review-order-table"><tr class="order-total"><th>Total</th><td><span class="amount">$12.34</span></td></tr></table>
 <div id="payment" class="woocommerce-checkout-payment"><div class="payment_method_edge_nmi">
  <input name="payment_method" type="radio" value="edge_nmi" checked><input name="payment_method" type="radio" value="other"><input type="hidden" name="woocommerce-pay-nonce" value="fixture-pay-nonce"><input type="hidden" name="woocommerce_pay" value="1"><input type="checkbox" name="terms" checked>
  <div id="edge-nmi-card-entry"><div id="edge-nmi-payment-component"></div></div><div id="edge-nmi-threeds"></div><p id="edge-nmi-customer-status"></p>
  <div id="edge-nmi-wallet-section"><div id="edge-nmi-wallet-component"></div></div>
 </div><div class="place-order"><button id="place_order" name="woocommerce_checkout_place_order">Pay for order</button></div></div>
</form>
<script src="?jquery=1"></script>
<script>
const fields=['nonce','payment_token','client_trace','eci','cavv','xid','cardholder_auth','ds_id','3ds_version','3ds_request_amount','3ds_request_currency','transaction_session_id','attempt_timeline'];
for(const field of fields){const input=document.createElement('input');input.type='hidden';input.name=input.id='edge_nmi_'+field;input.value=field==='nonce'?'fixture-nonce':'';document.querySelector('form').append(input);}
window.EdgeNmi={tokenizationKey:'fixture-key',processorId:'fixture-processor',applePayEnabled:true,threeDsEnabled:true,kountEnabled:false,currency:'GBP',amount:'0.00',stageBeaconEnabled:false};
window.fixtureWalletConfigs=[];window.fixtureMode='complete';window.fixtureRequests=[];window.fixtureUis=[];window.fixtureFastTimers=false;
const nativeTimeout=window.setTimeout.bind(window);
window.setTimeout=(fn,ms,...args)=>nativeTimeout(fn,window.fixtureFastTimers && ms>=15000?20:ms,...args);
window.fixtureMount=(element,options)=>{window.fixtureWalletConfigs.push(options.expressCheckoutConfig);element.innerHTML='<iframe title="Simulated card fields" src="about:blank"></iframe>';if(options.onExpressCheckout)window.fixtureWallet=options.onExpressCheckout;const timer=setTimeout(()=>{options.onFieldsAvailable();options.onChange?.({complete:true,token:'fixture-card-token'});},window.fixtureTokenDelay || 0);return{destroy(){clearTimeout(timer);element.innerHTML='';},updateExpressCheckoutConfig(){}};};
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
// Core order-pay binds a normal submit handler (not the Classic gateway event).
window.fixtureCoreBlocks=0;
jQuery('#order_review').on('submit.fixture',function(event){event.preventDefault();window.fixtureCoreBlocks++;window.fixtureRequests.push(Object.fromEntries(new FormData(this)));return false;});
</script><script src="blocks-engine.php?engine=1"></script><script>
window.addEventListener('load',()=>{(async()=>{
const pause=(ms=100)=>new Promise(resolve=>nativeTimeout(resolve,ms));
const until=async(test)=>{const end=Date.now()+4000;while(!test()){if(Date.now()>end)throw Error('Fixture did not reach expected state');await pause(10);}};
function check(ok,message){const li=document.createElement('li');li.textContent=(ok?'PASS: ':'FAIL: ')+message;document.querySelector('#results').append(li);if(!ok)throw Error(message);}
const form=document.querySelector('#order_review');const submit=()=>form.requestSubmit();
const reset=async()=>{jQuery(document.body).trigger('checkout_error');await until(()=>document.querySelector('#edge_nmi_payment_token').value);};
try{
 await until(()=>document.querySelector('#edge_nmi_payment_token').value);
 check(window.fixtureWalletConfigs.every(c=>c.amount==='12.34' && c.currency==='USD' && c.countryCode==='US'),'card and wallet SDK mounts use saved-order amount/currency/country despite empty-cart localization');
 window.fixtureMode='silent';submit();submit();await until(()=>window.fixtureUis.length===1);await pause();
 check(window.fixtureRequests.length===0 && window.fixtureCoreBlocks===0,'capture handler prevents core blocking/submission while 3DS is pending and ignores duplicate submits');
 const payload=window.fixtureUis[0].payload;
 check(!('processor' in payload) && window.EdgeNmi.processorId==='fixture-processor','saved-order 3DS does not inject the configured financial processor');
 check(payload.amount==='12.34' && payload.currency==='USD' && payload.firstName==='Saved' && payload.email==='saved@example.invalid' && payload.postalCode==='02110' && payload.country==='US','3DS receives saved-order total, currency and billing without checkout input fields');
 window.fixtureUis[0].events.complete({eci:'05',cavv:'fixture-cavv',cardHolderAuth:'verified'});await until(()=>window.fixtureRequests.length===1);
 let request=window.fixtureRequests[0];check(request.edge_nmi_payment_token==='fixture-card-token' && request.edge_nmi_cavv==='fixture-cavv' && request.edge_nmi_3ds_request_amount==='12.34' && request.edge_nmi_3ds_request_currency==='USD','native pay-form serialization carries provider token/authentication and saved-order amount');
 check(request['woocommerce-pay-nonce']==='fixture-pay-nonce' && request.edge_nmi_nonce==='fixture-nonce' && request.woocommerce_pay==='1' && request.terms==='on','native resume retains Woo pay nonce, pay marker, accepted terms and gateway nonce');
 submit();await pause();check(window.fixtureRequests.length===1,'already submitted authentication cannot produce a second native POST');
 await reset();window.fixtureMode='empty';submit();await until(()=>window.fixtureRequests.length===2);
 check(window.fixtureRequests.at(-1).edge_nmi_cavv==='' && window.fixtureRequests.at(-1).edge_nmi_payment_token,'sparse completed SDK evidence still reaches gateway without a new local veto');
 for(const mode of ['failure','gateway-error']){
  await reset();window.fixtureMode=mode;const before=window.fixtureRequests.length;const count=window.fixtureUis.length;submit();await until(()=>window.fixtureUis.length>count);await pause();
  check(window.fixtureRequests.length===before && !document.querySelector('#place_order').disabled && !form.classList.contains('processing'),'SDK '+mode+' submits nothing and restores usable pay button');
 }
 await reset();window.fixtureMode='silent';window.fixtureWallet({token:'fixture-wallet-token'});await until(()=>window.fixtureUis.at(-1).payload.paymentToken==='fixture-wallet-token');
 const beforeWallet=window.fixtureRequests.length;window.fixtureUis.at(-1).events.complete({eci:'06'});await until(()=>window.fixtureRequests.length===beforeWallet+1);
 check(window.fixtureRequests.at(-1).edge_nmi_payment_token==='fixture-wallet-token','wallet token resumes the native order-pay form through the same 3DS flow');
 await reset();window.EdgeNmi.threeDsEnabled=false;const beforeOff=window.fixtureRequests.length;const offUis=window.fixtureUis.length;submit();await until(()=>window.fixtureRequests.length===beforeOff+1);
 check(window.fixtureUis.length===offUis && window.fixtureRequests.at(-1).edge_nmi_payment_token==='fixture-card-token','configured 3DS-off native checkout tokenizes and submits without adding an authentication rule');
 window.EdgeNmi.threeDsEnabled=true;window.fixtureMode='complete';window.fixtureTokenDelay=250;
 const beforeDelay=window.fixtureRequests.length;const delayUis=window.fixtureUis.length;jQuery(document.body).trigger('checkout_error');submit();submit();await pause(100);
 check(window.fixtureRequests.length===beforeDelay && window.fixtureUis.length===delayUis,'a native pay click before tokenization neither submits an empty token nor starts duplicate authentication');
 await until(()=>window.fixtureRequests.length===beforeDelay+1);check(window.fixtureUis.length===delayUis+1,'delayed tokenization resumes one native authentication/submission');window.fixtureTokenDelay=0;
 await reset();document.querySelector('[value="edge_nmi"]').checked=false;document.querySelector('[value="other"]').checked=true;
 const beforeOther=window.fixtureRequests.length;const uiCount=window.fixtureUis.length;submit();await until(()=>window.fixtureRequests.length===beforeOther+1);
 check(window.fixtureUis.length===uiCount,'another gateway keeps its normal native submission');
 document.body.insertAdjacentHTML('beforeend','<h2>All order-pay regression checks passed</h2>');
}catch(error){const pre=document.createElement('pre');pre.textContent=error.stack;document.body.append(pre);}
})();});</script></body></html>
