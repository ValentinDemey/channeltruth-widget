=== ChannelTruth ===
Contributors: channeltruth
Tags: woocommerce, survey, attribution, marketing, analytics
Requires at least: 6.2
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Requires Plugins: woocommerce
WC requires at least: 8.0
WC tested up to: 10.9

Attribution Survey (for WooCommerce) — ask customers "How did you hear about us?" on the order confirmation page, and see responses and revenue by channel in wp-admin.

== Description ==

ChannelTruth adds a single, lightweight post-purchase survey to your WooCommerce order confirmation ("thank you") page. Customers pick how they heard about your store (Google, Facebook/Instagram, TikTok, a friend, a podcast, or their own answer), and you get a clear Channel vs. revenue breakdown in your dashboard — the kind of "zero-party data" attribution that survives ad blockers, iOS tracking prevention, and cookie consent banners.

**How it works**

1. Activate the plugin. It registers your site with the ChannelTruth API automatically — no account setup required.
2. Customize the question and answer options on the Settings tab (or leave the sensible defaults).
3. Customers answer the one-question survey right after checkout.
4. You see responses-by-channel and revenue-by-channel on the Dashboard tab, right inside wp-admin.

**Design principles**

* **Thin shell.** This plugin stores no survey responses in your WordPress database. Every response is sent, HMAC-signed, straight to the ChannelTruth API, which is where all reporting happens. See "External services" below for exactly what is sent and why.
* **Never breaks checkout.** The survey widget is vanilla JavaScript with no dependencies, loaded with `defer`, wrapped in its own error handling, and fails silently (it simply doesn't appear) if anything goes wrong — including if the external API is unreachable.
* **Privacy-conscious by default.** The customer's email address never leaves your site. Only a one-way HMAC-SHA256 hash of it is sent, used solely to tell "first-time" and "returning" customers apart in reports.
* **HPOS-compatible.** Orders are only ever read through `wc_get_order()` / `wc_get_orders()`, so this plugin works the same whether you use legacy post-based orders or High-Performance Order Storage.

**Manual placement**

If your theme, page builder, or checkout funnel doesn't use the standard WooCommerce order-received page, use the `[aswc_survey]` shortcode instead — place it anywhere on your custom thank-you page and it will pick up the current order automatically. You can also pass an explicit order: `[aswc_survey order_id="123"]`. Switch "Position" to "Manual" on the Settings tab so the survey doesn't also render automatically.

== External services ==

This plugin connects to the **ChannelTruth API**, an external service operated separately from WordPress.org, in order to store survey responses and calculate the channel/revenue reports shown on the Dashboard tab. This is core to how the plugin works and cannot be disabled short of deactivating the plugin.

The API base URL is `https://api.example.com` by default (configurable by a site administrator via the `ASWC_API_BASE_URL` constant in `wp-config.php`, for merchants who run their own instance).

**What is sent, and when:**

* **On activation (and automatically retried if it fails):** your site's home URL and the WordPress admin email address, to register the site and obtain API credentials. Sent to `POST /v1/sites/register`.
* **When a customer submits the survey (sent directly from the customer's browser to the API, not through your server):** the selected channel, the optional free-text "Other" answer (capped at 300 characters), the order ID, order total, currency, item count, whether the customer is returning, a one-way HMAC-SHA256 hash of the customer's email address (never the address itself), and a timestamp — all signed with a secret unique to your site so the API can verify it wasn't tampered with. Sent to `POST /v1/responses`.
* **Once a day (WP-Cron):** the previous day's order count and total revenue for your store, used to calculate your survey response rate. Sent to `POST /v1/rollups`.
* **When you view the Dashboard tab:** your site's API key is used, server-side, to request summary and per-channel statistics for the selected period. Your browser never sees this API key. Requests to `GET /v1/stats/summary` and `GET /v1/stats/channels`.
* **When you click "Download CSV" or "Delete all my data" on the Settings tab:** an authenticated, server-side request to export (`GET /v1/export.csv`) or permanently delete (`DELETE /v1/sites/{site_id}/data`) your site's survey data.

No customer name, email address, or physical address is ever transmitted in clear text. Uninstalling the plugin removes its local WordPress settings but does **not** delete data already stored by the API — use "Delete all my data" on the Settings tab first if you want that data removed.

ChannelTruth's Privacy Policy: https://example.com/privacy [placeholder — update before distributing this plugin]
ChannelTruth's Terms of Service: https://example.com/terms [placeholder — update before distributing this plugin]

== Installation ==

1. Make sure WooCommerce is installed and active.
2. Upload the `attribution-survey-for-wc` folder to `/wp-content/plugins/`, or install it through the WordPress admin Plugins screen.
3. Activate the plugin. It will attempt to connect to the ChannelTruth API automatically.
4. Go to **WooCommerce → ChannelTruth → Settings** to customize the question and answer options.
5. Place a test order to see the survey on the order confirmation page.

== Frequently Asked Questions ==

= Does this store survey responses in my WordPress database? =

No. Only connection settings (site ID, API key, HMAC secret) and your survey configuration (question text, options) are stored locally. Every survey response goes straight to the external ChannelTruth API — see "External services" above.

= What happens if the API is down? =

The survey widget simply won't appear; it never blocks or slows down the checkout/order-confirmation page. You'll also see a dismissible notice in wp-admin with a "Retry connection" button.

= Does this work with Cart & Checkout Blocks? =

Yes. The plugin hooks into `woocommerce_before_thankyou`, which fires on both the classic order-received template and the blockified Order Confirmation page, with logic to avoid rendering the survey twice on themes that fire both classic thank-you hooks.

= Can I change where the survey appears? =

Yes — on the Settings tab, set "Position" to "Manual" and place the `[aswc_survey]` shortcode wherever your theme or funnel builder needs it.

= Is this GDPR-friendly? =

The plugin never sends a customer's email address or name to the API — only a one-way HMAC hash used to distinguish new vs. returning customers. See "External services" above for the full list of what is sent.

== Screenshots ==

1. The one-question survey on the order confirmation page.
2. The Dashboard tab: responses and revenue by channel.
3. The Settings tab: question, options, and connection status.

== Changelog ==

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
Initial release.
