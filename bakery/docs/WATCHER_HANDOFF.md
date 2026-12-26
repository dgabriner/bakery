# Bakery Watcher handoff

Written 2026-12-25 (Pacific) by the Claude Code session that built the Watcher, for the next agent running a dedicated Watcher work burst.

**Read first:**
- `docs/WATCHER.md`: how it runs and how to add a routine.
- The header of `includes/bakery_watcher_rules.php`: the rule format.
- `AGENTS.md`: the three-agent contract.

This file holds what the code and those docs do not show.

The repository is public. No store, staff or driver names, contact details, credentials, or per-store dollar amounts appear here. Figures are aggregates from the laptop mirror of Live as of 2026-12-25.

---

## 0. Do this first

**The Watcher is running on Live from an unmerged branch.**

- At 04:49 UTC on 2026-12-26, Claude staged PR #305 with *Stage a branch*.
- Fifteen minutes later the owner promoted Staging to Live:
  - release `stage-20261226-050430-354bd4`, 22 changed files;
  - migration `140_bakery_watcher` applied on Live at 05:05 UTC, 4 statements.
- `main` (5a64b69) does not contain the Watcher.

Stage-main removes deploy files that the previously staged commit had. If `main` without #305 is staged, Staging loses every Watcher file.

If that build is then promoted, Live keeps `watcher.php` and the engine files as orphans, because promotion copies changed files and never deletes. But these shared files revert:
- `login_audit_api.php`: the hook goes, so no more passes;
- `includes/navigation_catalog.php`: the menu item goes;
- `includes/request_log.php`: the quiet poll view goes;
- both lang files: the page shows raw keys.

The four `watcher_*` tables, with the owner's votes and answers, survive.

**Get #305 merged before anyone stages `main` again.** Then confirm with the steps below.

- Staging: `https://staging.sourflour.org/stage_version.json`.
- Live: `https://bakery.sourflour.org/bake/deploy_status.php` and `.../migration_status.php`, both public JSON.
- Nobody has opened `watcher.php` signed in on Staging or Live yet.
- **There is no kill switch.** To stop passes on Live, either:
  - mute routines on the Routines tab (administrator), or
  - stage and promote a build whose `login_audit_api.php` has no hook.

  A config constant to disable passes would be cheap insurance. It is listed in §8a.
- The first hard evidence of Live passes will be the `watcher_*` tables in the next nightly mirror, `bakerysf_local`, which refreshes about 01:00 PT.

---

## 1. Vision and owner requirements

**The owner's request (2026-12-25), in substance:**
- A persistent, automatic Bakery Watcher that reviews activity in real time.
- Running ideas, questions and improvements based on what is happening.
- A separate view showing the Watcher's reasoning and activity.
- There is no AI API, so write code that looks for things.
- As development continues, it should re-inspect itself and update its routines.
- Its purpose: "truly understand everything about the Bakery" and recommend how to improve.

**Owner context from earlier sessions that shaped it:**
- **Simplify, then expand.** Usage data should drive cuts. Real use is concentrated in about 8 screens.
- **The bakery never closes.** Holidays are information, not closures.
- **Order changes** close D-1, with exceptions.
- **Managers see money.**
- **15 stops** is a driver's upper limit, not a target.
- **Pan Dulce production** runs on the Pan Dulce lead's handwritten list. Show demand beside the list; never replace it.
- **Coordination is delegated.** The owner does not want to be involved in GitHub claims or lang-file mechanics.
- **The owner ships fast.** The Watcher reached Live 15 minutes after staging. Treat Staging as one click from Live.

---

## 2. Status (2026-12-25, about 21:30 PT)

| Item | State |
|---|---|
| Claim | Issue #304, open, with a file-list update comment. |
| PR | #305 `claude/bakery-watcher`, 2 commits: `b24c45f` (feature) and `116edc3` (gate fixes). Open, mergeable, `gate` and `mysql` green, no review yet. 0 commits behind `main`. |
| Worktree | `%USERPROFILE%/CascadeProjects/bakery-claude-watcher`. This file is its only uncommitted change. |
| Staging | `116edc3`, staged as a branch (`stage_version.json` says source `branch`, pr 305). Migration 140 applied. |
| Live | Watcher files are Live. Migration 140 applied 2026-12-26 05:05 UTC. Passes run from the staff heartbeat. |
| Schema | `140_bakery_watcher` is applied on Staging and Live and listed in `includes/schema_git_ids.php`. `139` belongs to #302/#303 (unmerged). |
| Weekly review | Scheduled task `bakery-watcher-weekly-review` is enabled; first run Monday 2026-12-28 07:01 PT. It has never run. See §6. |

---

## 3. Architecture

**The engine, `includes/bakery_watcher.php` (about 1,180 lines).**

A *pass*:
- takes a per-database named lock;
- pins the session time zone to the Pacific offset;
- picks due routines, the most overdue first relative to each routine's cadence;
- runs each one with a per-statement time cap on web passes;
- merges hits into notes and writes the journal;
- applies vote-based auto-mute;
- restores the time zone and releases the lock.

**Rules.** `includes/bakery_watcher_rules.php` loads 8 area files, `includes/bakery_watcher_rules_{orders,production,delivery,money,customers,people,system,cross}.php`, about 7,000 lines in all.
- A rule is a PHP array with `kind`, `cadence`, `severity`, `version`, `requires`, and either `sql` plus a `hit` mapper or a `run` closure.
- Hits are `{subject, params, severity, link, score}`.
- 90 rules are a single SQL statement. 9 use `run` closures that reuse app helpers.

**Text.** A note stores only `rule_id`, `subject_key` and `params_json`, never the words. The words come from `lang/{en,es}.php` keys `watcher.r.<id>.{name,title,why,do}`: 382 per language, and 505 `watcher.*` keys in all with the page text. They are rendered at view time. Params ending in `_day` hold Y-m-d and are written out in the reader's language.

**State machine** (`bakery_watcher_apply_hits`):

| Change | Status |
|---|---|
| New subject | `new` (open) |
| Numbers moved | `changed` |
| Condition gone | `cleared` |
| Cleared and seen again | `reopened` |
| Owner: Done | stays `done` until the condition clears *and* returns |
| Owner: Not useful | `dismissed`, permanent |
| Owner: Later | `snoozed` for 7 days; survives the condition blinking off |

- Per-rule `limit`, default 12: notes already visible keep their place, and done or dismissed notes never take one.
- Every write is conditional on the status that was read, so an owner click during a pass wins.
- **Auto-mute:** 5 "Not useful" votes and 0 "Useful" in 60 days set `muted=2`. Votes cast before the latest mute or unmute do not count.

**Tables (schema 140):**

