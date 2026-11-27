import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
const checkout = readFileSync(new URL("../../assets/src/checkout/index.js", import.meta.url), "utf8");
assert.doesNotMatch(checkout, /threeDSChallengeWatchdog|threeDSHandoffWatchdog|3ds_handoff_retry|3ds_start_retry|blocksPending = \{ resolve, reject, timer:/);
for (const event of ["challenge", "complete", "failure", "error"]) {
  assert.ok(checkout.includes(`activeThreeDSUi.on("${event}"`), `SDK ${event} must be handled.`);
}
assert.match(checkout, /activeThreeDSRunId\s*\+=\s*1/, "Invalidated attempts must ignore late issuer callbacks.");
console.log("Issuer callbacks own 3DS outcomes; no local authentication timeout or restart.");
