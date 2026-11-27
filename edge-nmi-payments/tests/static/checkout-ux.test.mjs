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

const walletMarkup = php.indexOf('id="edge-nmi-wallet-section" hidden');
const cardMarkup = php.indexOf('id="edge-nmi-payment-component"');

assert.ok(walletMarkup >= 0, "The wallet section must start hidden.");
assert.ok(cardMarkup >= 0, "The card mount point must exist.");
assert.ok(
  walletMarkup < cardMarkup,
  "Available express wallets must appear before the standard card fields.",
);
assert.match(
  php,
  /\$wallets_enabled[\s\S]*?apple_pay_enabled[\s\S]*?google_pay_enabled[\s\S]*?if \(\$wallets_enabled\)/,
  "Disabled wallets must not render an empty checkout section.",
);
assert.match(
  php,
  /edge-nmi-wallet-divider"><span>Or pay by card<\/span>/,
  "The divider must describe the standard card alternative.",
);
assert.match(
  checkout,
  /onFieldsAvailable:\s*\(\)\s*=>\s*\{[\s\S]*?setWalletSectionVisible\(true\)[\s\S]*?wallet_fields_ready/,
  "The wallet section must remain hidden until NMI reports an available wallet.",
);

assert.doesNotMatch(checkout, /validateRequiredCheckoutFields|card_missing_checkout_fields/, "WooCommerce owns required checkout-field validation.");

assert.match(
  php,
  /#edge-nmi-threeds \{[\s\S]*?width:\s*100%;[\s\S]*?padding:\s*0;[\s\S]*?overflow:\s*auto;/,
  "The 3DS challenge must receive the full payment-column width without clipping.",
);
assert.doesNotMatch(
  php,
  /#edge-nmi-threeds \{[\s\S]{0,120}?padding:\s*0 20px/,
  "The old 3DS horizontal inset must not return.",
);

assert.match(
  checkout,
  /button\.dataset\.edgeNmiOriginalText[\s\S]*?status\.remove\(\)/,
  "Ending processing must remove the inline status element.",
);

assert.match(
  php,
  /id="edge-nmi-card-entry"[\s\S]*?id="edge-nmi-payment-component"[\s\S]*?id="edge-nmi-card-processing-mask"[\s\S]*?Processing payment/,
  "Card entry must include a dedicated processing mask.",
);
assert.match(
  php,
  /edge-nmi-card-processing[\s\S]*?#edge-nmi-payment-component[\s\S]*?pointer-events:\s*none/,
  "Processing must visually obscure and disable the hosted card fields.",
);
assert.match(
  checkout,
  /function setCardProcessingMask\(isProcessing\)[\s\S]*?aria-hidden[\s\S]*?cardFields\.inert = isProcessing/,
  "The card processing mask must also update accessibility and interaction state.",
);
assert.match(
  checkout,
  /setPlaceOrderUi\(isProcessing\);\s*setCardProcessingMask\(isProcessing\);/,
  "The card mask must follow every checkout processing-state transition.",
);

assert.match(
  php,
  /<details class="edge-nmi-order-diagnostics"[\s\S]*?<summary[^>]*>View technical diagnostics<\/summary>/,
  "Raw order diagnostics must be collapsed by default.",
);
assert.match(
  php,
  /Gateway refund not confirmed/,
  "The order screen must warn when WooCommerce has no NMI reversal reference.",
);
assert.match(
  php,
  /manual option records bookkeeping only and does not contact NMI/,
  "The order screen must distinguish manual bookkeeping from an NMI refund.",
);
assert.match(
  php,
  /_edge_nmi_last_result'[\s\S]*?\$reversal_type === 'void' \? 'voided' : \(\$is_full_refund \? 'refunded' : 'partially_refunded'\)/,
  "Successful gateway reversals must update the payment summary result.",
);
assert.match(
  php,
  /_edge_nmi_last_refund_transaction_id/,
  "Successful gateway refunds must retain their NMI transaction reference.",
);
assert.match(
  php,
  /if \(\$payment_source === ''\)[\s\S]*?_edge_nmi_payment_source', \$payment_source/,
  "Standard card checkouts must persist their payment source.",
);
assert.match(
  php,
  /transaction\.void\.success[\s\S]*?has_status\('refunded'\)[\s\S]*?refunded status retained/,
  "A gateway void confirmation must not downgrade an already-refunded order to cancelled.",
);

const refundHandlerStart = php.indexOf("public function process_refund");
const fullRefundBranch = php.indexOf("if ($use_void)", refundHandlerStart);
const voidRequest = php.indexOf("submit_followup_transaction($order, 'void')", fullRefundBranch);
const explicitDecline = php.indexOf("get_error_code() === 'edge_nmi_declined'", voidRequest);
const fallbackRefund = php.indexOf("submit_followup_transaction($order, 'refund'", explicitDecline);
const unknownReturn = php.indexOf("return $void_result", explicitDecline);

assert.ok(refundHandlerStart >= 0, "The automatic refund handler must exist.");
assert.ok(
  fullRefundBranch < voidRequest && voidRequest < explicitDecline && explicitDecline < fallbackRefund,
  "A full automatic reversal must try an NMI void before refund fallback.",
);
assert.ok(
  fallbackRefund < unknownReturn,
  "Only an explicit gateway decline may fall back from void to refund; unknown outcomes must stop.",
);
assert.match(
  php,
  /A full unsettled sale is voided automatically; otherwise edge\+ sends a linked refund/,
  "The order screen must explain automatic void/refund routing.",
);

console.log("Checkout hierarchy, processing, refund and WooCommerce ownership checks passed.");
