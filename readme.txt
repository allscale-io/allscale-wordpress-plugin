=== AllScale Checkout ===
Contributors: allscaleio
Tags: woocommerce, payment gateway, crypto, usdt, stablecoin
Requires at least: 6.8
Tested up to: 7.2
Stable tag: 1.0.2
Requires PHP: 8.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept crypto payments with fees as low as 0.2% (up to 1% standard) and instant USDT settlement to your wallet. Non-custodial. Requires WooCommerce.

== Description ==

AllScale Checkout is a WordPress plugin (built as a WooCommerce payment gateway) that lets your customers pay with crypto while funds settle instantly as USDT stablecoin directly to your wallet — AllScale never holds your money.

= Why use AllScale? =

* **Non-custodial.** Funds go straight to your wallet. No third party holds your money. No account freezes.
* **Low fees.** Free integration. Up to 1% standard rate, as low as 0.2% based on volume (vs. ~3% on traditional processors).
* **Instant settlement.** On-chain USDT — no waiting days for payouts.
* **Permissionless setup.** Sign up, paste your credentials, start accepting payments.

= Features =

* Native WooCommerce payment gateway.
* HMAC-SHA256 request signing and webhook verification (timing-safe).
* Test-connection button + automatic credential validation on save.
* Per-order AllScale Payment meta box: tx hash with block-explorer link, payment-method type, paid / fee / net breakdown.
* Webhook health observation: last-received timestamp, first-webhook celebration, stale-webhook warning.
* HPOS compatible. Block-based checkout compatible.
* Full i18n with text domain `allscale-checkout`.

= Requirements =

* WordPress 6.8+
* WooCommerce 10.5+
* PHP 8.2+
* An [AllScale account](https://allscale.io) with Commerce enabled

== Installation ==

1. Upload the plugin ZIP via *Plugins → Add New → Upload Plugin*.
2. Activate the plugin.
3. Go to *WooCommerce → Settings → Payments → AllScale Checkout*.
4. Paste your API key and secret from your AllScale dashboard.
5. Click **Test connection**, then **Save changes**.
6. Copy the webhook URL shown in settings and paste it into your AllScale store's webhook field.

== Screenshots ==

1. The "needs WooCommerce" notice that appears if the plugin is activated on a site that doesn't yet have WooCommerce — one click installs or activates it.
2. The gateway settings page in its healthy steady state: credentials verified, connection confirmed, webhook receiving.
3. The setup wizard's third step — copy your webhook URL into your AllScale dashboard. This is the only step AllScale's API can't automate.
4. The per-order AllScale Payment meta box: tx hash with explorer link, paid/fee/net breakdown, chain, payment method, intent ID.

== External services ==

This plugin connects to **AllScale's API at `https://openapi.allscale.io`** so your customers' payments can be created, confirmed, and settled to your wallet. Specifically:

**What is sent to AllScale, and when:**

- *On settings save and on every "Test connection" click:* the API key and a signed `GET /v1/test/ping` request — verifies the credentials are correct without sending order data.
- *When a customer clicks "Place order" with AllScale selected:* a signed `POST /v1/checkout_intents/` with the order's total amount in cents, currency (or stable-coin enum), your store's order number, an order description (the names of items in the cart, truncated), the customer's WooCommerce user ID and billing name, and the WooCommerce thank-you URL to redirect them back to after payment.
- *When the customer lands back on the thank-you page:* a signed `GET /v1/checkout_intents/{id}` to read the on-chain transaction details and reconcile the order.

**What AllScale sends back, and when:**

- *Hosted checkout URL* — the page your customer is redirected to to actually pay.
- *Webhook callbacks* — when an on-chain payment confirms, AllScale POSTs a signed message to `https://your-site.com/wc-api/allscale_checkout` containing the transaction hash, chain ID, the on-chain settled amount in USDT, and the payment method type. The plugin verifies the HMAC-SHA256 signature before applying any state change.

**Service terms and privacy:**

- AllScale's terms of service: [https://www.allscale.io/agreement](https://www.allscale.io/agreement)
- AllScale's privacy policy: [https://www.allscale.io/policy](https://www.allscale.io/policy)

Using this plugin makes your WooCommerce store an integration partner of AllScale. By installing and configuring it, you agree to AllScale's terms.

== Privacy ==

This plugin does not collect any analytics, telemetry, or user data on its own. It does not "call home" to allscale-io or any third party other than the AllScale API documented above.

**Personal data this plugin transmits to AllScale** for the purpose of processing each order:

- The customer's WooCommerce user ID (an internal numeric ID, only if they're a logged-in customer)
- The customer's billing first + last name
- The order number and total amount
- A short description of the items in the order (product names, truncated to 200 characters)

