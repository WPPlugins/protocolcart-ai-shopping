=== ProtocolCart AI Shopping ===
Contributors: protocolcart
Tags: woocommerce, ai shopping, ucp, ecommerce, analytics
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.6.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Track AI assistant shopping visits Google Analytics misses, and publish UCP and ACP product feeds for WooCommerce.

== Description ==

Google Analytics 4 and browser ad pixels rely on client-side JavaScript tags. When AI shopping assistants such as ChatGPT, Google Gemini, Google AI Mode, Claude, and Perplexity browse a WooCommerce store or assemble a cart, they read structured JSON and HTML endpoints directly on the server without running browser scripts.

**ProtocolCart AI Shopping** gives WooCommerce store owners instant server-side AI visit visibility and feed readiness out of the box, with no external account required:

* **Local AI Shopper Analytics Widget:** Counts and logs real server-side visits from ChatGPT (`ChatGPT-User`, `OAI-SearchBot`), Google AI (`Google-Extended`, Gemini), Claude, Perplexity, and Copilot right inside your WordPress Admin dashboard.
* **Automatic Google UCP (`/.well-known/ucp`) Discovery Manifest:** Publishes a valid Universal Commerce Protocol (`2026-08-25`) JSON manifest directly from your WooCommerce store settings.
* **Automatic ACP (`/.well-known/acp.json`) Product Feed:** Exposes published, visible WooCommerce products with live stock status, SKU identifiers, pricing, and direct cart URLs.
* **AI Bot `robots.txt` & Schema Repair:** Ensures verified AI shopping assistants are permitted in `robots.txt` and outputs Schema.org `Product`, `OfferShippingDetails`, and `MerchantReturnPolicy` structured data.
* **WooCommerce HPOS Compatible:** Fully compatible with WooCommerce High-Performance Order Storage (`custom_order_tables`).

= Optional ProtocolCart Cloud Bridge (Opt-In Only) =

Out of the box, this plugin runs 100% locally on your WordPress server and makes zero external network requests.

Store owners who want multi-gateway pre-filled checkout staging (supporting PayPal, Square, Authorize.net, WooPayments, Braintree, Apple Pay, and Stripe), 20,000+ SKU background cloud sync, and cross-competitor readiness scorecards can optionally enable the ProtocolCart Cloud Bridge under **WooCommerce > ProtocolCart AI**.

== External services ==

This plugin does **not** connect to any external service by default.

If and only if an administrator explicitly checks **Enable opt-in cloud telemetry and multi-gateway cart bridge** and enters a Store ID / API Key under **WooCommerce > ProtocolCart AI**, the plugin connects to `https://protocolcart.com`:

* `https://protocolcart.com/api/bridge/{store_id}/.well-known/ucp` and `/acp/feed` to fetch cloud-enriched discovery manifests (with 5-minute local WordPress transient caching).
* `https://protocolcart.com/api/v1/events` to record non-blocking AI crawler User-Agent, requested path, and product SKU telemetry for your merchant dashboard. No customer passwords or raw payment card numbers are sent.
* Service provider: ProtocolCart ([Terms of Service](https://protocolcart.com/terms) | [Privacy Policy](https://protocolcart.com/privacy)).

== Installation ==

1. Upload the `protocolcart-ai-shopping` folder to `/wp-content/plugins/`, or upload `protocolcart-ai-shopping.zip` via **Plugins > Add New > Upload Plugin**.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Visit **WooCommerce > ProtocolCart AI** to view recorded AI assistant visits and verify your live `/.well-known/ucp` and `/.well-known/acp.json` endpoints.

== Frequently Asked Questions ==

= Do I need a paid account to use this plugin? =

No. Local AI assistant visit logging, `/.well-known/ucp` (`2026-08-25`) discovery, `/.well-known/acp.json` catalog feeds, `robots.txt` rules, and `MerchantReturnPolicy` JSON-LD all run 100% locally for free with no account required.

= Does this work with PayPal, Square, Authorize.net, and WooPayments? =

Yes. Your store's existing WooCommerce checkout and payment gateways remain unchanged. When connected to the optional ProtocolCart Cloud Bridge, Store Checkout stages pre-filled WooCommerce carts for any active payment gateway.

= Does this slow down regular human visitors? =

No. The plugin adds zero frontend JavaScript files or stylesheets to your storefront.

== Changelog ==

= 1.6.2 =
* Security hardening: respect WooCommerce inventory display settings (`woocommerce_manage_stock`, `woocommerce_stock_format`, low-stock display thresholds, and `woocommerce_hide_out_of_stock_items`) so exact stock quantities are never exposed on `/wp-json/protocolcart-local/v1/products` or `/.well-known/acp.json` when hidden on the storefront.

= 1.6.1 =
* Security hardening: exclude password-protected products from `/wp-json/protocolcart-local/v1/products`, `/.well-known/acp.json`, Schema.org `wp_head` output, and product SKU telemetry.
* Added clean option and transient removal on plugin uninstall.

= 1.6.0 =
* Initial public directory release synced with ProtocolCart 1.6.0 engine.
* Added local WP-Admin AI Shopper Visits dashboard widget and visit table.
* Added local UCP 2026-08-25 and ACP 2026-04-17 discovery endpoints with canonical redirect bypass.
* Declared full WooCommerce High-Performance Order Storage (HPOS) compatibility.
