# Logging findings and the request-log upgrade

**Date:** 2026-12-03.
**Data source:** `bakerysf_local`, the nightly copy of Live taken 2026-12-02 01:00 PT. The two nightly runs on 2026-12-03 failed, so the copy is about two days old. Only SELECT queries were run against it.
**Code:** `main` at `53a143f`.
**Scope:** every place Sour Flour OS records what people do, what the records say about real use, what is wrong with them, and what this change adds so the next review can answer more.

"Last 30 days" means 2026-11-02 to 2026-12-02. Staff are named by role, not by name. A line marked *(inferred)* is reasoning, not a measurement.

---

## 1. In one page

- **There is no single usage log.** Usage is spread over four tables: `login_audit`, `login_audit_activity`, `login_audit_actions` and `client_errors`. Business events live in two more: `field_audit` and `operational_events`. File logs (`logs/error.log`, `logs/app.log`) are not readable from the app.
- **The main usage number is wrong by 38×.** `login_audit.page_views_count` adds one on every heartbeat, not only on page loads. It totals 510,072 against 13,433 real page views. Login History shows this number as "pages".
- **Three more audit fields overwrite themselves:**
  - `client_metadata` loses its session-start markers on the first heartbeat, so `started_by` is empty on 2,682 of 3,324 sessions.
  - `location_status` resets to `not_requested` on every page load, so 379 "not requested" rows carry GPS.
  - Sessions almost never close: 3,135 of 3,324 have no `logout_at`.
- **We cannot see speed, errors by page, devices, or what happens inside a page.**
  - No server timing is recorded anywhere.
  - The `error_id` a user reads out is only in a file log.
  - The OS version is mostly wrong: Chrome reports "Android 10" on every Android phone, which is why 451 of 631 sessions in 30 days say "Android 10".
  - In-page steps (schema 117) never reached Live.
- **The telemetry itself costs phones data.** Each open screen sent a full device report about 1 KB every 60 seconds, plus three more posts per page load. That makes about 1,300 heartbeat writes a day, four times all other log inserts together.
- **Secrets sit in logs:**
  - The survey link token is stored in 420 `field_audit` rows and 253 `survey_interactions` rows.
  - A QR sign-in token is in 2 `login_audit` rows.
  - Two of the four sign-in code digits are kept on 1,348 rows.
- **Nothing is ever deleted.** The 14 log-type tables hold 19.5 MB of the 41.9 MB database (46%).

**What this change does:**

- It adds one small `request_log` row per server request: page, view or action, role, status, server time, error id, and coarse device and network class.
- The page-view beacon the browser already sends now also carries load time, page weight and viewport, so this costs no extra request.
- It fixes the four overwrite bugs.
- It cuts the telemetry traffic each phone sends by roughly three quarters.
- It redacts tokens in new rows.
- It adds `scripts/usage_report.php` to read the results.

---

## 2. What is logged today

| Store | What it holds | Rows (all time) | Last 30 days | Size | Pruned? |
|---|---|---:|---:|---:|---|
| `login_audit` | One row per sign-in, updated by every heartbeat | 3,374 | 635 sign-ins plus about 1,300 updates a day | 4.6 MB | no |
| `login_audit_activity` | Session start, session end, page view (path only) | 16,401 | 3,119 | 5.3 MB | no |
| `login_audit_actions` (117) | In-page steps such as tabs and photo steps | **not on Live** | – | – | 90 days in code |
| `client_errors` | Browser JavaScript errors | 219 | 65 | 160 KB | no |
| `field_audit` | Who changed which field, with old and new value | 5,308 | 2,870 | 2.2 MB | no |
| `operational_events` | Business timeline: deliveries, routes, generation | 6,153 | 816 | 4.1 MB | no |
| `customer_notifications` | Portal messages | 5,008 | 915 | 2.1 MB | no |
| `driver_history` | Driver GPS points, one every 60 s on the route | 2,970 | 565 | 320 KB | no |
| `admin_signin_alerts` | Administrator sign-ins from a new device | 15 | 11 | 48 KB | no |
| `text_messages` | Twilio SMS in and out | 81 | 1 | 160 KB | no |
| `survey_interactions` | Survey link opens and submits | 253 | 2 | 160 KB | no |
| `square_webhook_events` | Square webhook ids (no payload) | 181 | 45 | 80 KB | no |
| `audit_log` (022) | Billing audit | **0** (no code writes it) | – | – | – |
| `logs/error.log`, `logs/app.log` | PHP errors and the user-facing `error_id`; 3 `app_log` calls | unknown on Live | | | no |
| Google tag (GA4 and Ads) | Page loads, including sign-in and survey pages we do not log | at Google | | | Google's |

