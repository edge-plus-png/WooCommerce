edge+ NMI Payments 1.1.1-rc9 source

Install edge-nmi-payments-v1.1.1-rc9-release-candidate.zip in WordPress. This source folder is for development.

Requirements: WordPress 6.8+, WooCommerce 10.0+, PHP 8.2+.
Build tools: Node.js 20.19+ or 22.12+; npm; Python 3.

From this folder:
  npm ci
  npm test
  npm run build
  python3 scripts/build-release.py

Native WooCommerce integration tests and webhook fixtures are in tests/integration.
The installable ZIP contains only the eight runtime files; no test or development dependencies.
Supported checkout scope and staff review procedure are in readme.txt.