| Table | Holds |
|---|---|
| `watcher_notes` | Unique on (`rule_id`, `subject_key`). Also holds `domain`, `kind`, `severity`, `params_json`, `link`, `status`, the seen/changed/cleared timestamps, `seen_count`, `snooze_until`, and the owner's `feedback`, `answer_text`, `feedback_by_user_id` and `feedback_at`. That is one vote per note, and the last click wins. |
| `watcher_rule_state` | Per routine: `rule_version`, last run, ms, hits and error; runs, fires and errors; `muted` (1 by hand, 2 by votes) with `muted_at` and `muted_by`. |
| `watcher_runs` | One row per pass: trigger and counts, including `notes_reopened`. |
| `watcher_journal` | The reasoning log. Indexes on time, run, (rule, time) and (outcome, id). |

**Rollback.** All four tables are additive, and nothing else reads them, so dropping them is safe for the app. But the owner's votes and answers live only there. Export them first: `--export`, local only.

**The screen, `watcher.php`.** Administrators and managers.
- Tabs: Right now, Ideas & risks (grouped by routine, top 3 shown, the rest folded), Questions (answer box), Reasoning, Routines, Done.
- Feedback posts in place via fetch.
- Mute, unmute and "Check everything now" are administrator-only on the server.
- `?view=poll` polls every 60 s. It is a quiet request-log view and shows a "new findings" banner; it reloads only on Right now at the top of the page.

**CLI, `scripts/watcher_run.php`:** a due pass, `--all`, `--rule=`, `--dry-run [--json]`, `--list`, `--export[=days]`.

---

## 4. Why it is built this way

- **Deterministic SQL, no server AI.** The owner said there is no API, and an LLM on a shared host would be slow, costly and unpredictable. Judgment lives in two places: the owner's votes, and a weekly Claude session on the laptop that can read everything.
- **Text in lang files, not the database.** The house rule is i18n in both lang files, the screen must read in Spanish, and wording can improve without re-running anything. The cost is in §9.
- **The heartbeat is the clock.** Live has no cron: every `cron_run` row is `source=self_heal`, and `scripts/` is not deployed. `login_audit_api.php` is posted on every staff page view and every 240 s while visible. It is a quiet endpoint, so it does not distort usage stats.
  - A deferred shutdown function runs the pass after the request-log row is written, the session is closed and the response is released (fastcgi).
  - It is throttled by the mtime of `storage/watcher/last_tick`, with a database fallback, to once per 5 minutes, with a 1 s budget.
  - The alerts bell endpoint was rejected because it already carries the heaviest server time.
- **Pacific time pinned per pass.** The connection never sets `time_zone`, and Live may be UTC. TIMESTAMP comparisons use `NOW()` under the pin. DATE columns use `:today`-style params computed in PHP.
- **Named params rewritten to positional.** The app runs with `ATTR_EMULATE_PREPARES=false`, so a name may appear only once per statement. `bakery_watcher_positional_sql` rewrites names and skips literals and comments, so rule authors can reuse `:today`.
- **Per-database lock name.** Staging and Live can share one MySQL server.
- **One routine per idea, grouped by area.** It made parallel authoring possible: 8 implementers, each followed by an independent skeptic. §9 critiques it.
- **Managers can vote but not mute.** Managers see money and act on notes, but quieting a routine hides it from the owner too.

---

## 5. The 99 routines, by purpose

Kinds: 40 risk, 24 question, 14 activity, 12 improvement, 7 idea, 2 tip. Cadence: 41 weekly, 36 daily, 11 hourly, 11 live. Notation: `id` (kind/cadence) followed by what it catches. ⓟ marks a PHP `run` routine.

**Live pulse (14 activity notes; context, not alarms).**
- `orders_activity_changes` (live): today's order changes, staff vs portal, and how many came after the cut-off.
- `orders_activity_book` (live): the size of each delivery day by line, and pieces with no driver.
- `production_kitchen_today` (live): kitchen screens opened today, and what was recorded.
- `production_next_bake_glance` (daily ⓟ): tomorrow vs the median of the last 4 same weekdays.
- `delivery_today_progress` (live): closes, photos and cash per driver; flags 45+ minutes idle mid-route.
- `delivery_route_changes_today` (live): stops added or removed today and tomorrow.
- `money_today` (live): billed, cash and open value today.
- `money_weekly_revenue` (weekly): billed this week and the confirm rate against 4 prior weeks.
- `customers_live_feed` (live): portal sign-ins and changes, new stores, sales touches.
- `customers_leads_pulse` (daily): open, overdue and stepless leads.
- `people_working_now` (live): who did what in the last 30 minutes.
- `people_day_so_far` (hourly): app use by group, clock-ins, portal use.
- `system_overnight_build_today` (live): when and by whom today's order build ran.
- `cross_book_to_door_funnel` (weekly): order book → truck → closed → billed, with the leak at each step.

**Money leaking or unbilled (15).**
- `money_unconfirmed_past_stops` (risk/daily): an invoice store with a run of unconfirmed stops, so no bill exists.
- `money_cod_stops_unrecorded` (risk/weekly): COD stops with no cash recorded, per driver.
- `money_cash_vs_billed_mismatch` (question/daily): cash keeps differing from the bill.
- `money_invoice_accounts_unbilled` (question/weekly): are invoice stores billed outside the app?
- `money_overorder_gap_history` (question/weekly): back-bill the over-order pieces from before 12-21?
- `money_invoice_integrity_guard` (risk/daily, sev 3): a bill that does not equal its lines. Should never fire.
- `money_counted_apart_short` (risk/daily): barras or bolillos recorded below the order.
- `money_unpriced_lines` (question/daily): $0 lines with no no-charge mark.
- `money_below_typical_price` (idea/weekly): a store far below the common piece price, with the yearly gap.
- `money_store_price_not_on_open_orders` (risk/daily): price changed after the orders were built.
- `money_credit_line_charged` (risk/daily): a stale-credit line with the wrong amount.
- `money_credits_exceed_drops` (risk/daily): credit above the bread recently left.
- `money_square_webhook_health` (risk/hourly, sev 3): Square payment messages refused.
- `cross_payment_trail_cold` (risk/weekly): ex-cash stores whose deliveries now leave no payment record.
- `customers_outbox_stuck` (risk/daily): store emails, including invoice-ready ones, queued and never sent.