`login_audit` averages 1,131 bytes a row. Most of that is the full user-agent text and the device JSON. The browser half of the telemetry is `includes/login_audit.js`. It is loaded by `includes/header.php`, for signed-in staff, and by `includes/portal_styles.php`, for portal pages.

---

## 3. What the logs say about real use

These are human page views, with bots removed.

| Page | Views (30 d) | People | Sessions |
|---|---:|---:|---:|
| driver.php | 1,269 | 5 | 489 |
| time_clock.php | 207 | 6 | 57 |
| baker_day.php | 137 | 3 | 11 |
| call_headquarters.php | 73 | 1 | 7 |
| manager.php | 68 | 2 | 5 |
| pack_list.php | 57 | 3 | 5 |
| route_manager.php | 52 | 2 | 6 |
| delivery_manager_review.php | 47 | 1 | 3 |

- **Drivers are the system.** They account for 1,224 page views, 3,665 of 5,308 field changes and 506 sessions in 30 days.
- Three drivers start a new session on every trusted-device restore. That explains 506 sessions for 3 people.
- **Phones dominate.**
  - Device type: 578 of 631 sessions in 30 days are "Mobile".
  - Browser: Chrome 156 is on 396 sessions. Safari 18.7 is on 68, and Safari 26/27 on 36.
  - OS: the true Android versions are unknown because of the frozen user agent.
- **Errors cluster on two screens.**
  - Of the 219 browser errors, driver.php has 145 and route_manager.php 68.
  - The largest groups are "IndexedDB connection lost" (74, until 2026-10-21), "Invalid or unexpected token" (46, still happening on 2026-11-30) and "Invalid regular expression flags" (28).
  - 123 of 219 have no stack trace.
- **Bots are 37% of all page views.** "New Bot" (104) and "Cursor Agent" (105) hold the manager role. 331 synthetic SF Baker impersonation sessions are tagged as customers. Any usage count must filter them out.
- **Some real work is invisible:**
  - The store survey and route-order screens load neither `login_audit.js` nor `shell.js`, only Google's tag.
  - `complete_delivery.php` has 0 page views but wrote 3,569 field changes.
  - Customer portal pages load no error beacon.
- **The scheduled cron may not run on Live** *(inferred)*.
  - All 14 `cron_run` heartbeats came from page-triggered self-heal; none came from `scripts/demand_scheduler.php`.
  - `staff_alert_digest` and `survey_dual_open` never recorded a run.

---

## 4. What is wrong with the logs

| # | Problem | Evidence | Fixed here? |
|---|---|---|---|
| 1 | `page_views_count` adds one on every heartbeat, location post and pagehide | 510,072 counted against 13,433 page views (38×). One admin tab left open 15 days reached 31,330. | **Yes.** Only a `page_view` counts, once per page load. Old rows stay inflated. |
| 2 | `client_metadata` is overwritten by every heartbeat | `started_by` is NULL on 2,682 of 3,324 sessions; impersonation markers are lost | **Yes.** Device fields merge into the session-start markers, and only when device fields arrive. |
| 3 | `location_status` resets to `not_requested` on every page load | 379 `not_requested` rows carry GPS; 3 `denied` rows carry GPS | **Yes.** `not_requested` never overwrites an answer. |
| 4 | Duplicate page views | 3,171 pairs share session and path within 2 s (bots 2,449, people 667) | **Yes.** The script runs once per page, and the server drops a second beacon for the same page load (same `Server-Timing` token; without one, the same path within 2 s). |
| 5 | Heartbeat traffic | About 1,300 UPDATEs a day, each a full device report | **Yes.** Every 4 min while visible, with a 2-field body (see §6). |
| 6 | Tokens in logs | Survey `t=` in 420 `field_audit` and 253 `survey_interactions` rows; QR token in 2 `login_audit` rows | **New rows yes.** Old rows: `scripts/scrub_log_tokens.php` (dry-run by default). Running it on Live is an owner decision (§8). |
| 7 | Sessions never close | 3,135 of 3,324 open; `duration_seconds` up to 47 days | **Yes, for stale rows.** `scripts/log_retention.php --apply` sets `logout_at = last_seen_at` when `logout_at` is empty and `last_seen_at` is more than a day old. A new sign-in also closes that person's older open rows the same way. |
| 8 | `error_id` only in the file log | An admin needs server log access to look up the code a user reads out | **Yes.** `request_log.error_id` keeps it with the page, user and time. |
| 9 | Android version frozen at 10 | 451 of 631 sessions say "Android 10" | **Yes, for new rows.** Client hints give the real version; a frozen 10 is stored as unknown. |
| 10 | Bots mixed into usage | 37% of page views | **Yes, for new rows.** `request_log.actor` is human, bot, customer or anon. The report counts people only by default. |
| 11 | No retention | Only `login_audit_actions` has a prune, and it is not on Live | **Partly.** `request_log` prunes itself to 90 days. `scripts/log_retention.php` prunes `client_errors` at 180 days and `login_audit_activity` / `login_audit` at 400 days. `field_audit` and `operational_events` stay off until the owner decides. |
| 12 | Square bad-signature 403 not logged | `square_webhook.php:41-44` | No. It now appears in `request_log` as a 403 on `square_webhook`. |
| 13 | 48 SMS stuck `queued`; no email ever sent | `text_messages`, `customer_notifications.email_status` | No (owner decision). |

