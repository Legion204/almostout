# AlmostOut QA report

Date: 2026-12-26. Plugin: AlmostOut (DB schema version 2), branch `main` at `0090839` plus the changes listed below (not committed).

Every number in this report comes from a run that was actually executed. The raw output is in `tests/qa/results/`.

## Summary

| Suite | Storage | Result |
|---|---|---|
| PHPUnit, all suites (208 existing + 88 new QA tests) | HPOS | **296 tests, 1629 assertions, all passed** |
| PHPUnit, new QA suite | Legacy posts storage | **88 tests, 681 assertions, all passed** |
| Playwright browser tests | HPOS (sandbox copy of the dev site) | **8 passed, 0 failed** |
| phpcs (whole plugin, project ruleset) | — | No violations |

Four bugs were found, and **all four are fixed**. Each fix has regression tests that fail on the old code and pass on the new:

- **BUG-1 (High):** reactivating the plugin silently stopped every planned reminder.
- **BUG-2 (Medium):** an order cancelled or trashed and then completed or restored again was never tracked again.
- **BUG-3 (Low):** a follow-up stayed "scheduled" after an unsubscribe, and was never planned again after consent came back or settings were turned back on.
- **BUG-4 (Low):** when the repeat order that closed a cycle was cancelled, failed, refunded or trashed, the earlier cycle was not reopened.

## 1. Environment detected

Nothing was installed or reinstalled except Playwright, which lives in `tests/e2e/node_modules`.

| Item | Found |
|---|---|
| WordPress site | `http://wordpress.test` (Laravel Valet, nginx + PHP-FPM), DB `wordpress` |
| PHP / MySQL / Node | PHP 8.3.6, MySQL 8.0, Node 24 |
| WP-CLI | 2.12 |
| WooCommerce | 11.3.2. HPOS on, compatibility sync off. Block checkout. Store timezone Asia/Dhaka, currency BDT |
| Other active plugins | Elementor, Elementor Pro, Plugin Check. Theme: hello-elementor |
| PHPUnit | Already set up. Uses its own DB `wordpress_almostout_tests` (prefix `wptests_`), and a guard refuses any DB name that doesn't end in `_tests` |
| Playwright | Not present. Added `@playwright/test` 1.66.1 in `tests/e2e`; it uses the system Chrome |

On the dev site, no payment gateway or shipping method is enabled, and the AlmostOut follow-up email is off. The sandbox (below) turns these on in its own copy only.

## 2. Isolation from production data

- **PHPUnit:** separate DB `wordpress_almostout_tests`. The existing guard is unchanged.
- **Browser tests:** a sandbox, `tests/e2e/bin/sandbox.sh`.
  - `create` copies the dev DB into `wordpress_almostout_e2e`. The script refuses any DB name not ending in `_e2e`.
  - `start` runs the same WordPress files on a second PHP server at `http://127.0.0.1:8890`. A prepend file (`tests/e2e/server/prepend.php`) sets the sandbox DB, URL, `DISABLE_WP_CRON` and `WP_HTTP_BLOCK_EXTERNAL`. `wp-config.php` is never edited.
  - A sandbox-only mu-plugin captures every email to `tests/e2e/.artifacts/mail/*.json` (nothing is really sent). It also adds an `X-AlmostOut-Sandbox: wordpress_almostout_e2e` header to every response.
  - Playwright aborts any request to another host and fails any page that lacks the sandbox header. Global setup checks the DB, URL, HPOS state and the header before any test runs.
  - Every WP-CLI call goes through `sandbox.sh wp`, which checks `DB_NAME`, `SELECT DATABASE()` and `home_url()` before running.

**Incident, reported for transparency.** In the first version of the sandbox, the PHP built-in server did not apply the prepend file to its router script. Three GET requests (`/`, `/checkout/`, `/?add-to-cart=743`) were therefore served from the **dev** database.