**Stores at risk: churn, onboarding, growth (14).**
- `orders_customer_shrinking` (risk/daily): weekly pieces down over 2 weeks, with $/week.
- `orders_customer_stopped` (question/daily): still active and routed, but no bread for weeks. Closed, paused or lost?
- `orders_request_unanswered` (risk/daily): requests, problems or failed deliveries with no follow-up.
- `cross_area_wide_drop` (question/weekly): most big stores in one zone cut together.
- `delivery_store_late_vs_deliver_by` (risk/weekly): repeatedly later than the store's deliver-by time.
- `delivery_store_drop_time_drift` (idea/weekly): drop time drifting later.
- `orders_product_few_customers` (idea/weekly): a product sold to very few stores.
- `customers_onboarding_stalled` (risk/daily): a new store whose order days and driver days do not line up.
- `customers_never_started` (question/weekly): an account that never got bread.
- `customers_signup_waiting` (risk/hourly): a portal sign-up awaiting approval.
- `customers_lead_links` (question/weekly): a Won lead with no live store.
- `customers_unreachable` (risk/weekly): an active store with no phone or email.
- `customers_portal_adoption` (idea/weekly): the share of stores self-serving in the portal.
- `customers_closed_still_scheduled` (risk/daily): a closed store still on orders or routes.

**The order book (11).**
- `orders_horizon_gap` (risk/hourly): a standing store with no built order for an upcoming day.
- `orders_late_change` (risk/hourly): an order changed after D-1, with the store's habit.
- `production_late_changes_after_bake` (risk/hourly): pieces moved after the bake started (about noon on D-1).
- `orders_bulk_change` (risk/hourly): one person changing many stores at once.
- `orders_unusual_upcoming_order` (risk/hourly): a day far from each store's weekday norm.
- `orders_standing_out_of_date` (improvement/daily ⓟ): the same weekday hand-corrected 3 times running.
- `orders_standing_day_without_route` (question/weekly): standing pieces on a day no driver goes.
- `orders_door_filled_offday` (improvement/weekly): bread repeatedly added on the delivery day itself.
- `orders_holiday_ahead` (question/daily ⓟ): holiday bookings that look ordinary.
- `orders_weekday_shift` (question/daily ⓟ): one weekday's store count moved while the rest of the week held.
- `cross_holiday_after` (tip/daily ⓟ): stale returns after a holiday against a normal day.

**Made vs sold, kitchen setup (9).**
- `production_bake_to_what_sells` (idea/weekly): Pan Dulce ordered vs kept, all stores.
- `production_standing_above_take` (improvement/weekly): a store's orders always above what it keeps.
- `production_store_stale_returns` (risk/weekly): a high stale share.
- `production_store_takes_more` (question/weekly): drivers leaving more than ordered.
- `delivery_driver_topups` (question/weekly): a driver moving bread between stores at the door.
- `production_make_ahead_unset` (question/weekly): which products are baked for several days?
- `production_dough_missing_formula` (improvement/daily): ordered doughs with no formula.
- `production_ingredient_costs_missing` (improvement/weekly): no cost or stock counts.
- `production_ingredient_stock_low` (risk/daily): at or below the reorder point.

**Routes, drivers, proof (15).**
- `delivery_open_stops_after_day` (risk/daily): a driver leaving stops open; they are almost never closed later.
- `delivery_silent_route` (risk/daily): a route day with nothing recorded.
- `delivery_driver_not_signed_in` (risk/daily): a driver with stops who never signs in.
- `delivery_batch_closeout` (question/weekly): 4+ stops closed within 10 minutes.
- `delivery_driver_proof_scorecard` (improvement/weekly): missing, burst or reused After photos.
- `cross_driver_overload_records_vanish` (risk/weekly): over 15 stops, closeout collapses.
- `delivery_over_stop_limit_upcoming` (risk/daily): over 15 stops in the coming week.
- `cross_weekday_load_imbalance` (improvement/weekly): busy weekdays vs light ones.
- `cross_neighbor_on_other_truck` (idea/weekly): a store alone on one truck while its neighbours are on another.
- `delivery_unrouted_orders_upcoming` (risk/hourly): an order with no working driver.
- `delivery_same_day_route_drop` (question/daily): stops taken off today; they also leave the billing lists.
- `delivery_store_repeatedly_removed` (question/weekly): a store that keeps coming off its usual days.
- `orders_empty_routed_stop` (improvement/weekly): a weekly stop with no standing order that day.
- `delivery_route_suggestions_waiting` (improvement/weekly): Delivery Manager ideas awaiting a decision.
- `people_driver_account_mismatch` (question/daily): standing stops still on an archived driver.

**Staff and accounts (8).**
- `people_punches_need_decision` (risk/daily ⓟ): shifts that payroll cannot count yet.
- `people_worked_without_punch` (risk/daily): app use on workdays with no clock-in.
- `people_signin_lockout` (risk/hourly): bursts of failed sign-ins or lockouts.
- `people_dormant_accounts` (risk/weekly): unused accounts whose code still works.
- `people_blocked_screen` (question/weekly): someone repeatedly refused a screen.
- `cross_owner_night_work` (question/weekly): most office saves made by one person at night.
- `system_bot_changed_real_data` (question/daily): an agent account edited real orders or routes.
- `system_agent_account_failing` (improvement/weekly): an agent account refused repeatedly.

**App health and usage, feeding the simplify goal (12), and the Watcher itself (1).**
- `system_quiet_workday` (risk/live): no app use for 3 hours on a route day.
- `system_errors` (risk/hourly): a screen erroring.
- `system_refused_saves` (risk/live): saves refused.
- `system_slow_screens` (risk/daily): screens or saves taking 1.5 s or more.
- `system_slow_phone` (tip/weekly): one person's phone much slower than the others'.
- `system_migration_pending` (risk/daily ⓟ): a schema migration in the code but not in the database.
- `system_overnight_job` (risk/daily): the build ran from a page open, not overnight.
- `system_build_could_start_earlier` (improvement/weekly): people online well before the build ran.
- `system_unused_menu_screens` (idea/weekly ⓟ): menu screens almost never opened.
- `system_screen_dropped` (question/weekly): a once-busy screen gone quiet.
- `system_exception_work_unused` (question/weekly): bell polling with no Manager Mode follow-up.
- `cross_habit_gone_dark` (question/daily): a team habit suddenly stopped.
- `system_watcher_health` (improvement/daily ⓟ): routines erroring, never running, or slow.

**Clusters to keep in mind.**
- **Unclosed stops.** At least 8 routines are symptoms of one cause, drivers not closing stops: the 5 listed in §8, plus `delivery_same_day_route_drop`, `cross_book_to_door_funnel` and `cross_payment_trail_cold`. One unclosed stop can raise notes in up to 6 of them.
- **Orders vs what stores keep.** 5 routines are this gap.
- **Standing orders vs standing routes.** 5 routines are these two disagreeing.

On day one they fire together.

---

## 6. Background execution and the weekly review

