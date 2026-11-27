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

assert.doesNotMatch(
  php,
  /['"]state['"]\s*=>\s*\$order->get_billing_state\s*\(/,
  "The server-side NMI transaction request must omit billing state.",
);
assert.doesNotMatch(
  checkout,
  /state\s*:\s*b\.state/,
  "Gateway.js 3DS requests must omit billing state.",
);
assert.doesNotMatch(
  checkout,
  /#billing_state/,
  "Checkout must not read billing state for an NMI-bound payload.",
);

console.log("NMI transaction and 3DS payloads omit billing state.");
