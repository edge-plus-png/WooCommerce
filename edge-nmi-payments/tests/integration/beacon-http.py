#!/usr/bin/env python3
"""Real HTTP diagnostic checks against the dedicated local fixture only."""
from pathlib import Path
import json, subprocess, time, urllib.request, urllib.error

site = Path('/private/tmp/edge-rc4-qualification/wordpress')
cli = Path('/private/tmp/edge-rc3-qualification/downloads/wp-cli.phar')
wp = ['/opt/homebrew/opt/php@8.3/bin/php', '-d', 'error_reporting=22527', str(cli), '--path=' + str(site)]
endpoint = 'http://127.0.0.1:8899/?wc-api=edge_nmi_beacon'
checks = 0
def evaluate(code):
    r = subprocess.run(wp + ['eval', code], capture_output=True, text=True, check=True)
    if 'Warning:' in r.stdout + r.stderr or 'WordPress database error' in r.stdout + r.stderr:
        raise RuntimeError(r.stdout + r.stderr)
    return r.stdout.strip()
def check(value, message):
    global checks
    if not value: raise AssertionError(message)
    checks += 1
    print('PASS:', message, flush=True)
def send(payload):
    request = urllib.request.Request(endpoint, json.dumps(payload).encode(), {'Content-Type': 'application/json'}, method='POST')
    try:
        with urllib.request.urlopen(request, timeout=20) as r: return r.status, r.read().decode()
    except urllib.error.HTTPError as r: return r.code, r.read().decode()
def state(order_id):
    return json.loads(evaluate(f'$o=wc_get_order({order_id}); echo wp_json_encode(["total"=>$o->get_total(),"currency"=>$o->get_currency(),"status"=>$o->get_status(),"transaction_id"=>$o->get_transaction_id(),"paid"=>$o->get_date_paid()!==null,"signals"=>(array)$o->get_meta("_edge_nmi_signals",true)]);'))
def financial(state): return {k: v for k, v in state.items() if k != 'signals'}
check(evaluate('echo home_url();') == 'http://127.0.0.1:8899', 'HTTP beacon fixture is restricted to localhost')
stamp = str(time.time_ns())
trace = 'EDGE-HTTP-BEACON-' + stamp
def make_order(method, trace_id):
    return int(evaluate('$o=wc_create_order();$o->set_payment_method(' + json.dumps(method) + ');$o->set_currency("GBP");$o->set_status("pending");$o->set_total("22.50");$o->set_transaction_id("local-reference");$o->update_meta_data("_edge_nmi_last_trace_id",' + json.dumps(trace_id) + ');$o->save();echo $o->get_id();'))
target = make_order('edge_nmi', trace)
other = make_order('edge_nmi', 'EDGE-HTTP-OTHER-' + stamp)
foreign = make_order('bacs', 'EDGE-HTTP-FOREIGN-' + stamp)
before = state(target)
other_before = state(other)
foreign_before = state(foreign)
nonce = evaluate('echo wp_create_nonce("edge_nmi_beacon");')
base = {'nonce': nonce, 'trace_id': trace, 'stage': 'local_http_diagnostic', 'context': {}}
check(send(dict(base, nonce='invalid-local-nonce')) == (401, 'invalid_nonce'), 'invalid nonce is rejected by the real beacon endpoint')
check(state(target) == before, 'rejected diagnostics do not alter the order')
check(send(dict(base, trace_id='EDGE-HTTP-UNMATCHED-' + stamp)) == (202, 'accepted'), 'unmatched diagnostics are accepted without selecting a recent order')
check(state(target) == before and state(other) == other_before, 'unmatched diagnostics leave both orders unchanged')
latest = json.loads(evaluate('$l=get_option("edge_nmi_local_attempt_log",[]);echo wp_json_encode(end($l));'))
check(latest['trace_id'] == 'EDGE-HTTP-UNMATCHED-' + stamp and 'order_id' not in latest, 'unmatched diagnostics remain in the global support log')
check(send(base) == (202, 'accepted'), 'an exact older-order trace is accepted through HTTP')
after = state(target)
check(financial(after) == financial(before), 'accepted diagnostics preserve total, currency, unpaid status and transaction reference')
check(len(after['signals']) == 1 and after['signals'][0]['context']['trace_id'] == trace, 'the matching diagnostic persists on its intended order')
check(state(other) == other_before, 'a newer unrelated order receives no matching diagnostic')
check(send(dict(base, context={'order_id': other})) == (202, 'accepted'), 'a conflicting candidate still follows the exact trace match')
check(len(state(target)['signals']) == 2 and state(other) == other_before, 'a conflicting candidate does not redirect diagnostic writes')
check(send(dict(base, trace_id='EDGE-HTTP-WRONG-' + stamp, context={'order_id': target})) == (202, 'accepted'), 'an order ID with an unrelated trace remains an unattached support event')
check(len(state(target)['signals']) == 2, 'an explicit order ID cannot override the stored trace')
check(send(dict(base, trace_id='', context={'order_id': target})) == (202, 'accepted'), 'an empty trace is handled without order attachment')
check(len(state(target)['signals']) == 2, 'an empty trace causes no order write')
check(send(dict(base, trace_id='EDGE-HTTP-FOREIGN-' + stamp, context={'order_id': foreign})) == (202, 'accepted'), 'events for another gateway stay in the global support log')
check(state(foreign) == foreign_before, 'another gateway order remains unchanged')
check(financial(state(target)) == financial(before), 'all HTTP beacon cases leave payment required and financial fields unchanged')
evaluate('$s=get_option("woocommerce_edge_nmi_settings",[]);$s["debug"]="no";update_option("woocommerce_edge_nmi_settings",$s);')
before_disabled = state(target)
log_disabled = evaluate('echo wp_json_encode(get_option("edge_nmi_local_attempt_log",[]));')
check(send(base) == (202, 'accepted'), 'debug-disabled diagnostic returns accepted without persisting')
check(state(target) == before_disabled and evaluate('echo wp_json_encode(get_option("edge_nmi_local_attempt_log",[]));') == log_disabled, 'debug-disabled diagnostics write neither order nor global support logs')
print(f'HTTP beacon fixture complete: {checks} checks.')
