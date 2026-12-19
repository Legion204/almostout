=== AlmostOut – Reorder Reminders for WooCommerce ===
Contributors: almostout
Tags: woocommerce, reorder, reminders, repeat customers, replenishment
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Remind customers just before they run out of what they bought, with a one-tap reorder link. Win repeat orders without paying for retargeting ads.

== Description ==

Customers who buy ghee, coffee, skincare, pet food or supplements run out on a schedule. AlmostOut emails them shortly before *they* are likely to run out, with a link that puts the same products back in their cart in one tap.

It is about the customer's supply, never your stock levels.

**How it works**

1. Set "Refill days" on a product: how many days one unit usually lasts. Variations can have their own value.
2. At checkout, customers tick a box to agree to refill reminders (classic and block checkout).
3. When the order is completed, AlmostOut works out when they will run out and emails them a few days before.
4. The reorder link adds the products to their cart, keeps anything already there and skips anything unavailable. It never logs anyone in and shows no personal details.
5. If they buy the product again in the meantime, the reminder for that product is cancelled.

**Features**

* Refill days per product, with a per-variation override.
* Consent checkbox for classic and block checkout. Customers who do not tick it are never emailed.
* Reminder email sent through WooCommerce, so it uses your email design. Products due around the same time are combined into one email.
* Checks before every send: the order is still valid, the customer has not reordered, and the products are in stock.
* One-click unsubscribe in every email, including the List-Unsubscribe header.
* Optional follow-up email with a single-use coupon, only for customers who have not reordered. The coupon only works for their email address, expires, and supports a minimum spend and excluded products.
* "Due for refill" page listing every customer who is almost out, including customers without an email address.
* "Message on WhatsApp" button: opens WhatsApp with a prefilled message for one customer at a time, for customers who agreed. You send it yourself.
* Scan of the last 180 days of orders to find customers who are due now. They are listed, never emailed automatically.
* Record consent for one customer at a time, with the date and how they agreed.
* Dashboard with estimated ad savings, based on your own ad cost per order.
* Setup checklist and a "Send test email" button.

**Estimated ad savings**

(orders via reminders × (1 − share who would have reordered anyway) × your ad cost per order) − AlmostOut discounts − message costs.

It is always labelled as an estimate. You enter your own ad cost; AlmostOut never assumes one. If the result is negative, it is shown as negative.

**What AlmostOut does not do**

AlmostOut makes no requests to outside services, contains no tracking, and does not send SMS or WhatsApp messages itself. There is no paid version.

== Installation ==

1. Install and activate WooCommerce (9.0 or later).
2. Install and activate AlmostOut.
3. Go to AlmostOut → Dashboard and follow the setup checklist:
	* set refill days on your products,
	* check that the checkout box is on (AlmostOut → Settings),
	* turn on the "AlmostOut: refill reminder" email under WooCommerce → Settings → Emails,
	* send yourself a test email.

Your site must be able to send email. If test emails do not arrive, set up an SMTP plugin or ask your host.

== Frequently Asked Questions ==

= Who gets reminder emails? =

Only customers who ticked the box at checkout, or whose consent you recorded yourself, and who have not unsubscribed. Leaving the box unticked on a later order does not remove consent given earlier.

= What happens with my old orders? =

Nothing, unless you run the scan on the Due for refill page. The scan lists customers from the last 180 days who are due for a refill. They are never emailed automatically, even if you later record their consent.

= Do guests get reminders? =

Yes. Reminders work for guest orders and registered customers alike.

= What if a customer has no email address? =

They are listed on the Due for refill page. If they agreed to reminders and have a phone number, you can message them on WhatsApp.

= How is "bought again" detected? =

A later paid order (processing or completed) from the same email address that contains the same product.

= Can a reminder be sent twice? =

No. If sending is interrupted, the reminder is marked "Needs review" on the Due for refill page and is never retried automatically. You tell AlmostOut whether it arrived.

= Does it work with HPOS and the checkout block? =

Yes, both.

= What is deleted when I delete the plugin? =

Scheduled jobs are always removed. Your AlmostOut data (reminders, contacts, statistics, settings, refill days on products and AlmostOut coupons) is deleted only if you tick "Uninstall" in AlmostOut → Settings first. Orders are never changed.

== Privacy ==

AlmostOut stores, on your own site: the customer's name, email address and phone number, when and how they agreed to reminders, which products they bought and when they are expected to run out, and when reminders were sent and their links used.

Nothing is sent to any other service. AlmostOut adds an exporter and an eraser to Tools → Export Personal Data and Tools → Erase Personal Data, and suggests text for your privacy policy.

== Changelog ==

= 0.1.0 =
* First release.
