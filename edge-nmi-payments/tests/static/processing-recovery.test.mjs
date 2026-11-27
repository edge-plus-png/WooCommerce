import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
const php = readFileSync(new URL("../../includes/class-wc-gateway-edge-nmi.php", import.meta.url), "utf8");
const checkout = readFileSync(new URL("../../assets/src/checkout/index.js", import.meta.url), "utf8");
assert.doesNotMatch(php, /__edgeNmiWarmup|setWarmState|shell-bootstrap/);
assert.doesNotMatch(checkout, /retryPaymentFieldsMount|armPaymentFieldsHealthCheck|MutationObserver|setInterval/);
assert.match(checkout, /function resetCheckoutAttempt[\s\S]*?setCheckoutProcessing\(false\)/);
assert.match(checkout, /function setCheckoutProcessing[\s\S]*?removeAttribute\("aria-busy"\)/);
console.log("One checkout UI owner clears processing; no speculative field-remount recovery.");