**Personal data this plugin stores locally** in the WordPress database, on each order:

- The AllScale checkout intent ID
- The on-chain transaction hash (public blockchain data)
- The settled amount, fee, and net amount in USDT
- The chain ID and payment-method type

No card numbers, no wallet seed phrases, no private keys, and no email addresses are sent or stored by this plugin.

== Frequently Asked Questions ==

= Does sandbox mode work? =

Sandbox mode has been retired. To test without real payments, create a **test store** in your AllScale dashboard and use its credentials. Both test and production stores share the same `openapi.allscale.io` base URL.

= Can the plugin configure the webhook URL automatically? =

No — AllScale does not expose webhook-management API endpoints. The merchant must paste the URL into the AllScale dashboard manually. The plugin shows when a webhook was last received so misconfigurations surface quickly.

= Are automatic refunds supported? =

No. AllScale is non-custodial; funds settle directly to your wallet. To refund a customer, send the amount back from your wallet, then update the order status in WooCommerce.

= Which currencies are supported? =

USD, AUD, CAD, CNY, EUR, GBP, HKD, JPY, SGD. You can also enable **native USDT pricing** for crypto-first stores.

== Changelog ==

= 1.0.2 =
* **Security hardening: a payment webhook is only applied to the order that owns the payment.** The order lookup now works on both High-Performance Order Storage and legacy (posts) order storage, and the matched order is verified before anything is changed.
* **Security hardening: payments are requested and verified in the order's own currency.** Paying an existing order while a currency switcher is active no longer uses the visitor's selected currency. A confirmed payment priced in a different currency is placed on hold for merchant review.
* **Security hardening: a webhook without a `status` is no longer assumed to be a confirmed payment.** AllScale sends `status` = 20 on every payment webhook; if a signed payload arrives without one, the plugin now reads the intent's status from the details endpoint (and asks AllScale to retry if that lookup fails) instead of defaulting to Confirmed.
* **Fix: payment retries no longer create concurrent payable intents.** Intent inspection and creation now run under an atomic order lock. Active intents reuse their original checkout URL and amount; only terminal no-payment intents may be superseded. Historical intent IDs remain searchable, and a second confirmed intent is flagged in order meta and notes for merchant reconciliation instead of being silently ignored.
* Payments confirmed after WooCommerce has already cancelled an order are now persisted and flagged with a merchant-facing order note. The order remains cancelled so restored stock is never fulfilled automatically.
* **Fix: an underpaid order no longer shows "Payment confirmed".** When a CONFIRMED callback arrived with `amount_cents` below the order total, the order was correctly placed on-hold but the stored AllScale status had already been written as Confirmed, so the customer's thank-you page and the admin meta box both showed a green success state. The stored status is now set to Underpaid on that path.
* **Security hardening: webhook replay and order locks are now atomic.** Database-backed owner tokens replace the transient check-then-set race. Webhook IDs are recorded durably, nonces are claimed only after signature validation, and lock/storage failures return a retryable `503` instead of processing without a lock.
* **Security hardening**: the saved API secret is no longer returned by the settings page or WooCommerce's `/wc/v2/payment_gateways` and `/wc/v3/payment_gateways` REST endpoints. It was previously exposed to users and read-only REST credentials allowed to inspect gateway settings; because the same secret signs payment webhooks, disclosure could allow forged payment confirmations.
* Submitting the API secret field empty through either the settings page or WooCommerce REST API now **keeps** the stored secret, so saving an unrelated setting cannot silently break webhook verification. Paste a new secret to replace it.
* **Security hardening: a confirmed payment must carry its intent amount.** Before completing an order, the plugin checks the intent's `amount_cents` (the amount the intent was created for; AllScale applies its own payment tolerance before reporting CONFIRMED) against the order total. Stable-coin-priced intents, whose details endpoint returns `amount_cents` = null, are checked via `amount_coins` × 100, matching AllScale's own webhook. If a CONFIRMED webhook omits the amount, the plugin reads it from the intent details endpoint (and asks AllScale to retry if that lookup fails); if no amount can be obtained at all, the order is placed on hold for merchant review instead of being marked paid on the status alone.
* The thank-you page's return-URL fallback now queries AllScale at most once every 10 seconds per order, so repeatedly loading the order-received URL no longer triggers a signed API call per page view.
* Pasted API secrets are no longer passed through `sanitize_text_field()`, which silently removed `%XX` sequences; the secret is stored exactly as entered (trimmed).
* The developer test scripts under `tests/` now refuse to run outside the CLI.
* **Raised minimum requirements: PHP 8.2, WordPress 6.8, WooCommerce 10.5.** PHP 7.4, 8.0 and 8.1 are end-of-life and have no official release fixing the critical PHP remote code execution flaws CVE-2026-109618 / CVE-2026-109619 (fixed in 8.2.35, 8.3.36, 8.4.27, 8.5.12). WooCommerce 10.5.3 is the first 10.5 release fixing the REST batch CSRF (CVE-2026-3589) and the Store API order-data exposure; WooCommerce 10.5 itself requires WordPress 6.8. Keep your server on the latest patch release of each.
* **After upgrading, rotate your AllScale API secret** and paste the new one into the settings page.

