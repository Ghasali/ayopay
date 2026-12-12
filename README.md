# Ayopay Payment Gateway for WooCommerce

WordPress & WooCommerce payment gateway plugin powered by **Ayolinx OpenAPI**.

## Supported Payment Methods

- **Payment Link** (`/v1.0/payment-link/create`) — Hosted checkout supporting multiple channels
- **QRIS** (`/v1.0/qr/qr-mpm-generate`) — BNC, NOBU, BSS with local QR code rendering & auto-polling
- **Virtual Account** (`/v1.0/transfer-va/create-va`) — BCA, BNI, BRI, Mandiri, CIMB Niaga, BSS
- **E-Wallet** (`/direct-debit/core/v1/debit/payment-host-to-host`) — DANA SNAP
- **Convenience Store / Retail** (`/v1.0/retail/create`) — Alfamart, Alfamidi, Pegadaian, Pos Indonesia, Dan+Dan

## Features

- Separate **Sandbox** and **Production** credential settings
- RSA-SHA256 B2B Access Token signing & transient token caching
- HMAC-SHA512 API request signing
- Asynchronous webhook/callback verification (`/wp-json/ayopay/v1/notify`)
- WooCommerce HPOS (`custom_order_tables`) compatible
- Connection test tool & manual order status sync action

## Installation

1. Upload the `ayopay` directory to `/wp-content/plugins/ayopay` (or upload the packaged `.zip` via **Plugins > Add New > Upload Plugin**).
2. Activate the plugin in **WordPress Admin > Plugins**.
3. Go to **WooCommerce > Ayopay (Ayolinx)** to configure your Sandbox/Production API credentials and RSA keys.
4. Register the **Callback URL** (`https://your-domain.com/wp-json/ayopay/v1/notify`) in your Ayolinx Merchant Dashboard.
5. Enable the desired payment gateways under **WooCommerce > Settings > Payments**.

## Security Note

Never commit your `private_key.pem`, `Client Secret`, or production credentials to version control. Configure all credentials via the WordPress admin settings page.

## License

This project is licensed under the **GNU General Public License v3.0 or later (`GPL-3.0-or-later`)** — see the [LICENSE](LICENSE) file for details. Copyright (c) 2026 Ghasali.
