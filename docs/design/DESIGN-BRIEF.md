# AlmostOut: UI/UX redesign brief

## Your task

Design a modern, polished interface for AlmostOut, a WordPress plugin for WooCommerce shops. Restyle and reorganise the existing screens. Do not add features or invent data.

Please deliver:

1. A short design direction: colours, type scale, spacing, radius, shadows and icon style, as CSS custom properties.
2. The shared components: page header, cards, key figures, tables, badges, buttons, form fields, switches, notices, tabs, empty states.
3. The four main screens at desktop width (about 1280px of content) and phone width (390px): Dashboard, Due for refill, Customer, Settings.
4. The smaller pieces: Record consent, the product field, the email content.
5. The important states listed for each screen, not only the ideal one.

Self-contained HTML and CSS is the most useful format. Screenshots of the current design are in the `screenshots` folder. They contain sample data only.

## What the plugin does

Customers who buy coffee, ghee, skincare, pet food or supplements run out on a schedule. AlmostOut emails them shortly before they are likely to run out, with a link that puts the same products back in their cart in one tap. Shops win repeat orders without paying for retargeting ads.

It is about the **customer's** supply, never the shop's stock level. The design must not suggest stock management.

**How it works**

1. The shop owner sets "Refill days" on a product: how long one unit lasts.
2. When an order is completed, the run-out date is the completed date + (refill days × quantity).
3. The customer gets a reminder email a few days before that date.
4. The reorder link fills their cart.
5. If they have not reordered, an optional follow-up email offers a single-use coupon.
6. If they buy again first, the reminder is cancelled.

**Who uses it:** small shop owners, not marketers or developers. They visit for a few minutes to answer: Is it working? Who needs my attention? What did it earn me?

## All features

- Refill days per product, with a separate value per variation
- Automatic reminder emails; products due close together go into one email
- Optional follow-up email with a single-use coupon (discount, expiry, minimum spend, excluded products)
- Sending by hand, one customer at a time
- WhatsApp button that opens a prefilled message; the owner sends it themselves
- One-tap reorder link
- Consent: everyone unless they unsubscribe (default), or only customers who tick a box at checkout
- Recording consent by hand, with the date and how the customer agreed
- One-click unsubscribe
- Scan of the last 180 days of orders to find customers who are due now; they are listed, never emailed automatically
- Customer page with reminders, products, orders, details and personal coupons
- Dashboard with results and an estimate of advertising cost saved
- Reminder health check, with a button to recover missing background jobs
- Setup checklist and test email
- Personal data export and erasure through WordPress's own tools

## Screens

The plugin has its own WordPress admin menu: **Dashboard**, **Due for refill**, **Settings**. The Customer and Record consent pages open from Due for refill.

### 1. Dashboard (`01`, `09`, `11`)

- **Header:** title, "View documentation", "WooCommerce connected".
- **Setup checklist:** 5 steps with progress; can be hidden. Set refill days, enable the reminder email, send a test email, enter acquisition cost and organic reorder rate (optional), scan past orders (optional).
- **Four key figures:** Due soon (next 7 days), Reminders sent, Reminder-attributed orders, Estimated net acquisition savings (last 30 days).
- **Recent activity:** customer, products, expected run-out, status.
- **Quick actions:** View customers due for refill (main action), Send test email, Scan past orders.
- **Reminder health:** normally one green line with the next send time. Warnings: background jobs not available, reminder email turned off, automatic emails off, emails running late, reminders with no background job (with "Schedule again" button), reminders needing review.
- **Results and savings estimate:** period switch (30 days, 90 days, 12 months, all time); emails, follow-ups, WhatsApp messages opened, link clicks and revenue; the estimate, its line-by-line breakdown, and an expandable "How is this calculated?".

States to design: first visit with nothing set up; everything healthy; health warnings; and the estimate when figures are missing, messaging costs are unknown, there are no orders yet, it is positive, or it is negative.

### 2. Due for refill (`02`, `10`)

The main working screen: a list of customers who are almost out. 20 rows per page.

- **Header:** automatic emails on/off, "Scan past orders (180 days)", and the result of the last scan.
- **Filters with counts:** All due, Ready to email, Follow-up due, Not emailed. Needs review and Missing job appear only when they have entries.
- **Search** by customer or product.
- **Columns:** Customer (name, email or phone), Products & cycle (one or more products, each with order number and days per unit), Expected run-out (date, "in 4 weeks" or "7 days overdue"), Email status / reason, Actions. Customer and run-out can be sorted.
- **Actions:** only those possible for that customer: Send email now, Send follow-up now, WhatsApp, Record consent (opens a short form inside the table), It arrived / It did not arrive.

