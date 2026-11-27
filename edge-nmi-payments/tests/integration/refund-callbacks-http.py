#!/usr/bin/env python3
"""Signed localhost HTTP callbacks for real persisted WooCommerce refund receipts."""
from pathlib import Path
import hashlib, hmac, json, os, subprocess, time, urllib.request, urllib.error

root = Path('/private/tmp/edge-rc5-qualification')
site = Path(os.environ.get('EDGE_RC7_SITE', str(root / 'baseline/wordpress')))
assert site.resolve().is_relative_to(root.resolve())
wp = ['/opt/homebrew/opt/php@8.3/bin/php', '-d', 'error_reporting=22527', str(root / 'downloads/wp-cli.phar'), '--path=' + str(site)]
endpoint = 'http://127.0.0.1:8899/?wc-api=edge_nmi_webhook'
secret = b'local-rc7-secret'
checks = 0
def evaluate(code):
    r = subprocess.run(wp + ['eval', code], text=True, capture_output=True, timeout=90)
    assert r.returncode == 0 and not r.stderr, r.stdout + r.stderr
    return r.stdout.strip()
fixture = str(Path(__file__).with_name('refund-callbacks.php').resolve())
setup = evaluate('$GLOBALS["edge_rc7_prepare_http"]=true;require ' + json.dumps(fixture) + ';')
data = json.loads(setup.split('RC7_HTTP_FIXTURE_JSON:')[1].splitlines()[0])
order = data['order']; receipts = data['receipts']; ids = list(receipts)
def snapshot():
    return json.loads(evaluate('$o=wc_get_order('+str(order)+');echo wp_json_encode(["status"=>$o->get_status(),"refunded"=>$o->get_total_refunded(),"refund_ids"=>array_map(fn($r)=>$r->get_id(),$o->get_refunds()),"last_refund"=>$o->get_meta("_edge_nmi_last_refund_transaction_id"),"followup"=>$o->get_meta("_edge_nmi_followup_state"),"followup_trace"=>$o->get_meta("_edge_nmi_followup_trace_id"),"review"=>$o->get_meta("_edge_nmi_needs_review"),"receipts"=>$o->get_meta("_edge_nmi_recorded_refunds")]);'))
def payload(index=0, **changes):
    receipt = receipts[ids[index]]
    return dict({'event_type':'transaction.refund.success','event_id':'local-http-'+str(time.time_ns()),'orderid':str(order),'transactionid':ids[index],'action_amount':'-'+receipt['amount'],'currency':receipt['currency'],'merchant_defined_field_1':receipt['trace_id'],'merchant_defined_field_2':data['key']}, **changes)
def send(event, valid=True):
    raw=json.dumps(event,separators=(',',':')).encode();stamp=str(int(time.time()))
    digest=hmac.new(secret,stamp.encode()+b'.'+raw,hashlib.sha256).hexdigest()
    request=urllib.request.Request(endpoint,raw,{'Content-Type':'application/json','Webhook-Signature':'t='+stamp+',s='+(digest if valid else '0'*64)},method='POST')
    try:
        with urllib.request.urlopen(request,timeout=20) as r:return r.status,r.read().decode()
    except urllib.error.HTTPError as e:return e.code,e.read().decode()
def check(ok, text):
    global checks
    assert ok,text
    checks+=1;print('PASS:',text,flush=True)
def unchanged(event, expected=(200,'ok'), valid=True):
    before=snapshot();check(send(event,valid)==expected,'HTTP result matches '+str(expected))
    check(snapshot()==before,'Persisted receipts/latest refund/Woo refund records and review/action state remain unchanged')

# Actual HMAC verification plus real HTTP handler; no direct method invocation.
unchanged(payload(),(401,'invalid_signature'),False)
unchanged(payload(1))
first=payload();unchanged(first)
unchanged(first,(200,'duplicate_event'))
unchanged(payload())
for bad in [{'action_amount':'-0.21'},{'currency':'USD'},{'merchant_defined_field_1':'EDGE-WRONG'},{'merchant_defined_field_2':'EDGEI-WRONG'}]:
    unchanged(payload(**bad),(202,'accepted_no_order'))
for state in ['in_flight','outcome_unknown','manual_review']:
    evaluate('$o=wc_get_order('+str(order)+');$o->update_meta_data("_edge_nmi_followup_state",'+json.dumps(state)+');$o->update_meta_data("_edge_nmi_followup_trace_id","EDGE-NEW-HTTP-ACTION");$o->update_meta_data("_edge_nmi_needs_review","yes");$o->save();')
    unchanged(payload())
check(len(snapshot()['refund_ids'])==2,'HTTP callbacks create no additional WooCommerce refund')
print('RC7 signed refund callback HTTP fixture complete: '+str(checks)+' checks.')
