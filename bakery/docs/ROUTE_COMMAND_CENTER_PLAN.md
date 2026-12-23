# Manager command center and route management: program plan

Claim: GitHub issue #289. Branches `claude/route-*`. Worktree on the owner's laptop: `..\bakery-claude-command`. Started 2026-12-23. Update this file at each milestone.

## Where things stand (2026-12-23, evening)

| PR | Branch | State |
|---|---|---|
| 1. Route writes keep their promises | `claude/route-command-center` | **#295**. CI green; reviewed; ready to integrate; not merged |
| 2. Driver out today (split, preview, server Undo) | `claude/route-callout` | **#296**, stacked on #295. Schema `138_route_stop_changes`; reviewed and fixed; browser-checked |
| 3. Build route plan keeps hand moves | `claude/route-rebuild-keeps-moves` | Stacked on #296; opened after #296 |
| 4. Manager visibility on `manager.php` | not started | #285 confirmed there is no overlap in `manager.php`, `manager_phone.php` or `morning_brief.php`. The bell's double build is unclaimed |
| 5. Loaded/packed stage propagation | not started | |

Golden Week: 8,924 passed, 0 failed, 0 known failures on `main` and on every branch tip.

Merge order: #295, then #296 (retarget it to `main` first), then PR 3. Schema 138 must be applied on Staging and Live before Driver out's history and Undo work. The code runs without it.

Reviews: each PR had an adversarial review (reviewers plus verifiers), and every confirmed issue is fixed. The deepest lesson:
- MySQL runs REPEATABLE READ, so the first plain read in a transaction fixes its snapshot.
- Route writers read "who holds this" before the transaction, take the driver lock first, then use locking reads for anything that decides a write.
- `bakery_driver_route_mutex()` (lowest driver id first) plus `bakery_driver_lock_orders()` give one lock order everywhere.

Known: `run_demand_self_heal_tests` fails 1 header check on Windows only (backslash paths in `get_included_files`). Linux CI passes it, and #285 has a test-only fix open.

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

1. **Merge.** Once the owner OKs it, merge #295 then #296, and open PR 3 against `main`.
2. **PR 4: manager visibility** in `manager.php` (admin desktop Routes board, about line 347):
   - list drivers holding stops on the date even if archived, with a badge and "Move these stops" (link to `driver_assignment.php?date=` with the Driver out panel);
   - N/15 per driver from `bakery_route_load_settings()['max_stops']`;
   - a "Changes since 6 PM yesterday" card from `operational_events`;
   - yesterday's cash recorded vs turned in per driver on the morning brief, via `money_day.php`.
3. **Bell speed (optional).** `staff_alerts_api.php` builds the command center twice per manager page.
4. **PR 5: loaded/packed stage.**
   - `in_transit` is never written.
   - Derive a per-stop stage from `driver_loads` and `pack_progress`.
   - When a moved stop's source van is loaded, the move toast should say which pieces go from van A to van B.

Owner decisions still open:
- Save as usual skips one-time stops. Is that the right default?
- Should Driver Assignment open on today before the D-1 cut-off?
- Which of the four route boards to retire (`driver_assignment.php` is the strongest base)?
- Are an archived driver's stops "no driver"?

## How to resume

```powershell
cd C:\Users\918825809\CascadeProjects\bakery-claude-command\bakery
git fetch origin; git status
php scripts/gate_db_lock.php status
$env:BAKERY_TEST_DB_LOCK_WAIT=900; $env:DB_NAME='bakerysf_test'; php tests/run_route_write_safety_tests.php
```

Run suites one at a time. Golden Week: `php tests/run_golden_week_tests.php`. It resets `bakerysf_test`, so take the lock first.
