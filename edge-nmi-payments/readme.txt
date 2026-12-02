=== edge+ NMI Payments ===
Tags: woocommerce, payments, nmi, 3ds
Requires at least: 6.8
Tested up to: 7.1.3
Requires PHP: 8.2
Requires Plugins: woocommerce
Stable tag: 1.1.1-rc10
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
WC requires at least: 10.0
WC tested up to: 11.2.1

NMI card payments with 3D Secure, authorization, capture, void and refunds.

== Description ==

Order lists and order details show security-code (C), postcode (P), address (A)
and 3DS checks. AVS/CVV results are saved per submitted auth/sale attempt even
with debug logging off. A green match means that specific check matched; it is
not a payment approval, capture confirmation or guarantee against fraud.
Browser-reported 3DS results are labelled separately from NMI-response results.
Missing, unsupported and ambiguous results remain neutral. Earlier orders without
saved verification results show Not recorded; no background gateway lookup is run.
Capture, void and refund requests do not replace the original verification checks.

Supports classic card checkout, Apple Pay and Google Pay, and a Checkout Block
card integration. Wallets require an eligible device and a configured NMI merchant
and are offered on classic checkout. Uses WooCommerce order CRUD with
High-Performance Order Storage (HPOS). Saved cards and subscriptions are not supported.

Card entry is hosted by NMI. Private API keys and webhook signing secrets stay
on the server. The customer browser contacts NMI to tokenize payment details
and complete bank authentication. An NMI merchant account and HTTPS are required.
NMI service terms and privacy information: https://www.nmi.com/privacy-policy/

== Installation ==

1. Install and activate WooCommerce, then upload and activate this ZIP.
2. Open WooCommerce > Settings > Payments > edge+ (NMI).
3. Configure matching public tokenization and private API keys for your merchant.
4. Enable 3DS and configure the webhook signing secret shared with NMI.
5. Configure the NMI webhook URL as https://YOUR-STORE/?wc-api=edge_nmi_webhook.
6. Use NMI's test account/test mode and test cards to validate before going live.

The plugin's test-mode setting chooses which configured keys are used. The
merchant's actual processing mode is controlled in NMI. Check both before testing.
Exclude checkout from page caching so payment/session nonces stay current.

== Payment operations ==

Sale takes payment immediately. Authorization leaves an order On hold; capture
or void using the named edge+ order action. Capture before fulfillment.
Use WooCommerce's gateway refund button for full or partial refunds. An unsettled
full payment may be voided instead of refunded. Only request refunds supported
by the merchant processor's settlement rules.

== Payments requiring review ==

Staff must monitor WooCommerce > edge+ Diagnostics and orders flagged for review.
Do not fulfill, retry payment, capture, refund, or ask the shopper to pay again
until the original transaction's outcome has been checked in NMI.

Match the order, trace ID, transaction ID, amount and currency in NMI reporting.
Record the result and operator in a private WooCommerce order note. An authorized
payment must be captured or voided exactly once. A captured payment must be
refunded exactly once. An unknown refund must be checked before another refund.

A timeout is not a decline. This plugin does not poll NMI to resolve unknown
outcomes. Correlated signed webhooks can reconcile supported events. If the
outcome is still uncertain, escalate to the merchant payment administrator/NMI
support and retain the review flag. Do not edit payment metadata to force a retry.
Once gateway evidence is conclusive, staff may correct fulfillment/order status
with a private audit note; unresolved payment metadata requires technical support.

== Frequently Asked Questions ==

= Does the webhook test prove NMI delivery? =
No. It tests the store's signature-validation path. Separately confirm a real
signed NMI delivery to the exact production URL, matching the actual NMI
transaction to the store's signature-verified callback and reconciliation record,
before production release.

= What must be checked before live use? =
Validate card and 3DS flows on both checkout types, HPOS, authorization/capture/
void, full/partial refunds, declines, duplicate/delayed events and unknown
outcomes. Validate Apple Pay/Google Pay last on eligible devices and merchant
settings. Complete the supported-version matrix and an approved low-value live
sale plus refund/void for your merchant and store before accepting customer payments.

== Changelog ==

= 1.1.1-rc10 =
* Adds payment-check indicators to legacy and HPOS order lists and order details.
* Records original NMI AVS/CVV results independently of debug logging; labels the
  source of 3DS evidence and leaves missing/unavailable results neutral.
* Payment requests, approval rules, 3DS, processor routing and reversals are unchanged.

= 1.1.1-rc9 =
* Restore the established Gateway.js 3DS request without injecting the financial Processor ID. Configured processor_id remains on sale, authorization, capture, void and refund requests.
* Preserve all existing 3DS evidence forwarding, order totals, callback reconciliation and payment outcome handling.

= 1.1.1-rc8 =
* Saved-order payment pages use the order total, currency and billing details supplied after WooCommerce validates access to the order. An empty or unrelated cart no longer supplies their SDK context.
* The Pay for order form uses the same tokenization, 3DS, duplicate-submit protection and completion flow as Classic checkout. WooCommerce retains payment-link, ownership and guest-verification checks; NMI remains the payment-outcome authority.

