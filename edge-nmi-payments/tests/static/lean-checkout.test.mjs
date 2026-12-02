import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const gateway = readFileSync(new URL("../../includes/class-wc-gateway-edge-nmi.php", import.meta.url), "utf8");
const entry = readFileSync(new URL("../../edge-nmi-payments.php", import.meta.url), "utf8");
const settings = gateway.slice(gateway.indexOf("public function init_form_fields()"), gateway.indexOf("public function payment_fields()"));
const paymentFields = gateway.slice(gateway.indexOf("public function payment_fields()"), gateway.indexOf("public function payment_scripts()"));
const paymentHandler = gateway.slice(gateway.indexOf("public function process_payment("), gateway.indexOf("public function handle_beacon("));

assert.match(entry, /Version: 1\.1\.1-rc10\s/);
assert.doesNotMatch(settings, /honeypot|anti_card_testing|decline_pattern|checkout_attempt_limit|checkout_failure_threshold/);
assert.doesNotMatch(paymentFields, /edge_nmi_company|honeypot/);
assert.doesNotMatch(paymentHandler, /honeypot|decline_pattern|guard_fingerprints|checkout_attempt_limit|checkout_lockout/);
assert.match(paymentHandler, /wp_verify_nonce\(\$nonce, 'edge_nmi_checkout'\)/);
assert.doesNotMatch(paymentHandler, /edge_nmi_idem_lock_|edge_nmi_submit_id|X-Edge-Idempotency-Key/);
assert.match(paymentHandler, /acquire_attempt_lock\(\$lock_key,\s*\$trace_id\)/, "Checkout must acquire its order lock atomically.");
assert.match(paymentHandler, /existing_checkout_result\(\$order\)/, "Existing payment outcomes must be checked before a charge.");
assert.match(gateway, /\|\|\s*\$this->has_unresolved_followup\(\$order\)/, "An unresolved or manually flagged follow-up must block another checkout charge.");
assert.match(gateway, /INSERT IGNORE INTO/, "Payment locks must use a unique database insert.");
assert.match(paymentHandler, /update_meta_data\('_edge_nmi_last_result',\s*'outcome_unknown'\)/, "Transport and unreadable response outcomes must stay unresolved.");
assert.match(paymentHandler, /payment_token/);

console.log("Lean checkout keeps payment validation/idempotency and omits local honeypot/lockout rules.");
