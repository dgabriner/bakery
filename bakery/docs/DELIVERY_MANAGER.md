# Delivery Manager

`delivery_manager.php` is where the person who runs deliveries works from. It answers four questions on one page:

1. What did the routes actually do, against what should have happened?
2. What should change, and how much time does each change save?
3. What does the manager know that the numbers cannot see?
4. What happened before, and did past changes help?

Administrators and managers open it. It is the home of the administrator's Driver Manager mode, the first Delivery link in the manager's More menu, a button on the Bakery Manager driver board (with the open suggestion count), and a link on the phone Routes tab.

| Piece | File |
|---|---|
| Page (GET renders, POST acts then redirects) | `delivery_manager.php` |
| Engine, loaders, writers | `includes/delivery_manager.php` (`bakery_dm_*`) |
| Drag and arrow reorder, confirms, rule form | `includes/delivery_manager.js` |
| Styles (`dm-` prefix, tokens) | `css/delivery_manager.css` |
| Nightly refresh | `scripts/delivery_manager_suggestions.php` |
| Tables | `database/schema/130_delivery_manager_routes.sql` |
| Tests | `tests/run_delivery_manager_tests.php` |
| Strings | `delivery_manager.*`, `page.delivery_manager`, `nav.item(_desc).delivery_manager`, `mode.bar.delivery_manager`, `manager_phone.delivery_manager`, `manager_phone.open_dispatch`. Dispatch keys stay listed for Integration; until those catalog rows land, Today and the Routes card use English and Spanish fallbacks. |
| Agent mission | `delivery-manager` in `includes/agent_work_map.php` |

## Tabs

| Tab | `view=` | What it shows | What it changes |
|---|---|---|---|
| Today | `today` (default), `date=`, `tab=today` | The 5–7 AM dispatch check (orders with goods and no driver, routes over the stop limit, routes still on archived drivers, drivers who have not started, drivers gone silent), the day in numbers, then one card per driver: first and last stop, real time, planned time, ETA and late risk on each open stop, a copyable late note in Spanish and English, how closely the driver followed the planned order, a small map, each stop's planned and real position, arrival, time window and flags, and regular stops that are on no route. For today or a later built route, a better order for the remaining stops. Links to every other delivery screen for the date. The page polls `delivery_manager.php?tab=today&format=json` every 60 seconds while the tab is visible, and asks before reloading if a count changed. | Assign an unassigned order (`bakery_driver_assign_orders` then `bakery_driver_reorder_remaining_stops`). Reorder a built route's remaining stops (`bakery_driver_reorder_remaining_stops`). |
| Suggestions | `suggestions`, `kind=order|driver|store` | Open suggestions, highest first, each with before and after, the minutes, the evidence and how sure the drive times are. | Apply, Not now (two weeks), Don't suggest again (with a reason), Mark reviewed for advice. |
| Set routes | `routes`, `day=1..7`, `optimize=driver` | Each driver's regular route for one weekday with the projected arrival, drive and stop minutes, windows and lateness, plus stores that have a regular order that day but no route. "Find the best order" previews the optimizer's order. | Reorder (drag or arrows, then save), move a store to another driver, take a store off the day, add a store where it fits best. Each can also change routes already built for later dates. |
| History | `history`, `weeks=4|8|12` | Per driver and weekday: routes, average stops, delivered share, real against planned time, on-time share, how often the plan was followed. Then route by route, and the change log with the real time before and after each change. | Nothing. |
| What we know | `knowledge` | The manager's rules, hidden suggestions, and the time model settings. | Add or remove rules; bring back a hidden suggestion. |

## Time model

The page reuses `includes/route_load.php`, the same model behind the route load warning on Driver Assignment:

- A stop takes the manager's override, else its learned median (arrival photo to delivery photo or confirmation), else the default (20 minutes).
- A drive between two stores takes its learned median once there are enough samples (3), else a straight line at the configured speed (15 mph), else the default (15 minutes).
- A route starts at the driver's usual first visit for that weekday (median of the last 8 weeks), else the Route load start (8:00 AM). With a "where routes start" rule, the first drive counts from there.
- Arrive-by and arrive-after come from the customer record, tightened by the manager's rules. Arriving early waits; arriving late is late.

Those settings are changed on Driver Assignment (the route load panel), not here.

## Suggestions

`bakery_dm_suggest()` is pure: it takes the model, the standing routes, the regular orders, the last 56 days of routes and the active drivers, and returns suggestions. Nothing is written until a manager applies one.

