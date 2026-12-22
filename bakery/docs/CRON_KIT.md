# Cron Kit: overnight jobs on DreamHost

Five scripts are designed to run unattended on DreamHost. Page views do not
create dated orders. The scheduled path is the cron line below. After 3:00 AM
America/Los_Angeles, a staff page can still send one same-origin POST to
`demand_self_heal.php` when today's sell day has no successful demand build.
That POST is the backup when the cron did not run. It runs the same build as
the cron. The dual survey does not open on a page view.

The demand cron takes a lock shared with that backup, so the two cannot build
the same morning at once. A second run on the same Pacific date does not build
again. It logs one line, `ran=0` and `reason=already_built`.

**The owner installs the crontab on DreamHost.** An agent cannot open the
DreamHost panel or save this line. Agents ship the script and this runbook.
Staging and Live cron installs are not performed from GitHub.

## Jobs

| Script | What it does | Suggested cadence |
|---|---|---|
| `scripts/demand_scheduler.php` | Materializes dated orders from standing orders over the rolling horizon; records `cron_run` + `storage/cron/demand_scheduler.json` | Nightly, early morning (PT) |
| `scripts/staff_alert_digest.php` | Emails one digest of critical/warning alerts to active administrators/managers. **Silent when clean** but still stamps `cron_run`. | Morning, before the manager's first coffee (PT) |
| `scripts/survey_dual_open.php` | Opens the next sell day's dual survey (lock stores and set order) for HQ and each active driver so end-of-day texts can carry the Ajustes link. Records `cron_run`. Does not send texts. | 5:00 PM America/Los_Angeles |
| `scripts/delivery_manager_suggestions.php` | Recomputes the Delivery Manager's route suggestions from the last 8 weeks and writes only the suggestion ledger. Never changes a route. Records `cron_run` + `storage/cron/delivery_manager_suggestions.json`. Without the line, `delivery_manager.php` still refreshes when it opens and the last refresh is over 6 hours old or a route or rule changed. | Nightly, after the demand scheduler (PT) |
| `scripts/log_retention.php` | Dry-run by default. `--apply` deletes old `client_errors` (180 days), then `login_audit_activity` and `login_audit` (400 days), in batches of 2,000, and closes sign-in rows whose last seen time is more than a day old. `field_audit` and `operational_events` stay off until the owner decides. | Nightly, after the suggestions job (PT) |
| `scripts/customer_notice_send.php` | Sends one digest email per customer for queued notices. Dry-run by default. `--send` delivers. `--prune` deletes notices older than 180 days. Queued notices older than 48 hours expire and are not sent. Records `cron_run`. **Not installed.** | Once a day, after email is configured (PT) |

## Install (DreamHost panel → Cron Jobs)

The Live tree is `/home/dh_dp755h/bakery.sourflour.org/bake`. Add this line if it is not already there. The panel clock must be America/Los_Angeles so 2:30 is 2:30 AM PT. Do not edit a line that already matches.

```cron
# Demand horizon fill, 02:30 America/Los_Angeles
30 2 * * * /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/demand_scheduler.php >> /home/dh_dp755h/cron_demand.log 2>&1

# Staff alert digest, 06:00
0 6 * * * /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/staff_alert_digest.php >> /home/dh_dp755h/cron_digest.log 2>&1

# Next-day dual survey, 17:00 America/Los_Angeles
0 17 * * * /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/survey_dual_open.php

# Delivery Manager route suggestions, 03:15 America/Los_Angeles
15 3 * * * /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/delivery_manager_suggestions.php >> /home/dh_dp755h/cron_route_suggestions.log 2>&1

# Log retention and stale sign-in close, 03:40 America/Los_Angeles
40 3 * * * /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/log_retention.php --apply >> /home/dh_dp755h/cron_log_retention.log 2>&1

# Customer notice digest — NOT INSTALLED. Add only after email is configured.
# 07:00 America/Los_Angeles
# 0 7 * * * /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/customer_notice_send.php --send --prune >> /home/dh_dp755h/cron_customer_notice.log 2>&1
```

Local dress rehearsal for the suggestions line: `DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/delivery_manager_suggestions.php --force --json`.

Local dress rehearsal for log retention (prints counts, deletes nothing): `DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/log_retention.php`. Add `--apply` only when you mean to delete.

Local dress rehearsal for customer notices (sends nothing): `DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/customer_notice_send.php --force --json`. `--send` is required to deliver, and still sends nothing while email is not ready.

The 5:00 PM line is also in the script header. Do not open the dual survey from a GET.

## Check after the demand line is saved

On the DreamHost shell, after 2:30 AM America/Los_Angeles, read today's line:

```bash
grep "^sell_day=$(TZ=America/Los_Angeles date +%F) " /home/dh_dp755h/cron_demand.log
```

One run writes one line, whatever happened. `ran=1` and `reason=ok` means it built. A later run the same day writes one more line, `ran=0` and `reason=already_built`, and does not add a second set of orders. Either of those means the day is built. In the app, the last-run time should be about 2:30 AM Pacific, not the time someone first opened a page.

A bad night still writes its line, so the same grep shows it:

