<?php
// Local browser regression harness. No NMI traffic and no real credentials.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) { http_response_code(403); exit; }
if (isset($_GET['engine'])) {
  header('Content-Type: text/javascript');
  echo str_replace('import { mountNmiPayments } from "@nmipayments/nmi-pay";', 'const mountNmiPayments = window.fixtureMount;', file_get_contents(__DIR__ . '/../../assets/src/checkout/index.js'));
  exit;
}
?>
<!doctype html><html lang="en"><meta charset="utf-8"><title>Blocks payment engine regression</title>
<body><h1>Blocks payment engine regression</h1><p>Simulated NMI SDK; no payments are sent.</p><ol id="results"></ol>
<div data-edge-nmi-blocks><div id="edge-nmi-card-entry"><div id="edge-nmi-payment-component"></div></div><div id="edge-nmi-threeds"></div><p id="edge-nmi-customer-status"></p></div>
<script>
const fields = ['nonce','payment_token','client_trace','eci','cavv','xid','cardholder_auth','ds_id','3ds_version','3ds_request_amount','3ds_request_currency','transaction_session_id','attempt_timeline'];
for (const field of fields) { const input=document.createElement('input'); input.type='hidden'; input.name=input.id='edge_nmi_'+field; input.value=field==='nonce'?'fixture-nonce':''; document.querySelector('[data-edge-nmi-blocks]').append(input); }
window.EdgeNmi={tokenizationKey:'fixture-key',processorId:'fixture-processor',threeDsEnabled:true,kountEnabled:false,currency:'GBP',stageBeaconEnabled:false,tokenWaitMs:10};
window.fixtureIssuerInfo='Bank instructions: <img src=x onerror="window.fixtureInjected=true">';
window.fixtureMode='complete'; window.fixturePayloads=[]; window.fixtureUis=[];
const nativeTimeout=window.setTimeout.bind(window);
window.setTimeout=(fn,ms,...args)=>nativeTimeout(fn,window.fixtureFastTimers && ms>=15000?20:ms,...args);
window.fixtureMount=(element,options)=>{
  element.innerHTML='<iframe title="Simulated NMI fields" src="about:blank"></iframe>';
  const timer=setTimeout(()=>{options.onFieldsAvailable(); options.onChange({complete:true,token:'fixture-token-12345'});},window.fixtureTokenDelay || 0);
  return {destroy(){clearTimeout(timer);element.innerHTML='';}, updateExpressCheckoutConfig(){}};
};
window.Gateway={create(){ const gatewayEvents={}; return {on(event,fn){gatewayEvents[event]=fn;},getKount(){return {createSession(){return new Promise(resolve=>{window.fixtureKountResolve=resolve;});}};},get3DSecure(){return {createUI(payload){
  window.fixturePayloads.push(payload);const events={};const ui={on(event,fn){events[event]=fn;},unmount(){},start(){
    if(window.fixtureStartFailures>0){window.fixtureStartFailures--;throw Error('Fixture transient SDK start error');}
    setTimeout(()=>{if(window.fixtureMode==='empty') events.complete({}); else if(window.fixtureMode==='complete') events.complete({eci:'05',cavv:'fixture-cavv',cardHolderAuth:'verified',threeDsVersion:'2.2.0',cardholder_info:window.fixtureIssuerInfo});
      else if(window.fixtureMode==='failure') events.failure({message:'fixture bank rejection'});
      else if(window.fixtureMode==='gateway-error') gatewayEvents.error({message:'fixture SDK error'});
      else if(window.fixtureMode!=='silent') events.challenge();},0);
  },events};window.fixtureUis.push(ui);return ui;}};}};}};