**In the app:**
- **Heartbeat hook:** at most once per 5 minutes, 1 s budget, any signed-in staff or portal session.
- **Page visit:** 0.8 s budget. Note: the session lock is still held during this pass; see §8.
- **Page poll:** 1.5 s budget, session closed first.
- **Cadence:** live every 5 minutes, hourly, daily after 05:00 PT, weekly about 7 days after the last run.
  - A `version` bump makes a routine due at once.
  - Nothing runs while nobody is signed in: nights, quiet Sundays and holidays are dark.
- **Pruning:**
  - runs on hook or CLI passes whose run id is a multiple of 50;
  - `checked` journal rows go after 14 days, everything else after 90;
  - cleared activity notes go after 14 days;
  - cleared notes with no feedback go after 180 days.

**On the laptop.** Scheduled task `bakery-watcher-weekly-review`, cron `0 7 * * 1` local; prompt at `%USERPROFILE%\.claude\scheduled-tasks\bakery-watcher-weekly-review\SKILL.md`.

Each run:
1. Makes its own worktree and claim issue.
2. Reads `--export=14` and `--dry-run --all --json` from `bakerysf_local`, plus `git log`.
3. Judges each routine as noisy, dead, broken or slow, answered, valued, or wrong. It spot-checks open notes against raw data.
4. Proposes at most 3 new routines.
5. Edits rules, bumping `version` and `changed`.
6. Runs the suite and i18n.
7. Appends `docs/WATCHER_REVIEWS.md`, with ids and counts only.
8. Opens a PR, never merges, and never uploads.

Its actual status and caveats:
- It has never run.
- It stops immediately if `watcher.php` is not on `origin/main`, so **it does nothing until #305 merges**.
- It needs the app open and the laptop awake. A recurring run more than 7 days late is skipped.
- The permission mode was not saved with the task, so runs may pause for tool approvals. The owner can set a mode in the Scheduled sidebar, or click "Run now" once to pre-approve.
- The export needs `watcher_*` tables on the mirror. They exist on Live now, so they will appear after the next nightly refresh.
- The export JSON contains store names and the owner's typed answers. It is **local only**.

---

## 7. Lessons learned

**Hosted MySQL 8 is not the laptop's MariaDB.**
- MariaDB's default `sql_mode` omits `ONLY_FULL_GROUP_BY`. Seven routines passed every laptop check and would have failed on Live.
- The main pattern: a correlated scalar subquery in the SELECT of a grouped query.
- The fix: group in a derived table, then correlate outside it. `ANY_VALUE` does not exist in MariaDB.
- The suite now sets MySQL 8's mode, and CI's `mysql` job runs the Watcher suite on real MySQL 8. That job passed on `116edc3`.

**The full gate has scanners that local checks missed.**
- `run_order_goods_guard_tests` scans root and `includes/*.php` for a goods `SUM(quantity)` with no credit or goods helper from 16 lines before to 11 lines after it. Billing, planning-console and allow-listed files are skipped.
- `run_schema_compare_tests` and `run_hosted_migration_worker_tests` need new schema ids in `includes/schema_git_ids.php`.
- `run_i18n_tests` bans em dashes and requires `ux.*` to be the last lang block.

**A date trap in an unrelated test.** `run_customer_order_power_tests` picked "the coming Friday" from today, so it failed every Thursday afternoon and every Friday. It now starts 2 days out.

**Skeptics paid for themselves.** Independent reviewers checked rule sentences against raw rows and found false claims that hit counts alone would never reveal:
- carry-forward copies counted as orders, which produced a fake −38% area drop;
- barras subtracted twice after 12-21;
- "9% more" for a driver who delivered 15% less;
- the nightly week-ahead build counted as "stops added".

Every new routine needs that kind of check.

**Breadth came first.** Ninety-nine routines from 8 parallel authors gave coverage, but also overlap and duplicated filters (§9). The next burst should consolidate before adding.

**Laptop test traps.**
- `bakerysf_test` is shared behind a lock: check `php scripts/gate_db_lock.php status` first.
- `run_auth_tests` resets it to demo fixtures.
- Old aborted runs leave state, such as customer skips.
- Pinned preview sessions:
  - must omit `auth_access_stamp` (its format is `1:<role_id>`; a wrong value logs the session out);
  - are garbage-collected if unused;
  - need a unique host such as `admin.localhost`.
- Drop private `test_*` snapshot copies when done: they hold customer data.

**`backed_out` is not a reliable abandonment signal.** Every finished clock-in and clock-out also logs one, and other pages log it inconsistently. Do not build a "gave up partway" detector on it.

---

## 8. Known bugs, weaknesses and limitations

**Still open after the core review.** Thirty-one engine, page and hook findings were confirmed or plausible, and all are fixed except these:
- **Page visits hold the session lock.** A plain `watcher.php` GET runs its 0.8 s pass with the session locked; only the poll and the hook close the session first.
- **Manager votes count toward auto-mute.** Five manager "Not useful" votes quiet a routine for the owner.
- **Page reads are unguarded.** Only the pass is wrapped in try/catch. `load_notes`, `counts`, `rule_board` and `latest_event_id` are not, so a broken rule file include breaks the page.
- **Loose statement cap.** It applies on web passes only, is never under 2 s, and is applied per statement, so one `run` routine can overrun the budget.
- **Accent folding.** `bakery_watcher_subject_key` uses iconv TRANSLIT, which varies by build. The risk is low because subjects are mostly ids.
- **Mislabels and dead code.**
  - The schema 140 header comment says the journal is pruned at 60 days; the code uses 14 and 90.
  - The export test is named "ids and numbers only", but params hold names.
  - `bakery_watcher_bind_params()` is dead code used only by a test.

**Design weaknesses:**
- **No history of wording or numbers.** A pass overwrites `params_json`, and the journal stores only subject keys. You cannot say what the Watcher told the owner on a given day, or "up from 5 to 9".
- **Params are snapshots.** Display names and US-formatted money are frozen at hit time; a renamed store keeps its old name in old notes. About 7 routines pass paired `*_en`/`*_es` params, which puts language in the data.
- **Coarse feedback.**
  - "Not useful" both dismisses the subject forever and counts against the whole routine.
  - A dismissed note never re-escalates, even from severity 1 to 3.
  - Snooze is always 7 days.
  - No routine reads `answer_text`; answers reach only the weekly session.
- **No deduplication across routines.** Known overlaps:
  - The unclosed-stops cluster: `delivery_open_stops_after_day`, `delivery_silent_route`, `money_unconfirmed_past_stops`, `money_cod_stops_unrecorded`, `cross_driver_overload_records_vanish`.
  - `orders_standing_day_without_route` vs `delivery_unrouted_orders_upcoming` vs `customers_onboarding_stalled`.
  - `cross_payment_trail_cold` vs `money_invoice_accounts_unbilled`.
  - `delivery_driver_topups` vs `production_store_takes_more`.
  - `orders_late_change` vs `production_late_changes_after_bake` vs `system_bot_changed_real_data`.
  - Six "today" feeds.

  There is also no per-store or per-driver view across routines.
