=== ProtocolCart AI Shopping ===
Contributors: protocolcart
Tags: woocommerce, ai shopping, ucp, google merchant center, checkout security
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Track AI shopping visits & referral revenue, publish UCP & ACP feeds, fix GMC Price-Mismatch JSON-LD, and shield WooCommerce checkout from card-testing bots.

== Description ==

Google Analytics 4 and browser ad pixels rely on client-side JavaScript tags. When AI shopping assistants such as ChatGPT, Google Gemini, Google AI Mode, Claude, Perplexity, and Microsoft Copilot browse a WooCommerce store, verify pricing, or hand off a cart, they read structured JSON and HTML endpoints directly on the server without executing browser scripts.

**ProtocolCart AI Shopping (`v1.9.0`)** gives WooCommerce store owners server-side AI visit & revenue visibility, UCP/ACP discovery feeds, Google Merchant Center structured-data compliance, and headless checkout card-testing protection right out of the box—with no external account required:

* **Local AI Shopper Visits & AI Referral Order Attribution:** Counts and logs server-side crawls from ChatGPT (`ChatGPT-User`, `OAI-SearchBot`), Google AI (`Google-Extended`, Gemini), Claude, Perplexity, and Copilot, plus tracks paid WooCommerce orders referred by AI assistants (`?utm_source=chatgpt.com`, `perplexity.ai`, `gemini.google.com`, `claude.ai`, `copilot.microsoft.com`).
* **SKU Cost of Goods (`COGS`) & POAS Net-Profit Tracking:** Adds a private Cost of Goods field in WooCommerce Product Pricing (and reads WooCommerce 9.x `_cogs_total_value`, SkyVerge, and WPFactory COGS meta) to compute net order profit after COGS and payment gateway fees, plus outputs deterministic `pc_order_{id}` `dataLayer` event IDs on the order-received screen for browser/server CAPI deduplication.
* **Automatic Google UCP (`/.well-known/ucp`) & ACP (`/.well-known/acp.json`) Feeds:** Publishes a valid Universal Commerce Protocol (`2026-08-25`) JSON manifest and an ACP catalog feed enriched with GTIN, MPN, Brand, and public product variations while strictly honoring WooCommerce inventory visibility rules.
* **Variable-Product Price-Mismatch & GMC Trust Identity JSON-LD:** Overrides WooCommerce's broad `AggregateOffer` range with the exact single-variation `Offer` when `?attribute_*` or `?variation_id=*` URLs are crawled, and outputs sitewide `OnlineStore`, `PostalAddress`, `ContactPoint`, and `MerchantReturnPolicy` structured data.
* **WooCommerce Headless Store API (`/wp-json/wc/store/v1/checkout`) Card-Testing Shield:** Blocks headless bot scripts, missing-nonce Store API checkout POSTs, rotating-email BIN enumeration, and declined-card velocity bursts before payment processor decline fees hit—with zero CAPTCHA friction for real customers.
* **AI Crawler `robots.txt` Controls:** Ensures verified AI shopping assistants are allowed in `robots.txt`, with an optional 1-click toggle to disallow free model-training scrapers (`GPTBot`, `CCBot`, `Bytespider`).
* **WooCommerce HPOS Compatible:** Fully compatible with WooCommerce High-Performance Order Storage (`custom_order_tables`).

= Optional ProtocolCart Cloud Bridge & IndexNow (Opt-In Only) =

Out of the box, this plugin runs 100% locally on your WordPress server and makes **zero** external network requests.

Store owners who want multi-gateway pre-filled checkout staging (PayPal, Square, Authorize.net, WooPayments, Braintree, Apple Pay, and Stripe), 20,000+ SKU background cloud sync, 4-channel hosted AI feeds, Server-Side Meta CAPI & GA4 Measurement Protocol relay, or automatic IndexNow price/stock notifications can optionally enable them under **WooCommerce > ProtocolCart AI**.

== External services ==

This plugin does **not** connect to any external service by default. All external requests are strictly opt-in:

