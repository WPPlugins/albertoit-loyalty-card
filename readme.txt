=== AlbertoIT Loyalty Card ===
Contributors: albertosoliman
Tags: woocommerce, loyalty, rewards, qr code, coupons
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.3.2
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A private QR loyalty card, purchase points and single-use product rewards for signed-in WooCommerce customers in EUR shops.

== Description ==

Customers find their card, points and available reward in WooCommerce My Account. Staff with WooCommerce management access can scan the card and credit a distinct purchase made outside the online shop. QR links do not contain names, email addresses, order details or point balances. Scanning a card does not authorize changing points.

* Earn one point for each whole euro paid for products, including product VAT and excluding shipping and fees. Online points accrue after eligible checkout orders are completed, not merely placed.
* Every 100 points earns a personal €5 product discount, subject to a €20 product subtotal including product VAT before the reward, excluding shipping. No cash payout. One unused reward is offered at a time. These economics are fixed in this version.
* Partial refunds recompute points on the remaining paid product amount. Unallocated refunds conservatively reduce product value. A completed order that is fully refunded or cancelled loses its points. A staff receipt refund is recorded separately by an administrator. Reductions below a threshold block unused rewards; discounts already spent are not clawed back.
* Guest orders and marketplace imports do not accrue points automatically. The product does not supply Apple Wallet or Google Wallet passes.

== Installation ==

1. Do not run the earlier AIT Treuekarte test build alongside this package. On a private staging shop, install WooCommerce, set the shop currency to EUR, enable coupons if using rewards, and use pretty permalinks. Upload and activate the plugin ZIP.
2. Visit Alberto IT Loyalty in WordPress admin and open Settings. Features start off. Enable the card, then opt in separately to online points, staff scans and rewards. Choose a card accent color if desired.
3. Sign in with a synthetic customer. Place a synthetic order with a simulated payment method, complete it in WooCommerce and open My Account → Loyalty card. Test a fixed product amount, the €20 minimum and coupon application with your pricing plugins configured before launching.
4. Test with a second account, signed-out browser, and your actual caching layer. The plugin ships in English. After publication, available translations are delivered through WordPress language packs. Exclude all localized loyalty-card account paths and the /treue/s/ scanner path from full-page caching. Assign staff access through WooCommerce roles. Do not enter online orders as staff receipts.
5. Before publishing, verify the exact site's pricing rules, gateway completion and refunds, privacy notice and backup/rollback. This ZIP was not tested with real payments or with every theme and extension.

== Frequently Asked Questions ==

= Does it support every currency? =
No. This version is limited to EUR and uses fixed product discount parameters.

= Who can see the card or apply a reward? =
Only a signed-in customer can see their own card and apply their own reward. Authorized staff can recognize the card when scanning it. Seeing the QR link alone does not grant access to the balance or reward.

= What is stored? =
The plugin stores an opaque QR identifier linked to a WordPress account, point totals by order or staff receipt, product values, dates, an internal staff reference for scanned receipts and reward ownership/usage. It uses WordPress/WooCommerce tables plus its own ledger table. It does not include analytics, telemetry, external QR generation or Wallet connections. On deactivation the records are retained and issued coupons are disabled. The WordPress privacy tools include loyalty export and erasure. Erasure removes loyalty records, the former QR and loyalty coupons without modifying shop orders. An open account retains a reset timestamp so earlier orders cannot earn again; prior orders may still show discounts already applied as part of the merchant's WooCommerce order history. Store owners should choose and explain their retention practices. Multisite and network activation have not been tested. Do not use receipt references that contain names or email addresses.

== Changelog ==

= 0.3.2 =
* Keep reward codes stable across WordPress authentication key and salt changes. Reuse earlier coupons for the same customer and threshold.
* Enqueue scanner styles, sanitize reward form inputs, and use WordPress.org language packs.

= 0.3.1 =
* Add suggested privacy text, personal data export and erasure, including controls against replaying erased points.
* First standalone release candidate: independent branding, customer card and scanner, discounts, settings, English and German strings, and setup guide.

== Third-party code ==

The plugin includes the unminified MIT-licensed QR Code Generator for JavaScript v1.5.2 by Kazuhiko Arase. The MIT license is in assets/QR-LICENSE.txt. Source: https://github.com/kazuhikoarase/qrcode-generator .
