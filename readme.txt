=== Ayopay Payment Gateway for WooCommerce ===
Contributors: ghasali
Tags: woocommerce, payment gateway, ayolinx, qris, virtual account, dana, alfamart
Requires at least: 6.0
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

WooCommerce payment gateway plugin powered by Ayolinx OpenAPI.

== Description ==

Ayopay Payment Gateway integrates WooCommerce with Ayolinx payment services:

* **Payment Link** (`/v1.0/payment-link/create`) - Hosted multi-channel checkout
* **QRIS** (`/v1.0/qr/qr-mpm-generate`) - BNC, NOBU, BSS with instant QR display & auto-polling
* **Virtual Account** (`/v1.0/transfer-va/create-va`) - BCA, BNI, BRI, Mandiri, CIMB Niaga, BSS
* **E-Wallet** (`/direct-debit/core/v1/debit/payment-host-to-host`) - DANA SNAP
* **Retail / Convenience Store** (`/v1.0/retail/create`) - Alfamart, Alfamidi, Pegadaian, Pos Indonesia, Dan+Dan

== Installation ==

1. Upload the `ayopay` folder to `/wp-content/plugins/`.
2. Activate the plugin in **Plugins > Installed Plugins**.
3. Go to **WooCommerce > Ayopay (Ayolinx)** to configure your Sandbox/Production credentials and RSA keys.
4. Copy the Callback URL shown on the settings page into your Ayolinx Merchant Dashboard.
5. Enable desired payment methods under **WooCommerce > Settings > Payments**.