---

## 5. What we cannot see today

1. **Speed.** No server time and no page load time are recorded anywhere.
2. **Errors by page and person.** Server errors exist only as file lines.
3. **What happens inside a page.** Schema 117 (`login_audit_actions`) is not on Live, and `page_path` drops the query, so the hub and the store views look identical.
4. **Saves.** Form posts and fetch saves leave no usage row; only `field_audit` and `operational_events` see some of them.
5. **The phones themselves.** We have the real OS version, memory, network class, Save-Data and screen width for almost no one.
6. **Signed-out pages.** The sign-in page, survey links and QR sign-in are seen only by Google.

---

## 6. The upgrade in this change

### 6.1 `request_log`: one row per request (schema 120)

- **Writer:** `includes/request_log.php`. It is started from `includes/error_boundary.php`, which every page loads through `includes/config.php`.
- **Cost:**
  - One INSERT at the end of the request, on the page's own database connection. It runs as the last shutdown function, after the page has been handed to the phone (`fastcgi_finish_request()` on PHP-FPM, `litespeed_finish_request()` on LiteSpeed), so the phone does not wait for the INSERT, the bot lookup or the prune.
  - A connection is opened only to record a failure on a page that had none.
  - One prune in 500 requests deletes rows past 90 days, at most 2,000 at a time. (`database/schema/120_request_log.sql` still says 120 days in its comment; the code keeps 90.)
  - The table comes from migration 120. `database/schema/` is not deployed to Staging or Live, so the fallback that creates the table from `120_request_log.sql` works only on a laptop. Until 120 is applied on a server, the module tries one INSERT, sets a flag file in `tmp/`, and tries again after 10 minutes. The page-view beacon skips its timing UPDATE while the flag is set.

| Column group | Contents |
|---|---|
| Who | `user_id`, `role`, `actor` (human, bot, customer, anon), `login_audit_id` |
| What | `page` (for example `driver`), `view_key` (a named view, tab, stage or POST `action`, such as `route` or `complete_stop`), `method`, `kind` (page, save, api, job, media) |
| Outcome | `status`, `server_ms`, `mem_mb`, `warnings`, `error` (exception or fatal), `error_id` |
| Device | `device` (phone, tablet, desktop, bot), `os` and `os_major`, `browser` and `browser_major`, `ect` (network class), `save_data`, `locale` |
| Browser timing | `client_ttfb_ms`, `client_dom_ms`, `client_load_ms`, `client_kb` (bytes actually downloaded), `client_requests`, `client_viewport_w`, `client_mem_gb`, `client_net` |

- **Never stored:**
  - query strings, form values or free text (`view_key` must match `^[a-z][a-z0-9_-]{0,39}$`)
  - IP addresses
  - the user-agent string
  - names or phone numbers
- **Quiet endpoints:** the beacon, GPS, keep-alive, build-check and route-manager polls are written only when they fail or take over 1.5 s. Otherwise they would bury the page loads.
- **Photos and files served through PHP** are `kind = media` and are quiet too, since one screen of thumbnails would otherwise be dozens of rows. That covers `driver_photo.php`, `customer_portal_delivery_photo.php`, `text_media.php` and `sfb_media.php`, any request whose `Sec-Fetch-Dest` is an image, script, style or other sub-resource, and, for browsers without that header, an `Accept` that asks only for images.
- **How timing arrives without an extra request:**
  - The server sends the row's 12-character token in a `Server-Timing` header.
  - `login_audit.js` reads it from the browser's navigation timing.
  - It sends the token with the page-view beacon it already posts, after the page has loaded.
  - `login_audit_api.php` matches the token to the session's own row.
  - Browsers without Server-Timing (iOS before 16.4) are matched to the newest untimed load of the same page in the same session within 2 minutes.
