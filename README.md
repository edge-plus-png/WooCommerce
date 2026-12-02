# edge+ NMI Payments for WooCommerce

## Install RC10

Download **[edge-nmi-payments-1.1.1-rc10.zip](https://github.com/edge-plus-png/WooCommerce/releases/download/v1.1.1-rc10/edge-nmi-payments-1.1.1-rc10.zip)** from the [RC10 release](https://github.com/edge-plus-png/WooCommerce/releases/tag/v1.1.1-rc10).

In WordPress, open **Plugins → Add New → Upload Plugin**, select the ZIP, and choose **Replace current with uploaded** when updating an existing installation. Use the named installable ZIP rather than GitHub's automatically generated source archives.

RC9 restores the previous 3D Secure request behaviour. The configured Processor ID remains on server-side payment, capture, void and refund requests; it is no longer injected into the browser's 3DS request. Keep the merchant's intended financial Processor ID configured and leave 3DS enabled.

This is a release candidate. Test the merchant's checkout after updating. Test-store acceptance does not establish production acquirer routing or live settlement.

## Order verification checks

RC10 adds **C** (security code), **P** (postcode), **A** (address) and **3DS** indicators to the WooCommerce order list and order details, for legacy order storage and HPOS. Original auth/sale response codes are saved per order with debug logging off. Missing, unsupported and ambiguous results stay neutral. Browser-reported 3DS evidence is labelled separately from verification returned by NMI. Payment approval is separate from these individual checks.

Older orders without saved results show **Not recorded**. There is no automatic gateway lookup or historical backfill, and captures/refunds/voids leave the original verification evidence intact. This feature does not change payment requests, routing, 3DS or approval rules. RC9 remains available in the release history.

## Apple Pay domain verification

Download the [Apple Pay verification file](.well-known/apple-developer-merchantid-domain-association) using GitHub's **Download raw file** button, or [open the raw file directly](https://raw.githubusercontent.com/edge-plus-png/WooCommerce/main/.well-known/apple-developer-merchantid-domain-association).

1. Upload the file, unchanged and with no `.txt` extension, to the website's document root under `.well-known/apple-developer-merchantid-domain-association`. This is a website file, separate from the WordPress plugin installation.
2. Confirm the exact checkout hostname serves it publicly over HTTPS. For the MowersUK test site, the URL is `https://mowersuk.purenetdesign.com/.well-known/apple-developer-merchantid-domain-association`.
3. In that merchant's **NMI Merchant Portal → Settings → Apple Pay**, add and verify the exact checkout domain in **Allowed Domains**. Register any other checkout hostname separately using the portal's instructions.

Adding the file to this repository does not upload it to the merchant's website or register its domain. Check the current verification file offered in the merchant portal when setting up Apple Pay; if NMI supplies a different file, use that file unchanged.

File provenance: retrieved on 27 November 2026 from the [edge+ NMI gateway](https://edge-plus.transactiongateway.com/.well-known/apple-developer-merchantid-domain-association), with identical bytes also served by [secure.nmi.com](https://secure.nmi.com/.well-known/apple-developer-merchantid-domain-association). The provider identifier matches the file currently hosted on shop-edge.uk. SHA-256: `6e6bea7f8889670155ec616394f08cff3c782e170f76db38c89ffdfe19107d51`.

See [NMI's Payment Component Apple Pay setup instructions](https://docs.nmi.com/docs/payment-component).

## Requirements and source

WordPress 6.8+, WooCommerce 10.0+, PHP 8.2+ and HTTPS. NMI merchant credentials are configured in WooCommerce; no merchant credentials are included here.

The `edge-nmi-payments/` directory contains the verified RC9 source and compiled runtime. See [source build instructions](edge-nmi-payments/README.source.txt), [plugin documentation](edge-nmi-payments/readme.txt), and [licence](edge-nmi-payments/LICENSE).
