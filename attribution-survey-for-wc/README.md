# Attribution Survey for WooCommerce — developer README

This is the WordPress/WooCommerce plugin half of the Attribution Survey product. It is a **thin PHP shell**: it renders a one-question survey on the WooCommerce order confirmation page, signs the order data with HMAC, and posts everything to an external FastAPI backend (built separately, same repo family as `channeltruth-api`). No survey response is ever stored in WordPress.

If you're coming from Python, read the "For a Python developer" section below before diving into the code — it maps the WordPress-specific concepts (hooks, the Settings API, nonces, autoloading) onto things you already know.

## What's actually been verified

Beyond PHPCS (see below), this plugin was tested in two rounds against a real, disposable WordPress + WooCommerce stack (`wordpress:php8.1-apache` + `mysql:8.0` + `wp-cli`, via Docker Compose).

**Round 1 — against a mock API** (a ~70-line Python `http.server` standing in for `channeltruth-api`, before it existed locally): confirmed clean activation with zero PHP notices on PHP 8.1, the "not connected"/"Retry connection" flow, that the thank-you-page widget renders exactly once despite both `woocommerce_before_thankyou` and `woocommerce_thankyou` firing on the classic checkout template (confirmed via `$wp_filter` inspection), that the HMAC signature and `customer_hash` extracted from real page output matched an independent Node recomputation byte-for-byte, that the widget script carries `defer`, and that the `aswc/v1/stats/*` REST proxy correctly returns `401`/`403`/`200` depending on the nonce. It also caught that WooCommerce's "Coming Soon" store-privacy mode (unrelated to this plugin) intercepts the whole front end on a freshly-activated store — see the manual checklist below.

**Round 2 — against the real `channeltruth-api`** running locally (`uvicorn --host 0.0.0.0`, reached from the WordPress container via `host.docker.internal:8000`), including real clicks in an actual Chrome browser. This round found and fixed **three real contract/integration bugs** that no amount of reading either codebase in isolation would have caught:

1. **`order_id` type mismatch.** The plugin sent `order_id` as a JSON integer; the API's `OrderPayload` schema (and its `VARCHAR(128)` DB column) expects a string. The API rejected every submission with `400 Malformed payload`. Fixed in `Survey_Renderer::build_widget_config()` by casting to `(string) $order->get_id()`.
2. **`GET /v1/stats/channels` response shape.** The written API contract describes this endpoint as returning a bare list; the real implementation wraps it as `{"channels": [...]}`. `admin.js` assumed a bare array and would have silently shown "no data" forever. Fixed by unwrapping `data.channels`.
3. **`revenue`/`aov` are JSON strings, not numbers** (Pydantic `Decimal` fields serialize as strings). `admin.js`'s `formatMoney()` only accepted `typeof value === 'number'` and would have rendered blank cells for every real amount. Fixed to coerce with `Number(value)`.

A fourth, smaller UX bug was caught by literally clicking through the flow in Chrome: when `localStorage` says an order was already answered, the widget left an empty bordered box on the page instead of removing it (the early-return happened before the container lookup existed in scope). Fixed in `widget.js` by resolving the container first and removing it on every bail-out path, not just after a failed `fetch()`.

With those four fixes, the full path was verified working in a real browser against the real API: registering a site, placing a WooCommerce order, seeing the signed widget render, clicking an answer, watching `POST /v1/responses` return `201`, reloading and confirming the widget was gone (not just skipped) via `localStorage`, resubmitting the same signed payload and getting `409`, and the Dashboard tab's cards/table/Chart.js graphs rendering the real response (1 response, "google", $150 revenue) with zero browser console errors.

**Round 3 — the real Cart & Checkout Blocks page, and what happens by email.** `/checkout/` on this install turned out to be the blockified Checkout Blocks page (the earlier rounds had been using directly-constructed `order-received` URLs, which happen to render the same regardless of which checkout page produced them — worth knowing if you're trying to isolate which template you're actually testing). Placing a real order through it — add to cart, fill the block checkout form, pay with Cash on Delivery, submit — rendered the widget correctly on the resulting Order Confirmation page, closing the one gap called out in earlier rounds.