= 1.0.1 =
* Corrected brand capitalization throughout the plugin's user-facing text from "Allscale" to "AllScale" (plugin name, settings labels, descriptions, notices, and error copy). Slug, namespaces, class names, option keys, hook names, the `AllscaleAdmin` script handle, and the text domain are unchanged.
* Fixed: the settings-page `wp_kses` allowlist was stripping the `hidden` and `data-as-*` attributes from form controls, which left an empty error bar permanently visible under "Connection" and disabled the "Test connection" and webhook "Copy" buttons. Added the required attributes so these controls work as intended.
* Fixed: USDT amounts on the order "AllScale Payment" meta box and the checkout thank-you page were shown at full token precision (e.g. "9.910611000000000000"). Trailing zeros are now trimmed for display ("9.910611"); stored values are unchanged.

= 1.0.0 =
* First stable release. The plugin is now considered production-ready after the v0 hardening cycle. No breaking changes from 0.0.5 — existing settings, credentials, and order meta carry over untouched.
* Plugin name simplified to "AllScale Checkout" (dropped the redundant "for WordPress" suffix). Slug, class names, namespaces, option keys, hook names, and the text domain are unchanged.
* Compatibility verified with WordPress 7.0 and WooCommerce 10.8.
* Hardening: admin asset-enqueue now unslashes and sanitizes the `$_GET` page-detection values.
* Plugin Check pass: form-control output now routed through `wp_kses` allowlist, translator comments repositioned for i18n linting, removed the discouraged `load_plugin_textdomain` call (WordPress.org auto-loads translations) and the now-unused `Domain Path` header, and trimmed the readme short description to 150 characters.
* Review prep: moved the thank-you polling and setup-wizard inline scripts into enqueued JS files, removed the default customer-facing "Powered by" attribution from the gateway description (admins can add their own), and corrected the terms/privacy URLs.