| Status | Tone now | Meaning |
|---|---|---|
| Ready to email | Blue | Due, waiting for the owner to send |
| Reminder scheduled | Blue | Will send automatically on the date shown |
| Sending… | Blue | In progress |
| Sent / Follow-up sent | Green | Done |
| Follow-up due | Amber | Reminder sent, customer has not reordered |
| Needs review | Amber | Sending was interrupted; the owner says whether it arrived |
| No consent | Amber | Customer has not agreed yet |
| No email | Grey | Phone only, or no contact details |
| Not sent | Grey | Skipped, for example out of stock |
| Unsubscribed | Red | Must never be contacted |

The dashboard also uses **Reordered** (green) and **Not emailed** (grey).

States to design: a full list, a customer with several products, no customers yet, no search results, scan running, success and error messages after sending.

### 3. Customer (`03`)

- **Header:** name and a status badge (Can be emailed, No consent, No email, Unsubscribed).
- **Four figures:** Paid orders, Total spent, Time since last order, Next run-out in / Overdue by.
- **Open refill reminders:** same content and actions as the list.
- **Products bought** and **Order history** (paged) tables.
- **Customer details:** email, phone, address, account or guest, consent, "Record consent".
- **Discount coupon:** existing coupons (Active, Used, Expired) with "Copy code", and a form to create one: type, amount, days valid, minimum spend.

### 4. Settings (`04`)

One long form today, with "Send test email" and "Save changes" in the header. Grouping it better, for example with tabs or side navigation, is welcome.

- **Reminder schedule:** automatic emails on/off, days before run-out, combine items due within, test email address
- **Customer consent and checkout:** who gets reminders (two choices), and the checkout text for each
- **Follow-up coupon:** on/off, discount type and amount, valid days, days after run-out, minimum spend, excluded products (search field)
- **WhatsApp message template:** text with the placeholders `{first_name}`, `{products}`, `{reorder_link}`, `{store_name}`
- **Estimated net acquisition savings:** acquisition cost, organic reorder rate, cost per email, cost per WhatsApp message, and the formula
- **Uninstall and data cleanup:** delete data on uninstall (a dangerous choice, and should look like one)

### 5. Smaller pieces

- **Record consent (`05`):** customer summary, date agreed, how they agreed, confirmation box. A shorter version opens inside the Due for refill table.
- **Product field (`06`):** "Refill days per unit" inside WooCommerce's own product editor. It must fit in there.
- **Reminder email (`07`):** heading, text, product list, "Reorder in one tap" button, unsubscribe link. The follow-up adds a coupon. The shop's WooCommerce email header, footer and colours surround it, so design only the content. Use email-safe HTML with inline styles.
- **Unsubscribe page (`08`):** shown inside the shop's own theme. Keep it plain.

## What feels dated or could be better

These are observations to consider, not fixed requirements.

- Every card has the same weight, so nothing stands out.
- The finished setup checklist still takes the best space on the dashboard.
- Health problems sit in a small side card and are easy to miss.
- Results are only text and numbers.
- The list repeats long status explanations on every row, which makes it tall and hard to scan.
- On phones, the list hides status and actions until a row is opened, and the Recent activity table has to be scrolled sideways.
- Settings is one very long page, and its main switches are ordinary checkboxes.
- WordPress Dashicons make it look older than it is.

## Current look

Teal `#0f766e` as the accent on a light grey `#f0f0f1` page, white cards with a `#dcdce0` border, 8px card corners, 6px button corners, WordPress's system font, 14px text. The product name and the bell icon stay. The colours can change.

## Rules the design must follow

**Technical**

- It sits inside WordPress admin: the dark left menu and top bar stay, and are not part of the design. Other plugins' notices can appear under the page header.
- Pages are rendered in PHP with plain CSS and a little plain JavaScript. No React, Tailwind or build step.
- Nothing may load from outside: no Google Fonts, CDN files or remote images. Use the system font, and inline SVG for any new icons.
- Actions such as sending are normal form submissions that reload the page. Filters, sorting, search and pages are links. Do not depend on live updates.
- Charts, if any, must work with plain SVG or CSS. Only totals per period are available today, so a trend over time would need new development. Mark any such idea as optional.
- Styles must stay inside the plugin's own pages.

**Content**

- Savings are always labelled as an **estimate**. Missing figures show as missing, never as 0. Negative results show as negative.
- Unsubscribed customers never get a send or WhatsApp button.
- WhatsApp only opens a message. Never write "Send WhatsApp" or show it as sent.
- Keep the meaning of labels and explanations. Long help text can move into a tooltip or an expandable section, but must stay reachable by keyboard and touch.
- Do not add upsells, a "Pro" version, fake reviews or invented numbers. The plugin is free and complete.

**Accessibility and language**

- WCAG 2.2 AA: contrast, visible focus, keyboard use, labels on every field, touch targets that are large enough.
- Status is never shown by colour alone; keep text with it.
- All text gets translated, so leave room for labels about 40% longer. Currency symbols and date formats vary by shop.