This round also added a mail catcher ([Mailpit](https://github.com/axllent/mailpit)) to see what WooCommerce's real "processing order" customer email contains: **no link back to the order or the survey at all**, just an order summary. So there is currently no path from that email back to the survey — consistent with "email fallback" being explicitly out of scope for this MVP (see brief §7), but worth confirming empirically rather than assuming, since a "View order" button would have been a plausible thing for WooCommerce to include by default (it doesn't, in the default customer-processing-order template).

## Quick start (wp-env)

[`@wordpress/env`](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) is the standard way to get a disposable WordPress + WooCommerce install for plugin development; it wraps Docker so you don't need to hand-configure MySQL/PHP/Apache yourself.

```bash
npm install -g @wordpress/env   # requires Docker Desktop running
```

Create a `.wp-env.json` at the plugin root (not committed, since it's dev-machine-specific) pointing at this folder and at WooCommerce:

```json
{
	"core": null,
	"plugins": [
		".",
		"https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip"
	]
}
```

Then:

```bash
wp-env start
# Site:      http://localhost:8888  (admin / password)
# Admin:     http://localhost:8888/wp-admin
```

Activate WooCommerce and this plugin from **Plugins**, run through the WooCommerce setup wizard, and place a test order to see the survey.

Because there's no real Attribution Survey API to talk to out of the box, either:

- run `channeltruth-api` locally and point this plugin at it by adding to `wp-config.php` (via `wp-env`'s `.wp-env.override.json` or `wp config set`):
  ```php
  define( 'ASWC_API_BASE_URL', 'http://host.docker.internal:8000' );
  ```
- or just observe the "not connected" admin notice and the "Retry connection" flow — the plugin is designed to degrade gracefully when the API is unreachable, which is worth testing on its own.

**A plain Docker Compose stack is also available** as an alternative to `wp-env` (used to produce everything in "What's actually been verified" above) — see `../.integration/docker-compose.yml` (one level up from this plugin, sibling to `channeltruth-api`). It wires `wordpress:php8.1-apache` + `mysql:8.0` + a `wp-cli` container together, bind-mounts this plugin directory so edits apply immediately, and points `ASWC_API_BASE_URL` at `http://host.docker.internal:8000` so it talks to a locally-running `channeltruth-api` (start that with `uvicorn app.main:app --reload --host 0.0.0.0 --port 8000` — it must bind `0.0.0.0`, not the default `127.0.0.1`, or the container can't reach it). `docker compose up -d` from that directory; site at `http://localhost:8898`, `admin` / `adminpass`.

Two gotchas that will otherwise waste your time:
- A fresh WooCommerce activation defaults to **"Coming Soon" mode**, which blanks every front-end page including the thank-you page. `wp option update woocommerce_coming_soon no` (or the Settings screen) turns it off.
- Widget/admin JS and CSS are enqueued with a static `?ver=1.0.0` query string. If you edit `assets/js/widget.js` or `assets/css/*.css` without bumping `ASWC_VERSION`, your browser will keep serving its cached copy of the old file — hard-reload (Ctrl/Cmd+Shift+R) to see changes while iterating locally.

## Running PHPCS

This machine had no local PHP/Composer install, so PHPCS was run in a disposable `php:7.4-cli` Docker container instead (Docker was available even though the PHP toolchain wasn't):

```bash
docker run --rm -v "$(pwd)":/plugin -w /plugin php:7.4-cli bash -c '
  apt-get update -qq && apt-get install -y -qq unzip git
  curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
  composer install --no-interaction --no-progress
  vendor/bin/phpcs
'
```

**Result: 0 errors, 0 warnings across all 11 scanned PHP files** (WordPress-Extra + WordPress-Docs + PHPCompatibilityWP against a PHP 7.4 target). `php -l` was also run against every `.php` file in the plugin to confirm there are no fatal syntax errors. `vendor/` is gitignored — it's a throwaway dev dependency tree, not something that ships in the plugin or gets committed.

A few real issues surfaced and were fixed as a direct result of actually running the linter (not just written to satisfy it in theory):

- A `phpcs:ignore` comment on the settings-repeater sanitization code referenced the wrong sniff name, so the real `WordPress.Security.ValidatedSanitizedInput.InputNotSanitized` error it was meant to suppress wasn't actually suppressed.
- `manage_woocommerce` isn't a capability PHPCS can see statically (WooCommerce registers it at runtime), so it's now declared via the `custom_capabilities` property on `WordPress.WP.Capabilities` in `phpcs.xml.dist` instead of accumulating warnings on every capability check.
- The two `$wpdb->query()` calls (transient-prefix cleanup in `uninstall.php` and `class-admin.php`) are direct-database-call warnings by design — there's no Transients API call that deletes by key prefix — and are now annotated with `phpcs:ignore` plus a comment explaining why.
- A couple of docblock/array alignment nits, and a doc-comment style fix on the plugin's placeholder `index.php` files (`// comment` isn't accepted as a *file* comment by `Squiz.Commenting.FileComment`, only `/** */` is).

To reproduce without Docker, once you have PHP 7.4+ and Composer locally:

```bash
composer install
vendor/bin/phpcs
# auto-fixable issues:
vendor/bin/phpcbf
```

`phpcs.xml.dist` pulls in `WordPress-Extra` + `WordPress-Docs` (full WordPress Coding Standards, not just the `WordPress-Core` subset), enforces the `attribution-survey-for-wc` text domain on every translation call, enforces the `aswc`/`ASWC` prefix on all globals, and checks PHP 7.4+ compatibility via `PHPCompatibilityWP`.

Also run the **Plugin Check** plugin (`wp plugin install plugin-check --activate` inside `wp-env`, then Tools → Plugin Check) before submitting to WordPress.org — it catches a few things PHPCS doesn't (readme.txt formatting, `Requires Plugins` header, etc.) and hasn't been run in this environment.

## Regenerating the `.pot` file

`languages/attribution-survey-for-wc.pot` in this repo was **hand-extracted by grepping for `__()`/`esc_html__()`/etc. calls**, because `wp-cli` wasn't available in the sandbox this was built in. Treat it as a reasonable starting point, not authoritative — regenerate it properly before release:

```bash
wp i18n make-pot . languages/attribution-survey-for-wc.pot --domain=attribution-survey-for-wc
```

## Architecture, for a Python developer

- **No framework, no dependency injection container.** WordPress plugins are a pile of global functions and hooks (`add_action`/`add_filter`), similar in spirit to Flask's `@app.route` or a pub/sub bus more than to Django. `includes/class-plugin.php` is the composition root: it's the one place that instantiates every other class and wires their methods onto hooks. Nothing else in the plugin does `new Plugin()`.
- **Namespacing + autoloading.** Everything lives under the `ASWC\` namespace (`attribution-survey-for-wc.php`). Instead of Composer's PSR-4 autoloader, there's a ~15-line `spl_autoload_register()` callback that maps `ASWC\Foo_Bar` → `includes/class-foo-bar.php`, matching the WordPress file-naming convention (`class-foo-bar.php`, not `FooBar.php`). Composer is only used for **dev tooling** (PHPCS), not runtime autoloading — that's deliberate, to avoid requiring `composer install` on a merchant's production site just to activate the plugin.
- **Hooks instead of function calls.** Where a Python app might call `renderer.render(order)` directly, WordPress/WooCommerce fires an *action* (`do_action('woocommerce_thankyou', $order_id)`) and every plugin that cares registers a callback for it (`add_action('woocommerce_thankyou', $callback)`). There's no central call site — `class-survey-renderer.php`'s `hooks()` method is where you'd look to find "what runs when the thank-you page loads."
- **No ORM, no raw SQL.** WooCommerce data (orders) is read exclusively through `wc_get_order()` / `wc_get_orders()`, which is WooCommerce's own repository-pattern-ish API. This is what makes the plugin HPOS-compatible (works the same whether orders are legacy custom-post-type rows or WooCommerce's newer dedicated order tables) — direct `$wpdb` queries against `wp_posts` would break under HPOS. `uninstall.php` is the one place that touches `$wpdb` directly, and only to clean up the plugin's own transient cache rows in the core `wp_options` table.
- **Escaping/sanitizing is manual and pervasive**, unlike a templating engine that auto-escapes. Every `echo` of dynamic data is wrapped in `esc_html()`/`esc_attr()`/`esc_url()`, and every `$_POST`/`$_GET` read is wrapped in `sanitize_text_field()`/`absint()`/`sanitize_key()` before use. This is WordPress.org's #1 review criterion, so it's applied even where the actual risk is low (e.g. an admin-only field).
- **Options, not a database table.** All plugin state (`aswc_site_id`, `aswc_api_key`, `aswc_hmac_secret`, `aswc_settings`, ...) lives in WordPress's built-in key-value `wp_options` table via `get_option()`/`update_option()`. No custom table is created — there's nothing here that needs one, since actual survey data lives entirely in the external API.
- **REST routes vs. admin-post actions.** `class-rest-proxy.php` registers `aswc/v1/stats/summary` and `aswc/v1/stats/channels` as proper REST API routes (`register_rest_route`) because the Dashboard tab fetches them asynchronously via JS `fetch()`, authenticated by a WordPress REST nonce (`X-WP-Nonce`). The CSV export and "delete all my data" actions, by contrast, are plain `admin-post.php?action=...` handlers — they're simple GET/link-triggered, one-shot actions (a file download, a destructive confirm-then-redirect), and forcing them through the REST API would add ceremony (JSON response wrapping, then a second step to trigger a download) for no benefit. Both patterns use the same underlying security primitives (nonce + `current_user_can( 'manage_woocommerce' )`).

## Design decisions made without asking (documented per the brief)

- **"Already answered" is not tracked server-side in WordPress.** The spec's anti-duplicate requirement (3.4) is satisfied entirely by the widget's own `localStorage` flag plus the API's `(site_id, order_id)` uniqueness constraint (409 treated as success). Storing an "answered" flag in WordPress order meta was considered but rejected: it's the one piece of response-adjacent state that would contradict the "no response data lives in WordPress" design principle, and it isn't needed for correctness since the API is the source of truth.
- **CSV export streams through `admin-post.php`, not a `aswc/v1` REST route.** The spec only mandates `aswc/v1/stats/*` as REST routes; the export is described as "a download link (proxy to the API)," which a direct authenticated admin-post handler satisfies more simply than round-tripping a binary/CSV body through `WP_REST_Response`.
- **Registration retry is rate-limited via a transient**, not attempted on literally every `admin_init`. If the external API is down, the plugin tries once, waits an hour (or until the merchant clicks "Retry connection," which bypasses the wait), and tries again — avoiding hammering a down service from every wp-admin page load across every connected store.
- **Multi-currency stores**: the daily rollup (`class-cron.php`) sums `$order->get_total()` across all of yesterday's paid orders and reports it under the store's single base currency (`get_woocommerce_currency()`). If you run a multi-currency plugin (WPML/WooCommerce Multi-Currency etc.) where orders are placed in different currencies, this will silently mix currencies in the reported total. Fine for the common single-currency store; flagged as a known gap for anyone adapting this further.
- **`is_returning_customer`** is computed via `wc_get_orders()` filtered by `customer_id` (or `billing_email` for guest checkouts) — a 2nd distinct order (by ID) makes the customer "returning." No order status is excluded, matching WooCommerce's own default order query behavior.

## Known TODOs / explicitly out of scope for this MVP

Per the brief, these are intentionally **not** implemented:

- Multi-question surveys / conditional logic.
- Email fallback if the widget can't render (e.g., heavily customized funnel builders that skip the thank-you template entirely — the `[aswc_survey]` shortcode is today's mitigation).
- Third-party integrations (Klaviyo, etc.).
- Translations beyond the `.pot` file (no bundled `.po`/`.mo` files).
- Freemius licensing SDK — the bootstrap (`attribution-survey-for-wc.php`) is intentionally minimal and doesn't hardcode any assumptions that would conflict with dropping the Freemius SDK in later.
- NPS / any second question type.

Also worth knowing:

- **Chart.js is vendored at `assets/vendor/chart.umd.js` (v4.4.4, MIT-licensed, downloaded from the official jsDelivr-mirrored npm release)** rather than hand-rolled or CDN-loaded, per the "no external CDN" WordPress.org rule. See `assets/vendor/README.txt` for upgrade instructions.
- **PHPCS has been run and passes clean** (0 errors, 0 warnings), and the plugin **has been tested end-to-end in a real Chrome browser against a real WordPress + WooCommerce install (including the real Cart & Checkout Blocks page) and the real `channeltruth-api`** — see "What's actually been verified" above. **Plugin Check (PCP) has not** been run in this environment; do that before submitting to WordPress.org.
- What's still genuinely unverified: the **classic shortcode-based** checkout (`[woocommerce_checkout]` on a non-block page/theme) specifically hasn't been exercised through a real add-to-cart-and-pay flow — only via directly-constructed `order-received` URLs, which render identically regardless of which checkout produced them, so this is a low-risk gap. Still on the manual test checklist below if you want to close it.

## Manual test checklist

Run through this in a real WordPress + WooCommerce install (e.g. via `wp-env`) before release:

0. **Before you start**: if orders/pages seem to render a blank "Great things are on the horizon" placeholder instead of real content, that's WooCommerce's own **Coming Soon** store-privacy mode (Settings → General on newer WooCommerce, or `wp option update woocommerce_coming_soon no`) intercepting the whole front end — unrelated to this plugin, but it will make every step below look broken until it's off. Ask us how we know.
1. **Install & activate**
   - [ ] Deactivate/delete any previous version, confirm a clean activation with WooCommerce active shows no PHP warnings/notices.
   - [ ] Deactivate WooCommerce, confirm the plugin shows a clean admin notice and doesn't fatal.
   - [ ] Reactivate WooCommerce; confirm the plugin resumes working without reactivating itself.
2. **Onboarding / connection**
   - [ ] With a reachable API, activating the plugin populates `aswc_site_id` / `aswc_api_key` / `aswc_hmac_secret` (check via `wp option get aswc_site_id` or a debug breakpoint — never in browser dev tools, they must not be exposed client-side).
   - [ ] Point `ASWC_API_BASE_URL` at an unreachable host, reactivate: confirm the "not connected" admin notice appears with a working "Retry connection" button, and that the site doesn't hang or fatal.
   - [ ] Fix the API URL and click "Retry connection": confirm it connects and the notice disappears.
3. **Test purchase & widget** (place these through a real add-to-cart → checkout → pay flow in the browser, not a scripted `wc_create_order()` — that's what actually exercises the checkout template's hooks; Cash on Delivery needs to be enabled as a payment gateway to check out without a real payment processor)
   - [ ] Place a test order through classic (shortcode) checkout; confirm the survey renders once on the thank-you page.
   - [ ] Place a test order through Cart & Checkout Blocks (`/checkout/` on a block theme is Checkout Blocks by default); confirm the survey renders exactly once (not zero, not twice).
   - [ ] Click a channel option; confirm a success/thank-you message appears and the option buttons disable.
   - [ ] Click "Other," type free text, submit; confirm it's accepted and truncates correctly if extremely long.
   - [ ] Confirm the widget CSS doesn't visibly clash with your active theme (spacing, contrast, overflow on mobile widths).
   - [ ] Point outgoing mail at a catcher (e.g. [Mailpit](https://github.com/axllent/mailpit): add it to `docker-compose.yml`, drop a `phpmailer_init`-based mu-plugin routing SMTP to it, since PHPMailer will otherwise reject WordPress's default `wordpress@localhost` From address too) and check the real "order received" customer email — as of WooCommerce 10.x's default template it contains no link back to the order or survey, which is consistent with "email fallback" being out of scope, but confirm this hasn't changed if you're on a different WooCommerce version or a customized email template.
4. **Duplicate handling**
   - [ ] Reload the same thank-you page after answering: the widget should not reappear (localStorage flag).
   - [ ] Clear `localStorage` and reload: the widget reappears; submitting again should be treated as success client-side even though the API returns 409.
5. **Dashboard**
   - [ ] Open **WooCommerce → Attribution Survey → Dashboard**; confirm cards, table, and both charts populate after a few test responses (allow for the API's own rollup/aggregation timing).
   - [ ] Switch the period selector (7/30/90 days) and confirm the data refetches.
   - [ ] Reload the tab twice within 5 minutes; confirm (via browser network tab or API server logs) that the second load is served from the WordPress transient cache, not a fresh API call.
6. **Settings**
   - [ ] Change the question text and save; confirm it updates on the next order's widget.
   - [ ] Add, reorder (↑/↓), and remove options in the repeater; save; confirm the order and set of buttons on the widget matches.
   - [ ] Toggle "Other" off; confirm the widget stops showing the Other button.
   - [ ] Switch "Position" to Manual; confirm the widget no longer auto-renders on the thank-you page, and that placing `[aswc_survey]` on a page renders it there instead.
   - [ ] Click "Download CSV"; confirm a CSV file downloads with the expected date range and no `customer_hash` column.
   - [ ] Click "Delete all my data," confirm the browser confirmation prompt, confirm the API purges the site's data, and that the Dashboard reflects the empty state afterward.
7. **Failure simulation**
   - [ ] Block outbound requests to the API host (firewall rule or `/etc/hosts` entry to a black hole) and place a test order: confirm checkout completes normally and the widget silently doesn't appear (no JS console errors visible to the customer, no page breakage).
   - [ ] With the API blocked, open the Dashboard tab: confirm it shows a clear "could not load stats" state rather than hanging or throwing uncaught errors.
8. **Uninstall**
   - [ ] Deactivate then delete the plugin from the Plugins screen; confirm all `aswc_*` options are gone (`wp option list | grep aswc`) and that no PHP notices appear during deletion.
   - [ ] Confirm (via the API's own admin tooling, or `channeltruth-api`'s test endpoints) that uninstalling did **not** delete the site's remote survey data — only the dedicated "Delete all my data" button should do that.