- **Real OS versions:** the server asks Chrome for `Sec-CH-UA-Platform-Version` and `ECT` with `Accept-CH`. From the second request on, Android phones report their true version and network class.
- **Volume** *(inferred)*: about 300 to 600 rows a day at today's use, and about 250 bytes a row with indexes. That is roughly 7 to 15 MB at the 90-day limit, less than `login_audit_activity` holds today.

### 6.2 `login_audit.js`: fewer and smaller posts

| | Before | After |
|---|---|---|
| Per page load | 3 posts: page view, user-agent hints and pagehide, each with about 25 device fields | 1 post after load, with timing. Device fields and hints only with a tab's first page. On leaving, a 2-field heartbeat beacon only if nothing was sent in the last 30 s, so `last_seen_at` and `duration_seconds` still end near the real last moment. |
| While a screen is open | A full post every 60 s, even when the phone screen is off or the tab is in the background | A 2-field heartbeat every 4 min, only while visible. "Online" in Login History uses a 10-minute window, so this still keeps people online. |
| In-page taps | 1 post per tap | Queued and sent together: after 10 s, at 10 taps, or when the page hides (via `sendBeacon`). The server stores each tap's own time, counted back from the database clock. |
| Location | Once per session, high accuracy | Unchanged (owner decision, §8) |

For a driver with the route open for an hour, that is about 60 heartbeats replaced by at most 15 small ones, plus one post per page instead of three. The estimate is roughly 100 KB an hour down to under 20 KB *(inferred from header and body sizes)*.

### 6.3 Fixes to the existing audit

- In `includes/login_audit.php`, `bakery_login_audit_touch()` now acts by `event_type`:
  - `page_view` counts the page and records the path.
  - `heartbeat`, `location` and usage posts only refresh `last_seen_at`.
  - Device fields merge into the session-start markers, which are kept in the session.
  - `not_requested` never overwrites an answer.
  - A page load counts once. The beacon carries the load's `Server-Timing` token, and a second beacon with the same token is dropped. Without a token, the same path within 2 s of the counted view is dropped; a dropped repeat does not move that window.
  - The page view's `login_audit_activity` row is dated when the page was opened (the beacon's `ago`, from the start of the page's own request), so it comes before the taps made on that page.
- `bakery_login_audit_request_context()` redacts tokens in `request_uri` and `referer`. That covers `login_audit` and `survey_interactions`.
- `bakery_audit_request_path()` (`field_audit`) redacts tokens.
- `includes/login_usage.php` gains `bakery_login_usage_record_batch()`. Each step is stored as "seconds ago" from the database clock (`DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ? SECOND)`, at most one hour). The connection never sets a time zone, so a PHP-made time would land hours off wherever PHP and MariaDB zones differ.
- `bakery_log_safe_url()` replaces the value of `t`, `token`, `qr`, `code`, `pin`, `key`, `sig`, `signature`, `auth`, `password`, `secret`, `otp`, `reset` and any `*_token` with `redacted`.

### 6.4 Reading it: `scripts/usage_report.php`

```
php scripts/usage_report.php              # last 30 days, people only
php scripts/usage_report.php --days=7
php scripts/usage_report.php --all        # include bots and signed-out visits
php scripts/usage_report.php --json
```

The report runs SELECT queries only. It prints the following, with percentiles worked out in PHP so it runs on any MySQL or MariaDB version:

- requests by role
- each page's views, users, server p50/p90, load p50/p90, median KB and errors, plus its top views
- saves and API writes by action
- the slowest screens
- errors with their last `error_id`
- device, OS, browser, network, memory and viewport mixes

### 6.5 Tests

- `tests/run_request_log_tests.php`, 107 checks, listed under the error-boundary mission in `includes/agent_program_map.php`:
  - page keys, view keys and request kinds, including media requests
  - device parsing, including the frozen Android user agent, Samsung, WebView, iPad and bots
  - redaction
  - quiet endpoints and quiet photos
  - insert, timing match and the cross-session guard
  - prune
  - no rows when a laptop points at the Live database
  - the response is released before the INSERT, and the log runs last at shutdown
  - the beacon does nothing while the table is known missing
  - the four audit fixes, one count per page-load token, and the 2 s window that does not slide
  - page views dated from when the page was opened
  - batches with tap times, with PHP set 14 hours away from the database
  - the 40-step cap
  - the shape of the browser script
