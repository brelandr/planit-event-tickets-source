=== PlanIt Event Tickets ===
Contributors: brelandr, landtechwebdesigns
Tags: tickets, event tickets, qr code, stripe, paypal
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html
Requires Plugins: planit-event-manager

Sell tickets for PlanIt events with Stripe, PayPal or Square. Capacity, promo codes, QR code tickets and email delivery, without WooCommerce.

== Description ==

PlanIt Event Tickets is a companion to **PlanIt Event Manager**. It adds attendee ticketing to your events without WooCommerce.

**Selling**

* Ticket types and add-ons per event, with price, capacity, min and max per order, and a sale window.
* Early-bird pricing: "until this date the price is X".
* Capacity is reserved the moment a buyer starts checkout, so you cannot oversell. Unpaid holds are released automatically (30 to 120 minutes, default 30).
* Free tickets skip payment and are issued immediately.
* Card payments through Stripe Checkout, PayPal or Square. Choose one under Events > Ticket Settings. Stripe and PayPal reuse the credentials and currency you set up in PlanIt Event Manager; Square credentials are entered under Ticket Settings.
* Promo codes: percentage or fixed amount, with a use limit, dates, a minimum, and optional limits to one event or ticket types. Add-ons are never discounted.
* Service fee and sales tax pass-through (tax added on top, or already included in your prices), shown on every receipt.
* Vendor and sponsor applications: mark a ticket type "by application", approve each request, and the applicant gets a private pay link while the space is held for them.

**Delivering**

* Each ticket has a human-friendly code and a signed QR code.
* Buyers get an email with every ticket, a link to a printable ticket page and a PDF download (optionally attached). Attendees with their own email address get a copy.
* "Email me my tickets again" for buyers who lost the email.

**Managing**

* Ticket orders list with search, status filters, bulk resend, a full order timeline and private notes.
* Webhook handling is idempotent, so Stripe retries never create duplicate tickets.
* Optional spam protection: when PlanIt Event Manager Premium has Turnstile or reCAPTCHA configured, the checkout form uses it.

**Collecting**

* Reusable question sets (13 field types, per ticket or per order, conditional questions) and versioned waivers. Every acceptance is stored with the exact text version accepted.

**At the door**

* Check-in screen with camera QR scanning, manual search by name, email or code, duplicate-scan protection, undo, and live counts. Attendee list with filters.

**Money and reporting**

* Refund a whole order, part of an order, or cancel single tickets from the order screen. Refunds are sent to Stripe with an idempotency key, so a retry can never refund twice, and seats can go back on sale.
* Refunds made in the Stripe or PayPal dashboard are picked up automatically. Disputes mark the tickets so they will not scan until the dispute is won.
* If someone pays after their hold expired and the seats are gone, they are refunded automatically and told why.
* Refund policy text per event, shown at checkout, in the receipt and in refund emails.
* Reminder emails before the event, CSV exports of orders and attendees (one column per question, waiver version and time), a printable A to Z check-in roster, and sales, capacity and check-in reports.
* WordPress privacy tools: personal data export, erase on request (amounts and payment references are kept), and optional automatic deletion of answers after the event.

**Building events**

