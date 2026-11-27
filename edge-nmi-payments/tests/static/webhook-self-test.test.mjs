import assert from "node:assert/strict";
import { readFileSync } from "node:fs";

const php = readFileSync(
  new URL("../../includes/class-wc-gateway-edge-nmi.php", import.meta.url),
  "utf8",
);

assert.match(
  php,
  /admin_post_edge_nmi_test_webhook'[\s\S]*?handle_test_webhook/,
  "The signed webhook self-test must be registered as an authenticated admin action.",
);
assert.match(
  php,
  /function handle_test_webhook\(\)[\s\S]*?current_user_can\('manage_woocommerce'\)[\s\S]*?check_admin_referer\('edge_nmi_test_webhook'\)/,
  "The self-test must require WooCommerce management permission and CSRF protection.",
);
assert.match(
  php,
  /hash_hmac\('sha256', \$signature_nonce \. '\.' \. \$raw, \$secret\)/,
  "The self-test must use NMI's nonce-dot-payload HMAC format.",
);
assert.match(
  php,
  /'Webhook-Signature' => 't=' \. \$signature_nonce \. ',s=' \. \$signature/,
  "The loopback request must send NMI's Webhook-Signature header.",
);
assert.match(
  php,
  /'event_type' => 'edge\.webhook\.test'[\s\S]*?'edge_nmi_test' => '1'/,
  "The loopback payload must be explicitly marked as a non-financial test event.",
);

const signatureCheck = php.indexOf("if (!$this->verify_webhook_signature($raw, $payload))");
const selfTestBranch = php.indexOf("$is_signed_self_test", signatureCheck);
const orderLookup = php.indexOf("$order = $this->find_order_for_webhook($payload)", signatureCheck);

assert.ok(signatureCheck >= 0, "The webhook signature gate must exist.");
assert.ok(
  signatureCheck < selfTestBranch && selfTestBranch < orderLookup,
  "The self-test must pass signature verification but exit before order lookup or reconciliation.",
);
assert.match(
  php,
  /'result' => 'test_verified'[\s\S]*?'non_financial' => 'yes'[\s\S]*?echo 'test_verified'/,
  "A successful test must record a non-financial result and return an unambiguous response.",
);
assert.match(
  php,
  /Send signed test webhook[\s\S]*?without creating, refunding, voiding, or modifying an order/,
  "Diagnostics must clearly explain the self-test's safety boundary.",
);

console.log("Signed webhook self-test security and isolation checks passed.");