- I found this, stopped the server and checked the dev DB.
- No orders, users, posts, AlmostOut rows or scheduled actions were written. Product 743 doesn't exist in dev, so nothing was added to a cart, and no session belonged to the test.
- Only `wp_options` showed changes, which is consistent with transient or cron writes from those page loads.
- Fix: `router.php` now loads the prepend file itself and refuses to serve if the sandbox constants aren't active. The sandbox header and the Playwright guards were added at the same time. Every route was then checked for the header.

The site owner has since said the local dev site is disposable. The sandbox is kept anyway, so browser tests start from a known state and never mix with manual dev work.

**End-of-session check of the dev DB.** I compared checksums against a baseline taken right after the fix (11:41):

- These tables are unchanged: `wp_posts`, `wp_postmeta`, `wp_users`, `wp_wc_orders`, `wp_wc_orders_meta`, `wp_actionscheduler_actions` and all 7 `wp_almostout_*` tables.
- `wp_options` changed again. Nothing in it refers to the sandbox (no `8890`, no `_e2e`, no `qa_` users). The newest order in dev is still #740; sandbox orders are #750 and up.
- I couldn't pin the change to specific rows. The timestamped rows I found were all written before the baseline (dashboard feeds and WooCommerce transients at 11:05–11:08). The likely cause is ordinary transient and lock churn from the dev site itself (for example Elementor's API lock).

## 3. What was added

### PHPUnit QA suite: `tests/qa/` (testsuite `qa`, 88 tests)