- **Ad hoc severity.** 2 routines default to 3, 52 to 2, 45 to 1. Per-hit overrides use dollar cut-offs that are not comparable across routines, so ranking across routines is arbitrary.
- **No push.** Nothing outside `watcher.php` reads `watcher_notes`: no bell, header badge or digest. Email is not an option yet, because the store email sender has never recorded a run.
- **No pagination.** Lists stop at 200 notes, and Reasoning at 200 or 400 lines.
- **Activity noise.** The 14 activity routines write `changed` journal lines whenever their numbers move. These fill Reasoning, bump `latest_event_id`, and make the "new findings" banner appear on other tabs almost every minute.
- **Read-only is only partly enforced.** A regex checks SQL rules. `run` closures are not checked, and passes do not use a read-only transaction or a read-only user.

**Verification limits:**
- **Never run against Live-sized MySQL.** Results were backtested on the MariaDB mirror. CI's MySQL 8 job runs against an almost empty `bakerysf_test`, which proves syntax and grouping, not results or speed.
- **Timings are rough.** They vary 1.5–2× with laptop load. Cold first runs of heavy routines reach 100–230 ms.
- **Backtests are approximate.** They use today's standing orders and routes. The backtest scripts lived in a temporary scratchpad and are gone.

---

## 8a. Unfinished work and technical debt (checklist)

1. Merge #305 before anyone stages `main` (§0). Rebase around #303 (§15).
2. Open `watcher.php` signed in on Live and read the first real notes. Check `system_watcher_health` and the timings in the export (§6).
3. Set the weekly task's permission mode, or click "Run now" once to pre-approve it (§6).
4. Fix the open review items: session lock on page visits, manager votes in auto-mute, unguarded page reads, the loose statement cap, accent folding, the schema comment, the export test name, and the dead `bind_params` (§8).
5. Add a kill switch: a config constant that disables passes (§0).
6. Exclude carry-forward copies in the `orders_*` and `customers_*` look-backs (§9).
7. Rebuild the backtest and clock-shift tooling in `scripts/` (the originals are lost), and add fixture tests that check what routines find (§9, §14).
8. Move the Watcher strings out of the hot lang files (§9, §15).
9. Settle the overlap pairs (§8), and the routines that depend on owner answers: `orders_standing_day_without_route` and `people_worked_without_punch` (§12).
10. Add a render test for `watcher.php` and a test for the heartbeat hook.

---

## 9. Architectural self-critique

**The biggest flaw: no shared definitions.**
- About 40 routines each compute "a store's usual week", "delivered", "goods only" and "human, not synthetic" in their own SQL.
- The synthetic filter appears on about 75 lines, and the credit filter on about 56.
- When `delivered_pieces` changed meaning on 2026-12-21, the same correction had to be found in several strings.
- The carry-forward exclusion is applied in `cross_*` and `production_*` but not in `orders_*` or `customers_*`, whose 90-day look-backs can still include the 11-11 to 12-11 copies.

**Other flaws:**
- **SQL in PHP strings, with no meaning-level tests.** The suite proves each routine parses, is read-only and runs on MySQL 8 settings. It does not prove what a routine finds.
- **Strings in the hot lang files.** About 1,000 lines sit in two single-writer files that every other agent also touches. Each weekly review PR will collide there.
- **The heartbeat as scheduler.** It is clever, but "daily" means "first staff page after 5 AM" and the night is dark. There is no window for an overnight baseline build.
- **Note identity is a free-form string.** Changing a routine's subject format orphans its notes, votes and answers.
- **Activity forced into the note model.** "Today" belongs in a panel computed on demand, not in persisted notes that churn the journal.
- **Breadth before depth.** On day one the owner sees many notes for one underlying problem and votes on symptoms, which feeds auto-mute the wrong signal.

**What was right:**
- The deterministic core.
- Rendering text at view time.
- The conditional, owner-wins state machine.
- The heartbeat as a no-cron fallback.
- Per-routine `version` and `changed` for visible self-updates.
- The skeptic-per-area build process.

**What I would build if starting again:**
1. **Three layers.**
   - Facts: one derived store-day, driver-day and line-day set, with the goods, synthetic, carry and holiday rules defined once.
   - Baselines: robust per-store and per-weekday medians and spread, computed nightly in PHP (MySQL has no MEDIAN).
   - Thin detectors that compare the two.
2. **Detectors as data:** metric, entity, comparison and threshold parameter. Raw SQL only for odd cases. Plus a seeded synthetic dataset with known answers, so each detector has a real test.
3. **Typed note identity** (entity type, id, period) plus a `cause_key`, so one root cause becomes one card with its symptoms underneath.
4. **A Watcher-owned lang file** merged at load time, not the hot files. Params hold only ids and numbers; names are looked up at render.
5. **Structured answers** as facts that rules read, and thresholds stored as tunable parameters.
6. **About 20 routines at launch,** aimed at the money clusters. Expand after two weeks of votes.
7. **A real scheduler:** one host cron line, or a token-protected endpoint the laptop calls. The heartbeat stays as a fallback.

---

## 10. Opportunities for deeper intelligence

Each needs no server AI. Heavy or judgment work goes to the weekly laptop session.

**Better data beats better maths.** About 22–25% of stops are closed in the app, bake records stopped in early December, credits have no reason, and stores have no hours. A required payment or visit outcome at stop close would improve about 10 routines more than any model could. That is a product decision: propose it to the owner rather than build it.

1. **A nightly baseline table** per store, weekday and line, holding ordered, delivered, credits and drop time over 8 and 26 weeks. Exclude holidays, the 10-29 to 11-16 gap and carry copies. It needs a migration and about 300 lines of builder, then about 10 routines rewritten. Every shrink, grow, late and stale note would then quote one shared "usual week". Effort: medium.
2. **Robust anomaly scores** ((value − median) / spread) written into `score`, so notes rank across routines. Effort: small once 1 exists.
3. **A demand forecast vs the Pan Dulce list,** at line level only, because per-product returns are artifacts. Keep an accuracy log so the owner can judge it before trusting it. Effort: medium, and it needs owner buy-in.
4. **Root-cause cards** via `cause_key` (driver-day, store, zone) for the clusters in §5. Effort: medium, in the engine and the page.
5. **Learning from votes and answers.**
   - Turn common answers into choices: closed, paused, on purpose, slipped, wrong.
   - Store them in a `watcher_facts` table (entity, fact, valid until) that rules join.
   - Store thresholds in `watcher_rule_state`, tuned weekly from the routine's useful-plus-done rate.
   - Count votes per subject, not only per routine.

   Effort: small to medium. This is the largest gain in trust.
