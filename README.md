# edge+ NMI Payments for WooCommerce

## Install RC9

Download **[edge-nmi-payments-1.1.1-rc9.zip](https://github.com/edge-plus-png/WooCommerce/releases/download/v1.1.1-rc9/edge-nmi-payments-1.1.1-rc9.zip)** from the [RC9 release](https://github.com/edge-plus-png/WooCommerce/releases/tag/v1.1.1-rc9).

In WordPress, open **Plugins → Add New → Upload Plugin**, select the ZIP, and choose **Replace current with uploaded** when updating an existing installation. Use the named installable ZIP rather than GitHub's automatically generated source archives.

RC9 restores the previous 3D Secure request behaviour. The configured Processor ID remains on server-side payment, capture, void and refund requests; it is no longer injected into the browser's 3DS request. Keep the merchant's intended financial Processor ID configured and leave 3DS enabled.

This is a release candidate. Test the merchant's checkout after updating. Test-store acceptance does not establish production acquirer routing or live settlement.

## Requirements and source

WordPress 6.8+, WooCommerce 10.0+, PHP 8.2+ and HTTPS. NMI merchant credentials are configured in WooCommerce; no merchant credentials are included here.

The `edge-nmi-payments/` directory contains the verified RC9 source and compiled runtime. See [source build instructions](edge-nmi-payments/README.source.txt), [plugin documentation](edge-nmi-payments/readme.txt), and [licence](edge-nmi-payments/LICENSE).
