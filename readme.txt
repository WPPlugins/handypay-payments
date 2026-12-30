=== HandyPay Payments ===
Contributors: kylekonstnar
Tags: payments, stripe, checkout, payment links, ecommerce
Requires at least: 6.2
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept payments anywhere on your WordPress site with HandyPay. Drop a button, share a payment link, manage everything from one dashboard.

== Description ==

**HandyPay** lets you accept card payments on your WordPress site without WooCommerce or a complicated checkout setup. Create a payment button, then drop it on a page, share it as a URL, or paste it in an email.

= Why HandyPay? =

* **One button, three ways to use it**: embed on a page, share a URL, paste raw HTML on any site.
* **Unlimited buttons**: one for every service, product, or tier. Manage them all from one screen.
* **Sharable payment links**: `/handypay/pay/your-slug` URLs you can drop in DMs, emails, social bios.
* **Reusable or one-time**: pay-me-anytime tip jar, or single-use ticket link that expires after one purchase.
* **Custom design**: colors, padding, corner radius, font (built-in Matter, Google Fonts, or upload your own).
* **Live preview**: see the button update as you configure it.
* **Built-in dashboard**: revenue stats, recent payments, status breakdown, sparkline chart.
* **Powered by HandyPay**: a complete merchant platform, including a mobile app, payouts, and dispute management.

= HandyPay Pro =

HandyPay Pro is an optional paid upgrade (US$14.99/month):

