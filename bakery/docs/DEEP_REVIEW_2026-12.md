# Deep review, December 2026

**Date:** 9 Dec 2026. **Code:** `main` at `9239158`.
**Asked for:** a review to make Sour Flour OS cleaner, faster and easier to extend.
**How:**
- Six parallel read-only reviews: runtime cost, duplicated business rules, dead code, structure, security, and tests/tooling.
- I checked every finding marked *verified* in the code. Some I also reproduced.
- Costs were measured on a private local copy of the 8 Dec Live snapshot (§2).

This repository is public, so §8 summarizes security without the details. The owner has them.

Pull requests from this review:

| PR | What | State |
|---|---|---|
| #185 | Security hardening: the request gate names the script it protects from the server, names in inline click handlers are escaped, and sign-in "next" paths refuse control characters | Needs merge, then Staging → Live |
| #186 | Re-confirming a delivery (Edit amounts) keeps its money and delivered pieces | Merge before the next Live promotion |
| #182 | Cheaper used screens: batched skip/pause checks, one schema read per request, pack yields read once (this file is part of it) | Review |

---

## 1. In one page

- **Security comes first.** The details are in §8. #185 fixes the three most serious issues. It should reach Live today.
- **A money bug is waiting on Staging (verified, reproduced).**
  - Edit amounts re-confirms a delivered stop. Re-confirming with the *same* numbers lowers the stored total and moves delivered pieces off the product line: $22.50 becomes $20.50, then $20.90.
  - 82% of Live stops have door credits, so nearly every edit would hit this.
  - Fixed in #186.
- **The used screens did far more database work than they need.** Statements per view, measured:
  - Pack List: 3,138 → 143
  - Baker Day: 797 → 86
  - Bakery Manager: 376 → 99
  - Dashboard: 374 → 64
  - My Route: 86 → 43

  Two patterns caused most of it. Helpers asked the database once per customer or per line for things that fit in one query. Every request also probed the schema table by table. #182 fixes both without changing any caller, and the rendered pages are byte-identical.
- **Pages still repeat whole computations.** Baker Day builds the same day's demand 7 times per view. A per-request memo for demand already exists, but only three pages switch it on (§4).
- **The same business facts are computed in many places, and the copies disagree.** Examples (§3):
  - Store-credit lines count as pieces in 31 of 32 piece sums.
  - "Set a dated quantity" has three implementations with different price and zero rules.
  - The Planning Console and operating demand disagree on three demand rules.
- **Expansion keeps colliding on a few registries.** The language files, `agent_work_map.php`, the deploy manifest and one schema test change in most PRs. Each new suite or migration forces an edit to a hot file (§5).
- **About 6,000 lines are dead,** and 16 root pages have no link or caller (§6). 43 MB of the 67 MB tree is placeholder photos and walkthrough videos.
- **CI misses things.**
  - Pull requests run only the suites mapped to the changed files.
  - `main` has no branch protection.
  - CI uses MariaDB while Staging and Live run MySQL. That difference broke migration 121 this week (§7).

---

## 2. What the used screens cost

Statements per page view, sent by one signed-in user of the page's role:

- Data: a private copy of the 8 Dec Live snapshot (Live schema plus migrations 117, 120 and 121).
- Code: `main` (`497cc9d`) against this PR, served by `php -S`.
- Driver 1 had 15 stops that day.
- Each number is the second request, so caches are warm.

| Screen (role) | `main` | With #182 | Local time `main` → #182 |
|---|---:|---:|---:|
| Pack List (manager) | 3,138 | **143** | 1,394 → 449 ms |
| Pack List, product view (manager) | 5,187 | **143** | 2,001 → 458 ms |
| Baker Day, pack stage (baker; Pack List redirects bakers here) | 797 | **86** | 547 → 294 ms |
| Bakery Manager (manager) | 376 | **99** | 478 → 284 ms |
| Operations Dashboard (administrator) | 374 | **64** | 378 → 251 ms |
| Planning Console (administrator) | 70 | **35** | 575 → 502 ms |
| My Route (driver) | 86 | **43** | 338 → 221 ms |
| Survey (driver) | 29 | **18** | 172 → 141 ms |
| Time Clock (driver) | 20 | **13** | 152 → 133 ms |
| Call HQ (driver) | 17 | **10** | 140 → 122 ms |