6. **Honest money.** Replace booked value with booked × the store's usual delivered/ordered ratio × its collection rate. Always use the stop's own line prices. Effort: small after 1.
7. **Did acting help?** On Done, store the metric, and compare it 4 weeks later with the store's baseline and with similar stores where nothing was done. Effort: medium.
8. **A weekly brief in the app,** written by the Claude session. The hard part is delivery: the repo is public, and the session must not upload to Live. It would need a payload of ids and template keys rendered by PHP, delivered through a signed admin endpoint or by the owner uploading it. Owner decision.
9. **Route geometry** from the existing customer coordinates, computed weekly on the laptop: wrong-truck stores and tour order vs the drop order. Effort: medium to large. Drop timestamps are sparse.
10. **Change-point detection** (CUSUM) so `cross_habit_gone_dark` catches fading habits, not only stopped ones. Effort: small.

**Ideas considered and not built:**

**Routines dropped after testing:**

| Routine | Why it was dropped |
|---|---|
| `production_demand_drift` | Irregular buyers and one new store caused 9 identical false cards. |
| `production_kitchen_list_missing` | The owner chose not to record the plan. |
| `delivery_route_order_learning` | "Reorder" events are normal next-stop taps. |
| `billing_customer_revenue_drop` | Priced from standing values; duplicated shrink. |
| `leads_best_to_call_this_week` | Its filter did nothing, and nobody has worked leads since October. |
| `platform_alert_bell_cost` | The numbers were right but the conclusion was wrong. |
| `money_high_door_credits` | Duplicated stale returns. |

**Not built for other reasons:**
- **Merged into other routines:** Square invoices outside the app, photo-but-not-closed, notices unread.
- **A "shrink with cause" note:** one sentence template cannot mention a cause only when one exists.
- **A server-side LLM:** rejected for cost, privacy and predictability.

**Engine ideas deferred:**
- store rendered sentences or a params history per event;
- a per-store or per-driver view with supersede metadata;
- votes split into "not this subject" and "this routine is noise";
- re-escalating dismissed notes;
- answers that drive rules;
- a header or bell badge, or a daily digest;
- a host cron;
- shared "clean orders" SQL helpers.

**Data capture the critic proposed.** It is out of the Watcher's scope, because each item needs new UI and an owner decision:
- a reason picker on door credits and quantity cuts;
- a required payment outcome at stop close;
- store hours and a "store closed" outcome;
- an end-of-route prompt for open stops;
- route start and end events;
- a "baked as listed" confirm;
- a store group or chain id;
- a daily weather or event row;
- a "short from kitchen" flag;
- a source tag on audit rows (click, bulk, self-heal, bot).

---

## 11. Business knowledge acquired (not obvious from code)

**Rhythm:**
- **Stops a day:** about 8–10 on Sundays, 15–25 on Mondays and 25–61 on other days.
- **Pieces:** 5–12k on weekdays, about 2k on Sundays. Pan Dulce is about 95% of units or more.
- About 74 active human stores; 20 more customer rows are synthetic SF Baker accounts.
- **Pan Dulce:** baked for the next day. The bake starts around midday on D-1, which is the cut-off the routines use, and Pack runs into the evening.
- **Sourdough:** bakes on Tuesday and Friday for several delivery days (`bakery_production_cadence_bake_date_for_delivery`).
- **Weekday load repeats unevenly every week.** Thursdays have run about 19 stops per driver against about 9 on Wednesdays.
- **Recording gap, 2026-10-29 to 11-16:** 8–33 orders a day, mostly 11–19, against about 50 normally. Baselines that include it, or the Thanksgiving spike after it, show false +30% to +77% swings. Use same-weekday medians without those weeks.

**What is recorded, and what never formed.** Last real record of each. Dates are record dates unless marked "delivery".

| Step | Last record |
|---|---|
| Demand confirmation | 2026-08-24 |
| Driver load | 2026-08-23 (delivery 08-25) |
| Pack ticks | 2026-08-25 (one day only) |
| Production plan commit | delivery 2026-09-02 |
| The lead's list | 6 dates, last 2026-11-20 |
| Bake movements | delivery 2026-12-05 |
| COD turn-in | 2026-10-13 (two rows of $0) |
| Route surveys | 2026-11-17 |

- The owner silenced several of these on purpose (`bakery_operating_floor_untracked_types()`). Do not re-raise them.
- Ingredient `unit_cost` is NULL everywhere, so no margin or waste costing is possible.
- **Stop closeout:**
  - About 22–25% of dated stops are closed in the app, by only three drivers.
  - Stops are closed the same day or never: 0 of 256 were closed later.
  - **Overload hurts closeout.** Across all drivers, the close rate falls from about 37% on driver-days of up to 15 stops to about 18% above 15. For the driver who closes the most stops, it falls from about 59% to about 6%.
  - `failed` has been used once ever, so a missed stop and a delivered-but-unclosed stop look the same.

**Orders:**
- **Dated beats standing.** One `daily_orders` row per store and date. An empty dated header means no delivery.
- **The builder** makes D to D+6 on every run, started by self-heal on the first page open after 03:00 PT. A missed build delays carry-forwards, restores, the route-load rebuild and the stale-punch close, but not today's orders.
- **Standing orders have no timestamps.** A deleted standing row's audit loses its store id. Most standing and route edits come from the owner's account, about 80% of them between 21:00 and 04:00.
- **About 4k phantom pieces a week** (3.8–4.3k in December) are standing pieces on weekdays with no standing route. They are generated, never routed, never delivered, but counted in demand.
- **Carry-forward copies** ("Pendiente de ayer") were 15–32% of Pan Dulce pieces from 11-09 to 12-07. There have been none since about 12-11, because `carry_only_real_misses=1` and drivers never mark failed. Exclude them as `bakery_planning_is_carry` does.
- **The 187-piece mix.** About 40 stores share one 187-piece Pan Dulce standing mix, most of them at one shared price.
  - Its stops are rarely closed.
  - They are routinely removed from routes in the late afternoon, and also in the morning by another login.
  - Removed stops leave the closeout and carry lists, yet still hold their pieces in demand: about 90 orders in the two weeks to 12-24, about half of them this mix.
  - Unanswered owner question (§12).

