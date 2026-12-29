=== AlmostOut – Reorder Reminders for WooCommerce ===
Contributors: riyad204
Tags: woocommerce, reorder, reminders, repeat customers, replenishment
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Remind customers just before they run out of what they bought, with a one-tap reorder link. Win repeat orders without paying for retargeting ads.

== Description ==

Customers who buy ghee, coffee, skincare, pet food or supplements run out on a schedule. AlmostOut emails them shortly before *they* are likely to run out, with a link that puts the same products back in their cart in one tap.

It is about the customer's supply, never your stock levels.

**How it works**

1. Set "Refill days" on a product: how many days one unit usually lasts. Variations can have their own value.
2. When an order is completed, AlmostOut works out when the customer will run out and emails them a few days before.
3. Every email has a one-click unsubscribe link, and customers can tick "Do not send me refill reminders" at checkout. Customers who unsubscribe never get reminder emails.
4. The reorder link adds the products to their cart, keeps anything already there and skips anything unavailable. It never logs anyone in and shows no personal details.
5. If they buy the product again in the meantime, the reminder for that product is cancelled.

**Features**

* Refill days per product, with a per-variation override.
* Set refill days for many products at once with Bulk edit, or for one with Quick edit. The product list shows them in a column.
* Choose who gets reminders: every customer unless they unsubscribe (default), or only customers who tick a box at checkout to agree. Works with classic and block checkout.
* Reminder email sent through WooCommerce, so it uses your email design. Products due around the same time are combined into one email.
* Checks before every send: the order is still valid, the customer has not reordered, and the products are in stock.
* One-click unsubscribe in every email, including the List-Unsubscribe header.
* Optional follow-up email with a single-use coupon, only for customers who have not reordered. The coupon only works for their email address, expires, and supports a minimum spend and excluded products. You choose the word the code starts with.
* "Due for refill" page listing every customer who is almost out, including customers without an email address.
* Customer page: click a customer to see their open reminders, products bought, order history and details, and to create a personal single-use coupon that their next reminder email shows and their reorder link applies.
* Send by hand: turn off automatic emails and use "Send email now" on the Due for refill page, one customer at a time. The same checks apply, and an email is never sent twice.
* "Message on WhatsApp" button: opens WhatsApp with a prefilled message for one customer at a time. You send it yourself. Hidden for customers who unsubscribed.
* Scan of the last 180 days of orders to find customers who are due now. They are listed, never emailed automatically.
* Record consent for one customer at a time, with the date and how they agreed.
* Dashboard with estimated net acquisition savings, based on your own acquisition cost and organic reorder rate.
* Scheduler health check: a dashboard warning when a planned email has no background job, with a button to schedule it again.
* Setup checklist and a "Send test email" button.

**Estimated net acquisition savings**

(reminder-attributed orders × (1 − organic reorder rate) × average customer acquisition cost) − redeemed coupon discounts − messaging costs.

It is an estimate, not guaranteed savings. You enter your own acquisition cost, organic reorder rate and cost per message; AlmostOut never assumes them, and shows what is missing instead of a figure. If the result is negative, it is shown as negative.

**What AlmostOut does not do**

AlmostOut makes no requests to outside services, contains no tracking, and does not send SMS or WhatsApp messages itself. There is no paid version.

== Installation ==

1. Install and activate WooCommerce (9.0 or later).
2. Install and activate AlmostOut.
3. Go to AlmostOut → Dashboard and follow the setup checklist:
	* set refill days on your products,
	* choose who gets reminders (AlmostOut → Settings),
	* turn on the "AlmostOut: refill reminder" email under WooCommerce → Settings → Emails,
	* send yourself a test email.

Your site must be able to send email. If test emails do not arrive, set up an SMTP plugin or ask your host.

== Frequently Asked Questions ==

= Who gets reminder emails? =

By default, every customer with a completed order for a product with refill days, unless they unsubscribed or ticked "Do not send me refill reminders" at checkout.

If you choose "Only customers who tick a box at checkout" in Settings, only customers who ticked the box, or whose consent you recorded yourself, get reminders. Leaving the box unticked on a later order does not remove consent given earlier.

Some countries, for example in the EU and the UK, require customers to agree before you email them, with limited exceptions for existing customers. Choose the setting that fits the law where you and your customers are.

= What happens when a customer unsubscribes? =

They never get another reminder email and the WhatsApp button is hidden for them, in both modes. Only consent you record yourself afterwards (for example, if they ask to get reminders again) turns reminders back on.

= What happens with my old orders? =

Nothing, unless you run the scan on the Due for refill page. The scan lists customers from the last 180 days who are due for a refill. They are never emailed automatically, in either mode, even if you later record their consent.

= Do guests get reminders? =

Yes. Reminders work for guest orders and registered customers alike.

= What if a customer has no email address? =

They are listed on the Due for refill page. If they have a phone number and have not unsubscribed (or, in opt-in mode, agreed to reminders), you can message them on WhatsApp.

= How is "bought again" detected? =

A later paid order (processing or completed) from the same email address that contains the same product.

= Can I send reminders myself instead of automatically? =

Yes. Untick "Automatic emails" in AlmostOut → Settings. Nothing is then emailed automatically, and each row on the Due for refill page gets a "Send email now" button (and "Send follow-up now" when the follow-up coupon is on). You can also send to customers found by the past-order scan this way. Customers who unsubscribed can never be emailed.

= Can a reminder be sent twice? =

No. If sending is interrupted, the reminder is marked "Needs review" on the Due for refill page and is never retried automatically. You tell AlmostOut whether it arrived.

= Does it work with HPOS and the checkout block? =

Yes, both.

= What is deleted when I delete the plugin? =

Scheduled jobs are always removed. Your AlmostOut data (reminders, contacts, statistics, settings, refill days on products and AlmostOut coupons) is deleted only if you tick "Delete data on uninstall" in AlmostOut → Settings first. Orders are never changed.

== Screenshots ==

1. Dashboard: orders from reminders and the estimated net acquisition savings.
2. Due for refill: who is almost out, with a button to email or message each customer.
3. Customer page: open reminders, products bought, order history and a personal coupon.
4. The reminder email, with a personal coupon and the one-tap reorder button.
5. Product list: refill days in a column. Bulk edit sets them for many products at once.
6. Settings: the reminder schedule.

== Privacy ==

AlmostOut stores, on your own site: the customer's name, email address and phone number, when and how they agreed to or declined reminders, which products they bought and when they are expected to run out, and when reminders were sent and their links used.

Nothing is sent to any other service. AlmostOut adds an exporter and an eraser to Tools → Export Personal Data and Tools → Erase Personal Data, and suggests text for your privacy policy.

== Changelog ==

= 1.0.0 =
* First release.
