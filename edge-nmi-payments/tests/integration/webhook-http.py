#!/usr/bin/env python3
"""HTTP webhook checks against the isolated local WordPress fixture only."""
import hashlib, hmac, json, subprocess, time, urllib.request, urllib.error
from pathlib import Path

wp = ['/opt/homebrew/opt/php@8.3/bin/php', '-d', 'error_reporting=22527', '/private/tmp/edge-rc3-qualification/downloads/wp-cli.phar', '--path=/private/tmp/edge-rc4-qualification/wordpress']
endpoint = 'http://127.0.0.1:8899/?wc-api=edge_nmi_webhook'
secret = b'local-webhook-fixture-secret'
def evaluate(code):
    result = subprocess.run(wp + ['eval', code], text=True, capture_output=True, check=True)
    return result.stdout.strip()
def send(payload, signature=True, tamper=False, legacy=False):
    body=json.dumps(payload,separators=(',',':')).encode()
    nonce=str(int(time.time()))
    mac=hmac.new(secret,nonce.encode()+b'.'+body,hashlib.sha256).hexdigest()
    headers={'Content-Type':'application/json'}
    if signature: headers['Webhook-Signature']=f't={nonce},s={"0"*64 if tamper else mac}'
    if legacy: headers['X-NMI-Signature']=hmac.new(secret,body,hashlib.sha256).hexdigest()
    request=urllib.request.Request(endpoint,body,headers,method='POST')
    try:
        with urllib.request.urlopen(request,timeout=20) as result:return result.status,result.read().decode()
    except urllib.error.HTTPError as error:return error.code,error.read().decode()
def check(value,message):
    if not value:raise AssertionError(message)
    print('PASS:',message,flush=True)
evaluate('foreach([(int)floor(time()/60),(int)floor(time()/60)+1] as $bucket) delete_transient("edge_nmi_wh_invalid_".md5("127.0.0.1:".$bucket));')
order_id=int(evaluate('add_filter("pre_wp_mail","__return_true"); $o=wc_create_order(); $o->set_payment_method("edge_nmi"); $o->set_total("10.00"); $o->set_currency("GBP"); $o->set_transaction_id("qa-http-webhook"); $o->update_meta_data("_edge_nmi_last_result","outcome_unknown"); $o->update_meta_data("_edge_nmi_needs_review","yes"); $o->save(); echo $o->get_id();'))
payload={'event_id':f'qa-http-{order_id}','event_type':'transaction.sale.success','orderid':str(order_id),'transactionid':'qa-http-webhook','amount':'10.00','currency':'GBP','response':'1'}
check(send(payload,False,legacy=True)==(401,'invalid_signature'),'legacy signature alias is rejected')
check(send(payload,False)==(401,'invalid_signature'),'unsigned event rejected by real HTTP endpoint')
check(send(payload,tamper=True)==(401,'invalid_signature'),'tampered signature rejected by real HTTP endpoint')
check(send(payload)==(200,'ok'),'signed event accepted by real HTTP endpoint')
check(evaluate(f'$o=wc_get_order({order_id}); echo $o->get_status().":".$o->get_meta("_edge_nmi_needs_review");')=='completed:no','signed success resolves unknown order in database')
check(send(payload)==(200,'duplicate_event'),'duplicate event ID acknowledged without reapplying')
payload['event_id']+= '-late'
check(send(payload)==(200,'ok'),'delayed success with new event ID is accepted')
check(evaluate(f'$o=wc_get_order({order_id}); echo $o->get_status().":".$o->get_meta("_edge_nmi_needs_review");')=='completed:no','delayed approval preserves paid state without review')
payload['event_id']+='-failure';payload['event_type']='transaction.sale.failure';payload['response']='2'
check(send(payload)==(200,'ok'),'late contradictory decline is acknowledged')
check(evaluate(f'$o=wc_get_order({order_id}); echo $o->get_status().":".$o->get_meta("_edge_nmi_needs_review");')=='completed:yes','late decline retains paid state and requires review')

# Exercise the HTTP signature boundary and actual database reconciliation.
for action in ['sale','auth']:
    failure_id=int(evaluate(f'$o=wc_create_order(); $o->set_payment_method("edge_nmi"); $o->set_total("10.00"); $o->set_currency("GBP"); $o->set_status("on-hold"); $o->update_meta_data("_edge_nmi_last_result","outcome_unknown"); $o->update_meta_data("_edge_nmi_needs_review","yes"); $o->update_meta_data("_edge_nmi_last_trace_id","EDGE-HTTP-FAILURE-{action}"); $o->update_meta_data("_edge_nmi_last_idempotency_key","http-key-{action}"); $o->update_meta_data("_edge_nmi_last_transaction_type","{action}"); $o->save(); echo $o->get_id();'))
    event={'event_id':f'rc2-failure-{failure_id}', 'event_type':f'transaction.{action}.failure', 'orderid':str(failure_id),
           'merchant_defined_field_1':f'EDGE-HTTP-FAILURE-{action}', 'merchant_defined_field_2':f'http-key-{action}',
           'amount':'10.00','currency':'GBP','response':'2'}
    if action=='sale':
        evaluate('foreach([(int)floor(time()/60),(int)floor(time()/60)+1] as $bucket) set_transient("edge_nmi_wh_invalid_".md5("127.0.0.1:".$bucket),120,60);')
        check(send(event,tamper=True)==(429,'rate_limited'),'invalid signatures are limited when their bucket is exhausted')
    check(send(event)==(200,'ok'),'signed exact '+action+' failure bypasses invalid-signature quota')
    check(evaluate(f'$o=wc_get_order({failure_id}); echo $o->get_status().":".$o->get_meta("_edge_nmi_needs_review").":".$o->get_meta("_edge_nmi_last_result");')=='failed:no:declined_or_failed','exact '+action+' failure resolves unknown through the real HTTP endpoint')
    check(send(event)==(200,'duplicate_event'),'duplicate terminal failure is acknowledged without changing the order again')
# Correctly signed unsupported event types cannot approve an unpaid order.
evaluate('foreach([(int)floor(time()/60),(int)floor(time()/60)+1] as $bucket) delete_transient("edge_nmi_wh_invalid_".md5("127.0.0.1:".$bucket));')
unsupported_id=int(evaluate('$o=wc_create_order();$o->set_payment_method("edge_nmi");$o->set_total("10.00");$o->set_currency("GBP");$o->set_transaction_id("qa-unsupported");$o->save();echo $o->get_id();'))
for kind in ['transaction.credit.success','transaction.validate.success','transaction.sale.approved']:
    event={'event_id':kind+str(unsupported_id),'event_type':kind,'orderid':str(unsupported_id),'transactionid':'qa-unsupported','amount':'10.00','currency':'GBP','response':'1'}
    status,body=send(event)
    check(status==200 and body=='ignored_event_type','signed '+kind+' is ignored')
    check(evaluate(f'$o=wc_get_order({unsupported_id});echo $o->get_status().":".($o->is_paid()?"paid":"unpaid");')=='pending:unpaid','unsupported '+kind+' leaves financial state unchanged')
check(evaluate('global $wpdb;echo (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", "edge_nmi_webhook_seen_%"));')=='0','webhook deduplication creates no permanent seen-event options')
print('HTTP webhook fixture complete.')