- `tests/run_login_history_tests.php` now expects `usage_batch` in the script.

---

## 7. What the next review will be able to answer

- Which screens each role really opens, how often, and which views and actions inside them (`page` and `view_key`).
- How long each screen takes: on the server, until it is usable, and until it has fully loaded on the phone. Also how much data each load costs.
- Which saves fail or run slow, with the `error_id` next to the user and page.
- What the phones are: real Android version, memory, network class, Save-Data and screen width. That decides how far simplification has to go for older phones.
- Signed-out traffic on the sign-in page and survey links, which today only Google sees.

This needs schema 120 applied on Staging and on Live by the owner's normal migration path. The runtime fallback cannot create it there, because `database/schema/` is not deployed; until 120 is applied, each server makes one failed INSERT every 10 minutes and records nothing. A laptop pointed at the Live database (`USE_PROD_DB` true) writes no `request_log` rows, so local browsing never lands in Live's numbers.

---

## 8. Owner decisions

Shipped in the December 2026 startup-and-logs loop (schema `132_driver_photo_date_index`):

- Staff pages load `includes/self_heal_day.php` for the beacon day. `daily_order_generation.php` loads only when the beacon will actually print.
- `bakery_client_build_id()` is cached in `tmp/client_build_id` for 60 seconds. A failed write falls back to the disk scan. The 5-minute `build_id.php` poll still sees a deploy within a minute.
- `driver_photos` gains `idx_driver_photos_delivery_date` and `idx_driver_photos_customer_date`. Existing indexes stay.
- Each response `Server-Timing` header now carries `oc;desc="1"`, `oc;desc="0"`, or `oc;desc="?"` when OPcache status cannot be read.
- `scripts/log_retention.php` is dry-run by default. `--apply` prunes `client_errors` (180 days), `login_audit_activity` then `login_audit` (400 days), in batches of 2,000, and closes stale open sessions. `field_audit` and `operational_events` stay off. A retention value from 1 to 29 days is refused as `too_low`.
- A new sign-in closes that person's older open `login_audit` rows (`logout_at = last_seen_at`), except when the sign-in is an impersonation. The close runs after the administrator sign-in alert, and a close failure does not skip that alert.
- If a later page view, heartbeat, or usage post arrives for a row that was closed automatically, the row opens again (`logout_at` is cleared) so Login History and last-seen keep recording. A real sign-out still writes the real logout time, even if the row was already closed.
- `scripts/scrub_log_tokens.php` is dry-run by default and prints counts only. The owner runs it per host. New `client_errors.page_href` values are redacted on insert.
- `120_request_log.sql` comment says 120 days; `includes/request_log.php` prunes at 90. This note is the doc fix. The schema file was not edited.

Left open:

1. **Migrations 117 and 120 on Staging and Live.** Neither has a `schema_migrations` row on Live yet. In-page steps (117) and the request log (120) start recording only after they exist.
2. **Retention for `field_audit` and `operational_events`.** Both stay off (`0` days) in `scripts/log_retention.php` until the owner picks a limit, such as 12 months, or leaves them forever.
3. **Old tokens.** `scripts/scrub_log_tokens.php` can redact the survey `t=` values and QR tokens. Whether to run `--apply` on Live is an owner decision. Dry-run first.
4. **A short credential fragment.** Keep storing a short credential fragment on sign-in rows? This loop did not change that.
5. **Automatic high-accuracy GPS on every session.** It costs battery on older phones and was denied on 293 of 635 sessions in 30 days. Keep it, make it low-accuracy, or ask drivers only?
6. **Google Analytics and Ads on staff pages.** The tag loads on every staff page and every driver load. Keep it on staff pages, or limit it to public pages?
7. **Bot and synthetic tagging.** Mark the SF Baker impersonation sessions as bot, and move bots 104 and 105 off the manager role? Role changes are not done in SQL.
8. **Scheduled cron.** No scheduled run of `demand_scheduler`, `staff_alert_digest` or `survey_dual_open` has been recorded. Check the DreamHost cron entries.
9. **48 SMS stuck `queued` and 0 emails ever sent.** Is the Twilio status callback configured, and is email meant to be on?
10. **Inflated history.** Login History will show correct page counts for new sessions only. Should old `page_views_count` values be recomputed from `login_audit_activity`?