Local `php -S` has no OPcache, so the times include compiling 35,000–70,000 lines of PHP per request. Statement counts carry over to Live better. There the database is a separate MySQL host, and each prepared statement is two round trips (`ATTR_EMULATE_PREPARES` is off).

**What #182 changed** (all callers untouched):

1. **Skip and pause checks.**
   - Demand builders asked `customer_delivery_skips`, `customer_delivery_pauses` and `standing_order_pauses` once per customer, per date, per build.
   - Those tables hold 0, 0 and 2 rows on Live.
   - Now each date costs two queries, and all week pauses cost one.
   - Every writer clears the request cache.
2. **Schema probes.**
   - `table_exists()` and `column_exists()` now read `SHOW TABLES` once per request and `SHOW COLUMNS` once per table. A name not found is still checked live.
   - `bakery_portal_column_exists()`, an uncached copy that ran 17 `information_schema` queries on every My Route view, now uses the shared cache.
   - Two `CREATE UNIQUE INDEX` statements no longer fail on every My Route view. Migrations 042/043 already made those keys.
   - Runtime DDL is allowed on Live and Staging, so this happened in production.
3. **Pack yields.** Pack List read `product_pack_yields` for every line it drew. Each yield table is now read once per request, and every writer clears the cache.

Twelve pages were rendered before and after and compared byte for byte. Only per-request tokens differed. All local suites pass except environment-bound ones (§7).

**Page weight** (not changed here): Pack List sends 1.5 MB of HTML per view (2.6 MB in the product view), and My Route about 200 KB. Every staff page carries 10–16 KB of inline script, which the browser cannot cache.

---

## 3. Correctness: money and quantities

*Verified* means I read or reproduced it. *Reported* means a reviewer cited file:line and I have not re-checked it.

| # | Finding | Status | Where |
|---|---|---|---|
| C1 | An identical re-confirm lowers the stored total and the delivered pieces. Store-credit lines were counted as ordered goods, and a piece was priced from a total already net of credits. | Verified, reproduced; **fixed in #186** | `complete_delivery.php` (`bakery_delivery_invoice`, `bakery_apply_delivery_line_quantities`) |
| C2 | Store-credit lines (quantity = credits) count as product pieces in 31 of 32 piece sums: My Route stop lines, operating demand, Pack List, Route Manager, portal cards. Two money sums use raw `line_total`. | Reported | `driver.php`, `includes/demand_review.php:173-226`, `includes/product_inventory.php:78-90`, `includes/route_manager.php:105-113`, `includes/manager_phone.php:553` |
| C3 | "Set one dated line" exists about 13 ways. Some reprice from the catalog, some keep the old price. Driver mode **deletes** a zeroed line, which lets the next standing sync put standing quantities back. | Reported; owner decision: should a quantity edit reprice? | `includes/customer_order_mutations.php:966`, `includes/demand_review.php:2319`, `includes/driver_route_control.php:349,399` |
| C4 | The Planning Console computes "dated beats standing" its own way. It disagrees with operating demand on all-zero orders, missing dated orders and Pan Dulce standards for routed customers. | Reported; owner decisions | `includes/planning_console.php:1806-1933` vs `includes/demand_review.php:973-1124` |
| C5 | Daily Orders can still change lines on confirmed or invoiced orders, priced from the live catalog. | Reported; owner decision: should edits stop at confirmation or at invoicing? | `includes/daily_orders_actions.php:163-239,308-360` |
| C6 | Daily Brief multiplies delivered, failed and open stop counts by the number of order lines, because of a `LEFT JOIN` on items. | Verified | `includes/daily_brief.php:774-789` |
| C7 | Saving one standing route deletes the customer's row **before** rejecting an invalid or archived driver, with no transaction. | Verified | `includes/driver_assignment_actions.php:286-320` |
| C8 | `date('N') === 7` compares a string to an int, so the Sunday branch of "save as standing route" never runs. Customer Overview keys Sunday as 0 while stored rows use 7. | Reported (`=== 7` verified) | `includes/driver_assignment_actions.php:139-160`, `customer_overview.php:219-222` |
| C9 | Driver-mode quantity edits skip the store Pan Dulce price: no `product_line_name` is passed to the resolver. Pan Dulce Standards treats a `"0.00"` store price as set and writes $0 lines. | Reported | `includes/driver_route_control.php:381-385`, `includes/pan_dulce_standards.php:156-183` |
| C10 | A $0 line not flagged no-charge is repriced from the catalog at confirm. The suite prints "SKIP known failure" and still exits 0. | Reported | `complete_delivery.php` (missing-price repair), `tests/run_billing_center_tests.php:41-50` |

