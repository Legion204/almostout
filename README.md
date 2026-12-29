# AlmostOut – Reorder Reminders for WooCommerce

AlmostOut emails your customers shortly before **they** run out of something they bought from you, with a link that puts the same products back in their cart in one tap. It is about the customer's supply, never your stock levels.

It suits products that get used up on a schedule: ghee, coffee, skincare, pet food, supplements.

- Version: 0.1.0 (first release, not yet published on WordPress.org)
- Requires: WordPress 6.5+, WooCommerce 9.0+, PHP 7.4+
- Works with: HPOS (custom order tables), the cart and checkout blocks, and classic checkout
- License: GPL-2.0-or-later

## Contents

- [How it works](#how-it-works)
- [Features](#features)
- [Install](#install)
- [Set up](#set-up)
- [Settings](#settings)
- [Testing on a live site](#testing-on-a-live-site)
- [Privacy](#privacy)
- [Uninstalling](#uninstalling)
- [Development](#development)
- [Project layout](#project-layout)

## How it works

1. On each product, you set **Refill days per unit**: how long one unit usually lasts. Variations can have their own value.
2. When an order is completed, AlmostOut works out when the customer will run out:
   completed date + refill days × quantity.
3. A few days before that date (3 by default), the customer gets a reminder email. Products running out within 7 days of each other go into one email.
4. The **Reorder in one tap** button adds those products to their cart. It keeps anything already in the cart, skips anything unavailable, never logs anyone in and shows no personal details.
5. If the customer buys the product again in the meantime, that reminder is cancelled.
6. Optionally, if they still have not reordered a few days after running out, a follow-up email offers a single-use coupon.

Before every send, AlmostOut checks again that the order is still valid, the customer has not reordered, they can still be emailed, and the products are in stock.

## Features

- **Who gets reminders.** Either every customer unless they unsubscribe (the default), or only customers who tick a box at checkout. Customers who unsubscribe are never emailed again.
- **Reminder and follow-up emails** sent through WooCommerce, so they use your store's email design. You can edit the wording under WooCommerce → Settings → Emails.
- **One-click unsubscribe** in every email: a confirmation page, plus the standard `List-Unsubscribe` headers when your site sends over SMTP.
- **Follow-up coupon** (off by default). It is single use, only works for the customer's email address, and expires. It supports a minimum spend and excluded products, and there is at most one per refill cycle.
- **Due for refill page.** Lists every customer who is almost out, including customers without an email address, and shows why someone is not being emailed. Filter by ready to email, follow-up due or not emailed, search by customer or product, and record consent right in the list.
- **Customer page.** Click a customer on the Due page to see their open reminders, the products they bought, their order history and contact details, and to create a personal single-use coupon. The coupon is attached to their open reminders: reminder emails sent after that show the code, and the discount is applied when they open a reorder link. Creating it sends nothing.
- **Send by hand.** Turn off automatic emails if you prefer, and use **Send email now** (and **Send follow-up now**) on the Due page, one customer at a time. Manual sends go through the same checks and are never sent twice or to anyone who unsubscribed.
- **WhatsApp button.** Opens WhatsApp (wa.me) with a prefilled message and reorder link for one customer at a time. You send it yourself; AlmostOut does not send messages.
- **Past-order scan.** Finds customers from the last 180 days who are due now. They are listed on the Due page and never emailed automatically.
- **Manual consent.** Record that one customer agreed, with the date and how they agreed.
- **Dashboard.** Key figures, recent activity, quick actions, reminder health, and the estimated net acquisition savings with its breakdown (see [Settings](#settings) for the formula).
- **Scheduler health check.** The dashboard warns when a reminder is scheduled but has no Action Scheduler job, links to the affected customers, and puts the jobs back with one click. Jobs lost by deactivating the plugin come back automatically.
- **Setup checklist** and a **Send test email** button.
- **Privacy tools.** A personal data exporter and eraser, plus suggested privacy policy text.

AlmostOut makes no requests to outside services, contains no tracking, and has no paid version.

## Install

The plugin needs no build step and no Composer packages to run. Build a clean zip that leaves out the development files (tests, sample-data script, Composer files):

```bash
git clone git@github.com:Legion204/almostout.git
cd almostout
git archive --format=zip --prefix=almostout/ -o ../almostout.zip HEAD
```

Then, in WordPress:

1. Make sure WooCommerce is installed and active.
2. Go to **Plugins → Add New Plugin → Upload Plugin**, choose `almostout.zip`, then **Install Now** and **Activate**.

Use the `git archive` command rather than GitHub's **Download ZIP** button. GitHub's zip also leaves out the development files, but it names the folder `almostout-main`, which WordPress treats as a different plugin. That causes problems when you update later.

To update, build a new zip from the latest code and upload it again. WordPress offers to replace the installed version, and your data and settings are kept.

## Set up

Open **AlmostOut → Dashboard** and follow the setup checklist:

1. **Set refill days on your products.** Edit a product; the field is on the **General** tab, and on each variation. To set many at once, tick them in the product list and choose **Bulk actions → Edit**; **Quick edit** sets one. A **Refill days** column shows the result. Products without refill days never get reminders, so nothing is emailed until you do this.
2. **Turn on the reminder email** under **WooCommerce → Settings → Emails → AlmostOut: refill reminder**.
3. **Send yourself a test email** from the dashboard, or to any address from **AlmostOut → Settings**. If it does not arrive, your site cannot send email yet. Install an SMTP plugin or ask your host.
4. Optional: **enter your average acquisition cost and organic reorder rate** to see the savings estimate.
5. Optional: **scan past orders** on **AlmostOut → Due for refill**.

## Settings

**AlmostOut → Settings**

| Setting | Default | Notes |
|---|---|---|
| Automatic emails | On | When off, nothing is emailed automatically; send from the Due for refill page. Follow-ups are then sent by hand too. |
| Remind before run-out | 3 days | |
| Combine items due within | 7 days | Products due close together go into one email. |
| Reminders go to | Every customer, unless they unsubscribe | Or "Only customers who tick a box at checkout". Changing it updates reminders not yet sent. |
| Checkout text (opt-out / opt-in) | "Do not send me refill reminders" / a consent sentence | One text for each mode. |
| Follow-up coupon | Off | 10% off, valid 7 days, sent 5 days after the run-out date (or after the first email, if that went out later), no minimum spend. |
| Coupon code starts with | `ALMOSTOUT` | Your own word at the start of coupon codes, for example `GHEE-7KQ2M9XP`. The last 8 characters are always random. Used for follow-up and personal coupons. |
| WhatsApp message template | Prefilled text | Placeholders: `{first_name}`, `{products}`, `{reorder_link}`, `{store_name}`. |
| Average customer acquisition cost (CAC) | Empty | What you pay in advertising to acquire one customer, in the store currency. No estimate until you enter it. |
| Estimated organic reorder rate | Empty | 0–100%. Your assumption, not a measurement. No estimate until you enter it. |
| Cost per email / Cost per WhatsApp message | Empty | Subtracted from the estimate. Enter 0 if sending is free; while empty, messaging costs are shown as unavailable. |
| Delete data on uninstall | Off | See [Uninstalling](#uninstalling). |

**Estimated net acquisition savings** =
(reminder-attributed orders × (1 − organic reorder rate) × average customer acquisition cost)
− redeemed coupon discounts − messaging costs.

- An order counts if it was placed within 7 days of clicking a reminder link (same browser), or if it used a coupon from a reminder. Each order counts once, however many emails or clicks came before it.
- Discounts are the amounts used on those orders, without tax. Unused coupons cost nothing.
- Messaging costs are the messages sent in the period × your cost per message. AlmostOut has no access to your provider's bills, and WhatsApp messages count when you open them.
- Your figures apply to the whole period shown, including the past. Update them if you change the store currency.
- Cancelled, deleted and fully refunded orders are left out, and revenue is shown after refunds.
- The figure is always labelled as an estimate. A negative result is shown as negative.

**Consent and the law.** Some countries, for example in the EU and the UK, require customers to agree before you email them. There are limited exceptions for existing customers buying similar products. Choose the mode that fits the law where you and your customers are.

## Testing on a live site

A zip built as above is safe to install on a real site. Before you do:

- **Back up the site** (files and database).
- **Check the versions:** WordPress 6.5+, WooCommerce 9.0+, PHP 7.4+.
- **Nothing is emailed straight away.** Reminders are only created for orders completed *after* activation, and only for products with refill days. Old orders are only looked at if you run the scan, and scanned customers are never emailed automatically.
- **Real customers will get emails** once you set refill days and the reminder email is on. To stay fully in control, turn off **Automatic emails** and send each reminder yourself with **Send email now** on the Due for refill page.
  - To try it on yourself first, switch **Reminders go to** to *Only customers who tick a box at checkout*.
  - Then set refill days on one product and place an order with your own email, ticking the box.
  - Mark the order **Completed**. Use a short refill period (for example 4 days) to see the reminder soon. Or open **WooCommerce → Status → Scheduled Actions**, search for `almostout_send_reminder`, and run the action.
- **Email delivery** depends on your site's mail setup. Send a test email first.
- **Background jobs** use WooCommerce's Action Scheduler, which runs through WP-Cron. On low-traffic sites, a real server cron job calling `wp-cron.php` makes sends more punctual.
- **Never run the sample-data script on a live site.** It is development-only and not included in the zip anyway.

## Privacy

AlmostOut stores, on your own site only:

- the customer's name, email address and phone number;
- when and how they agreed to or declined reminders;
- which products they bought and when they are expected to run out;
- when reminders were sent and when links were used.

- **Export and erase:** AlmostOut adds itself to **Tools → Export Personal Data** and **Tools → Erase Personal Data**. Erasing removes the customer's AlmostOut data. Unused coupons are deleted; used coupons stay without the email address. Order totals stay for the dashboard without the link to the person.
- **Privacy policy:** suggested text appears under **Settings → Privacy → Policy guide**.

## Uninstalling

- **Deactivating** stops all scheduled jobs.
- **Deleting** the plugin also stops them.
- **Deleting with "Delete data on uninstall" ticked** in Settings also removes AlmostOut's tables, settings, refill days on products and AlmostOut coupons.
- Orders are never changed. The consent record saved on an order stays part of that order.

## Development

Requirements: PHP 7.4+, Composer, WP-CLI, a local WordPress + WooCommerce site, and a **separate** MySQL database for tests.

```bash
composer install          # dev tools only: PHPUnit, WordPress test suite, PHPCS
```

### Tests

The tests run against a separate database, `wordpress_almostout_tests`, with the table prefix `wptests_`. The WordPress test suite drops and recreates tables, so **the test bootstrap aborts unless the database name ends in `_tests`**. Database credentials are read from your site's `wp-config.php`; you can override them in `tests/wp-tests-config-local.php`, which git ignores.

```bash
mysql -e "CREATE DATABASE wordpress_almostout_tests"
vendor/bin/phpunit                        # all tests
vendor/bin/phpunit --testsuite unit       # unit tests only
vendor/bin/phpunit --filter OptOutTest    # one test class
```

### Coding standards and Plugin Check

```bash
vendor/bin/phpcs          # WordPress Coding Standards + PHP 7.4 compatibility
vendor/bin/phpcbf         # fix what can be fixed automatically
wp plugin check almostout --exclude-directories=bin,tests,vendor \
  --exclude-files=.distignore,.gitignore,.gitattributes,.phpunit.result.cache,phpcs.xml.dist,phpunit.xml.dist,composer.json,composer.lock,README.md
```

### Sample data (development sites only)

`bin/sample-data.php` creates about 30 tagged test orders with `@example.com` addresses, so you can see reminders without real customers. It only runs under WP-CLI.

```bash
wp eval-file wp-content/plugins/almostout/bin/sample-data.php create     # products and orders
wp eval-file wp-content/plugins/almostout/bin/sample-data.php process    # turn them into reminders
wp eval-file wp-content/plugins/almostout/bin/sample-data.php reminders  # list reminders
wp eval-file wp-content/plugins/almostout/bin/sample-data.php send-now all
wp eval-file wp-content/plugins/almostout/bin/sample-data.php remove     # removes only the sample data
```

To catch emails locally instead of sending them, use [Mailpit](https://mailpit.axllent.org/) and point PHP's `sendmail_path` at `mailpit sendmail`.

## Project layout

```
almostout.php            Plugin header, constants, bootstrap
uninstall.php            Uninstall entry point (logic in includes/Uninstall.php)
readme.txt               WordPress.org readme
includes/
  Plugin.php             Wires everything up; stops cleanly without WooCommerce
  Install.php            Custom tables and versioned upgrades
  Settings.php           Options and sanitising
  Scheduler.php          Orders → reminder items, grouping, scheduling, cancelling
  Sender.php             Claims and sends reminders and follow-ups (never twice)
  Checks.php             Pre-send checks
  Coupons.php            Follow-up coupons and personal coupons
  Attribution.php        Orders placed via a link or coupon
  Scan.php               Past-order scan in background batches
  Privacy.php            Exporter, eraser, policy text
  Domain/                Pure logic: dates, tokens, phone numbers, consent rules, savings formula
  Repository/            Database access for the custom tables
  Checkout/              Checkout checkbox (classic and block)
  Emails/                WooCommerce email classes
  Frontend/              Reorder link, unsubscribe page, pending coupon
  Admin/                 Dashboard, Due page, customer page, settings, checklist, WhatsApp, manual consent
templates/               Email and unsubscribe templates (overridable from your theme)
assets/admin.css         Admin styles
tests/                   PHPUnit unit and integration tests
bin/sample-data.php      Development sample data (WP-CLI only)
```