* **Reduced transaction fees** on every payment.
* **Custom payment-page branding**: your logo, colors, and a footer message, added by the separate HandyPay Pro add-on, installed from [handypay.me](https://handypay.me).

HandyPay Brand (US$5.99/month) adds your own branding and keeps the standard transaction fee.

The "Secure checkout powered by HandyPay" credit on the payment page is off by default and only appears if you turn it on under HandyPay → Settings.

= What you need =

1. A HandyPay merchant account. Sign up at [merchant.handypay.me](https://merchant.handypay.me/onboarding) (free).
2. One click to connect. HandyPay creates your API key and sets up payment confirmations for you.
3. Two minutes for setup.

= Features =

* Drop-in `[handypay_pay]` shortcode with attributes for amount, currency, description, button text, colors, font, padding, and size.
* Payment Buttons admin: create unlimited buttons, each with its own price and styling.
* Sharable payment links at clean URLs.
* Webhook reconciliation with HMAC-SHA256 signature verification.
* Built-in dashboard mirroring the HandyPay merchant portal.
* Custom font uploads (.woff2, .woff, .ttf, .otf).
* Curated Google Fonts: Inter, Roboto, Poppins, Manrope, DM Sans, Plus Jakarta, Work Sans, Space Grotesk.
* Onboarding wizard for first-time merchants.
* Test mode toggle.

== Installation ==

1. Install **HandyPay Payments** from **Plugins → Add New** (search "HandyPay"), or upload the `handypay-payments` folder to `/wp-content/plugins/`. Click **Activate**.
2. Go to **HandyPay** and click **Connect HandyPay**. Sign in at handypay.me and your store is linked in one click. We create the API key and register the webhook for you automatically. No keys to copy, no webhook to set up by hand.
3. Go to **HandyPay → Payment Buttons** and create your first button, then drop it on any page with the block, shortcode, or your page builder.

Prefer to enter credentials manually? You still can under **HandyPay → Settings**.

== External services ==

This plugin connects to the **HandyPay payments API** (`https://api.handypay.me`) to create payment sessions, render signed buttons, and reconcile payments through HandyPay's payment processor (**Stripe**). This connection is required for the plugin to accept payments.

* **When:** when a button or payment link is rendered, when a customer starts a payment, when HandyPay sends a webhook to your site, and when the store owner views the dashboard or manages payments.
* **Data sent:** payment amount and currency, button/link descriptions, the customer's email (if provided at checkout), and your HandyPay API key for authentication. Raw card details are collected by HandyPay/Stripe directly and are never sent to or stored on your site.
* **Also sent with each request:** your site address and the plugin version.
* **HandyPay:** Terms: https://handypay.me/terms · Privacy: https://handypay.me/privacy
* **Stripe (payment processor):** Terms: https://stripe.com/legal · Privacy: https://stripe.com/privacy

**Feedback form (HandyPay).** If an admin sends the Feedback form inside HandyPay's screens, the message, the email address entered in the form, your site's host name, the HandyPay screen it was sent from, the language, the window size, the browser's user agent and the plugin version go to HandyPay's support team at `https://api.handypay.me`. Nothing is sent unless the form is submitted.

**Google Fonts (`https://fonts.googleapis.com` and `https://fonts.gstatic.com`).** Only if you choose a Google font for your pay button: the visitor's browser then loads that font from Google on pages that show the button (and yours does in the Settings preview), which gives Google the visitor's IP address and browser details. The built-in Inter font and fonts you upload yourself come from your own site. Terms: https://policies.google.com/terms · Privacy: https://policies.google.com/privacy

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No. HandyPay is standalone and works on any WordPress site, including page-builder themes like Elementor, Divi, Bricks, Beaver Builder, and the default block editor.

= Where does the payment actually happen? =

On a HandyPay-hosted Stripe Checkout page. Customers leave your site, complete payment, and return to your configured success page. PCI compliance is handled by HandyPay and Stripe. Your WordPress site never touches card data.

= Can prices be tampered with? =

No. Amounts are signed server-side when the button renders, and re-verified on the way to checkout. Customers can't modify prices via DevTools.

= Which currency does the plugin use? =

Each payment button, block or shortcode can name its own currency. A button that names none charges in the default currency under **HandyPay → Settings → Checkout**, which changes only when you change it. Dashboards and charts never add unlike currencies together; detailed reports remain grouped by ISO currency code.

= How are webhooks verified? =

HandyPay signs every webhook with HMAC-SHA256. The plugin verifies in constant time using PHP's `hash_equals` before processing.

= Can I use my own fonts? =

Yes. Upload `.woff2`, `.woff`, `.ttf`, or `.otf` files via **HandyPay → Settings → Fonts**, then pick them in Settings → Button look. Each button can also override the font via the `font="..."` shortcode attribute.

= Does it work on multisite? =

Yes. Activate per-site; each site has its own API key and settings.

= What countries are supported? =

Wherever HandyPay supports onboarding merchants. See [handypay.me](https://handypay.me) for the current list.

== Screenshots ==

1. Overview: revenue, refunds, payments and average, with a chart and what to do next.
2. Payments: tabs, dates, search, details and refunds.
3. Payment buttons: every button with its price, uses and link.
4. A payment button with its live preview.
5. The payment page your customers see.
6. Settings.

== Changelog ==

= 1.3.1 =
Connecting HandyPay is easier, and the plugin only says you are ready when customers can really pay.

* Connecting no longer fails when it takes longer than 15 minutes, or when a second HandyPay page is open. New merchants can create their account on the way.
* Connect works in one press from every HandyPay screen, also for shops whose WordPress runs on another address than their pages.
* If your HandyPay account is not finished yet, the plugin says so and what to do, instead of "ready to take payments".
* New: Connect again, for when a key was deleted or belongs to the wrong account.
* The setup page tells WooCommerce shops when HandyPay is still switched off at their checkout.
* Shops without https are told that payments cannot be confirmed, and how to fix it.
* When a security plugin or firewall blocks HandyPay, you now see it on your dashboard, with the address to allow.
* Fixed: a notice about a suspended account could stay after the suspension was lifted.

= 1.3.0 =
A new look for every HandyPay screen, matched to the HandyPay merchant portal, and many of its features inside WordPress.

* New Overview: revenue, refunds, payments and average for 7, 30, 90 days or 12 months, in your site's time zone and never mixing currencies or test payments.
* New Payments screen: tabs, dates, search, a details panel, refunds with a reason, and an export of exactly what you see.
* New Customers screen: who paid, how often and how much.
* New Subscribers screen: everyone with a subscription in your HandyPay account, with cancel, resume and the customer's manage link.
* New for payment buttons: let the customer cover the HandyPay fee, let the customer choose the amount (tips and donations), a QR code to download or print, duplicate, and sharing by email and WhatsApp.
* New look for the payment page your customers see.
* Reports and Disputes are in the menu now. Reports compare with the period before and can be exported.
* Settings are sorted into tabs. New: Disconnect removes this site's connection and keys, and keeps your payments.
* Refunds and disputes made in the HandyPay portal or by the customer's bank now show here too, for payments made from this version on.
* Changed: payments with a button placed on one of your pages now count as uses, so one-time and limited buttons stop there too.
* Changed: the last day to pay is now in your site's time zone.
* Fixed: payment confirmations were not set up right away the first time a new site was connected.
* Fixed: Google fonts with two words in their name did not load on buttons.
* Fixed: buttons with long names or names in other alphabets can be saved, and what you typed is kept when something is wrong.
* All screens work with the keyboard and on phones.

= 1.2.1 =
* Fixed: the Pay button on shared payment link pages did nothing. Links now work again, also on sites with plain permalinks, and trying a link with a test card no longer uses it up.
* Fixed: a button without a currency could start charging in another currency after a sale. The default currency is now a setting that changes only when you change it, and new blocks always save their currency. If you have pages to check, HandyPay lists them for you.
* Fixed: stores that had ticked "test mode" in version 1.0 without a test API key could not take payments after updating. Test mode is switched off for them, with a notice.
* Test mode is now clearly shown on HandyPay screens, the main dashboard, and WooCommerce orders and settings, with a Go live button. It can only be turned on when a test API key is saved.
* Payment confirmations now set themselves up when you paste an API key, not only when you press Connect. The plugin checks them once a day, turns them back on if HandyPay had stopped them, and warns you if it cannot. New button: Settings → Repair connection.
* Fixed: connecting while in test mode left live payments without confirmations.
* Fixed: if connecting took too long, the new API key stayed in the browser's address bar. It is now removed and you are told which key to delete.
* Fixed: the Success page and Cancel page settings could not be chosen and were cleared when saving.
* Fixed: payments for a quantity above one were never marked as paid.
* Fixed: corner radius, padding, hover color and font set in the block editor were not saved.
* The button Name field now says that customers see it. If you typed private notes there, please rename those buttons.
* Rate limits treat one IPv6 connection as one visitor. Developers: use the `handypay_client_ip` filter on sites behind a proxy.
* Deleting this plugin no longer deletes the branding saved by HandyPay Pro.
* Corrected plan prices and listed every outside service the plugin contacts.

= 1.2.0 =
* Subscription lifecycle webhooks: the plugin now subscribes to customer.subscription.created/updated/deleted, invoice.paid, and invoice.payment_failed, so HandyPay for WooCommerce sees renewals, failed renewals, and cancellations. Existing sites re-register their endpoint on the next admin visit.
* Fixed: a customer's subscription event could be mistaken for this site's own HandyPay Pro billing and change the plan status. Plan updates now come only from pro-subscription events and the plan refresh button.
* API client: fetch, list, cancel, resume, and open the customer manage page for subscriptions; subscription checkouts accept trial days, a saved customer, and one-time sign-up items.
* Add-ons hub recognises HandyPay for WooCommerce by its real plugin folder and links to it for subscriptions.

= 1.1.0 =
* Added recurring checkout API support for HandyPay for WooCommerce subscriptions.
* Test mode is real: separate Live and Test API key slots (both encrypted), a working mode switch, and per-mode webhook secrets. Keys pasted into the wrong slot are sorted automatically by their prefix, and installs holding a test key in the single slot migrate on update.
* Merchants who have not finished HandyPay onboarding default into test mode (a mode you choose by hand always wins), with an orange notice on HandyPay screens naming the 4242 4242 4242 4242 test card.
* Test payments are tagged TEST in the Payments list and excluded from every KPI, report, chart, and CSV, so test money never mixes into real totals. Test webhook events can never change live payments.
* Payments can be dismissed and restored, with a dismissed view - handy for decluttering after testing.
* Refund honesty: the Payments screen now respects the API's refund status instead of recording success blindly; failed refunds change nothing and say so.
* New dashboard service hub: live system status, the latest HandyPay product updates, help and support entry points, and your payout bank account at a glance with a direct link to add or manage it.

= 1.0.1 =
* Added country-aware currency symbols and all currently enabled HandyPay merchant currencies to payment controls.
* Payment buttons now default to the site's primary payment currency.
* Dashboard and report charts isolate currencies instead of combining unlike amounts.
* Fixed webhook subscriptions: the plugin now registers the event names the HandyPay API actually sends, so payments, bookings, and orders confirm automatically again. Existing sites re-register themselves on the next admin visit — no action needed.
* Payment statuses now sync for expired checkouts and delayed (asynchronous) payment methods, and a checkout is only marked paid once the money has actually moved.
* New: a floating Feedback button on every HandyPay screen — report an issue or idea straight to the HandyPay team and get a case reference back.
* Plan & Billing: refresh your plan status after subscribing on the HandyPay dashboard, plus clearer past-due billing warnings.
* Security hardening from a full audit: stricter refund amount validation with duplicate-submit protection, rate limiting on public checkout endpoints, webhook amount/site verification, an HTTPS allowlist for the API base URL, safer CSV exports, and multisite-aware uninstall.
* Refreshed the HandyPay logo across the plugin to match the current brand icon.

= 1.0.0 =
* First stable release.
* Refund management from the Payments screen.
* Dispute management with evidence submission.
* Redesigned create-button form and admin tables (shadcn-style), toast and confirm dialogs, and a full-screen admin app shell.
* External-services disclosure added (HandyPay API + Stripe).

= 0.4.0 =
* Custom font uploads (.woff2/.woff/.ttf/.otf) + curated Google Fonts.
* Payment Buttons (renamed from Payment Links) with per-row Copy URL and Copy Shortcode.
* Plan & Branding admin: free vs Pro, upgrade flow, branded payment page (logo, colors, footer text, hide HP branding).
* Subscription webhook handlers update the cached plan automatically.
* Dashboard nudge for free merchants to upgrade.

= 0.3.0 =
* Payment Links (now "Payment Buttons"): create reusable / one-time / capped / expiring buttons with their own URLs.
* Public landing page at `/handypay/pay/<slug>`.
* `[handypay_pay link="slug"]` shortcode mode.
* Webhooks increment use count for one-time and capped links.

= 0.2.0 =
* Live preview on the settings page.
* Button color, hover color, padding, font size, font weight, corner radius controls.
* Size presets (Small / Medium / Large).
* Matter typeface (same as the HandyPay merchant portal).
* Built-in dashboard mirroring the HandyPay merchant portal.

= 0.1.0 =
* Initial release.

== Upgrade Notice ==

= 1.3.0 =
New look and new screens. One-time and limited buttons placed on your pages now stop when they are used up.

= 1.2.1 =
Fixes shared payment links, buttons that could change currency, and payments that were not confirmed. After updating, open HandyPay once and check the pages it lists.

= 1.0.0 =
First stable release with refunds, disputes, and a redesigned admin. Re-activate once to apply database upgrades.

= 0.4.0 =
Adds custom font uploads, the Plan & Branding screen, and renames Payment Links to Payment Buttons. Re-activate the plugin once to flush rewrite rules and create the new options.
