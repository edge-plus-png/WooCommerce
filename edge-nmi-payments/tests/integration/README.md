# Release QA integration fixtures

These fixtures are development files and are excluded from the release ZIP.
They never use real gateway credentials. Never run them against a merchant store.
`payment-lifecycle.php` refuses to run unless WP-CLI is active and the isolated
installation's home URL contains `127.0.0.1:8899`. Its HTTP interceptor refuses
unexpected requests and checks that every expected response is consumed once.

## Verified installations

RC4 qualification on 2026-11-11 uses native MariaDB 10.11.19 and the installable
RC4 ZIP. Three WordPress/WooCommerce pairs (6.8.3/10.0.4, 7.1/11.0.1 and
7.1.3/11.2.1) each pass on PHP 8.2.34, 8.3.35, 8.4.26 and 8.5.8, in legacy
and HPOS storage: 24 combinations, 4,188 native assertions. Each runs 84 payment
lifecycle checks, 70 checkout retry/follow-up ownership checks and 22 legacy / 19
HPOS diagnostic checks. The merchant PHP patch is 8.3.36; local is 8.3.35.

`checkout-retries.php` includes `checkout-ownership.php` and verifies native
WooCommerce order reuse after ambiguous responses, no additional financial
request, authoritative signed results surviving lost HTTP responses, supported
event types and core-owned fulfilment status. `concurrent-checkout.php` uses two
workers plus real local HTTP: both storage modes prove stale contenders reload
paid state, and callbacks return 503 while a financial operation owns the order,
then reconcile once after release. The concurrency cases enable order caching.

RC4 also rechecks both original £22.50 race cases, real HTTP signature and beacon
boundaries, full classic and Blocks checkout against native WooCommerce (desktop,
mobile, decline/new attempt, unknown/retry blocked and localized totals), cold
Gateway/Kount startup and actual SDK terminal-event handling. Changing a coupon
during issuer verification discards the old run; a late completion cannot submit
it, and a fresh customer attempt uses the new amount. All provider responses are
simulated, external HTTP/email is blocked, and this does not establish current
NMI issuer, wallet-device or target-store acceptance. RC4 orchestrators, fixture
sources and exact results are in workspace `output/release-1.1.1-rc4/`.