= 1.1.1-rc7 =
* Retain each newly approved linked refund reference with its own amount, currency and trace. Delayed success callbacks acknowledge that refund without changing the latest refund, a newer gateway action or unrelated review flags.
* Check historical refund callbacks against their own receipt, preserving signature, order-key, amount/currency and event-ID duplicate checks. No additional NMI request, retry or payment state is introduced.
* Existing refunds without these receipts retain the previous conservative reconciliation behavior; no historical receipt is inferred or migrated.

= 1.1.1-rc6 =
* Preserve the pre-capture adjustment snapshot so later refunds do not deduct it twice from the captured balance. Full and partial reversals retain existing NMI decision and unknown-outcome handling.

= 1.1.1-rc5 =
* Capture uses the edited On-hold order payable balance rather than its original authorization amount.
* Order locks use unique acquisition handles and atomic ownership checks for expiry handover and release.

= 1.1.1-rc4 =
* Let WooCommerce choose fulfilment status after a confirmed payment; retire the custom sale-success status override.
* Keep genuinely uncertain checkout attempts attached to the existing payable order and prevent an additional financial request or automatic unpaid-order cancellation.
* Serialize checkout, follow-up actions and signed callbacks with one order guard, and reload authoritative order state after acquiring it.
* Preserve matching signed outcomes if a financial HTTP response is lost; support confirmed sale, authorization, capture, void and refund results.
* Reconcile documented NMI event types only; unrelated credit, validation and generic status aliases cannot mark a checkout paid.
* Use NMI's documented signed webhook format and expiring callback deduplication; retire unsigned sandbox and legacy-signature bypasses.
* Read structured WooCommerce totals, including refreshed classic checkout fragments and Blocks totals, instead of scraping localized price text.
* Discard unfinished bank verification when checkout details change; ignore stale callbacks and require a new customer attempt with the refreshed total.
* Load Gateway.js before enabled services and request Kount once; remove speculative field remounts and local bank-authentication waiting timers.
* Make detailed diagnostics opt-in and metadata-only; retire duplicate submit identifiers/locks, parallel processing UI and the background review-notice job.
* Local qualification uses simulated provider responses; target-store NMI/issuer and eligible-device wallet acceptance remains required.

= 1.1.1-rc3 =
* Save diagnostic signals as metadata only so concurrent browser callbacks cannot overwrite order totals, status or payment properties during checkout.
* Match diagnostic traces using a lookup supported by legacy order storage and HPOS, and verify the returned order before attaching events.
* Retain unmatched browser diagnostics in the local attempt log without attaching them to an unrelated order.

= 1.1.1-rc2 =
* Resolve an uncertain checkout from a signed NMI failure identifying the same attempt; retain holds for stale, conflicting or uncorrelated events.
* Share documented gateway-error classification across sale, authorization, capture, void and refund; retain actual error messages.
* Handle NMI code 301 and HTTP 429 as rate limiting, ask the customer to wait, and never automatically resubmit a payment.
* Apply the fixed-window webhook limiter only to invalid signatures so genuine signed deliveries are not blocked by shared-IP traffic.
* Pass the configured processor to Gateway.js 3DS and complete the eight browser device-data fields.
* Display issuer cardholder instructions safely and describe wallet tokenization without claiming financial approval.
* Continue forwarding available 3DS evidence without a mandatory five-field or card-brand gate.
* Release candidate: new local qualification does not replace sandbox and wallet acceptance on the target store.

= 1.1.1-rc1 =
* Remove local token/3DS format restrictions and mandatory browser diagnostic checks before gateway submission.
* Forward completed authentication callback values for the gateway to evaluate; retain server-calculated order totals.
* Remove the extra compulsory postcode/country check and obsolete local anti-bot/velocity/decline-policy code.
* Stop automatically restarting 3DS or rejecting an unfinished challenge on a local timer.
* Treat documented gateway rejection/configuration/input errors as failures rather than unknown outcomes.
* Retain session validation, explicit authentication failures, duplicate-charge prevention and signed webhook reconciliation.
* Release candidate: synthetic integration/browser tests do not establish acceptance on an affected live store.

= 1.1.0 =
* Add Checkout Block card support and HPOS compatibility declarations.
* Match signed negative refund amounts while retaining trace, amount and currency checks.
* Preserve strict 3DS evidence, bounded checkout recovery and duplicate-payment safeguards.
* Correct the admin refund-button instructions and unrecorded wallet label.
* Include installation requirements and the manual payment-review procedure.

= 1.1.0-rc42 =
* Match NMI negative refund webhook amounts to positive WooCommerce refund requests without relaxing capture, currency or transaction checks.

= 1.1.0-rc41 =
* Add Checkout Block card integration using the shared tokenization/3DS engine.
* Cancel delayed 3DS setup when checkout changes or unmounts; bind result handlers on SDK startup retry.
* Wait for delayed NMI tokenization without showing a premature card error.
* Declare HPOS and Checkout Block compatibility and plugin requirements.
* Correct order lookup compatibility and document payment review operations.
* Package runtime files without development dependencies or internal notes.