| Kind | When | Applies by |
|---|---|---|
| `follow_rules_order` | A route's order breaks a first, last or before-another-store rule. | New stop order |
| `faster_order` | The optimizer saves at least 8 minutes (or 5% of the route) without making a stop late. | New stop order |
| `on_time_order` | A different order is not shorter but gets a late stop there in time. | New stop order |
| `match_actual` | Over at least 3 routes the driver followed the planned order less than 70% of the time, kept their own order at least 75% of the time, and their order is no slower. | New stop order (the drivers' order) |
| `late_window` | A store was reached after its arrive-by time (5 minutes grace) on half or more of at least 3 visits, and no order suggestion already fixes it. Applies when moving that store earlier fixes it; otherwise it is advice. | New stop order or advice |
| `follow_rules` | A keep-with-driver rule names another driver, or the route's driver is on an avoid rule. | Move the store |
| `usual_driver` | Another driver made at least 70% of at least 3 visits. | Move the store |
| `route_store` | A store has a regular order that day but no route. Goes to its usual driver, else where it adds the least time. | Add the store |
| `better_driver` | Moving a store to another driver saves at least 15 minutes of driving and stop time, without overloading or making that route late. | Move the store |
| `balance` | A route finishes after the limit or has too many stops; a store fits another route at no extra time. | Move the store |
| `inactive_stop` | An inactive store is still on a regular route. | Take the store off the day |
| `repeat_misses` | A store was skipped or not delivered on 3 of the last 4 routes that weekday. | Advice |

Moves are measured in driving and stop minutes, not clock time, so a stop slipped into the wait before an afternoon window is not counted as free. The optimizer is deterministic: it tries the current order, a nearest-next order and a deadline order, improves each with the best single move per pass, and breaks ties toward the order closest to the current one, so drivers see the smallest change that does the job. Pins and before-rules are hard limits; a locked route gets no order suggestion.

All thresholds live in `bakery_dm_thresholds()`.

## The ledger and "regularly"

`delivery_route_suggestions` keeps each suggestion under a stable key (kind family + weekday + driver or store), so decisions stick:

- open: listed; it carries a New badge for its first day;
- snoozed: Not now, back after 14 days;
- dismissed: Don't suggest again, with the reason, until someone brings it back under What we know;
- applied: done (it reopens only if the same change becomes worth suggesting again);
- expired: it no longer applies.

Suggestions refresh in three ways, and each refresh is logged in `delivery_route_refreshes`:

1. Opening Today or Suggestions does **not** run the engine. If the last refresh is over 6 hours old or a standing route, rule, time setting or customer changed (`bakery_dm_signature`), the page shows "refreshing…" and a background POST runs the engine under a lock so two refreshes cannot overlap.
2. The Refresh suggestions button.
3. Nightly: `scripts/delivery_manager_suggestions.php` (see `docs/CRON_KIT.md`). Live file promotion does not copy `scripts/`, so on Live the background refresh is the path until the script is on the host.

`bakery_dm_signature` hashes every standing-route and rule row in PHP. It does not use `GROUP_CONCAT`, which MySQL cuts off at 1024 bytes by default.

## Writes

Every route change goes through the existing writers:

| Change | Writer |
|---|---|
| Regular stop order | `bakery_standing_route_save_order` (moved out of `drivers.php`, which now calls it) |
| Regular driver for a store and day | `bakery_standing_route_save` |
| Built route order | `bakery_driver_reorder_remaining_stops` |
| Built stop to another driver | `bakery_driver_transfer_assignments` |
| Unassigned dated order onto a driver | `bakery_driver_assign_orders` (append), then `bakery_driver_reorder_remaining_stops` |

Dated beats standing. A regular change reaches routes that are already built only when "Also change routes already built" is ticked, only for later dates within 8 days, and never moves a delivered, skipped or at-the-door stop. One-off and carried stops keep their places. A suggestion whose route changed since it was made is refused ("The route changed…"), never half-applied. Every change is logged in `delivery_route_changes` with the order before and after and the planned minutes.

## Manager knowledge

`delivery_route_rules`, one row per rule, optional weekday:

| Rule | Effect |
|---|---|
| First stop, Last stop | Pins the store in any order the engine proposes. |
| Arrive by, Arrive after | Tightens the store's time window. |
| Always this driver, Never this driver | Steers driver suggestions; a conflict becomes a suggestion. |
| Before another store | Keeps one store ahead of another. A loop is refused. |
| Lock a driver's order | No order suggestions for that driver. |
| Note | Shown with the rules; for what the team should know. |
| Where routes start | The start point for the first drive. Only one is active. |

## Today dispatch defaults

These stay easy to change in `bakery_dm_thresholds()`:

- A route over 15 stops is a warning (`stop_limit_warning`; the live limit still comes from Route load `max_stops`).
- A driver with no clock-in and no app activity is "not started" 20 minutes after their usual start (median of the last 4 same weekdays).
- A driver with open stops and no close, photo or ping for 45 minutes is silent.
- Assign never runs without a tap. Late notes are copy-only; the server sends nothing.
- Today no longer builds the Daily Run strip. Opening Today stays a dispatch board; the strip needed the whole Daily Run, which this page no longer builds. Daily Run itself is still the place for the stage strip.
- The 60-second poll does not reload the page. If a count changes, Today shows “New changes. Tap to update.”
- After a background suggestion refresh, “Refreshing suggestions…” hides. The new suggestion count appears on the next view.

## Known limits

- The map is a sketch from stored coordinates, not a road map; stores at one address fan out around it.
- Drive times between stores with no shared history are straight-line estimates; each suggestion says how sure its drive times are.
- The staff alert digest does not mention route suggestions yet.