---

## 4. Efficiency beyond #182

The build counts in E1 were measured. The rest come from the runtime review, with file:line cited, and were not re-checked.

| # | Finding | Effort | Where |
|---|---|---|---|
| E1 | The same day's demand is built several times per request: Baker Day 7×, Dashboard 3×, Manager 2×. Each build runs about 7 queries. A memo exists (`demand_review.php:22-28`), but only `index.php`, `manager.php` and `planning_console.php` turn it on. Switching it on for GET requests in `pack_list.php`, `baker_day.php` and `baker_mix.php` is S. | S | `includes/demand_review.php` |
| E2 | Every delivery Confirm re-reads 90 days of fleet history before it replies (`bakery_route_load_refresh_order`). The driver waits on it, and the cost grows with history. Run it after the response, or leave it to the nightly rebuild. | S | `complete_delivery.php:1422-1428`, `includes/route_load.php:914-1078` |
| E3 | The request gate loads all of SF Baker and the customer portal on every request: about 16,000 lines, 68% of startup PHP, only to read three script-name lists. | M (hot `auth.php`) | `includes/auth.php` (gate) |
| E4 | The self-heal beacon POSTs on every staff page view after 3 AM (45–55 extra requests a day). Throttle it per session; don't remove it, because it is the only thing that runs the overnight job. | S | `includes/header.php:55-58`, `includes/daily_order_generation.php` |
| E5 | My Route reads the route stops 3× per view, office flags 3×, and the pickup manifest 2×. The delivery save endpoints open a second DB connection. `SET NAMES` costs a round trip the DSN already covers. | S–M | `driver.php`, `complete_delivery.php`, `includes/database.php:29` |
| E6 | Every header render and every 5-minute build check stats about 490 files to compute the asset version. | S | `includes/client_cache.php:13-54` |
| E7 | `driver_photos` has no index on `delivery_date` or `(customer_id, delivery_date)`. Duplicate prefix indexes exist on `daily_order_items` and `daily_order_assignments`. | S (needs a schema id) | `database/schema/001_baseline.sql` |
| E8 | It is unknown whether Live runs OPcache. That decides whether E3 and the 540 KB Spanish catalog cost about 1 ms or 20–60 ms per request. Check `opcache_get_status()` under the web server. | S | host |

---

## 5. Structure: what makes the next change cheaper

**Registries every change must touch.** Commits since 1 Sep:

| File | Commits | Why it changes |
|---|---:|---|
| `lang/en.php` and `lang/es.php` | 112 each | Every string. 54 and 50 keys are duplicated (the `time_clock` block twice), and parity is tested for only 3 prefixes. |
| `includes/agent_work_map.php` | 80 | Every new suite must be registered, or `run_agent_work_map_tests` fails. |
| `tests/run_schema_compare_tests.php` | 40 | It asserts the next free migration number as a literal, so every migration edits it. |
| `includes/navigation_catalog.php` | 36 | Menu and role lists. |
| `scripts/deploy_manifest.ps1` | 30 | A hand list of root pages. The deploy already ships every root file it finds, so the list is redundant. |

These are the "hot files" in `AGENTS.md`, and they are why three agents conflict. Suggested changes:
- Each suite declares `@covers` in its header, and the map reads it.
- Assert the *rule* for the next migration number (unique, higher than the last), not a literal.
- Drop the redundant deploy list.
- Replace the language layout assertions with a duplicate-key check plus a full key-set check.

**Big files with clean seams.** These are pure moves, with no behaviour change:
- `includes/planning_console.php` has 11,322 lines and 243 functions. None of them mixes SQL and HTML. It splits along its own section markers into core, load, derive, insights, build and one file per lens. A loader keeps the old path. Three test guards read the file by exact name and need a prefix match first.
- `complete_delivery.php` is the delivery-confirmation library (37 functions, 32 SQL statements) living in a page. 14 suites `require` the page to reach it. Move lines 80–1455 to `includes/complete_delivery.php` and turn its 12-case switch into `_action_*` functions, like `includes/standing_orders_manager_actions.php`.
- `includes/sf_baker.php` (4,908 lines) and `includes/manager_phone.php` (2,872) have similar seams.

