# Manager command center and route management: program plan

Claim: GitHub issue #289. Branches `claude/route-*`. Worktree on the owner's laptop: `..\bakery-claude-command`. Started 2026-12-23. Update this file at each milestone.

## Where things stand

| PR | Branch | State |
|---|---|---|
| 1. Route writes keep their promises | `claude/route-command-center` | Built and tested; see "PR 1" below |
| 2. Driver out today (split a route, preview, server Undo) | `claude/route-callout` | Not started. Schema `138_route_stop_changes` claimed on #289 |
| 3. Build route plan keeps manual dated moves | `claude/route-rebuild-keeps-moves` | Not started |
| 4. Manager visibility on `manager.php` | to be named | Not started |

Golden Week baseline on `main` 6e50c4b: 8,924 passed, 0 failed, 0 known failures (GW-2 and GW-3 were fixed by #268).

## Ownership (2026-12-23)

- Burst 2 (#257, 23 Grok loops) is merged and closed. #260, #268, #272, #278 and #280 are all merged.
- #285 (another Claude session, "Codebase maturity assessment") owns security, money, speed, dead code and driver JS. It is the single writer for `includes/auth.php`, `config.php`, `header.php` and `agent_work_map.php`. It approved one work-map line for PR 1.
- Stay out of `bakery_dm_unassigned_orders()` in `includes/delivery_manager.php` until #285's dead-code PR merges.
- Lang keys go next to their own prefix, never directly before `ux.stage.demand`. #290 appends there.

## What the audit found (most important first)

The audit was six parallel readers plus a critic, on 2026-12-23. Its full output is in the session scratchpad and is not kept in the repo.

1. **A route-only edit changed production.** Reorder, move and Undo refilled a manager's explicit zero from standing. Every reorder and transfer called `bakery_route_stop_restore_removed_day`. **Fixed in PR 1.**
2. **Transfer and Add stop deleted and re-inserted assignments.** This un-skipped skipped stops, lost notes and ids, and broke recovery cases. **Fixed in PR 1.**
3. **Stale screens overwrote newer work.** A reorder pulled stops back from other drivers. Undo replayed a browser snapshot. The unrouted list stole stores routed meanwhile. The edit modal deleted stops it never showed. **Fixed in PR 1.** Server-side Undo is still open (PR 2).
4. **A standing driver change wrote standing demand** over an all-zero weekday, and **Save as usual** turned one-time stops into weekly routes. **Fixed in PR 1.**
5. **Build route plan wipes every manual dated move** for standing customers. It also refills zeroed routed stops (line ~1164, `bakery_driver_assign_from_standing_routes`). Open: PR 3.
6. **`in_transit` is never written.** Every "on the van" guard is dead code, and there is no packed/loaded stage per stop. Moving a stop after loading tells nobody to move bread. Open: PR 5 (in-day propagation).
7. **Six definitions of "no driver".** Archived-driver stops vanish from Bakery Manager. There is no 15-stop warning on manager screens and no "changes since last look". Open: PR 4.
8. **Four standing editors plus a fifth (`customer_routes.php`) disagree** on counts and order. Owner decision: which to retire. `driver_assignment.php` is the strongest base.
9. **Performance.** The alert bell builds the command center 2+ times per manager page. Driver Assignment is a 171 KB page and recomputes the whole demand review after every move. #285 owns the speed items; coordinate there.

Usage (Live request log, 16 days to 2026-12-23):
- Drivers make most route edits themselves on the phone: 84 prep removes, 25 adds, 37 reorders.
- Driver Assignment had 7 opens. Delivery Manager had fewer than 3.
- The owner uses `drivers.php` (32), `standing_routes.php` (27), `route_summary.php` (32) and `route_manager.php` (17).

## PR 1: route writes keep their promises

Files:
- `includes/driver_assignments.php`
- `includes/driver_assignment_actions.php`
- `includes/driver_assignment.js`
- `includes/standing_route_analysis.php` (seed gate only)
- 5 lang keys
- one work-map test line
- new `tests/run_route_write_safety_tests.php` (52 checks, red on main, green on the branch)
- `tests/run_empty_stop_guard_tests.php`

That last suite changes on purpose. "Move restores standing" became "move keeps the zero and reports it", with source checks that transfer and reorder never call the restore.

Decisions taken (safe defaults, listed on the PR):
- A refill happens only when an order lands on a route for the first time (add, append of an unrouted order, prep add, rebuild).
- Transfer skips skipped (`cancelled`) stops. A failed stop moves and becomes pending.
- Save as usual leaves out stores with no usual route on that weekday, and names them.

## Next steps, in order

1. **PR 2, Driver out today.**
   - Add a "Driver out" action on the Driver Assignment card.
   - Show a preview: per receiving driver, stops before → after, pieces before → after, finish time from `bakery_route_load_report`, and 15-stop warnings. "No change to standing routes" and "no change to demand" are stated, not assumed.
   - Place stops with `bakery_route_load_cheapest_insert` across the active drivers that day.
   - Apply in one transaction with one change-set id.
   - Use table `138_route_stop_changes` (change_set, assignment_id, daily_order_id, from/to driver, from/to position, user, created_at, undone_at) for server Undo: undo only rows unchanged since.
   - Show pieces per driver on cards with `bakery_driver_assignment_goods_pieces`.
2. **PR 3.** The rebuild keeps stops with a manual change row for the date, plus stops whose driver differs from standing, and lists what it will reset before a destructive rebuild. Stop refilling routed zeros in the rebuild.
3. **PR 4.**
   - On `manager.php` Routes: show archived-driver stops with "Move these stops", N/15 per driver, and "changes since yesterday 6 PM" from `operational_events`.
   - In the morning brief: yesterday's cash gap per driver from `money_day.php`.
4. **PR 5.** A per-stop stage read helper (packed vs quantity, loaded by the driver's load row, delivered, invoiced). The move toast says "move N pieces from Van A to Van B" when the source driver is loaded.

## How to resume

```powershell
cd C:\Users\918825809\CascadeProjects\bakery-claude-command\bakery
git fetch origin; git status
php scripts/gate_db_lock.php status
$env:BAKERY_TEST_DB_LOCK_WAIT=900; $env:DB_NAME='bakerysf_test'; php tests/run_route_write_safety_tests.php
```

Run suites one at a time. Golden Week: `php tests/run_golden_week_tests.php`. It resets `bakerysf_test`, so take the lock first.