**Pieces and money:**
- **`delivered_pieces`** (header) includes barras and bolillos only before 2026-12-21. After that they are billed on their own lines. Never subtract them twice.
- **Over-order pieces,** 10-14 to 12-18, went to `unallocated_delivered_pieces` on no priced line, so they were never invoiced. Owner decision pending.
- **About 80%** of Pan Dulce `delivered_quantity` values are estimated. Only the header count is real. Door credits are one number per stop, spread across lines in item-id order, so per-product waste numbers are artifacts.
- **On closed stops,** stores keep about 70–80% of what they ordered, and the bill is about 64–67% of booked value. Booked is an upper bound.
- **Migration 095** (applied 2026-10-13 PT) moved every signature-collection store to invoice terms, so 66 of 74 active stores are now invoice. Since then:
  - dozens of former cash stores leave no payment trail at all (about 46 in the survey's estimate);
  - `invoice_sent_at` has never been set, and status `invoiced` has never been used;
  - for the collection method, use `bakery_payment_terms_pan_dulce_collection_sql`.

  The owner still believes most Pan Dulce is COD.
- **Square webhooks** store ids only, with no link to orders. Store prices live in `customers.default_pan_dulce_price` and have no history.

**People and noise:**
- **Bots:** two agent users have the Manager role and make about 16% of requests. `field_audit.actor_type` says `human` for bot and self-heal work, so join `users.is_bot`.
- **Driver records and logins** do not map one to one: one driver has no login, and one archived driver still has an active login.
- **Drivers stopped using the time clock** in November.
- **Deliver-by times** exist for only 14 stores, and no store hours exist.
- **Complaints arrive by phone,** so `customer_delivery_issues` has 1 row.
- **`request_log`** starts 2026-12-08 and keeps 90 days.
- **Column types:** `occurred_at` and `created_at` are TIMESTAMP, except `customer_notifications.created_at` and `sfb_batch_turns.occurred_at`. Those two, plus `delivery_confirmed_at`, the punch columns and `last_login_at`, are DATETIME in PT.

**Rules every routine must respect:**
- exclude synthetic customers and bots;
- take dates from PHP in PT;
- count delivered if any one of three signals is set (assignment delivered, order status delivered, or `delivery_confirmed_at`);
- exclude carry copies, the gap weeks and holidays from baselines;
- goods only, with the 12-21 piece semantics;
- no per-product returns;
- respect route removals and untracked steps;
- `standing_orders.day_of_week` runs 1–7, with a legacy 0 meaning Sunday;
- copy only ids out of builder metadata, which contains names.

---

## 12. Owner preferences and unanswered questions

**Preferences:**
- Plain language.
- Never hide money from managers.
- Holidays are not closures.
- D-1 is a soft cut-off.
- 15 stops is a maximum.
- Keep the Pan Dulce lead's list as an input.
- Simplify using usage data.
- Agents handle coordination mechanics without asking.
- Ask about product decisions.

**Open questions.** Each should become a setting or a fact. Question 6 is partly answered: on 2026-12-03 the owner said cookies, puercos and others are made ahead, but no product has `make_ahead_days` set. For question 2, the owner also said then that most Pan Dulce is COD and that invoice accounts "need to work better". The rest are unanswered.
1. The 187-piece mix on about 40 stores: real demand, a placeholder, or stale? Why is it removed in the afternoon?
2. Are invoice stores billed outside the app (QuickBooks, paper)? Is migration 095's terms change what the owner intended?
3. Back-bill the 10-14 to 12-18 over-order pieces?
4. Standing-order weekdays with no standing route: real, or stale?
5. Are drivers paid by route? If so, mute `people_worked_without_punch`.
6. Which products are made ahead?
7. Note retention: is 180 days for untouched cleared notes right?
8. Should driver leads or bakers see a filtered Watcher?
9. May the Pan Dulce lead's list be challenged by a forecast?
10. How may a weekly brief reach Live?
11. The store email sender has never run, and invoice-ready notices pile up. Install it?

---

## 13. Files, functions and dependencies

**Engine `includes/bakery_watcher.php`:**

| Function | Role |
|---|---|
| `bakery_watcher_tick` | Lock and time-zone pin around `bakery_watcher_tick_locked`. |
| `bakery_watcher_maybe_tick` | The hook's throttle. |
| `bakery_watcher_run_rule` | Runs one rule; uses `bakery_watcher_positional_sql`. |
| `bakery_watcher_apply_hits` | The state machine. |
| `bakery_watcher_learn_from_feedback` | Auto-mute. |
| `bakery_watcher_note_action` | Owner actions on a note. |
| `bakery_watcher_rule_mute` | Mute and unmute. |
| `bakery_watcher_note_text` | Renders a note's words. |
| `bakery_watcher_load_notes`, `_counts`, `_load_journal`, `_rule_board` | Read side for the page. |
| `bakery_watcher_export` | Export for the weekly session. |
| `bakery_watcher_use_rules` | Test injection of a fake rule set. |

**Other files:**
- **Rules:** `includes/bakery_watcher_rules.php` (format, helpers `bakery_watcher_money/num/pct/day`) plus the 8 area files, each with private helpers prefixed `bakery_watcher_<area>_`.
- **Page:** `watcher.php` and `css/watcher.css`. **CLI:** `scripts/watcher_run.php`. **Schema:** `database/schema/140_bakery_watcher.sql`.
- **Hook:** the top of `login_audit_api.php`.
- **Quiet view:** `watcher:poll` in `bakery_request_log_quiet_views()` (`includes/request_log.php`).
- **Menu:** the Workday item in `includes/navigation_catalog.php`. This also lets managers past the request gate.
- **Deploy:** `scripts/deploy_manifest.ps1`, `includes/schema_git_ids.php`.
- **Work map:** mission `bakery-watcher` in `includes/agent_work_map.php`.
- **CI:** the `mysql` job step in `.github/workflows/test-gate.yml`.

**App helpers the rules depend on.** A change to any of these can break a routine, which then shows only on the Routines tab or in `system_watcher_health`:
- Planning and production: `planning_console_config.php` (holidays, carry detection), `production_cadence.php`, `demand_review.php`, `bakery_operating_demand_lines`.
- Navigation and usage: `navigation_catalog.php`, `login_history_insights.php`.
- Other: `time_clock.php`, `hosted_migration_runtime.php`, `schema_migration_numbers.php`, `bakery_operating_floor_untracked_types()`, `bakery_sfb_ops_origin_clause()`.

---

## 14. Testing and baseline

- **The suite:** `DB_NAME=bakerysf_test php tests/run_bakery_watcher_tests.php`. Check `php scripts/gate_db_lock.php status` first.
  - Baseline: **0 failures**. The total varies with the test data, because placeholder checks run per hit: 1,421 on the laptop and 1,417 on CI MySQL 8 for `116edc3`.
  - It drops and recreates nothing. It creates the watcher tables only if they are missing. If schema 140 changes, drop them in `bakerysf_test` first.
  - It covers the engine with fake rules: the state machine, limits, snooze blink, unmute stickiness, retired rules, links, the lock, due times and parameter rewriting.
  - Every real routine runs under MySQL 8 `sql_mode` and has both languages (activity routines need no `do`).
  - SQL routines are regex-checked as read-only; `run` closures are not.
  - Placeholders are checked only on the first 3 hits of routines that find something on `bakerysf_test`, about 8 routines today.
  - Page checks are string checks only: role, CSRF, which tables it writes.
- **Try routines on the mirror:**
  - `php scripts/watcher_run.php --dry-run --all` on `bakerysf_local`, read-only: hits, ms and sample sentences.
  - For a real pass, copy the nightly snapshot into a private `test_*` database first. Never write to `bakerysf_local`.
  - A full pass on the 2026-12-25 snapshot: 99 routines, 0 errors, about 3.8 s CLI. It produced 104 open findings, 5 urgent, 47 questions. A second pass changed nothing.
- **The full CI gate on `116edc3`:** green on MariaDB and on MySQL 8.
- **Laptop environmental failures,** identical on clean `main`: `run_surface_hygiene_tests` (3) and `run_time_clock_tests` (2). Plus the Windows-only suites listed in the local-gotchas notes.
- **Also run when touching shared files:** i18n, lang catalog, request log, login history, navigation, deploy surface, agent work map, and order-goods guard.

---

## 15. Potential conflicts with other agents

- **PR #303** (`claude/role-audit-activity-log`, schema 139, claim #302; mergeable, green) touches 6 of the same files:
  - `lang/en.php`, `lang/es.php`;
  - `includes/navigation_catalog.php`;
  - `includes/schema_git_ids.php`: both append; the result must list 139 and 140;
  - `login_audit_api.php`: both add code near the top;
  - `tests/run_customer_order_power_tests.php`: both fix the same Friday trap.

  Merge one, then rebase the other. #303 also adds `ui_activity_log`, a rich new signal for future routines.
- **Schema numbers.** On `main`, `next_schema_migration.php` still says 139 until #303 merges. The next free id is **141**. Claim it in an issue.
- **Hot files** (`lang/*`, `navigation_catalog.php`, `agent_work_map.php`, `deploy_manifest.ps1`): single-writer by contract. Moving Watcher strings out of the lang files (§9) needs an explicit claim.
- **Claim #289** (route command center) is still open, and other agents (Grok, Codex) edit route and delivery pages. Routines that read `route_stop_changes`, `dated_route_*` and `daily_order_assignments` depend on their semantics.
- **Self-merge.** Grok/Cursor and Codex have self-merged before. `main` needs a PR and green checks, but that is not enforced for admins. After any burst, check `git log origin/main`.

---

## 16. Priorities for a dedicated Watcher work burst

1. **Land it safely.** Merge #305 (rebase against #303), then verify the Live tables in the nightly mirror and read the first real notes. Fix the 6 open review items in §8 (5 behaviour items plus the mislabels and dead code); they are small.
2. **Build the facts and baseline layer,** and move the unclosed-stop and money cluster onto it. That cluster has the most money and the most duplication, and its definitions have already drifted.
3. **Root-cause cards** for that cluster, so votes land on the cause.
4. **Structured answers in `watcher_facts`,** read by routines. Per-subject votes, with administrator votes weighted.
5. **Fixture tests** for the top 20 routines. Move backtest tooling into `scripts/`.
6. **Move Watcher strings** into their own lang file. Claim it.
7. **One severity scale** based on expected dollars × anomaly score.
8. **Outcome tracking** for Done notes.
9. **A forecast vs the Pan Dulce list,** and a weekly brief in the app, after owner decisions.
10. **Prune.** Retire or merge routines that have not fired on Live for 4 weeks or that duplicate a cluster card. Fewer, sharper notes earn more trust than 99.

---

## 17. Burst 2 (claim #306, schema 141): what changed and what is next

Written 2026-12-26 by the Claude Code session that ran the trust and memory burst. Branch `claude/watcher-intelligence`, PR #307 (draft, stacked on #305), worktree `C:/Users/918825809/CascadeProjects/bakery-claude-watcher2`.

**Merge order:** #305 first (Live already runs it), then #307. Migration 141 must run after #305's 140. Until 141 runs, the code behaves like schema 140 (`bakery_watcher_has_memory()`).

**What changed** (details in `docs/WATCHER.md`, section "Trust"):
- Engine: held vs cleared, verified resolution of Done, "no source data" keeps notes, run status, journal snapshots, owner knowledge, reason-coded feedback, administrator-only auto-quiet, protected routines, rev conflicts, one SQL definition per list, explainable priority weighted by each routine's window, investigations by store and driver, monitoring health, since-your-last-visit, sanitized export.
- `includes/bakery_watcher_facts.php`: the shared definitions section 9 asked for. Routed (working driver now) vs assigned (history) vs routed-on-day (look-backs), real customers, people vs bots, goods lines, dated zeros and empty headers, skips and pauses, one-day removals, carry copies. Rules use them.
- All 99 routines carry evidence, window, protected and group, and were rechecked area by area by an implementer and an independent skeptic against the mirror. Money text no longer calls a missing record a loss.
- `watcher.php`: Briefing (default), Findings, Questions inbox, Learned, Reasoning, Routines, Done.
- Tests: `run_bakery_watcher_tests.php` (1,525) and the new `run_bakery_watcher_scenarios_tests.php` (the 30 burst scenarios plus review regressions); both in CI's MySQL job.
- `scripts/watcher_run.php`: `--health`, sanitized `--export`, `--export-private`. Weekly review prompt rewritten (laptop, outside the repo).

**Measured on the Live mirror** (private copy, 2026-12-26 snapshot, new engine, one full pass): 112 open findings (Live had 102), 4 urgent (6), 46 questions (46). The Briefing reduces this to 7 ranked decisions; one driver investigation gathers 19 findings from 10 routines (the unclosed-stops cluster); all 99 routines on schedule. Full dry run on the laptop: 3.7 s before, about 2.8 s after (all results byte-identical for the speed changes).

**Not done, in priority order:**
1. Merge #305, then #307; run migration 141; watch the first Live passes in the next mirror (`php scripts/watcher_run.php --health` against `bakerysf_local`).
2. Prune and merge routines once votes exist (section 16 item 10). The open count did not shrink: investigations group them, but lists still hold every finding.
3. Collapse same-cluster findings in "Needs your decision" (today two silent-route cards and an open-stops card can appear side by side for different drivers).
4. Owner answers to the questions in section 12, now askable in the Questions inbox with structured choices.
5. Outcome tracking for Done findings (did the metric improve 4 comparable weeks later), and a weekly owner summary built in the app.
6. The page's own SQL has run only on MariaDB; CI's MySQL job covers the engine and rules.
7. Drop the private databases `test_watcher_ui` (anonymized) and `test_watcher_live` (real data) when no longer needed.