**POST handling.**
- My Route has 6 actions in 3 blocks, Pack List 9 in 6, Survey 12 in one 377-line block, and Manager 11.
- The pattern to copy: `time_clock.php`, `production_manager.php`, or the Standing Orders trio (page, `_api.php`, `_actions.php`).
- `daily_orders.php` and `standing_orders_manager.js` post to the page and keep duplicate dispatchers beside their `_api.php` files.

**One owner per fact.** There are no shared helpers for:
- the stop and delivery status taxonomy: 50 inline arrays, and `in_transit` is never written;
- "current assignment": seven rules;
- the operating date and time zone: 197 bare `date('Y-m-d')`, and the DB connection never sets `time_zone`.

**Shared UI and JS.**
- `css/base.css` defines `.sf-btn`, `.sf-card`, `.sf-badge` and `.sf-alert`, but few pages use them.
- There are 6 identical private escape helpers, 4 copies of `bakery_portal_status_badge_class`, 12 `escapeHtml` copies and 18 toast helpers.
- Fix: one `includes/ui.php`, plus `window.Bakery` helpers in `includes/shell.js`.

**`function_exists()` as dependency management.** 827 of 1,377 guards wrap functions that are always loaded. Dead fallback copies exist, for example `bakery_driver_chrome_date` in `driver.php` and `nav.php`.

**Tests pinned to source text.** 392 reads of source text in 85 suites, about 156 of them "string is absent" checks. Those pass silently after a refactor moves the code. Fix: a `t_module_source($slug)` helper that reads all of a module's files.

---

## 6. Dead code and surface area

From the dead-code review, which checked links, `fetch` and `action` callers, the deploy manifest and the auth lists against `docs/PAGE_USAGE.md`. Recheck reachability before deleting anything. Classification of the 179 root pages:

| Class | Pages | Lines |
|---|---:|---:|
| Unreachable and unused | 16 | 1,934 |
| Reachable, no recorded use | 100 | 40,381 |
| Used | 56 | 30,133 |
| Ask the owner | 7 | 2,359 |

- **Unreachable, safe to retire** (keep `.htaccess` denies, because deploys never delete files on hosts):
  - pages: `playground.php`, `closeout_radar.php` (+ its 485-line include), `ai_photo_text.php`, `customer_portal_deliveries.php`, `get_driver_orders.php`;
  - API files nothing calls: `driver_assignment_api.php`, `production_center_api.php`, `text_comms_api.php`;
  - one-off probes: `driver_pages_probe.php`, `trace_driver_list.php`, `health_prod.php`, `health_driver.php`, `setup_directories.php`.
- **Never-loaded includes:** `includes/email_utils.php`, `includes/page_probe.php` and `includes/nav_historical.php` (1,453 lines). `includes/database.php` still runs 8 `function_exists('bakery_page_probe_step')` checks on every request.
- **Never-called functions:** about 870 lines. Examples: the old form and table kit in `includes/common_functions.php`, and `redirect`, `sanitize_input`, `format_price` and `generate_token` in `includes/config.php`.
- **Dead front-end files:** `css/driver_overview.css`, `includes/driver_overview.js` and `assets/css/style.css` (2,093 lines). `header.php` also installs a `MutationObserver` for markup nothing emits any more.
- **Gitignored files that still ship:** three root files are gitignored on the laptop, yet the deploy picks up every root `.php` on disk (`generate_invoice_simple.php`, `simple_invoice.php`, `get_customers_no_address.php`). Two suites depend on them and are therefore desktop-only.
- **Media in git:**
  - `uploads/product_photos/catalog/` is 27.7 MB of placeholder photos: 61 unique files, and one image is stored 30 times.
  - 21 walkthrough videos total 15.7 MB.
- **Twenty one-off scripts** nobody references. Several connect to production, for example `scripts/apply_production_*.php`.
- **Ask the owner before removing:**
  - Zazie weekly sheet, special orders and users stay.
  - Which baker home stays: Baker Day or the classic screens. A file flag switches between them.
  - Bot feeds `daily_status_api.php` and `sales_leads_api.php`.
  - The OAuth mail pages, if Live does not use Gmail.
  - `today.php` and `daily_brief.php` as candidates to fold into Manager.

---

## 7. Tests, CI and tooling