* Event recipes: describe an event, its tickets, questions and waivers in a JSON file or pick a starter template, then apply it (safe to repeat), export it, or duplicate it for next year with the dates shifted. Also available as `wp planit-tickets recipe`.
* Optional total capacity per event, shared by all ticket types.
* Blocks: **Event Tickets** (purchase form for the current or a chosen event) and **Ticket Order** (the buyer's order page). The shortcodes still work.

Ticket sales need an active licence from landtechwebdesigns.com. If a licence lapses, existing orders and tickets keep working; only new sales and new ticket types pause.

== Installation ==

1. Install and activate **PlanIt Event Manager** first.
1. Upload this plugin to `/wp-content/plugins/` and activate it.
1. In PlanIt Event Manager settings, add your Stripe secret key (test mode first). Using Square instead? Choose Square under Events > Ticket Settings and add its access token, location ID and webhook signature key there.
1. In Stripe, add a **new** webhook endpoint pointing at the URL shown under Events > Ticket Settings, send the events listed there (including refunds and disputes), and paste its signing secret there.
1. Using PayPal instead? Choose PayPal under Events > Ticket Settings, create a **new** PayPal webhook for your app with the URL shown there (the events are listed beside it) and paste its Webhook ID. Do not reuse PlanIt's own PayPal webhook.
1. Edit an event and use Events > Ticket Types to add tickets.
1. Enter your licence key under Events > Ticket Settings.

The ticket form appears below the event content automatically. To place it yourself, turn that setting off and use `[planit_tickets event="123"]`. For a dedicated order page use `[planit_tickets_order]`.

== Frequently Asked Questions ==

= Does it need WooCommerce? =

No.

= Will it interfere with PlanIt's featured-listing payments? =

No. Ticket checkout sessions are tagged separately and use their own webhook endpoint and signing secret.

= What happens if someone pays after their hold expired? =

If tickets are still available the order is honoured. If not, the payment is refunded in full automatically, the buyer is emailed, and the site owner gets a notice.

= Is my customers' IP address stored? =

By default only a one-way hash is stored, used for rate limiting. You can change this under Ticket Settings.

== External Services ==

This plugin connects to the following services.

**Stripe (payments)** - used to take card payments for paid tickets. When a buyer continues to payment, the plugin sends Stripe the ticket names, quantities, prices, the order number and the buyer's email address, and the buyer is redirected to Stripe's hosted checkout. Stripe sends payment confirmations back to your site's webhook. Not used for free tickets. [Terms of Service](https://stripe.com/legal/ssa) | [Privacy Policy](https://stripe.com/privacy)

**Stripe refunds** - when you refund an order, or a late payment is refunded automatically, the plugin sends Stripe the payment reference, the refund amount and the order number. Stripe also tells your webhook about refunds and disputes made in its dashboard. Same Stripe terms and privacy policy as above.

**PayPal (payments, optional)** - used instead of Stripe when you choose PayPal as the payment method. When a buyer continues to payment, the plugin sends PayPal (api-m.paypal.com, or api-m.sandbox.paypal.com in test mode) the order total and currency, ticket names and quantities, the order number and your site's return links, and the buyer is redirected to PayPal to approve. When they return, the plugin asks PayPal to capture the payment. Refunds send PayPal the capture reference and refund amount. PayPal sends confirmations, refunds and disputes to your site's webhook, and your site asks PayPal to verify each webhook signature. Not used for free tickets. [Terms of Service](https://www.paypal.com/legalhub/paypal/useragreement-full) | [Privacy Policy](https://www.paypal.com/webapps/mpp/ua/privacy-full)

**Square (payments, optional)** - used instead of Stripe or PayPal when you choose Square. When a buyer continues to payment, the plugin sends Square (connect.squareup.com, or connect.squareupsandbox.com in test mode) the order total and currency, ticket names and quantities, the order number, the buyer's email address and your site's return link, and the buyer is redirected to Square's hosted checkout. When they return, the plugin asks Square for the payment. Refunds send Square the payment reference and refund amount. Square sends payments, refunds and disputes to your site's webhook, signed with your signature key. Not used for free tickets. [Terms of Service](https://squareup.com/us/en/legal/general/ua) | [Privacy Policy](https://squareup.com/us/en/legal/general/privacy)

**LandTech License Server (landtechwebdesigns.com)** - used to activate, validate and deactivate your licence. When an administrator saves a licence key, and once a day while a key is stored, the plugin sends your site URL and licence key. [Terms of Service](https://landtechwebdesigns.com/terms-and-conditions/) | [Privacy Policy](https://landtechwebdesigns.com/privacy-policy/)

**Cloudflare Turnstile / Google reCAPTCHA (optional)** - only if you enable spam protection in PlanIt Event Manager Premium. The checkout form then loads that provider's script and sends the visitor's response token to it for verification. This plugin does not configure or contact the provider itself.

No data is sent to any service when the plugin is activated.

== Third-party libraries ==

* chillerlan/php-qrcode 5.x (MIT) - https://github.com/chillerlan/php-qrcode - generates the QR codes.
* chillerlan/php-settings-container (MIT) - https://github.com/chillerlan/php-settings-container - dependency of the above.

* barcode-detector 3.2.5 (MIT) - https://github.com/Sec-ant/barcode-detector - QR scanning fallback for browsers without the native BarcodeDetector. Bundled locally in `assets/lib/barcode-detector/`, no CDN.
* zxing-wasm 3.1.8 (MIT) - https://github.com/Sec-ant/zxing-wasm - the barcode reader (`zxing_reader.wasm`) used by the above.
* zxing-cpp (Apache-2.0) - https://github.com/zxing-cpp/zxing-cpp - compiled into the wasm file.

The PHP libraries are installed with Composer (`composer install --no-dev`) from the `composer.json` and `composer.lock` files included in the plugin. PNG QR codes in emails need the PHP GD extension; the web ticket page uses SVG and does not.

== Source code ==

This plugin has no JavaScript build step: the JS in `assets/js/` and `blocks/` is hand-written and shipped as is. The only compiled files are the unmodified `barcode-detector` and `zxing-wasm` builds in `assets/lib/barcode-detector/` (see its README.txt for exact files and how to fetch them). The full source is public at https://github.com/brelandr/planit-event-tickets-source. To build the plugin from it, run `composer install --no-dev` in the plugin folder.

== Privacy ==

The plugin stores, for each order: buyer name, email and optional phone, attendee names and optional emails, and a hashed (or optionally raw) IP address. Vendor applications store the applicant's name, email, optional phone, organisation and message. Card details are entered on Stripe's, PayPal's or Square's own pages, never on your site. Answers to your questions, waiver acceptances (name, time, waiver version and a hash of its text) and check-in records are stored too. Use Tools > Export Personal Data and Erase Personal Data to handle requests: erasing removes names, emails, phone numbers, answers and waiver signatures from the orders concerned, and keeps amounts, currency and payment references for your accounts. You can also have answers and waiver identity details deleted automatically a set number of days after the event (Ticket Settings). CSV exports and the roster contain personal data, so store and delete them with care. Data is deleted on uninstall only if you enable "Delete all data on uninstall".

== Changelog ==

= 0.8.0 =
* Add: Square as a third payment method (hosted payment links, refunds, signed webhook, disputes).
* Add: Promo codes (percentage or fixed, limits, dates, minimum, event or ticket-type scope) with an atomic use counter.
* Add: Service fee and sales tax pass-through (added on top or included), on receipts, emails, exports and gateway line items.
* Add: Vendor and sponsor applications: approve, hold the space, private pay link, automatic release; privacy export and erase.
* Add: PDF tickets: download from the order page, optional attachment to the tickets email.
* Modified: Database schema version 5 (promo codes and applications tables, new order columns). Suggested refund amounts follow what was actually paid.

Earlier releases (0.7.0 added the blocks, 0.6.0 added PayPal) are in `changelog.txt` in the plugin folder.

== Upgrade Notice ==

= 0.8.0 =
Adds Square, promo codes, fee and tax pass-through, vendor applications and PDF tickets. Updates the database on first load; back up first. Nothing is removed and existing orders are unchanged.
