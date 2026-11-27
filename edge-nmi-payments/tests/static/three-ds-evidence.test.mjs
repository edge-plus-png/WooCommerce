import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const php = readFileSync(
  new URL("../../includes/class-wc-gateway-edge-nmi.php", import.meta.url),
  "utf8",
);
const checkout = readFileSync(
  new URL("../../assets/src/checkout/index.js", import.meta.url),
  "utf8",
);

assert.match(
  checkout,
  /cardHolderAuth:\s*read\("cardHolderAuth",\s*"cardholderAuth",\s*"cardholder_auth"\)/,
  "Gateway.js cardholder authentication must be normalized across supported response names.",
);
assert.match(
  checkout,
  /setHidden\("edge_nmi_cardholder_auth",\s*authentication\.cardHolderAuth\)/,
  "The normalized cardholder authentication result must be posted with checkout.",
);
assert.match(
  php,
  /name="edge_nmi_3ds_request_amount"[^>]+id="edge_nmi_3ds_request_amount"/,
  "Checkout must expose a hidden field for the browser-reported 3DS request amount.",
);
assert.match(
  php,
  /name="edge_nmi_3ds_request_currency"[^>]+id="edge_nmi_3ds_request_currency"/,
  "Checkout must expose a hidden field for the browser-reported 3DS request currency.",
);
assert.match(
  checkout,
  /amount:\s*getCheckoutAmount\(\),[\s\S]*?currency:\s*getCheckoutContext\(\)\.currency,[\s\S]*?captureThreeDSRequestEvidence\(payload\.amount,\s*payload\.currency\)/,
  "The diagnostic values and Gateway.js request must use the same captured amount and currency.",
);
assert.match(
  checkout,
  /applyThreeDSAuthentication\(threeDSAuthentication\);\s*applyThreeDSRequestEvidence\(\);\s*recordStage\("checkout_submit_resumed"\)/,
  "WooCommerce checkout rebuilds must not lose the 3DS request evidence before POST.",
);
assert.match(
  php,
  /if \(\$cardholder_auth !== ''\) \$body\['cardholder_auth'\] = \$cardholder_auth;/,
  "The final NMI sale request must forward cardholder_auth.",
);
assert.match(
  php,
  /'cavv_present'\s*=>\s*\(\$cavv !== ''\)/,
  "The operational log must record CAVV presence without recording its value.",
);
assert.match(
  php,
  /'cardholder_auth',\s*\n\s*'three_ds_version'/,
  "The sanitized gateway-request evidence must include the cardholder_auth status.",
);
assert.match(
  php,
  /\$key === 'cavv'[\s\S]*?\$this->masked_value_reference\(\$value\)/,
  "CAVV evidence must remain masked in support diagnostics.",
);
assert.match(
  php,
  /'evidence_source'\s*=>\s*'browser_reported_gateway_js_request'[\s\S]*?'overall_match'\s*=>\s*\$three_ds_sale_context_match/,
  "Support evidence must distinguish the browser-reported 3DS request from NMI-confirmed authentication data.",
);
assert.match(
  php,
  /record_support_event\('three_ds_sale_context_compared',[\s\S]*?\$three_ds_sale_context/,
  "The support bundle must retain the 3DS-to-sale amount and currency comparison.",
);
assert.match(
  php,
  /three_ds_sale_context_mismatches[\s\S]*?\$type === 'three_ds_sale_context_compared'[\s\S]*?\$match === 'no'/,
  "The support-bundle summary must count detected 3DS-to-sale mismatches.",
);

console.log("3DS callback values are forwarded with masked, observational request diagnostics.");
