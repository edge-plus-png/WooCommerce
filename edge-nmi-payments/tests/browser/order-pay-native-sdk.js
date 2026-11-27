// Local QA mock; not a payment SDK and never included in a runtime archive.
window.fixtureMount=(element,options)=>{
 element.innerHTML='<p>Simulated card token ready</p>';
 const timer=setTimeout(()=>{options.onFieldsAvailable();options.onChange?.({complete:true,token:'local-native-token'});},0);
 return {destroy(){clearTimeout(timer);element.innerHTML='';},updateExpressCheckoutConfig(){}};
};
window.Gateway={create(){return {on(){},get3DSecure(){return {createUI(payload){
 const events={};return {on(event,fn){events[event]=fn;},unmount(){document.querySelector('#edge-nmi-threeds').innerHTML='';},start(selector){
  const target=document.querySelector(selector);
  const p=document.createElement('p');p.textContent='Simulated bank verification: '+payload.amount+' '+payload.currency+' / '+payload.email+' / '+payload.country;target.append(p);
  for(const [label,event,value] of [['Complete simulated bank verification','complete',{eci:'05',cavv:'local-native-cavv',cardHolderAuth:'verified'}],['Fail simulated bank verification','failure',{message:'Local fixture failure'}]]){
   const button=document.createElement('button');button.type='button';button.textContent=label;button.addEventListener('click',()=>events[event](value));target.append(button);
  }
 }};
}};}};}};