</script>
<script src="?engine=1"></script>
<script>
(async()=>{
const api=window.EdgeNmiCheckout;
const pause=(ms=100)=>new Promise(r=>setTimeout(r,ms));
const until=async(test)=>{const end=Date.now()+3000;while(!test()){if(Date.now()>end)throw Error('Fixture did not reach expected SDK state');await pause(10);}};
const context={active:true,amount:'10.00',currency:'GBP',billing:{firstName:'Release',lastName:'QA',postalCode:'SW1A 1AA',country:'GB',email:'qa@example.test'}};
function check(ok,message){const li=document.createElement('li');li.textContent=(ok?'PASS: ':'FAIL: ')+message;document.querySelector('#results').append(li);if(!ok)throw Error(message);}
async function ready(){api.mount({...context});await pause();}
try {
 await ready();let data=await api.prepare();
 check(data.edge_nmi_payment_token==='fixture-token-12345' && data.edge_nmi_cavv==='fixture-cavv','3DS completion returns token and authentication to Blocks');
 check(data.edge_nmi_3ds_request_amount==='10.00' && data.edge_nmi_3ds_request_currency==='GBP','Blocks total is used as 3DS request context');
 check(data.edge_nmi_nonce==='fixture-nonce' && !('edge_nmi_submit_id' in data),'checkout nonce survives Blocks serialization without a redundant submit ID');
 check(!('processor' in window.fixturePayloads[0]) && window.EdgeNmi.processorId==='fixture-processor','a configured financial processor does not override the established 3DS request');
 check(['browserJavaEnabled','browserJavascriptEnabled','browserLanguage','browserColorDepth','browserScreenHeight','browserScreenWidth','browserTimeZone','deviceChannel'].every(k=>typeof window.fixturePayloads[0][k]==='string'),'all eight documented browser device fields are supplied');
 check(document.querySelector('#edge-nmi-cardholder-info')?.textContent===window.fixtureIssuerInfo && !document.querySelector('#edge-nmi-cardholder-info img') && !window.fixtureInjected,'issuer instructions render as text without executing markup');
 check(!Object.keys(data).some(k=>/cardholder.?info/i.test(k)),'issuer instructions are displayed but not sent as payment API fields');
 api.reset();await pause();const java=window.navigator.javaEnabled;window.navigator.javaEnabled=()=>{throw Error('Unavailable');};
 data=await api.prepare();check(window.fixturePayloads.at(-1).browserJavaEnabled==='false' && data.edge_nmi_payment_token,'unavailable Java detection reports false and does not block payment');window.navigator.javaEnabled=java;
 delete window.EdgeNmi.processorId;api.reset();await pause();data=await api.prepare();
 check(!('processor' in window.fixturePayloads.at(-1)),'unconfigured processor preserves the gateway default');window.EdgeNmi.processorId='fixture-processor';
 api.reset();await pause();window.fixtureMode='empty';data=await api.prepare();
 check(data.edge_nmi_payment_token==='fixture-token-12345' && ['cardholder_auth','cavv','eci','3ds_version','ds_id'].every(field=>data['edge_nmi_'+field]===''),'all five missing callback fields still return the token for Blocks submission');
 check(!document.querySelector('#edge-nmi-cardholder-info'),'a new authentication clears instructions from the previous attempt');
 window.fixtureMode='complete';
 api.reset();await pause();window.fixtureTokenDelay=1200;api.unmount();await ready();
 data=await api.prepare();check(data.edge_nmi_payment_token==='fixture-token-12345','delayed tokenization resumes the same checkout without a false error');
 window.fixtureTokenDelay=0;api.reset();await pause();window.fixtureMode='failure';
 let failed=false;try{await api.prepare();}catch(e){failed=true;}check(failed,'issuer failure rejects payment setup');
 await pause();window.fixtureMode='gateway-error';failed=false;try{await api.prepare();}catch(e){failed=true;}check(failed,'gateway error rejects payment setup');
 await pause();window.fixtureMode='hold';let uiCount=window.fixtureUis.length;const first=api.prepare();const firstResult=first.then(()=>false,()=>true);await until(()=>window.fixtureUis.length>uiCount);
 failed=false;try{await api.prepare();}catch(e){failed=true;}check(failed,'duplicate payment setup is blocked while 3DS is open');
 const stale=window.fixtureUis.at(-1);api.update({...context,amount:'12.00'});
 check(await firstResult,'changing total cancels earlier authentication');
 stale.events.complete({eci:'05',cavv:'stale-result'});await pause();
 check(document.querySelector('#edge_nmi_cavv').value==='','late 3DS completion cannot restore invalidated evidence');
 window.fixtureMode='complete';data=await api.prepare();
 check(data.edge_nmi_3ds_request_amount==='12.00','retry authenticates the updated total');
 api.update({...context,amount:'12.00',currency:'USD'});
 check(document.querySelector('[name=\"edge_nmi_3ds_request_currency\"]').value==='GBP','a context refresh preserves evidence already handed to Store API');
 api.reset();await pause();data=await api.prepare();check(data.edge_nmi_3ds_request_currency==='USD','currency changes authenticate the updated Blocks currency');
 api.reset();await pause();window.fixtureStartFailures=1;uiCount=window.fixtureUis.length;failed=false;
 try{await api.prepare();}catch(e){failed=true;}
 check(failed && window.fixtureUis.length===uiCount+1,'SDK startup error does not automatically create another authentication');
 await pause();data=await api.prepare();check(data.edge_nmi_cavv==='fixture-cavv','a new customer attempt can complete after an SDK startup error');
 api.reset();await pause();api.update({...context,billing:{firstName:'Release',lastName:'QA',email:'qa@example.test'}});await pause();
 data=await api.prepare();check(data.edge_nmi_payment_token==='fixture-token-12345','optional postcode/country do not add a local authentication veto');
 for(const mode of ['silent','hold']) {
  api.reset();await pause();window.fixtureMode=mode;window.fixtureFastTimers=true;
  uiCount=window.fixtureUis.length;let settled=false;
  const waiting=api.prepare().then(value=>{settled=true;return value;},error=>{settled=true;throw error;});
  await until(()=>window.fixtureUis.length>uiCount);await pause(100);
  check(!settled && window.fixtureUis.length===uiCount+1,'local '+mode+' timer neither rejects nor restarts unfinished bank verification');
  window.fixtureUis.at(-1).events.complete({eci:'06',cardHolderAuth:'attempted'});
  data=await waiting;check(data.edge_nmi_eci==='06' && data.edge_nmi_cavv==='','late completed callback with optional authentication fields returns to checkout');
  window.fixtureFastTimers=false;
 }
 api.reset();await pause();window.fixtureMode='hold';uiCount=window.fixtureUis.length;
 const pending=api.prepare().then(()=>false,()=>true);await pause();api.unmount();
 check(await pending,'unmount cancels pending verification');
 await pause(600);
 check(window.fixtureUis.length===uiCount+1,'unmount prevents any further SDK UI creation after cancelling active verification');
 window.EdgeNmi.kountEnabled=true;window.fixtureKountResolve=null;await ready();uiCount=window.fixtureUis.length;
 const kountPending=api.prepare().then(()=>false,()=>true);await until(()=>!!window.fixtureKountResolve);api.unmount();
 window.fixtureKountResolve('stale-kount-session');await pause(600);
 check(await kountPending,'unmount cancels verification while the Kount session is loading');
 check(window.fixtureUis.length===uiCount && document.querySelector('#edge_nmi_transaction_session_id').value==='','late Kount session cannot mutate or restart a cancelled attempt');
 const summary=document.createElement('h2');summary.textContent='All browser regression checks passed';document.body.append(summary);
} catch(e) { const pre=document.createElement('pre');pre.textContent=e.stack;document.body.append(pre); }
})();
</script></body></html>