- **CI on pull requests runs only the mapped suites** (`--changed-since`). The full gate runs only after merge, and `main` is not protected.
  - 25 of 62 pushes to `main` failed between 6 Oct and 9 Dec.
  - A full run takes about 2 minutes, so running it on every PR is affordable.
  - The owner can add a ruleset that requires the `gate` check.
- **MariaDB in CI, MySQL on the hosts.** MariaDB-only DDL has broken twice (053 → 054, and 121 this week). Have `run_schema_compare_tests` reject `ADD COLUMN IF NOT EXISTS` and similar in new files, and add a MySQL job.
- **Ignored and unignored paths.**
  - On Windows, `.gitignore`'s `*Copy*.php` hides the registered suite `run_education_copy_parity_tests.php`.
  - `.claude/` is not ignored; it holds nested worktrees.
  - The gates lint by walking the disk, which also lints other branches' worktrees (1,902 files instead of 602).
- **Silent passes.** Known failures and conditional skips exit 0 (38 skip sites in 13 suites).
- **A suite rewrites a tracked doc.** `run_characterization.php` rewrites `docs/CHECKPOINT_0C_CHARACTERIZATION_FINDINGS.md` on every run, so every gate leaves a dirty tree.
- **On the owner's Windows laptop, 9 suites cannot pass** (they fail the same way on `main`):
  - 7 start `php -S` through `exec` or need Python;
  - `run_driver_route_ux_tests` needs Node;
  - the Zazie fixture is read with Windows line endings.

  All of these run on Linux CI.
- **"One gate at a time" is prose only.** 21 worktrees share `bakerysf_test`, and no lock exists.
- **Docs that mislead the next agent:**
  - "MariaDB" in `AGENTS.md`, `README.md` and `BAKERY_PRODUCT_CONTEXT.md`;
  - "eight desktop-only suites", when there are seven;
  - language parity described as enforced;
  - the model-window section in `AGENTS.md`, which ended in August.

---

## 8. Security (summary)

Nine findings were reported to the owner directly. This repository is public, so they are not described here.

- **Fixed in #185**, to merge and promote to Live as soon as possible:
  - one critical access-control issue;
  - one high cross-site scripting issue;
  - one medium redirect issue.
- **Needs an owner action outside the code:** one item.
- **Needs owner decisions:** the remaining items. They cover sign-in strength, session revocation when staff leave, edits to invoiced orders (C5), and error text sent to browsers.

---

## 9. Suggested order of work

1. **Today:** merge #185 and promote Staging → Live. Do the owner action from §8.
2. **Before the next promotion:** merge #186.
3. **Review #182.**
4. **Next small packets, one claim each:**
   - E1 and E2: the demand memo on Pack List and Baker Day, and defer the confirm-time route-history refresh.
   - C6 and C7: Daily Brief counts, and the standing-route delete.
   - A store-credit-aware "goods" SQL helper for piece sums (C2).
   - Full CI gate on PRs, plus a MySQL-safety check for migrations (§7).
   - The `.gitignore` fixes, and stop `run_characterization` from writing a tracked file.
5. **Owner decisions:** C3, C4, C5, the dead-page removals in §6, and the baker home.
6. **Structural, one at a time:**
   - move `complete_delivery.php` into `includes/`;
   - split `planning_console.php`;
   - action dispatchers for the used pages;
   - `@covers` headers to take suites out of the hot work map.

---

## 10. How these numbers were measured

1. Load a nightly snapshot into a private `test_*` database. The local app user may create `test_*` databases. `scripts/run_migrations.php` refuses that target, so apply any newer `database/schema/NNN_*.sql` files with the `mysql` client.
2. Serve a worktree with `php -S` through a small router that does three things:
   - defines `bakery_page_probe_step()`, so `includes/database.php` hands it the connection right after connecting, and the router attaches a logging `PDOStatement` class;
   - records `SHOW SESSION STATUS` (`Questions`, `Com_*`) at shutdown;
   - writes one JSON line per request.
3. Sign in by writing a PHP session file (`user_id`, `user_role_slug`, `last_regeneration`, …) into the worktree's `tmp/sessions/`. Send it with `PHPSESSID`.
4. Compare the rendered HTML before and after with 64-hex tokens and `?v=` stamps normalized.

The runtime review also suggests a permanent version: count statements in `includes/database.php` and report them in the existing `Server-Timing` header.