- `reason=failed`: the build stopped with an error. The error text is on the line just above it (the cron line sends errors to the same file). No success was stamped, so the page backup will try again after 3:00 AM.
- `reason=refused`: the database guard would not run against this database (for example the wrong database name in the host config). Nothing was built.
- `reason=locked`: the page backup was building at the same moment. Nothing was built by this run; check that a later line or the app shows the day built.

Stale time clock punches are closed after the orders are built, and only on a run that built (`ran=1`). A time clock error is written to the log and does not stop or undo the orders. A locked or repeat run does not touch punches.

Example of a build:

```text
sell_day=2026-12-11 ran=1 reason=ok orders=12 carried=1 reported=40 restored=0 time_clock_closed=0 time_clock_reported=0 db=bakerysf
```

`carried` is stops copied as "Left from yesterday". `reported` is stops that were not copied and are listed for the day instead: stops nobody closed, and Not delivered stops held back because the customer asked us not to come or a manager already resolved the case (resolved, closed, or a credit).

Files-only Live promotion does not copy `scripts/`. The cron runs the file that is already on the host. Confirm that host file is this version before trusting the line. The page backup lives in `includes/daily_order_generation.php` and `demand_self_heal.php`, which do copy.

Log paths on the shell host:
- `/home/dh_dp755h/cron_demand.log`
- `/home/dh_dp755h/cron_digest.log`
- `/home/dh_dp755h/cron_log_retention.log`
- App stamps: `operational_events` row `cron_run` (the board reads this) and `bake/storage/cron/demand_scheduler.json`, `bake/storage/cron/staff_alert_digest.json`

Both scripts refuse to run against local/test targets unless `--force`. On DreamHost they run as-is. `--force` only lets the script run against a local or test database. It does not rebuild a day that is already built: the demand script still checks the day and the lock, and answers `ran=0 reason=already_built` when the day already has a successful run.

## Verify after installing

1. **Local dress rehearsal** (safe, uses `MAIL_DRIVER=log`):
   ```bash
   cd bakery
   DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/demand_scheduler.php --force --json
   DB_NAME=bakerysf_test USE_PROD_DB=false php scripts/staff_alert_digest.php --force --to=you@example.org --json
   cat storage/cron/demand_scheduler.json
   cat storage/cron/staff_alert_digest.json
   ```
   The demand line passes when it says `"ran":true` (built now) or `"reason":"already_built"` (built earlier today). Both mean the day is built. `--force` does not force a second build, so on a day that is already built expect `already_built`, not a new build. `"reason":"failed"`, `"refused"` or `"locked"` means it did not build.
2. **From the app** open `health_deploy.php` and confirm:
   - `cron.demand_scheduler.age_hours=<number under 26>`
   - `cron.staff_alert_digest.age_hours=<number under 26>`
   - `null` means that job has never stamped a run on this host.
3. **Dashboard / Daily Run:** the board shows the last run in Pacific time.
   It warns only when the 2:30 AM PT run is already due (after 3:30 AM PT)
   and tomorrow has no dated orders. A missing `storage/cron/*.json` file
   is not a warning when the database heartbeat or tomorrow's orders exist.
4. Digest delivery still also writes `operational_events.staff_alert_digest_sent` when email goes out;
   clean nights only write `cron_run` (that is still success).

## If the 2:30 AM job did not record a run

Staff page GETs do not create dated orders. After 3:00 AM America/Los_Angeles, a signed-in administrator, manager, driver, driver assistant, or sales user loads a staff page (Manager, Daily Run, Driver, route pages, Sales). The browser sends one same-origin POST to `demand_self_heal.php` with the CSRF token. That request runs the same build as `scripts/demand_scheduler.php`: dated orders from standing, pan carry-forward, and `bakery_route_load_rebuild`. It writes a `cron_run` row with `source=self_heal`. It does nothing when today's sell day already has a successful `demand_scheduler` run, including a run from the cron or from this POST. It fills customers who have no dated order. It does not overwrite existing orders, one-time skips, or exceptions. A second request the same day is a no-op. The endpoint has no other action, and it does not send email or SMS.

Live file promotion does not copy `scripts/`. The self-heal lives in `includes/daily_order_generation.php` and `demand_self_heal.php`, which do copy. The cron line is still the overnight path when the file is on the host and the panel runs it.

Danny: open the DreamHost panel, Cron Jobs, for user `dh_dp755h`. The panel clock must be America/Los_Angeles. Confirm this line is present and unchanged:

```cron
30 2 * * * /usr/local/bin/php /home/dh_dp755h/bakery.sourflour.org/bake/scripts/demand_scheduler.php >> /home/dh_dp755h/cron_demand.log 2>&1
```

Then read `/home/dh_dp755h/cron_demand.log`. A missing script, `CLI only`, or `Configuration error: required database environment variables are not set` means the cron process never reached a database stamp. The self-heal covers the sell day after 3:00 AM PT once a staff page loads. Leave the cron line in place.

## Notes

- Test delivery without touching recipient lists: `--to=you@example.org`.
- Both scripts exit 0 on success; non-zero exits mean misconfiguration and land in the cron log.
- **Do not claim Staging/Live cron install from a GitHub-only agent run.**