1. **ProtocolCart Cloud Bridge (`https://protocolcart.com`) — Opt-In Only:**
   * Enabled only when an administrator explicitly checks **Enable opt-in cloud telemetry, 4-channel feed hosting, and multi-gateway cart bridge** and enters a Store ID / API Key under **WooCommerce > ProtocolCart AI**.
   * Connects to `https://protocolcart.com/api/bridge/{store_id}/.well-known/ucp` and `/acp/feed` (cached locally for 5 minutes), `/api/v1/events` (AI crawler & AI-referred order conversion telemetry), and `/api/stores/{store_id}/card-shield` (non-PII hashed attack block counts). No customer passwords or raw payment card numbers are ever transmitted.
   * Service provider: ProtocolCart ([Terms of Service](https://protocolcart.com/terms) | [Privacy Policy](https://protocolcart.com/privacy)).

2. **IndexNow Search Notification (`https://api.indexnow.org/indexnow`) — Opt-In Only:**
   * Enabled only when an administrator explicitly checks **Notify api.indexnow.org when public product prices or stock change** under **WooCommerce > ProtocolCart AI**.
   * Sends the store's public product URL and auto-generated verification key URL to `https://api.indexnow.org/indexnow` (debounced to at most once every 5 minutes per product) so participating search engines refresh updated pricing and availability faster.
   * Service provider: IndexNow ([Terms & Documentation](https://www.indexnow.org/documentation) | [FAQ & Privacy](https://www.indexnow.org/faq)).

== Installation ==

1. Install **ProtocolCart AI Shopping** directly via **Plugins > Add New** in WordPress, or upload `protocolcart-ai-shopping.zip` via **Plugins > Add New > Upload Plugin**.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Visit **WooCommerce > ProtocolCart AI** to review AI assistant visits, configure Merchant Trust JSON-LD & Card-Testing Shield thresholds, and verify your live `/.well-known/ucp` and `/.well-known/acp.json` endpoints.

== Frequently Asked Questions ==

= Do I need a paid account to use this plugin? =

No. Local AI assistant visit & AI-referred revenue tracking, SKU COGS net-profit math, `/.well-known/ucp` (`2026-08-25`) discovery, `/.well-known/acp.json` catalog feeds, variable-product Price-Mismatch JSON-LD, `OnlineStore` Trust JSON-LD, and the WooCommerce Store API Card-Testing Shield all run 100% locally for free with no account required.

= Does this work with PayPal, Square, Authorize.net, and WooPayments? =

Yes. Your store's existing WooCommerce checkout and payment gateways remain unchanged, and the Card-Testing Shield protects checkout submissions before gateway authorization fees are incurred.

= Does this slow down regular human visitors? =

No. The plugin adds zero external frontend JavaScript files or stylesheets to your storefront.

== Screenshots ==

1. POAS Net-Margin Feed Tiers, SKU COGS Profit Calculator & Server-Side CAPI / GA4 Attribution Overview.
2. 40-Point Google Merchant Center Misrepresentation & OnlineStore Trust JSON-LD Shield.
3. WooCommerce Store Readiness, Price-Mismatch Resolver & Headless Checkout Card-Testing Diagnostic Tools.

== Changelog ==

= 1.9.0 =
* Added local WooCommerce Headless Store API (`/wp-json/wc/store/v1/checkout`) and Classic Checkout Card-Testing Attack Shield (blocks headless script User-Agents, missing-nonce Store API POSTs, rotating-email BIN enumeration, and declined-card bursts with zero CAPTCHA friction).
* Added sitewide `OnlineStore`, `PostalAddress`, `ContactPoint`, and `MerchantReturnPolicy` Trust JSON-LD for Google Merchant Center parity.
* Added variable-product `?attribute_*` and `?variation_id=*` single-SKU `Offer` JSON-LD resolver (`woocommerce_structured_data_product`) plus GTIN, MPN, Brand, and variation catalog enrichment.
* Added private SKU Cost of Goods Sold (`_pcart_dir_cogs` + WC 9.x `_cogs_total_value` compatibility), local AI-referred paid order & net-profit tracking, and deterministic `pc_order_{id}` `dataLayer` CAPI deduplication on `woocommerce_thankyou`.
* Added optional `robots.txt` toggle to disallow free model-training crawlers (`GPTBot`, `CCBot`, `Bytespider`) and optional opt-in IndexNow price/stock push.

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