RC3 qualification on 2026-11-11 uses native MariaDB 10.11.19 and the installable
RC3 ZIP. WordPress 7.1 + WooCommerce 11.0.1 (the merchant's version pair) passed
on PHP 8.2.34, 8.3.35, 8.4.26 and 8.5.8, in both legacy and HPOS storage.
Additional endpoint checks use WordPress 6.8.3 + WooCommerce 10.0.4 on PHP 8.2.34,
and WordPress 7.1.3 + WooCommerce 11.2.1 on PHP 8.5.8, both storage modes.
Each combination runs 84 payment-lifecycle assertions and 22 legacy / 19 HPOS
diagnostic-order assertions. The live server's PHP is 8.3.36; the local 8.3
runtime is 8.3.35.

Two deterministic concurrent-checkout regressions reproduce the old £22.50 to
£0.00 overwrite with RC2 and preserve £22.50 with RC3. They exercise lookup and
metadata-only persistence independently. Local HTTP tests add 19 diagnostic
beacon and 16 signed-webhook assertions per storage mode. These tests use
synthetic orders, keys and gateway responses; external HTTP and email are
blocked. They do not establish real NMI, wallet-device, or live-site acceptance.

RC2 qualification on 2026-11-05 uses an isolated native MariaDB 10.11.19
installation: WordPress 6.8.3, WooCommerce 10.0.4, PHP 8.2.34/8.3.35/8.4.26/8.5.8,
both legacy and HPOS storage. Each combination runs 84 lifecycle assertions,
including code 301/HTTP 429, unique financial-attempt references, exact failure
reconciliation and a failure webhook arriving before an ambiguous HTTP result.
All gateway responses and keys are synthetic. This does not establish live NMI,
wallet-device, or newer WordPress/WooCommerce acceptance for RC2.

Earlier candidate qualification (historical):

- WordPress 6.8.3 + WooCommerce 10.0.4
- WordPress 7.1.3 + WooCommerce 11.2.1
- PHP 8.2.33, 8.3.33, 8.4.25, 8.5.10 (exact matrix runtime versions)
- Legacy order storage and HPOS, 25 assertions per combination

The original isolated installations use the official WordPress SQLite integration. The
fixture translates MySQL's unlimited LIMIT literal to SQLite's signed integer
maximum to preserve refund-query semantics on WooCommerce 10. This adaptation is
restricted to the fixture. A separate native MariaDB 10.11.19 matrix subsequently passed all 400
assertions across the same WordPress/WooCommerce endpoints, both storage modes
and native PHP 8.2.34, 8.3.35, 8.4.26 and 8.5.8. RC41 was installed from the ZIP
on fresh databases; its installed bytes and actual WooCommerce compatibility
registration were also verified. Gateway responses remain simulated. The remote NMI auth/capture used MariaDB 10.11.19.

## Running the lifecycle fixture

Prepare a local WordPress installation with home/siteurl set to
`http://127.0.0.1:8899`, WooCommerce active and this plugin active. Keep all keys
synthetic. The fixture persists local gateway settings because WooCommerce may
instantiate a separate gateway object for refunds. It suppresses email.

```sh
wp --path=/path/to/isolated/wordpress eval-file tests/integration/payment-lifecycle.php
```

A successful run ends with `Payment lifecycle fixture complete.` and 84 `PASS:`
lines. Treat a fatal error or WordPress database error as failure even if your
WebAssembly runner returns process exit code zero.

Before switching storage, sync the isolated fixture's orders:

```sh
wp --path=/path/to/isolated/wordpress wc hpos sync
wp --path=/path/to/isolated/wordpress option update woocommerce_custom_orders_table_enabled yes
```

Use `no` to repeat against legacy storage. Never change a real store's storage
setting as part of these fixtures. Official WordPress `@php-wasm/cli` can execute
WP-CLI under different PHP minors using its `PHP=8.2` (etc.) environment setting.
Run one database's fixtures sequentially.

## Diagnostic order safety and race tests

`diagnostic-order-safety.php` checks exact trace attribution, unmatched events,
explicit order IDs, metadata-only writes, unchanged financial properties and
signal retention against actual WooCommerce objects. It also tests a partially
created legacy order whose total has not yet been written. Use the isolated
installation described above:

```sh
wp --path=/path/to/isolated/wordpress eval-file tests/integration/diagnostic-order-safety.php
```

`diagnostic-race.php` needs two WP-CLI processes and a fresh private marker
directory under `/private/tmp/edge-rc4-qualification/`. Set
`EDGE_DIAGNOSTIC_RACE_DIR` to that directory, `EDGE_DIAGNOSTIC_RACE_MODE` to
`lookup` or `save`, and run `eval-file` with `EDGE_DIAGNOSTIC_RACE_ROLE=beacon`
and `EDGE_DIAGNOSTIC_RACE_ROLE=checkout` in parallel. Run only on legacy storage.
The worker pauses a stale financial write so checkout's correct total is
persisted first. A safe build never attempts that write. The qualification
orchestrator and baseline/fixed results are retained with the release evidence.

## HTTP webhook tests

`webhook-http.py` is deliberately restricted to the test installation under
`/private/tmp/edge-rc4-qualification/wordpress`, its localhost server at port 8899, and the
synthetic HMAC key `local-webhook-fixture-secret`. It checks actual request
routing, signature rejection, duplicate acknowledgment and delayed reconciliation
against persisted WooCommerce orders, exact auth/sale failure resolution, and valid
signed deliveries after the invalid-signature quota is exhausted. It does not
call NMI or a merchant endpoint.

`beacon-http.py` uses the same isolated installation and tests the actual
diagnostic HTTP handler: nonce rejection, exact trace matching, unmatched
callbacks, conflicting order IDs, other gateways and unchanged financial data.
Run the lifecycle fixture first to establish synthetic settings, then each
Python HTTP fixture with the local PHP server running on port 8899.

## Browser checks

Serve the source directory on localhost and open `tests/browser/blocks-engine.php`.
It substitutes only the NMI SDK with a controllable simulator and runs the actual
checkout engine. It rejects non-local requests. The page lists each assertion.

The full Checkout Block to Store API test additionally used a real isolated
WooCommerce Checkout Block, with a local-only must-use fixture substituting the
NMI SDK and intercepting gateway HTTP. Order #38 reached order-received with a
persisted paid HPOS order. This full-flow test is simulated gateway evidence;
actual NMI-backed Blocks acceptance is still required.

## Evidence

RC3 results, orchestrators, package hashes and test limitations are in workspace
`output/release-1.1.1-rc3/`. The original order investigation is separately recorded
in `output/order-42160-investigation-2026-11-11/`; no historical merchant order is
changed by these fixtures or the release package.

RC2 evidence is in workspace `output/release-1.1.1-rc2/`. The earlier workspace
`output/release-rc41/verification.md` distinguishes actual NMI test
approvals from controlled fixtures, records release gates and links all matrix logs.

RC5 capture and lock regressions
-------------------------------
`capture-and-locks.php` runs through real WooCommerce authorization, editing an
On-hold order, capture/refund, lost response and signed callback reconciliation.
Run only on the isolated localhost fixture with external HTTP/email blocked.
`lock-worker.php` is driven by `output/release-1.1.1-rc5/qualify-concurrency.py`
in the workspace. It coordinates independent WordPress processes at SQL and
HTTP boundaries to check insertion, expired-owner replacement, old release, and
capture contention with checkout/refund/void/webhook. No real NMI payment is sent.
The in-memory PHP tests are supplemental; MariaDB integration is the lock proof.

## RC6 pre-capture adjustment / refund accounting

`refund-capture-balance.php` runs against isolated localhost real WooCommerce/MariaDB with synthetic NMI responses. It covers full void, settled void-decline/refund fallback, fractional and repeated partial refunds, over-refund rejection, definite declines and lost responses, signed capture reconciliation, refreshed snapshots after staff edits, older captures without the snapshot and post-capture manual bookkeeping. The captured adjustment snapshot is stored before sending; historical captures are not backfilled from ambiguous current totals.


## RC7 recorded-refund callback regression

`refund-callbacks.php` uses real WooCommerce refund CRUD and MariaDB order locks with synthetic, intercepted NMI responses in the isolated localhost fixture. It verifies durable receipts for equal/unequal partial refunds, delayed/duplicate callbacks, correct per-refund amount/currency/trace, order isolation, diagnostic-history rollover, unrelated review/unresolved actions, and absence of receipts after declined/unknown refunds. Existing older refunds without the new receipt metadata retain conservative behavior.

`refund-callbacks-http.py` posts real HMAC-signed HTTP requests to the local receiver with the installed runtime ZIP active. It verifies signature rejection, delayed older unequal refunds, exact event-ID deduplication, malformed context, and preservation of unresolved newer actions and existing review flags. It creates no real provider requests. Both fixtures enforce localhost isolation; they must never be run against a merchant site.