| File | Tests | Covers |
|---|---|---|
| `ActivationTest.php` | 8 | Activation (tables, defaults, existing settings kept); deactivation (jobs stopped, data kept, other plugins' jobs untouched); reactivation restoring jobs (BUG-1); notice when WooCommerce is missing; HPOS and block-checkout compatibility declared |
| `OrderLifecycleTest.php` | 29 | Which statuses are tracked; guest checkout and linking the guest to an account later; consent checkbox; mixed orders; the same product twice; repeat orders, same or different product; unpaid or other customers' orders don't cancel; refunded, cancelled and failed orders; full and partial refunds; trash and delete; BUG-2 and BUG-4 regressions and edge cases |
| `FollowupLifecycleTest.php` | 6 | BUG-3 regressions: unsubscribe cancels the follow-up; consent given again, auto-send off then on, follow-ups off then on all plan it again; never planned late; a finished follow-up is never planned again |
| `RefillConfigTest.php` | 7 | Saving refill days (rounding, max 3650, junk removed, capability check); per-variation values (0 = off, blank = inherit); separate due dates per variation; changing days later |
| `EmailAndHistoryTest.php` | 6 | HTML and plain-text email; escaping; delivery failure → needs review and never resent; reorder link → cart → checkout closes the cycle and cancels the follow-up; history events in order; link expiry |
| `CouponTest.php` | 8 | Generated code format; single use, overall and per user; restricted to the customer's email; expiry at 23:59:59 store time; still valid on the last day; usage given back on cancel; minimum spend and excluded products; fixed amount and 100% cap; no coupon without an email |
| `ActionSchedulerTest.php` | 8 | Group and args; the sweep scheduled once; a crash inside a job → failed → the sweep moves it to needs review → resolve; lock busy → retried; order processing retried; missing reminder; auto-send turned off after queuing; reconcile queued once |
| `WhatsAppTest.php` | 5 | Message text (name, product list, store name, encoding); custom template; no placeholder injection through a customer name; refusals (no phone, unsubscribed, no consent) |
| `SecurityTest.php` | 8 | All 8 `admin-post` handlers refuse subscriber, customer, editor and author, and refuse an admin with a forged or missing nonce; a nonce for one reminder doesn't work for another; admin screens need `manage_woocommerce`; settings sanitization; SQL wildcards in search; hashed tokens, and the two token types can't be swapped; no header injection; private or draft products never added to the cart |
| `HposTest.php` | 3 | The requested storage is active; meta goes through order CRUD only; the repurchase lookup works on both storages |

`QaTestCase.php` holds the shared helpers. `tests/bootstrap.php` now switches to legacy posts storage when `ALMOSTOUT_TESTS_HPOS=no`.

### Playwright suite: `tests/e2e/` (8 tests)

| Spec | What it does in the browser |
|---|---|
| `01-refill-journey` | The requested scenario, in eight steps. The admin sets refill days on a product. A customer account is created, and the customer orders through the block checkout (COD), which the admin completes. The reminder shows on the Due page and in Scheduled Actions. The admin runs the action. The captured email is checked: subject, name, product, reorder link. The customer clicks the reorder link, which fills the cart, and places a second order. The original reminder and follow-up are cancelled |
| `02-guest-reorder-before-send` | Guest checkout, then the guest buys again before the email (same email in upper case). The pending send is cancelled |
| `03-admin-tools` | Out-of-stock notice, then a single manual send; the WhatsApp link; unsubscribe confirm and done pages; BUG-3: the follow-up job is cancelled on unsubscribe |
| `04-security` (3 tests) | An editor gets 403 on all three admin pages; forged requests to 8 actions get 403; invalid reorder and unsubscribe tokens do nothing; a name containing HTML is shown as text |
| `05-reactivation` | BUG-1 through the real Plugins screen: deactivate, activate, and the job comes back at the same time |
| `06-repeat-order-cancelled` | BUG-4 through the real screens: the customer buys again in the shop, the admin cancels that order on the order screen, and the earlier cycle is back on the Due page with its email planned at the same time |

## 4. How to run

```bash
# PHPUnit (from the plugin folder)
vendor/bin/phpunit                                   # everything, HPOS
vendor/bin/phpunit --testsuite qa                    # QA suite only
ALMOSTOUT_TESTS_HPOS=no vendor/bin/phpunit --testsuite qa   # QA suite on legacy posts storage

# Browser tests
cd tests/e2e
npm install
bin/sandbox.sh create     # copy dev DB → wordpress_almostout_e2e and prepare it (once)
bin/sandbox.sh start      # http://127.0.0.1:8890
npx playwright test       # report: npx playwright show-report .artifacts/html-report
bin/sandbox.sh stop       # or: bin/sandbox.sh destroy (also drops the sandbox DB)
```

Sandbox login: `qa_admin` / `qa-admin-pass`. That account exists only in the sandbox DB.

## 5. Results, before and after the fixes

| Run | Result | File |
|---|---|---|
| Existing suite, baseline before any change | 208 tests, 947 assertions, OK | — |
| QA suite before the fixes, HPOS | 68 tests, **65 passed, 3 failed**: the BUG-1 test and both BUG-2 tests | `tests/qa/results/before-fix-hpos.txt` |
| QA suite before the fixes, posts storage | 68 tests, **65 passed, 3 failed** (the same 3) | `tests/qa/results/before-fix-posts.txt` |
| BUG-3 and BUG-4 tests on the original `Scheduler.php` and `Reminders.php`, HPOS | All 8 BUG-4 tests and 3 of the 6 BUG-3 tests **failed**, along with the 3 BUG-2 tests | `tests/qa/results/before-fix-bug3-bug4-hpos.txt` (testdox lists each failure twice) |
| Everything after all four fixes, HPOS | 296 tests, 1629 assertions, **OK** | `tests/qa/results/after-fix-all-hpos.{txt,log}` |
| QA suite after all four fixes, posts storage | 88 tests, 681 assertions, **OK** | `tests/qa/results/after-fix-qa-posts.{txt,log}` |
| Spec 05 on the original code | **Failed**: "the reminder job is back", expected 1, received 0 | screenshot below |
| Specs 03 and 06 on the original code | **Both failed**: follow-up state expected "none", received "scheduled"; the earlier cycle stayed closed | screenshots below |
| Playwright, final full run | **8 passed** (3.5 min) | `tests/qa/results/e2e-final-run.txt`, `e2e-final-results.json` |

The QA suite grew from 68 tests before the fixes to 88. The additions are BUG-1 and BUG-2 edge cases, the 6 BUG-3 tests, and 8 BUG-4 test runs (6 methods, one with 3 data sets). These replace the earlier test that only pinned BUG-4's behaviour.

Three of the BUG-3 tests pass on the original code as well: consent given again, never planned late, a finished follow-up left alone. On the old code the follow-up was never cancelled and never re-planned, so those checks held trivially. They guard the new re-planning against sending late or twice. The existing UninstallTest prints database-error noise during teardown; that was already there in the baseline.

**Earlier browser runs that failed.** All of these were test-harness problems, not plugin problems:

- **Run 3.** Specs 01 and 02 timed out after "Place Order": no order was created and the page went blank. That run happened while the full PHPUnit suite was running on the same MySQL server. The server log shows no checkout request reaching PHP, so the root cause is not confirmed. It hasn't come back in four later runs with nothing running alongside. Screenshots: `tests/qa/report-assets/e2e-run3-spec01-failed.png`, `e2e-run3-spec02-failed.png`. Run browser tests on their own.
- **Run 4, after spec 05.** Action Scheduler marks its posts-to-tables migration "incomplete" whenever *any* plugin is deactivated. A queued job sets it back about a minute later. The sandbox has WP-Cron off, so that job never ran. Action Scheduler therefore stayed on its hybrid store, which rejects `--group=almostout`. Fix in the harness: spec 05 and global setup run `wp action-scheduler migrate`, which does the same work immediately. On a live site this takes care of itself.
- **Runs 4–5.** The "Scheduled Actions" admin list shows 10 rows per page, and older runs' pending jobs pushed the new one onto page 2. The specs now search the list by action ID.

## 6. Bugs

### BUG-1 — Reactivating the plugin silently stops every planned reminder (High, **fixed**)

**What happens.** Deactivation correctly cancels all AlmostOut jobs. Activation doesn't recreate them. Every reminder stays `scheduled` in AlmostOut's tables with no Action Scheduler job behind it, so no email is ever sent. The dashboard still says "Reminder scheduled" and reports healthy. The hourly sweep's re-check was also delayed by its 1-hour transient.

**Steps to reproduce (original code):**
1. Set refill days on a product. Complete an order for it, so the reminder is `scheduled` with a pending `almostout_send_reminder` action.
2. Plugins → AlmostOut → Deactivate, then Activate.
3. WooCommerce → Status → Scheduled Actions → Pending: there is no `almostout_send_reminder`. The AlmostOut dashboard still shows the reminder as scheduled.

![Dashboard after reactivation on the original code](tests/qa/report-assets/bug-1-before-fix-reactivation-failed.png)

**Fix:**
- `Install::activate()` sets a one-time option (`almostout_restore_jobs`) and clears the sweep transient.
- On the next `action_scheduler_init`, `Scheduler::maybe_restore_jobs()` consumes the option and calls `Scheduler::restore_jobs()`. For each live, unsent reminder that has no job, it re-plans the send from its due date. A reminder that became overdue while the plugin was off is not emailed automatically, which matches how overdue reminders are already handled. Missing follow-up jobs are re-planned at their `followup_at`.
- `Uninstall` removes the new option.
- Files: `includes/Install.php`, `includes/Scheduler.php`, `includes/Uninstall.php`.

**Regression tests:**
- In `ActivationTest`: restore after reactivation, at the same time and including the follow-up; no email for overdue reminders; `restore_jobs` is idempotent.
- In the browser: `05-reactivation`.

### BUG-2 — An order cancelled or trashed by mistake is never tracked again (Medium, **fixed**)

**What happens.** When an order is cancelled, failed or trashed, its reminder items are closed with `close_reason = order_cancelled`. If the shop then completes the order again, or restores it from the trash, the closed item blocks a new one. The duplicate check and the `UNIQUE (order_item_id)` key both stop it. The customer is never reminded.

**Steps to reproduce (original code):**
1. Complete an order for a product with refill days. A reminder is created.
2. Set the order to Cancelled. The reminder closes (correct).
3. Set the order back to Completed. No reminder comes back, and AlmostOut's tables have no open item for the order.

The same happens with Trash and then Restore.

**Fix:**
- `Reminders::is_reopenable()` is true only for items closed with `order_cancelled`.
- `Reminders::reopen_item()` updates that same row back to `open` with fresh dates, so it stays one row per order line.
- `Scheduler::create_items()` reopens such an item instead of skipping it.
- Items closed for any other reason (reordered, refunded and so on) are still skipped.
- Files: `includes/Scheduler.php`, `includes/Repository/Reminders.php`.

**Regression tests** (`OrderLifecycleTest`, run on both storages):
- Cancelled → completed again.
- Trash → restore.
- Completing twice keeps one item and one job.
- A fully refunded order set back to completed is not tracked.

### BUG-3 — A follow-up stays "scheduled" after the customer unsubscribes (Low, **fixed**)

**What happened.** After an unsubscribe, the reminder's `followup_state` stayed `scheduled` and its `almostout_send_followup` job stayed pending. When it ran it did nothing (`skipped`), so no email was sent and the customer wasn't harmed. But admin screens showed a planned follow-up that would never go out.

The reverse was also missing. Follow-ups were never planned again when a customer gave consent again, or when automatic sending was turned back on (turning it off had already cancelled them).

**Steps to reproduce (original code):**
1. Enable follow-ups and send a reminder. A follow-up job is planned.
2. Open the unsubscribe link and confirm.
3. Scheduled Actions still lists a pending `almostout_send_followup` for that reminder. Running it gives `skipped`.

![Spec 03 on the original code: the follow-up is still "scheduled" after the unsubscribe](tests/qa/report-assets/bug-3-before-fix-followup-still-scheduled.png)

**Fix** (`includes/Scheduler.php`, `includes/Repository/Reminders.php`):
- `recheck()` now handles the follow-up through a new `recheck_followup()`. It runs after every unsubscribe, opt-out, consent and settings re-check.
  - A planned follow-up is cancelled (job removed, state back to `none`) when it can't go out: automatic sending is off, follow-ups are off, or the customer can no longer be emailed.
  - Once it can go out again, a sent reminder with no follow-up gets one planned, at the same time as before. This happens **only if that time is still to come** (`schedule_followup( $id, true )`), so a follow-up is never sent late. Sent, skipped and cancelled follow-ups are never planned again.
- Turning follow-ups on or off in Settings now queues the background re-check, as changing auto-send or the consent mode already did.
- That re-check, `reconcile_all()`, now also covers sent reminders, through the new `Reminders::reconcile_ids()`.
- Behaviour change to note: turning follow-ups on now also plans them for reminders already sent, but only those whose follow-up time is still to come.

**Regression tests:**
- `FollowupLifecycleTest`, 6 tests.
- In the browser: `03-admin-tools` now checks that the follow-up job is cancelled on unsubscribe.

### BUG-4 — Cancelling the repeat order doesn't reopen the earlier cycle (Low, **fixed**)

**What happened.** A repeat order for the same product closes the earlier reminder as "bought again". If that repeat order was later cancelled, failed, fully refunded or trashed, the earlier cycle stayed closed. The undone order has no cycle of its own either, so the customer got no reminder at all.

**Steps to reproduce (original code):**
1. A customer has an open reminder for a product.
2. They order the product again. The old reminder closes as "bought again".
3. Cancel the second order. The old reminder stays closed, no new one exists, and it isn't on the Due page.

![Spec 06 on the original code: the earlier cycle stays closed](tests/qa/report-assets/bug-4-before-fix-cycle-not-reopened.png)

**Fix** (`includes/Scheduler.php`, `includes/Repository/Reminders.php`):
- When an order is cancelled, failed, refunded, trashed or deleted, `cancel_order()` now also calls `reopen_reordered()`. It reopens every item that this order had closed as "bought again", using the new `Reminders::items_reordered_by()` and `reopen_reordered_item()`.
- A partial refund that gives back every unit of a product reopens the cycles for that product only.
- Each affected reminder is opened again with `Reminders::reopen()`. Send states that closing had cancelled go back to `none`; `sent` is kept, so a reminder is never emailed twice.
- The reminder's due date is refreshed, and it is planned again through the normal re-check:
  - A reminder whose time is still to come is emailed at its original time.
  - One whose time has passed waits on the Due page, as overdue reminders always do.
- The send-time checks still close it if some other later order also contains the product.

**Regression tests:**
- In `OrderLifecycleTest`:
  - cancelled, failed, fully refunded and trashed repeat orders;
  - a partial refund of one product;
  - an overdue cycle is not emailed late;
  - the repeat order cancelled then completed again closes the cycle again;
  - a sent reminder is not sent again.
- In the browser: `06-repeat-order-cancelled`.

## 7. Observations: design questions, not bugs

- A different variation of the same parent product counts as "bought again" and closes the cycle (`RefillConfigTest`). This is fine if variations are sizes; not if they are different products.
- A second order for the same product on the same day replaces the cycle (due date from the newer order's quantity) instead of adding the quantities.
- A contact is identified by billing email. A logged-in customer who orders with a different email becomes a separate contact.
- Sanitizer quirks: `absint('-3')` gives 3 in the excluded-products list, and WooCommerce's `wc_format_decimal('1e9')` gives `19`. Both are harmless; values are still clamped.
- In the sandbox, the Plugins screen logs `plugins_api()` warnings because outside HTTP is blocked on purpose. The plugin itself logged no PHP notices or warnings during the browser tests.

## 8. Screenshots

Failure screenshots:
- `tests/qa/report-assets/bug-1-before-fix-reactivation-failed.png`: BUG-1 on the original code.
- `tests/qa/report-assets/bug-3-before-fix-followup-still-scheduled.png` and `bug-4-before-fix-cycle-not-reopened.png`: specs 03 and 06 on the original code.
- `tests/qa/report-assets/e2e-run3-spec01-failed.png` and `e2e-run3-spec02-failed.png`: the run 3 checkout timeouts (blank page).

Passing journey screenshots, in `tests/qa/report-assets/e2e/`:
- `journey-1-product-refill-days.png` to `journey-8-followup-cancelled.png`, one per step.
- `guest-cancelled-send-job.png`.
- `admin-tools-*.png`: out-of-stock notice, manual send, unsubscribe pages.
- `reactivation-dashboard-after-reactivation.png`.
- `repeat-order-due-page-after-cancel.png`: BUG-4 fixed, the cycle is back on the Due page.
- `security-escaped-name.png`.

Each run also writes the full HTML report, traces and videos of failures to `tests/e2e/.artifacts/` (git-ignored).

## 9. Recommended next steps, by severity

All four bugs are fixed in the working tree. What's left:

1. **High:** ship the BUG-1 fix. Also add a dashboard health check that flags `scheduled` reminders with no pending job. That covers any other way jobs can be lost, such as a manual clean-up of Action Scheduler or a DB restore.
2. **Medium:** ship the BUG-2 fix.
3. **Low:** ship the BUG-3 and BUG-4 fixes, and mention in the changelog that turning follow-ups on now also plans them for recently sent reminders.
4. **Product decision:** decide how variations and same-day repeat orders should count (section 7), then pin the decision with a test.

## 10. Files changed

- **Plugin code (bug fixes only):** `includes/Install.php`, `includes/Scheduler.php`, `includes/Repository/Reminders.php`, `includes/Uninstall.php`.
- **Test setup:** `phpunit.xml.dist` (new `qa` suite), `tests/bootstrap.php` (storage switch, QA base class).
- **New:** `tests/qa/`, `tests/e2e/`, `QA-REPORT.md`.
- **Ignore files:** `.gitignore` (e2e `node_modules`, `.artifacts`, `.playwright-cli`). `.distignore` and `.gitattributes` keep `QA-REPORT.md` out of release zips; `tests/` was already excluded.

Nothing has been committed.