= 0.0.5 =
* Packaging hygiene: release ZIPs now exclude dev-only content (`.wordpress-org/` marketplace assets, internal `docs/`, dev-facing `README.md`) via a `.distignore` file. v0.0.4 ZIPs accidentally bundled all of that — merchants now get only the runtime code. No code-behavior changes.

= 0.0.4 =
* WordPress.org submission prep: added `== External services ==` and `== Privacy ==` readme sections required by WordPress.org for any plugin that communicates with an external API. Added `== Screenshots ==` section referencing the four images in `.wordpress-org/`. No code-behavior changes.

= 0.0.3 =
* **Renamed**: plugin headline framing changed from "for WooCommerce" to "for WordPress". The plugin still requires WooCommerce (and still ships as a WC payment gateway under the hood) — that's now positioned as a dependency rather than the marketing headline. Class names, namespaces, option keys, hook names, and the text domain are unchanged.
* GitHub repository renamed from `allscale-checkout-woocommerce` to `allscale-wordpress-plugin`. Old URLs continue to redirect via GitHub's rename mechanism.

= 0.0.2 =
* Remove `Api_Client::get_intent_status()` — dead code, never called (the return-URL fallback uses `get_intent_details` for full fields). Restore in 5 lines if a future polling path needs it.
* Documentation accuracy: clarify in architecture.md that `Admin::render_notices` ships 4 notice types (settings save result, first webhook, sandbox migration, credentials missing) and the other 3 from the design brief live in their own surfaces (WC-required notice in `Plugin`, currency-unsupported inline on the settings page, activation/get-started via the setup wizard).

= 0.0.1 =
First pre-release of the AllScale Checkout rewrite. Deliberately labeled v0 — not yet production-stable, expect rough edges.

Major changes vs the prior 0.1.x community beta:

* Sandbox toggle removed (AllScale API consolidated to one base URL — use test-store credentials to test).
* Status enum expanded from 6 to all 12 documented AllScale states.
* Return-URL fallback now reads full intent details (the 0.1.x fallback used the wrong endpoint and never worked correctly).
* `redirect_url` moved to top level; `user_id` / `user_name` now sent.
* AllScale error codes mapped to user-facing copy.
* 0.1 USDT minimum payment enforced up-front.
* Settings save validates credentials via `/v1/test/ping` before storing them.
* New: 4-step setup wizard on first activation.
* New: Test connection button in settings (AJAX-backed).
* New: AllScale Payment meta box on each order — status pill, paid/fee/net breakdown, tx hash with block-explorer link, payment-method type, chain badge.
* New: Front-end thank-you status block (confirmed / pending with auto-refresh / failed).
* New: Webhook health observation (last-received timestamp, first-webhook celebration, stale-after-7-days warning).
* New: Native USDT pricing opt-in for crypto-first stores.
* New: Branded "needs WooCommerce" notice with one-click Install or Activate CTA.
* Fixed: Webhook handler now registered unconditionally on `init`, no longer dependent on the gateway constructor running.
* Fixed: `mb_strimwidth` for order descriptions — CJK / emoji product names no longer get sliced mid-character.
* Fixed: Order_Locker mutex around state mutations — webhook + return-URL fallback can't race.
* Fixed: Late failure-state webhooks no longer revert already-paid orders.
* Fixed: `cancelled` added to terminal-status exclusion.
* Fixed: Gateway and Blocks_Integration classes now lazy-loaded after their WooCommerce parents are confirmed available — avoids a fatal when this plugin loads before WooCommerce.
* Full i18n with text domain `allscale-checkout`.

== Upgrade Notice ==

= 1.0.2 =
Security release. Requires PHP 8.2, WordPress 6.8 and WooCommerce 10.5. Rotate your AllScale API secret after upgrading.

= 1.0.0 =
First stable release. Safe drop-in upgrade from 0.0.x — no settings or data changes required.

= 0.0.1 =
First v0 release. Sandbox mode has been retired — use test-store credentials. If you're coming from the 0.1.x community beta, the first activation will show a one-time notice if your previous environment setting was sandbox.
