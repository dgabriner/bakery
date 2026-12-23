# Planning Console

`planning_console.php` is the place to run the delivery and bake plan from. Version 2 (section 0) puts five lenses on one URL: Today, Week, Plan, Kitchen and Results. The Week lens is the original read-mostly board: customers grouped by zone, their standing and dated orders, the driver for each day, what happened on past days, and what is coming in the next seven. Administrators and managers open it from Manager Mode, More, Workday (after Daily Orders), or from the catalog under Orders & Customers.

| Piece | File |
|---|---|
| Page script (GET only; JSON when `part=` is set) | `planning_console.php` |
| Loaders, derivations, rules, renderers | `includes/planning_console.php` (contract and requires) loads 16 parts in section order: `planning_console_config`, `_links`, `_loaders`, `_derive`, `_lens_derive`, `_cells`, `_rows`, `_insights`, `_build`, `_gaps`, `_render`, `_render_page`, `_lens_today`, `_lens_plan`, `_lens_kitchen`, `_lens_results` (all `includes/planning_console_*.php`) |
| Drawer fetch, in-page actions, filters, phone day switch, carry fragment | `includes/planning_console.js` |
| Styles (`pc-` prefix, tokens, dark mode) | `css/planning_console.css` |
| Tests | `tests/run_planning_console_tests.php` |
| Strings | `planning_console.*`, `page.planning_console`, `nav.item(_desc).planning_console` in `lang/en.php` and `lang/es.php` |
| Return target | `return=planning.<lens>.<D>` in `includes/operational_exceptions.php` (lens and date optional, both validated) |
| Admin home | On a computer, Full Admin's home is the console (`bakery_admin_workspace_mode_home('full')` in `includes/admin_workspace_mode.php`, same user-agent check as the request log). On a phone it stays the Operations Dashboard. Driver Manager and Production Manager keep the console and list it first in More. Bakery Manager and the Operations Dashboard link to it. |
| Agent mission | `planning-console` in `includes/agent_work_map.php` |

## 0. Version 2: one URL, five lenses (Dec 2026)

The owner asked for the console to be the place they run the whole system from. That means three things in one page:
- how the bakery did;
- what is promised for the next weeks, regular and one-off;
- what the kitchen has to make.

Version 2 keeps one URL and adds a `lens` parameter. Each lens answers one question and loads only what it shows.

| Lens | `lens=` | Question it answers | Date nav step |
|---|---|---|---|
| Today (default) | `today`, or missing or unknown | Did yesterday close? Are today and tomorrow covered? What do we bake tonight? | 1 day |
| Week | `week` | Who gets what from whom, last 7 and next 7 days. This is the v1 board, unchanged apart from the fixes below. | 7 days |
| Plan | `plan` | The next 4 weeks: on the books against the standing forecast, holidays, capacity, what is coming up, and the standing book. | 7 days |
| Kitchen | `kitchen` | What the orders say to bake against the kitchen list (Laura's list), then per bake run by line, dough and product, beside what was recorded. | 1 day |
| Results | `results` | How the last 12 weeks went: volume, money, closing, drivers, product lines, customers and data trust. | 7 days |

**Shared chrome:**
- a compact header and the date nav;
- the trust chip, a `<details>` holding the old banner sentence;
- a sticky lens bar whose links carry `date`, `zone`, `driver` and `q`;
- a "How to read these numbers" `<details>` on Week and Results.

The zone, driver and search form, the span toggle and the view toggle belong to Week only. Self links keep `lens`, `q` and `state`. `lens=today` is the default and is left out of links.

**The rail per lens** (`bakery_planning_lens_rules`):

| Lens | Rules shown |
|---|---|
| Today | R1, R2, R3a and R4 for dates up to D+1, T15 and NG |
| Week | all |
| Plan | R3a, R3b, R5, T10, R6, R7, R8, R10, R11, R12, T21, I9 and NG |
| Kitchen | none (full width) |
| Results | R1, R5, T10, R6, R9, I9 and T21 |

Below 1024 px the rail follows the lens.

**Windows per lens** (`bakery_planning_window($D, $span, $today, $lens)`):
- Plan reads orders and the series to the end of a 4-week grid that starts on the Monday of D's week.
- Kitchen reads lines to D+9, because a Friday run on D+6 covers Monday.
- Results starts its model on the Monday 12 weeks before D's week.
- Every lens except Week uses D..D+6 for the matrix data the rail needs.

**Extra reads per lens:**

| Lens | Reads |
|---|---|
| Today | product meta (L11) |
| Plan | product meta, last stored line price per customer and product (L12) |
| Kitchen | product meta with batch yields; the plan commits and the kitchen list in one read; inventory-day sums (L14). The list and yield schema checks run on this lens only. |
| Results | product meta, pieces per date and product line (L13) |

Carries are left out of every one of these reads. The B7 test holds every lens to 20 queries. Measured on the 2 Dec mirror: Week 16, Today 17, Plan 18, Kitchen 19, Results 18.

**Plan lens work lists (loop 08).** The Plan lens opens with three lists built from data the page already loaded, so they add no query:
- **Gaps, next 7 days.** Dates before today are not listed; a past D links to Plan at today. "Order, no driver" follows R3a: kind `route` offers Route it, kind `drop` offers Drop (`save_order` quantity 0 for every standing product that weekday). A dated order already generated, or a dated order set to 0, links to Driver Assignment. "Driver, no order" keeps Standing Routes and Standing Orders links only.
- **7-day generation check.** Standing customers expected vs dated orders generated. A day with missing stops is called out. A date after the horizon reads "not generated yet", never missing. The drawer still uses `bakery_planning_date_not_generated`, now backed by `bakery_planning_date_generation_counts`.
- **Data to fix.** R11 counts open lists of standing routes with no stop order, stores with no map point or zone, inactive stores with standing, and duplicate routes. Each row links to Standing Routes, Customers, Zones or Standing Orders.

The Week customer row and the drawer show "Last confirmed delivery" for a lapsed store, with the standing pieces a week still on the books. Results adds an ordered / kept / credited table per customer and weekday, sorted by the lowest keep rate; fewer than 8 closed stops is marked "few deliveries".

### 0.1 Vocabulary

The console uses these words the same way everywhere.

| Word | Meaning |
|---|---|
| order | A dated `daily_orders` row. Carried copies are counted apart and never in a total. |
| stop | A routed order: an order with a driver assignment. |
| unrouted | An order with no driver. It is still baked, so it is in the kitchen numbers, flagged. |
| planned | An order past the generated horizon (or on a date not generated yet) with no driver, whose customer has a standing driver that weekday. Generation will route it. Shown with a dashed chip, not the red "no driver". |
| closed | Driver-confirmed or delivered in the app. A day or driver with stops and nothing closed reads "Not recorded", never 0% and never green. |
| on the books (committed) | Dated orders on a generated date. Money is the stored line prices. |
| forecast | Standing used where no dated order exists yet: after the horizon, or on a date the generator has not filled. Shown with "≈" and a dashed chip. Money is "≈$" from each customer's last stored line price for that product, never the catalog. Unpriced pieces are counted and shown. |
| missing | Standing pieces on a generated date with no dated order. Not baked and not counted; flagged. |
| empty shell | An order with no lines that is not fill-blocked. Like Daily Production, it counts its standing pieces, labelled apart and shown as forecast (≈), since nothing is on the books for it yet. It is not a "route stop with no pieces" and not a gap in the standing book. |
| band (likely extras) | The median off-standing pieces of the last 4 clean same weekdays. Shown beside a forecast, never added to it. |
| reliability | How far the standing book has been from what was ordered over 8 clean same weekdays. "Firm" is under 3%, "usually holds" under 8%, "extras likely" otherwise. |
| own max | A driver's most routed stops on one clean day in the last 56 days. Above it is marked in the warn tone. |
| upper limit | The `max_stops` route setting (15, set in Driver Assignment's route settings). The owner reads it as the most stops one driver should carry. Above it is flagged in the bad tone on Today, Plan and the Week footer. Today and Plan never flag a past day; the Week footer flags every day it shows, as in v1. |
| cut-off | Order changes close the day before delivery, with exceptions. The console already locks today ("on the road"); Today's tomorrow card and tomorrow's drawer say changes close today. A note, never a lock. |
| kitchen list | Laura's list: the targets saved in Production Center for a delivery date (`production_plan_items`, in pieces). A product with no row is "not on the list", never 0. A saved 0 is a 0. |
| batch units | Pieces said in the kitchen's own unit (gallons of dough, trays, barras) from `product_pack_yields`, the same yields Production Center uses to read a kitchen list. Shown only where a yield exists. |
| history figures | Own max, likely extras and reliability are read before today in every lens, whatever D is, so a future D shows the same figures. Orders and photos load from min(D, today). A D far in the past reads them up to the end of its own window. |
| bake run | One bake date for one family, covering 1 to 3 delivery dates (`includes/production_cadence.php`). The daily family bakes Mon for Tue through Thu for Fri, and Fri bakes Sat, Sun and Mon. Sour Flour bakes Tue for Wed to Fri, Fri for Sat and Sun, and Sun for Mon. |
| clean date | A past date with orders recorded and not under-recorded. Only clean dates feed typical, bands, own max and reliability. |

### 0.2 The demand rule (`bakery_planning_demand_for_date`)

This rule is shared by Plan, Kitchen and Today. It applies per customer per delivery date, and dated beats standing:
1. A carried copy counts apart and in no total.
2. A dated order with pieces counts its stored lines, routed or not. Unrouted and removed-but-open orders are flagged.
3. An order emptied to 0 (a staff skip, or lines set to 0) wins over standing and counts 0.
4. An empty shell counts standing, labelled apart, on the forecast side.
5. With no order:
   - a past date counts nothing;
   - a generated date counts the customer as missing;
   - a forecast date counts standing, if the customer is active, not absent, and has standing pieces that weekday.

Route-only stops (a standing route with no standing pieces) forecast 0.

A bake that covers more than one delivery day lists each night's pieces, then labels the sum as the cycle total. Compare one night with Baker Day for that same delivery date. On the books, standing forecast and empty-order pieces stay separate numbers.

**Where Production differs.** `bakery_planning_kitchen_runs` splits pieces by family through each product's line. It never calls `bakery_production_bake_list`, `bakery_operating_demand_*` or `bakery_demand_review_build`, because they can run DDL on GET. Daily Production can differ for two named reasons:
- it also counts carried copies;
- it fills 187 Pan Dulce pieces for route-only stops with no order (`demand_review.php`). On clean weeks that fill was about six times what those stops actually ordered.

### 0.3 Owner answers (3 Dec 2026)

| Question | Owner's answer | What the console does |
|---|---|---|
| Which number does the bakery bake to? | Sour Flour bakes close to its orders. Pan Dulce runs on Laura's list, which stays. The aim is to show what the orders say the kitchen would need beside her judgement, not to replace it. | Kitchen opens with "Orders vs the kitchen list" (0.4). |
| Is anything made ahead? | Yes: cookies, puercos and others are made one day for several days ahead. | The comparison shows the next 3 delivery days, how far each list quantity lasts, and names an earlier list a product sits on. |
| Are holidays closed days? | No. The bakery does not really close; there may be production breaks, which the owner will name. | Holiday flags and R10 are information, not warnings. |
| What is the edit cut-off? | The day before delivery, sometimes adjusted. | Today's tomorrow card and tomorrow's drawer say changes close today. Today stays locked as before. |
| Should managers see money? | Yes, dollar totals wherever they fit. | The console already shows stored money; the manager phone is a follow-up outside this claim. |
| Where does billing happen? | Most Pan Dulce is cash on delivery. Some invoice accounts need to work better. | Follow-up, outside this claim. |
| Is `max_stops = 15` a limit? | An idea, likely an upper amount. | Above 15 is flagged in the bad tone; above a driver's own max stays a warn. |

**Still open:**
1. Are unrouted orders baked? The console counts them in Kitchen and flags them. None of the 673 checked was delivered, and they hold 19 to 22% of pieces.
2. Marcos and Sergio carry 18 to 26 standing stops on most days (own max 26 and 25), so the 15 limit flags most of their days. Is 15 the real limit, or should the route setting move to about 25? The setting is in Driver Assignment's route settings, and every flag follows it.
3. Which days are production breaks? There is no closed-day calendar yet; it needs a schema id.

### 0.4 Orders vs the kitchen list (Kitchen lens)

For the bake on D, one table per run (`bakery_planning_kitchen_list_model`, pure):
- The daily run (Pan Dulce and the other daily lines) shows when it has orders or a list. A Sour Flour run shows only when something of it is on the list. When D has runs but none to compare (a Sunday, when only Sour Flour bakes), the section says so instead of "no bake runs".
- **Orders say:** the run's delivery days, on the books and forecast apart, from the demand rule (0.2). Under it, the same in batch units.
- **Orders, next 3 days** (`kitchen_ahead_days`): the first delivery day and the two after, for products made ahead.
- **Kitchen list:** Production Center's saved targets for the run's delivery days. Production Center saves one delivery day at a time. If none is saved, the table still shows what the orders say the kitchen would need, with a link to Production Center. A product with no row reads "Not on the list", or "On the Tue Dec 1 list" when it sits on one of the two lists before.
- **Days with no list yet:** a delivery day of the run with orders for the family and no list saved is named above the table ("No kitchen list for Sun Dec 6"). A day with no orders needs no list. A product with orders on such a day reads "List for some days only" instead of a difference, so a missing day is never read as a list of 0.
- **List minus orders:** signed pieces. When the list runs short on one of the run's own days still ahead, the difference and Lasts are marked in the warn text colour, never red: the kitchen may know better.
- **Made ahead:** a product whose row is below the day's orders (often a saved 0, since Production Center does not take blanks) and that sits on one of the two lists before shows that list ("On the Tue Dec 1 list") in Lasts, with no shortfall mark.
- **Lasts** (`bakery_planning_kitchen_lasts`): how far the list quantity goes against the orders day by day, from the first day with a list, up to 7 delivery days (`kitchen_lasts_days`). It reads "Through Sat Dec 5", "Short on Fri Dec 4", "Past Wed Dec 9" or "No orders through ...".
- **Batch units:** gallons keep one decimal, and two under 0.1 ("0.03 gal"), so a real order never reads as 0.
- A dough row (2 or more products) sums gallons only when every product in it counts in gallons, and shows list minus orders only when every product with orders is on the list.

On the 3 Dec mirror the list is saved for 19 and 20 Nov only, and for 20 Nov it holds 5 of the 31 products with orders. Conchas: orders 694 against a list of 1,494 (+800, lasting through Fri 20 Nov). Grajea, Guayaba and Nuez sit below the day's orders.

## 1. Why there is a new root page

The owner asked for one place to see who gets what, from which driver, last week, what is typical and the week ahead. That request overrides the standing rule against new root pages. Before this page the same questions needed `customer_routes.php`, `customer_schedule.php`, `customer_overview.php`, Daily Orders, Driver Assignment, Route Summary and Standing Routes side by side, and none of them left carry-forward copies or the late-October recording gap out of their numbers.

The console supersedes the read views of `customer_routes.php`, `customer_schedule.php` and `customer_overview.php`. Those pages stay as they are in this PR. Redirecting or retiring them, and routing their duplicate `update_driver` writers through `bakery_standing_route_save`, is a later loop.

Production does not read this plan yet. The console shows delivery numbers, not the bake list.

## 2. Windows relative to the focus date D

D is the `date` parameter (strict `Y-m-d`, clamped to today-180 .. today+60, default today). All windows are computed by `bakery_planning_window` and `bakery_planning_hist_end`.

| Window | Dates | Feeds |
|---|---|---|
| Matrix, `span=next` | D .. D+6 | Matrix columns, cells, row "next expected" |
| Matrix, `span=last` | D-7 .. D-1 | Matrix columns, cells |
| Strip | D-7 .. D+6 (14 cards) | Strip cards and flag chips |
| Model | D-84 .. D+6 | The one order-level query (L6): typical, history, close-out, lapse, usual driver, cells |
| Photos | D-56 .. min(D+6, today) | Last-delivery thumbnail, lateness, visit state |
| History end | min(D-1, today-1) | Every rule that looks back (T1, R1, R3a/b, R5, R6, R9, I9, usual-driver mix). A future D never counts days that cannot be closed yet as unclosed. |
| Horizon end | today + `bakery_demand_horizon_days()` - 1 (today+6) | `missing` inside, `forecast` beyond |
| Close-out | the 7 days before D | Trust banner (T1) and per-driver close-out (R1) |
| Lapse | routed stops D-56 .. D-1, confirmations D-28 .. D-1 | R5 |
| Sell-through and fill rate | D-84 .. D-1 | R6, R3b |
| Holidays | D .. D+13 | R10 |

Weekday is ISO everywhere: `date('N')` in PHP, `WEEKDAY(d)+1` in SQL, and standing day 0 is normalised to 7.

## 3. Cell resolver

`bakery_planning_cell` is pure. It builds the same customer array `bakery_demand_review_classify_customer` uses, so `base` is exactly what Daily Orders would call the day, then applies the console precedence. First match wins.

| State | Rule | Look |
|---|---|---|
| `inactive` | customer inactive and date >= today | grey, struck through |
| `skipped` | skip row, or a range/week pause with no order, or a fill-blocked order with 0 dated pieces | grey |
| `removed_open` | removal row, dated pieces > 0, no assignment | red outline |
| `carry` | the order is a carry-forward target | purple, "carried from :date" |
| `unrouted` | effective pieces > 0 and no driver | red |
| `missing` | base `missing_daily`, today <= date <= horizon end | amber |
| `forecast` | base `missing_daily`, date > horizon end | neutral, standing pieces, no $ |
| `not_recorded` | base `missing_daily`, date < today | hatched grey, never 0, never green |
| `changed` / `one_off` | base | blue |
| `route_empty` | driver present and effective pieces 0 | hollow |
| `none` | no order, no standing pieces, no route (added in code: the matrix shows customers on days they get nothing) | blank |
| `empty` | base `empty_daily` (an order with no billable line) | hollow grey |
| `matches` | otherwise | green tint, only when date >= today |

Driver resolution is dated beats standing: a non-cancelled assignment wins; with no order the standing route driver is used; an order with no live assignment (none at all, or only skipped ones) has no driver and shows the standing driver as a ghost chip (`ghost_standing`).

**Outcome overlay** (date < today and an assignment exists): delivered or confirmed is solid; failed is red; otherwise `bakery_route_stop_visit_state` decides from the status and that day's photos (arrival from before photos, proof of delivery from After or Receipt photos). `arrived_not_closed` keeps its own class. Pending, in transit and rescheduled become `not_recorded`. A past `matches` cell renders with `pc-cell--past` plus its outcome class and is never green; `data-state` stays `matches` so the filters still work.

**Lock** (`bakery_planning_lock`), first match: inactive, past, today, carry, skipped, paused, advanced (`bakery_demand_review_is_advanced_status`). A cell is editable only when no lock applies, so dated writers are offered for tomorrow onward only.

## 4. Deliberate differences from `bakery_baker_day_customer_routes`

The console resolves the driver per customer and date itself instead of calling the baker-day helper. On a date with no cancelled assignment, no removal and no dated order lacking an assignment, the two agree (a parity test pins this). They differ on purpose in three places:

- **Cancelled assignments are ignored.** Every assignment join filters `COALESCE(delivery_status,'pending') <> 'cancelled'` and picks one row per order with `MIN(id)`.
- **A removal beats the standing fallback.** A customer taken off the route for a date is `removed_open` (when the order still holds pieces), not quietly put back on the standing driver.
- **A dated order with no assignment is unrouted.** The standing driver shows as a ghost chip, not as the driver of record.

**Today's driver cards count Manager's stops.** On the Today lens, for D and D+1 only, each driver card's stops, pieces and closed come from one set: the rows `bakery_manager_phone_driver_stops` returns (through `bakery_planning_load_manager_stops`). Every assignment row on that date is a stop, as on Manager: a skipped stop, a skipped row left on the old driver after a move, and a carry-forward target all count. A moved order therefore shows on both drivers' cards, as on Manager. Pieces are each row's order's non-credit pieces from L6; closed is delivered or confirmed and never a skipped row. Nothing else changes: the grid, footers, strip, insights, the usual-driver mix and the own-max ceiling still use the live assignment above. The 15-stop cap and "above own max" flags on those cards still compare live stops only (`cap_stops`); whether skipped stops should count there is an owner decision.

## 5. Data-trust rules

- **Carry exclusion.** Orders that are active carry-forward targets (`route_carry_forwards` with outcome carried or restored) never enter pieces, ordered value, stops, close-out, typical, the usual-driver mix or any rule count. The one exception is the Today driver cards, which count them as Manager does (section 4). They show as their own `carry` state and in the strip's carry chip, and they are never editable.
- **Under-recorded days.** A past date is under-recorded when non-carry orders with pieces are fewer than 0.8 times today's active standing customers for that weekday (`bakery_planning_is_under_recorded`). Measured on the Live mirror for D = 2026-12-01: clean dates score at least about 0.82; the 29 Oct to 16 Nov gap scores 0.00 to 0.74. Fri 30 Oct scores 1.08 (its 5,271 pieces equal the Friday standing book), which is harmless. Under-recorded days are hatched in the strip and the sparkline and left out of the typical baseline.
- **Typical** is the median of up to 8 recent clean dates for that weekday in D-84 .. D-1. With fewer than 3 the strip says "too few clean days" and shows no number.
- **Not recorded is never 0.** A missing column comes back as NULL and renders as `route_health.not_recorded`. Hatched sparkline weeks are null and drawn full height with `pc-spark__na`, never as a 0 bar. A past strip day with 0 stops shows "not recorded", never "0 of 0", and confirmed $ appears only when it is above 0.
- **Trust banner (T1).** When fewer than 80% of non-carry routed stops in the 7 days before D were closed in the app, a banner sits above everything and kept, trend and lapse figures carry a "partial" tag.
- **Money.** Ordered value is the stored `SUM(quantity * unit_price)` of non-credit lines. Confirmed value is `delivery_order_total` (or `total_amount`) only when `delivery_confirmed_at` is set. Cash is `amount_collected`. The console never reads `products.price` or `line_total`, and store-credit lines (`is_store_credit = 1`) are left out of pieces and value. Days after the horizon show standing pieces only, never $.
- **Origin.** Every customer query applies `bakery_sfb_ops_origin_clause`, so synthetic SF Baker customers never appear.

## 6. Panel, source and query cost

| Request | Queries | Source | Measured |
|---|---|---|---|
| Page | L1 customers, L2 zones, L3 drivers (plain SELECT, never `bakery_get_drivers`), L4 standing routes, L5 standing lines, L6 orders (D-84 .. D+6, one row per order), L7 lines (matrix dates), L8 absences, L9 photo days, route load settings, plus `bakery_route_load_report` only when D >= today and assignments exist on D | `bakery_planning_build` | Test budget 20; measured 16 on fixtures. Live mirror: L6 147 ms over 3,282 rows, lines 10 ms, photos 3 ms, standing 5 ms, absences 1 ms |
| Drawer (`part=drawer`) | L1, L3, L4, L5, L6, L7, L8, L10 drawer photos, skip undo ids | `bakery_planning_drawer` | Test budget 12; measured 8 |
| Carry fragment (`part=carry`, today only, on click) | the `pan_carry.php` readers for today's stops, following the real-miss rule | `bakery_planning_carry_exposure` | lazy, bounded by today's stops. Open stops no longer count; only a not-delivered stop or a manager request. |

The page never runs Daily Run, `bakery_demand_review_build`, readiness or any generation. It never calls `bakery_customer_delivery_state` or `bakery_get_drivers` (both can run DDL), `bakery_standing_route_store_analysis` (carry-polluted history), `bakery_billing_store_credit_product_id` (can INSERT) or `new PhotoHandler()` (mkdir). The test suite runs the build, drawer, page render and carry fragment inside `START TRANSACTION READ ONLY` and checks that row counts, `MAX(id)`, `CHECKSUM TABLE` and every insert, update, delete, replace and DDL counter are unchanged.

## 7. Actions and endpoints

The page itself never writes. The drawer offers buttons only when the cell is editable; each one posts through an existing endpoint, and `includes/csrf.js` adds the token. The JS has a fixed allowlist of seven actions and only the four URLs in the bootstrap.

| UI | Endpoint, action | Params | Console guard |
|---|---|---|---|
| Save for this day (per product) | `daily_orders_api.php`, `set_dated_quantity` | `customer_id, date, product_id, quantity` | editable |
| Put standing back | `daily_orders_api.php`, `apply_standing_to_dated` | `customer_id, date` | editable and state `changed` or `empty` |
| Create dated order | `daily_orders_api.php`, `create_dated_order` | `customer_id, date` | editable and state `missing` |
| Skip this day / Undo skip | `daily_orders_api.php`, `skip_dated_day` / `undo_skip_dated_day` | `order_id, date` | skip: editable, order with lines; undo: `bakery_daily_order_skip_undo_ids`. Also R4's one-click fix |
| Save standing for every weekday (per product, with confirm) | `standing_orders_manager_api.php`, `save_order` | `customer_id, product_id, day_of_week, quantity` (0 deletes) | customer active; shows already-generated dates that will not change |
| Standing driver, "Use :driver" (R3a, R12) | `standing_routes.php` POST `save_route` | `customer_id, driver_id` (0 removes, with confirm), `day_of_week` | active drivers only; lists already-planned dates with Driver Assignment links |
| Carry removal | link only: `driver_assignment.php?date=<target>&return=planning` | none | no POST to Driver Assignment |

Success is `res.ok && json.success === true`; the drawer is then fetched again, the cell is swapped, the row is marked stale until reload, and a toast shows. A 401 or 403 shows "session expired".

**Never rendered, linked or posted:** `reprice_order_from_catalog`, `clear_day`, `update_quantity`, `add_item`, `generate_from_standing`, `generate_week_from_standing`, `remove_order`, `skip_unassigned_stops`, `copy_prior_to_dated`, `apply_suggested`, `bulk_save`, `copy_orders`.

## 8. Insight rules and thresholds

Thresholds live in `bakery_planning_thresholds()`. Every rule count leaves out carry targets and cancelled assignments (the Today driver cards are not a rule count; they follow Manager, section 4). The rail groups items as Act (high, open by default), Review (medium) and For the owner (info).

| Id | Rule | Threshold | Severity | Action or links |
|---|---|---|---|---|
| T1 | Closed share of non-carry routed stops, 7 days before D | < 0.80 | banner | none |
| R1 | Per driver, same window | >= 10 stops and closed < 40%; high when 0 closed | high / medium | Route Closeout, Route Summary (pending) |
| R2 | Carry targets in D-7 .. D+6 | any | high | Driver Assignment (latest target) |
| R3a | Standing pieces on a weekday with no standing route | any; "drop" when >= 4 orders, 0 routed, 0 confirmed in 8 weeks, else "route" | high | drop: Standing Orders link and drawer; route: `save_route` with the usual driver, else the drawer |
| R3b | Standing route with no standing pieces that weekday | any | info | drawer only; $0 special riders are legitimate |
| R4 | Off route with an open order (removal, pieces, no assignment) | any | high | `skip_dated_day` for date > today, else Daily Orders |
| R5 | Active standing customer, >= 6 routed stops in 8 weeks, 0 confirmed in 4 weeks | gate: every driver who served it closed >= 25% of their own stops, else "cannot tell" | medium | Customer Hub, Standing Orders |
| T10 | No standing, typical >= 100 pcs a week, nothing in 14 days | as stated | medium | Customer Hub |
| R6 | Kept share per customer and weekday, 12 weeks | n >= 8 and kept < 60%; suggestion ceil(1.1 x median kept / 5) x 5 | medium | drawer (standing inputs) |
| R7 | Driver-day stops over `max_stops`, or >= 4 zones in one standing driver-day | as stated | info | Driver Assignment |
| R8 | Distinct standing drivers in one zone and weekday | >= 3 in the rail; 2 is a badge | info | `?view=zones` |
| T21 | Standing driver-day with <= 2 stops | as stated | info | none |
| R9 | First same-day photo after `deliver_by`, 8 weeks | >= 6 days and late share >= 60% | medium | Customer Hub |
| R10 | Holiday in D .. D+13 with standing or dated pieces. The bakery stays open (owner, 3 Dec), so it is information. | any | info | Daily Orders |
| NG | Strip date with expected customers and no dated orders | high when <= tomorrow, else info | high / info | Daily Orders; the page never generates |
| T15 | Fill-blocked order that still holds pieces | any | medium | Daily Orders |
| R11 | Data quality: no stop order, no location or zone, inactive with standing, unpriced lines, duplicate standing routes | counts > 0 | info | Standing Routes, Customers, Zones, Standing Orders, Daily Orders |
| R12 | Usual driver differs from standing (`status=change`, reason `standing_routes.reason_usual`), suppressed when the newest assignment already uses the standing driver | as stated | info | `save_route` with the usual driver |
| I9 | Median ordered value per stop, 8 weeks | < $35 with >= 4 stops | info | none |

Owner cards are static and have no buttons: carry rule, close-out first, standing history, record absences properly, holiday calendar.

**Evidence behind the rules** (Live mirror, D = 2026-12-01; only confirmed or corrected findings are used):

| Item | Evidence |
|---|---|
| Carry (R2, `carry` state) | 245 carried or restored targets, 90 chained, 103 backdated, 215 on a non-route day; about 21.3k pcs a week; $35,567 pending. Tonight's exposure comes from the real carry rule (Wed 12-02 upper bound +30 stops, 6,002 pcs). |
| T1, R1 | 7 days before D: Sergio 0 of 73 (last closed 11-19), Marisol 0 of 21 (none), Marcos 22 of 83, Laura 24 of 27, Juan 7 of 9. Banner: 53 of 213 = 25%. |
| Typical, hatching | 0.8 rule: gap dates 0.00 to 0.74, Fri 30 Oct 1.08, clean dates at least about 0.82. |
| R3a | 7 never routed in 8 weeks (7-11 American Canyon Tue, 7-Eleven San Pablo Tue, Casa Latina Richmond Mon and Sun, El chavo Sat, Mi Reyna Sun, Mission Kids Thu); 10 routed sometimes. Usual-driver prefill for Sutter Tue, Casa Latina Richmond Wed, Conveniencie Wed. |
| R3b | 1010 Market Tue 4 of 5, Habibi Tue 4 of 6, Bar 49 Sat 0 of 5, Omar Thu and Sat 0 visits. |
| R4 | November had 73 such orders, 15,899 pcs. |
| R5 | 7-Eleven San Pablo, 7-11 American Canyon, Civic Center Market, Eddy Market (2,964 pcs a week). 26th and Guerrero is "cannot tell" (Marisol gate). |
| T10 | Habibi about 355 pcs a week, nothing real since 10 Nov. |
| R6 | 20 customer-days kept < 60% with n >= 8 (El Faro Tue 31%, Casa latina Fri 33%, Casa María, Leland, Golden Gate, Daly 1, Cordova Thu 58%). Kept depends on the driver (Sergio 64.5% vs Marcos 82.7%). |
| R7 | Marcos 22/26/27 and Sergio 25/22 stops against `max_stops` 15; Sergio Thu spans 4 or more zones. Info only, rebalancing is not a directive. |
| R8 | Mission on Tue, Wed, Fri and Sat. |
| T21 | Juan Wed 1, Juan Fri 2, Laura Wed 2, Laura Sun 1. |
| R9 | Capp 10 of 10, Leland 24 of 24, Daly 1 10 of 11, Daly 2 and Amigos Daly 11 of 11. |
| R10 | Thanksgiving had 52 stops, 1 closed, 28 carried. Dec 24, 25, 31 and Jan 1 flag when they enter D .. D+13. |
| NG | 12-07 shows "not generated" until the nightly run. |
| T15 | Oct 21 had 392 pcs, Oct 24 had 211 pcs on emptied orders. |
| R11 | 123 of 239 standing routes with no stop order; 7 routed customers without coordinates; Fell Market zone_id NULL; 2 inactive customers with 778 standing pcs a week; 7 unpriced lines (61 pcs). |
| R12 | Standing keeps no history; the Wednesday Juan to Sergio change was a plan edit. 0 "change" cells at D. |
| I9 | Ruta Sour Flour about $76 per stop. |

Not shown, because review dropped them: rebalancing Thursday and Saturday as a directive, uneven weekday load as a lever, raising `default_service_minutes`, a fixed Mission driver per weekday, "assign drivers to all 17 gaps" as a blanket fix, and the 11k-pieces overproduction figure.

## 9. Links out

All links go through `bakery_planning_link`, an allowlisted builder. Labels reuse the `nav.item.<page>` keys. `return=planning.<lens>.<D>` is added only on the eight targets that honor it (Customer Hub, Daily Orders, Driver Assignment, Route Closeout, Billing Center, Daily Production, Pack List, Production Center). The lens and D are the ones the console was showing; the page sets them once with `bakery_planning_link_context()`, and the drawer fetch sends them too. `bakery_ops_return_resolve()` checks the lens against `bakery_planning_lenses()` (which lives in `operational_exceptions.php` for that reason) and the date against the calendar. It sends the back link to `planning_console.php?date=D&lens=<lens>`. Anything that does not validate is dropped, which leaves the plain `planning` key and the target page's date. Target pages echo the cleaned value into their own date-switch and save forms, so the lens survives those. In the tables below `return=planning` stands for that full value.

| Target | URL |
|---|---|
| `hub` | `customer_record.php?customer_id=N&date=D&return=planning` |
| `daily_orders` | `daily_orders.php?date=D&view=edit&review=all&customer=<name>&return=planning#order-<id>`, or the day form `?date=D[&driver_id][&zone]&return=planning` |
| `som` | `standing_orders_manager.php?customer_id=N&day=1..7&full_week=1` (always `full_week=1`) |
| `route_summary` | `route_summary.php?date=D[&driver_id=N][&filter=...]` |
| `journey` | `route_photo_journey.php?date=D[&driver_id=N]` |
| `driver_assignment` | `driver_assignment.php?date=D[&filter=unassigned][&attention=failed]&return=planning` |
| `closeout` | `route_closeout.php?date=D&driver_id=N&attention=open&return=planning` |
| `standing_routes` | `standing_routes.php?view=stores` |
| `review` | `delivery_manager_review.php?view=customers&customer=N...` or `view=drivers&driver=N` |
| `invoice` | `customer_invoice.php?daily_order_id=ID` (confirmed past orders only) |
| `billing` | `billing_center.php?panel=invoices&customer_id=N&return=planning` |
| `daily_run` | `daily_run.php?date=D` |
| `customers` | `customers.php?q=<name>&highlight=N` |
| `zones` | `zones.php` |
| `photo` | `driver_photo.php?id=ID[&size=thumb]` |
| `production` | `production.php?date=D&return=planning` |
| `pack_list` | `pack_list.php?date=D&return=planning` |
| `production_center` | `production_center.php?date=D&return=planning` |
| `baker_mix` | `baker_mix.php?date=D` |
| `manager` | `manager.php?view=...&date=D` |
| `daily_brief` | `daily_brief.php` |
| `self` | `planning_console.php?lens=...&...` (lens bar, cards that open the Week lens at a date, drawer deep links and the zones view) |

No retired page is linked; `run_retired_pages_tests` scans both console PHP files.

## 10. Known debt

- **The dated writers have no server-side past or advanced lock.** `bakery_demand_set_dated_quantity`, `apply_standing_to_dated` and `bakery_daily_order_skip` trust the caller; the console only offers them for editable cells. A server-side lock (and never re-pricing a past date) belongs to the `demand` mission as its own loop.
- **`special_units` is not loaded.** Special order lines do not feed the cell classifier yet, so $0 special-only riders read as `route_empty`.
- **The carry rule.** Tonight's estimate follows `bakery_pan_carry_only_real_misses`: a copy is counted only for a not-delivered stop or a manager request. Open stops no longer count. The console still shows existing carry targets apart and leaves them out of totals.
- **Standing has no history.** Comparisons of past dates use today's standing orders and routes, so a plan edit can look like a driver swap (R12 carries a note).
- **The holiday list is hard-coded** (Dec 24, 25, 31, Jan 1, Jul 4, Thanksgiving). A closed-day calendar needs a schema id.
- **Photo time is upload time.** Lateness (R9) and visit timing are approximate for drivers who upload in batches.
- **The kitchen lens has no people's counts.** Made, counted and loaded have not been recorded by people since 25 Aug 2026, and automated rows on 1 Dec are not counts. The lens says "Not recorded" rather than 0.

## Analysis, 1 Dec 2026

This is the owner analysis that shaped the console's rules, kept as written. It was run on the local Live mirror as of 1 Dec 2026; the figures are a snapshot, not live numbers.

**Data:** the local Live mirror as of 1 Dec 2026. It has deliveries through 30 Nov and dated orders through 6 Dec. Only real customers are counted. The synthetic SF Baker personas are left out. 65 Fairmount is kept, because it is a real routed customer even though it has the SF Baker flag. "Ordered $" means quantity times the unit price stored on each order line. No figure uses live catalog prices.

### The short version

- **Real demand is flat.** Leave out carry-forward copies and the last two weeks (17 to 30 Nov) ran 52,248 pieces and $36,482 ordered a week. The 8-week norm (31 Aug to 25 Oct) was 53,523 pieces and $37,306. That is about 2% lower.
- **Two things distort every recent number.**
  - From 29 Oct to 16 Nov, orders were only created on the day of delivery, so that period is under-recorded.
  - Since 17 Nov, carry-forward has copied unclosed stops onto the next day, about 21,000 phantom pieces a week.
- **Drivers have nearly stopped closing stops in the app.** Sergio has not closed one since 19 Nov. Marisol has not closed one since 24 Oct. Without close-outs the system cannot tell what was delivered, so carry-forward keeps feeding itself.
- **The route plan and the order plan disagree.**
  - 17 customer-days have a standing order but no driver: 4,230 pieces a week.
  - 21 route slots have no standing order.
  - This week that means 12 orders with no driver ($1,633) and 20 stops with nothing on them.
- **Biggest wins, in order:**
  1. Stop carry-forward from making up stops.
  2. Get close-out back.
  3. Fix the plan mismatches.
  4. Stop or confirm the lapsed customers.
  5. Then look at quantities and Sergio's route.

---

### 1. How the delivery week typically runs

Window: 31 Aug to 25 Oct 2026, 8 clean weeks. Daily averages.

| Weekday | Customers with an order | Of those, given a driver | Pieces | Ordered $ |
|---|---|---|---|---|
| Mon | 26.5 | 16.8 | 6,234 | $4,305 |
| Tue | 49.6 | 42.1 | 10,614 | $7,414 |
| Wed | 40.3 | 30.1 | 6,524 | $4,527 |
| Thu | 49.9 | 29.9 | 10,435 | $7,236 |
| Fri | 33.4 | 24.4 | 5,794 | $4,018 |
| Sat | 58.3 | 48.3 | 11,714 | $8,233 |
| Sun | 13.5 | 7.1 | 2,208 | $1,573 |
| **Week** | **271.5** | **198.7** | **53,523** | **$37,306** |

- Tuesday, Thursday and Saturday are the heavy days, at 10.4k to 11.7k pieces each. Monday, Wednesday and Friday run at about half that. Sunday is small.
- Pan dulce is about 98% of pieces. Sour Flour and Traditional appear only on Monday, Wednesday and Saturday.
- About 22% of ordered pieces (roughly 11.9k a week) were on orders that never had a driver. On Thursday it was 40% of orders. These orders have no delivery record of any kind, so nobody knows whether they went out.

**Drivers: current standing route plan, stops per week (239 total)**

| Driver | Mon | Tue | Wed | Thu | Fri | Sat | Sun | Week | Area |
|---|---|---|---|---|---|---|---|---|---|
| Marcos | 19 | 22 | 10 | 26 | 14 | 27 | 0 | 118 | Centro, some Mission |
| Sergio | 0 | 13 | 14 | 25 | 7 | 22 | 0 | 81 | Mission, Daly City/San Mateo, East Bay, North Bay; Wed Ruta Sour Flour |
| Marisol | 0 | 0 | 0 | 0 | 0 | 12 | 9 | 21 | Weekend Ruta Sour Flour and Mission |
| Laura | 0 | 13 | 2 | 0 | 0 | 0 | 1 | 16 | Tue Mission |
| Juan | 0 | 0 | 1 | 0 | 2 | 0 | 0 | 3 | Almost nothing now |
| **Total** | 19 | 48 | 27 | 51 | 23 | 61 | 10 | 239 | |

- Average stops per route-day, 3 Aug to 30 Nov: Marcos 16.0 (max 26), Sergio 12.8 (max 25), Marisol 8.9, Juan 5.5, Laura 5.4.
- Marcos typically runs from about 08:30 to 17:30.

**Zones: standing stops per weekday**

| Zone (active customers) | Mon | Tue | Wed | Thu | Fri | Sat | Sun |
|---|---|---|---|---|---|---|---|
| Centro (25) | 10 | 21 | 9 | 23 | 10 | 24 | 1 |
| Mission (16) | 5 | 13 | 6 | 11 | 10 | 10 | 7 |
| Ruta Sour Flour (14) | 1 | 0 | 10 | 0 | 0 | 10 | 2 |
| Daly City/San Mateo (7) | 1 | 7 | 1 | 7 | 1 | 7 | 0 |
| East Bay (6) | 1 | 4 | 1 | 6 | 2 | 6 | 0 |
| North Bay (2) | 0 | 2 | 0 | 2 | 0 | 2 | 0 |
| No zone (Fell Market, Omar, Briana) | 1 | 1 | 0 | 2 | 0 | 2 | 0 |

Several zones are split across drivers on the same day:
- Tuesday Mission: Laura 8, Marcos 3, Sergio 2.
- Friday Mission: Sergio 4, Marcos 4, Juan 2.
- Tuesday Daly City: Sergio 4, Laura 3.

**What happens at the door.** These figures cover only stops a driver closed in the app: 1,139 stops, Sep to Nov.
- Drivers left 75% of the pieces ordered.
- Stores sent back 10.8% of what was left as credits.
- So customers kept about 67% of what was ordered.
- The standard 187-piece pan dulce stop averaged 132 left, 16 sent back and 116 kept. On 112 of 344 such stops, the driver left 100 pieces or fewer.
- Results depend heavily on the driver. On Tuesdays, Marcos's stops kept 91% of pieces and Sergio's kept 63%.

**Close-out, typical (Sep to Oct).** Drivers closed about half their stops in the app: Juan 69%, Marcos 50%, Sergio 47%, Laura 33%, Marisol 2%.

---

### 2. What changed recently

**Routed stops per week by weekday**

| Weekday | Typical (31 Aug to 25 Oct) | Prior 4 wks (6 Oct to 2 Nov) | Last 4 wks (3 to 30 Nov) | of which carried | Clean (17 to 30 Nov, no carries) |
|---|---|---|---|---|---|
| Mon | 16.9 | 15.5 | 26.3 | 14.5 | 17.5 |
| Tue | 43.0 | 38.8 | 32.0 | 1.0 | 36.5 |
| Wed | 30.8 | 30.5 | 26.0 | 7.5 | 26.5 |
| Thu | 30.1 | 27.3 | 31.5 | 2.8 | 44.5 |
| Fri | 24.4 | 26.0 | 31.3 | 11.3 | 24.5 |
| Sat | 50.0 | 45.3 | 33.3 | 4.5 | 51.5 |
| Sun | 7.4 | 5.8 | 21.3 | 17.0 | 8.5 |
| **Week** | **202.5** | **189.0** | **201.5** | **58.5** | **209.5** |

**"Last 4 weeks vs prior 4" is not a real trend.** The last 4 weeks contain two different recording problems:

1. **Recording gap, 29 Oct to 16 Nov.**
   - Standing orders were not generated ahead of time. Orders exist only where they were typed in on the day.
   - Weekly orders went from 275 to 286 in early October down to 182, 92 and 116.
   - Sundays 1 and 8 Nov have no orders at all. Mon 16 Nov has no real orders, only carries written later.
   - The scheduler self-healed on 17 Nov.
2. **Carry-forward, from 17 Nov.**
   - Any open pan dulce stop is copied to the next service day.
   - That gives 245 carried or restored stops, and about 21,300 pieces a week in 17 to 30 Nov.
   - Only 7 of the 225 carried stops were ever closed as delivered.
   - Sundays went from about 8 stops to 35 and 38. Mondays went from 19 to 40 and 45.

**What really changed, with clean comparisons:**

- **Demand:** flat. Pieces fell 2.4% and ordered value 2.2% (typical vs 17 to 30 Nov, carries excluded).
- **Close-out collapsed for three drivers.** Carry stops are excluded below.

  | Driver | Sep to Oct | 17 to 30 Nov | Last stop closed |
  |---|---|---|---|
  | Sergio | 47% | 18% (27 of 146) | 19 Nov |
  | Marcos | 50% | 33% (57 of 174) | 29 Nov |
  | Marisol | 2% | 0% (0 of 41) | 24 Oct |
  | Laura | 33% | 90% (37 of 41) | 30 Nov |
  | Juan | 69% | 76% (13 of 17) | 25 Nov |

- **Thursday now gets a driver for almost every order.** Thursday routed stops rose from about 30 a day to 44.5, and 51 are planned for 3 Dec. Thursday orders did not grow: 49.9 then, 48 now. The new stops are orders that used to go out with no driver.
- **Sergio's load jumped.**
  - Thursday went from 14.3 stops a day (Sep to Oct) to 25.
  - Saturday went from 17.0 to 22.
  - Marcos is close to his own history.
- **Route shuffles.**
  - The Wednesday Ruta Sour Flour run (Zazie, Noe Cafe, Rainbow Grocery, Cafe XO, Mainstay) moved from Juan to Sergio. Wed 2 Dec is the first all-Sergio Wednesday.
  - Juan's Tuesday route (about 7 stops) is gone.
  - Laura's Tuesday grew from 9.1 stops to 13.
- **Off-day extras mostly stopped.** These are orders on days with no standing order. There were 41 to 48 a week until mid-October and 7 to 16 a week since. The Wednesday and Friday blocks were cut. 15 customers still had Wednesday extras in 17 to 30 Nov.
- **Same-day route removals started 15 Oct.**
  - 206 removals so far, mostly on Tuesday and Thursday.
  - The bot account made 39 of them in October.
  - In November, 73 removed stops left 15,899 pieces on open orders.
- **Product mix.**
  - Pan dulce: -2.3%.
  - Conchas: -9.4%.
  - Sour Flour: -19% (471 to 383 pieces a week).
  - Store-credit pieces rose 2.5 times (422 to 1,050 a week).
- **Customers.** Ordered value a week, typical vs 17 to 30 Nov:
  - Down: 1010 Market -15%, Conveniencie -13%, Plaza -11%, City Discount -11%, Salama -6%.
  - Up: Lucky Pork +17%, Casa Guadalupe +10%, Princess Market +9%.
  - Lapsed on-demand customers, with last confirmed delivery:
    - Habibi Market, 10 Nov. It averaged 355 pieces a week before.
    - Tacolicious Valencia, 6 Nov.
    - Tropisueno, 12 Nov.
    - Marcellas, 18 Nov.
    - Tacolicious Todo El Dia, 9 Nov.
  - The only new customer is Omar, from 28 Nov.
- **Cash for invoice-terms customers stopped being recorded on 14 Oct.** On 13 Oct all 15 confirmed invoice-terms stops had a cash amount. From 14 Oct, none did. That looks like a change in the app flow (collection by signature), not drivers giving up.
- **Thanksgiving (26 Nov) was routed like a normal day.** It had 52 stops and 1 was closed. 28 stops then carried to Friday.

---

### 3. What to expect: 1 to 14 December

Orders for 1 to 6 Dec are already dated. They are exact copies of standing, with 0 differences and 0 blocked. From 7 Dec on, the figures are a projection from standing orders and standing routes.

The last column shows what carry-forward would add **if drivers close nothing the day before**. It is computed with the app's own carry rule.

| Date | Basis | Planned stops | Orders | Pieces | Ordered $ | Carry exposure if nothing is closed |
|---|---|---|---|---|---|---|
| Tue 1 Dec | dated | 48 | 50 | 10,761 | $7,519 | |
| Wed 2 Dec | dated | 27 | 26 | 5,088 | $3,522 | +30 stops / 6,002 pcs |
| Thu 3 Dec | dated | 51 | 48 | 10,350 | $7,176 | +3 / 1,053 |
| Fri 4 Dec | dated | 23 | 24 | 4,904 | $3,399 | +27 / 5,681 |
| Sat 5 Dec | dated | 61 | 55 | 11,457 | $8,068 | +4 / 861 |
| Sun 6 Dec | dated | 10 | 9 | 2,001 | $1,429 | +40 / 8,853 |
| Mon 7 Dec | standing | 19 | 23 | 5,913 | ~$4,078 | +7 / 1,527, plus re-carries of Sunday's |
| 8 to 13 Dec | standing | same as weekday above | | | | same pattern |
| Mon 14 Dec | standing | 19 | 23 | 5,913 | ~$4,078 | |

- A standing week is 50,474 pieces and about $35,190 ordered. That is about 6% below the September to October norm, because the off-day extras are gone.
- On Thursday 3 Dec, Marcos has 26 stops ($3,309) and Sergio has 25 ($3,864).
- On Saturday 5 Dec, Marcos has 27 stops ($3,998), Sergio 22 ($3,246) and Marisol 12 ($611).
- At the 76 to 81% left-at-door rate, Thursday's 10,350 ordered pieces means about 7,900 to 8,400 actually left. That rate comes only from closed stops.
- Expect the last day before each date to bring a few edits: 0 to 15 orders a day recently.

**Already on the books and looks wrong**

1. **12 orders with no driver, $1,633.**
   - Tue: Conveniencie, Sutter, 7-Eleven San Pablo, 7-11 American Canyon.
   - Wed: City Discount, Conveniencie, Casa Latina Richmond.
   - Thu: Mission Kids.
   - Fri: Casa Lucas.
   - Sat: El chavo.
   - Sun: Mi Reyna, Casa Latina Richmond.
   - Mondays 7 and 14 Dec add 5 more: Amigos, Casa Latina Richmond, Casa Lucas, El chavo and Plaza, 1,855 pieces.
2. **7-Eleven San Pablo and 7-11 American Canyon** each have a 307-piece Tuesday standing order with no driver.
   - Those Tuesday lines first carried pieces on 27 Oct.
   - San Pablo was last confirmed delivered on 6 Aug. American Canyon on 1 Oct.
3. **Four standing customers look lapsed but still produce 2,964 pieces a week:**
   - 7-Eleven San Pablo: 921 a week.
   - 7-11 American Canyon: 921 a week.
   - Civic Center Market: 561 a week, last delivered 27 Oct.
   - Eddy Market: 561 a week, last delivered 16 Oct.
4. **20 routed stops with nothing ordered:**
   - Habibi Market (lapsed) on Tue, Thu and Sat.
   - 1010 Market on Tue, Thu, Sat and Sun. It is routed 7 days but orders only Mon, Wed and Fri.
   - Omar on Thu and Sat. His only order is 2 pieces on Monday.
   - Bar 49, Marcellas, Tacolicious Valencia and Cafe XO, which ride the route as $0 special-only stops. The special_orders table is empty, so nothing tells the driver what to bring.
   - Both Civic Center Farmer's Market accounts.
   - Laura's whole Sunday is one empty stop.
5. **7 item lines have no price** (61 pieces): 26th and Guerrero, Noe Valley Farmer's Market, Special Market Customer and Civic Center Farmer's Market.
6. **The heaviest routes belong to drivers who are not closing stops.**
   - Sergio has 25 stops on Thursday and 22 on Saturday.
   - Marisol has 12 on Saturday and 9 on Sunday.
   - Expect most of the carry exposure above to come from their routes.
7. **Sergio's Thursday stop order puts Leland at stop 8 and the three Daly City stores at stops 10 to 12.**
   - Leland wants delivery by 08:00 and has been late 48 of 50 days (median arrival 11:15).
   - The Daly City stores want delivery by 12:00.
8. **No holidays fall in these 14 days.** But Fri 25 Dec and Fri 1 Jan will generate a full Friday (23 stops, 4,904 pieces) unless someone skips them. Nothing is loaded yet.

**A realistic base.** Take the 50,474 standing pieces. Remove the 2,964 pieces at lapsed customers and the 4,230 with no driver, and add back the 614 counted in both. That leaves about 43,900 pieces a week actually routed to live customers. This is arithmetic, not a query.

---

### 4. Suggestions, ranked

Each suggestion has a tag:
- **[Console now]**: the Planning Console can show it or act on it through existing pages and endpoints.
- **[Owner]**: needs your decision or a conversation with a driver or customer.
- **[Later]**: needs code or schema work beyond the console. Production is not fully integrated, so these come after.

#### 1. Stop carry-forward from inventing stops. [Console now] [Owner] [Later]
- **Evidence:**
  - 245 carried or restored stops since 17 Nov. Only 7 of the 225 carried stops were ever closed.
  - 103 of the 245 were written after their target date had already passed. For example, all 27 for Sun 22 Nov were written Mon 23 Nov at 07:56.
  - 90 were copies of copies. Habibi was carried 13 days in a row.
  - 215 of 245 landed on a weekday the customer has no route.
  - 148 of the 225 carried stops came from days when that driver took no photo at all.
  - Carry targets hold $35,567 of order value.
- **Benefit:**
  - Removes about 21,000 phantom pieces a week from every total.
  - Ends the swollen Sundays and Mondays.
  - Managers stop deleting carries each morning.
- **What it takes:**
  - Console: show carried stops in their own "unverified carry" band, left out of the totals. Link to the carry board on driver_assignment.php, where carries are already removed.
  - Owner: decide whether to pause carry-forward until close-out is reliable.
  - Later, a claimed loop on includes/pan_carry.php:
    - Never target a past date.
    - Never re-carry a carry.
    - Carry only when the driver used the app that day, or a manager confirms.
    - Carry to the customer's own next route day.

#### 2. Make close-out the first thing each morning. [Console now] [Owner]
- **Evidence:**
  - 17 to 30 Nov close rates: Sergio 18%, Marcos 33%, Marisol 0%, Laura 90%, Juan 76%.
  - The day-close feature (operating_day_closeouts) has never been used.
  - Saturday close-out is low for everyone: Marcos 34%, Sergio 21%.
- **Benefit:** every other number depends on it: what was delivered, what stores kept, what money is owed, and what carries.
- **What it takes:**
  - Console: show yesterday's unclosed stops per driver, with links to route_closeout.php and route_summary.php, plus a 7-day close rate per driver.
  - Owner: talk to Sergio first (no close since 19 Nov), then Marisol (none since 24 Oct), then Marcos.

#### 3. Fix the 17 "order, no driver" and 21 "driver, no order" rows. [Console now] [Owner]
- **Evidence:**
  - Over about 7 weeks, most no-driver rows almost never went out: Casa Latina Richmond Mon and Sun 0 of 11, 7-Eleven San Pablo Tue 0 of 6, 7-11 American Canyon Tue 0 of 6, Mi Reyna Sun 0 of 5, El chavo Sat 0 of 5.
  - The Monday group does get delivered when it lands on a route. Laura took Amigos and Plaza on 30 Nov.
- **Benefit:** clears 12 unrouted orders ($1,633) and 20 empty stops this week, and takes 4,230 phantom pieces a week out of bake totals.
- **What it takes:**
  - Console: a gap list with 8 weeks of history per row and two actions. "Route it" goes through bakery_standing_route_save. "Drop the standing day" goes through standing_orders_manager_api save_order.
  - Owner: decide row by row. Likely outcomes:
    - Route the Monday five.
    - Drop the stale Sunday, Saturday and 7-Eleven Tuesday lines.
    - Remove 1010 Market's extra route days, Omar's Thursday and Saturday, and Habibi's empty days.

#### 4. Confirm or stop the lapsed customers. [Owner] [Console now]
- **Evidence:**
  - 2,964 standing pieces a week go to four customers with no confirmed delivery in 5+ weeks: 7-Eleven San Pablo, 7-11 American Canyon, Civic Center Market and Eddy Market.
  - On-demand lapses: Habibi, Tacolicious Valencia, Marcellas, Tropisueno, Tacolicious Todo El Dia.
  - Bart front has had no orders since 18 Aug.
- **Benefit:** cuts about 6% of the standing book that is probably not delivered.
- **What it takes:**
  - Owner: phone calls.
  - Console: a "last confirmed delivery" flag per customer, linking to customer_record.php, which already has a deactivate action.

#### 5. Skip properly instead of only removing the stop, and load holidays. [Console now] [Owner] [Later]
- **Evidence:**
  - In November, 73 removed stops kept 15,899 pieces ($11,156) on open orders.
  - From Sep to Nov, removed customer-days held 42,469 pieces.
  - Pause and skip tables are unused: 0, 0 and 2 rows.
  - Thanksgiving generated 52 stops.
- **Benefit:** removed stops stop counting as demand, and a planned absence shows up ahead of time.
- **What it takes:**
  - Console: within the 7-day horizon, use daily_orders_api skip_dated_day. It zeroes the order, blocks refill and can be undone. Also list "removed, order still open".
  - Owner: decide on 24, 25 and 31 Dec and 1 Jan.
  - Later:
    - A staff version of pause and skip. The portal helpers notify the customer and record the customer as the actor.
    - A pause check in carry-forward.
    - A holiday calendar, which needs a schema id.

#### 6. Right-size standing quantities where stores keep about half. [Owner] [Console now] [Later]
- **Evidence:**
  - On closed stops, customers kept 67% of what was ordered.
  - Casa latina, Casa Latina Richmond and Casa María get about 50% of their order left at the door.
  - Share sent back as credit, on closed stops: Casa Lucas 32%, El Prado 22%.
  - 1010 Market took 2,707 of 4,715 pieces (57%).
  - Accounts with enough closed stops to trust: Casa latina 47, Casa María 60, Golden Gate 59, Leland 45, Cordova 44.
  - Heavy returners: Estrella, El Faro, Rainbow and Mina.
- **Benefit:** less overproduction and less van waste. The size is uncertain because only closed stops count, and 83% of per-product delivered quantities are estimates.
- **What it takes:**
  - Console: show ordered vs left vs kept per customer and weekday, with the driver and the number of closed stops. Apply changes through standing_orders_manager_api.
  - Owner: talk to each customer.
  - Later: check against van leftovers once production is integrated.

#### 7. Split Sergio's route by geography and give Thursday a third driver. [Owner] [Console now]
- **Evidence:**
  - Sergio's Thursday is 25 stops: Mission 9, Daly City 7, East Bay 6, North Bay 2, no zone 1.
  - His stops span about 68 km north to south.
  - His planned path averages 97.5 km a day. A simple north-to-south sweep of the same stops would be 52.3 km.
  - Leland and the Daly City stores are late (see section 3).
  - Juan has 1 stop on Wednesday and 2 on Friday. Laura has no Thursday.
  - Today's counts are within each driver's own past maximum (Marcos 26, Sergio 25), so this is about geography and time windows, not proven overload.
- **Benefit:** shorter drives and on-time Daly City and Leland deliveries.
- **What it takes:**
  - Owner: check driver availability. Fix Sergio's app use first so the change can be measured.
  - Console: per driver-day stops, zones and planned km. Route edits go through bakery_standing_route_save.

#### 8. Fold the near-empty driver-days. [Owner] [Console now]
- **Evidence:**
  - Juan: Wednesday 1 stop (40 pieces), Friday 2 stops (37 pieces).
  - Laura's Sunday is one 1010 Market stop with no order.
- **Benefit:** fewer half-empty trips.
- **What it takes:** standing route edits in the console.

#### 9. Fill route order, coordinates and zones. [Console now]
- **Evidence:**
  - 123 of 239 standing route rows have no stop order. That includes every Wednesday and Sunday row.
  - 7 routed stores have no coordinates: Casa Latina Richmond, Fell Market, Estrella, Mina, Yellowstone, Habibi, Omar.
  - Zone problems:
    - Fell Market has zone text but no zone_id.
    - Omar has no zone.
    - Leland is tagged East Bay but sits in SF.
    - The "North Bay" customers are in SF.
    - Ruta Sour Flour is a route label, not a place.
- **Benefit:** sensible stop orders, and maps and load estimates that cover every stop.
- **What it takes:** data-quality badges in the console, with links to customer_record.php and customer_routes.php.

#### 10. Fix delivery windows so "late" means something. [Owner]
- **Evidence:**
  - Late against their window: Leland 48 of 50 days, Capp 14 of 15, Noe Cafe 9 of 9.
  - Casa María is never late (0 of 71), so windows work when the route fits them.
- **Benefit:** happier customers, or honest windows.
- **What it takes:** move these stops early on the route, or update the window with the customer.

#### 11. Decide what Ruta Sour Flour should earn per stop. [Owner] [Console now]
- **Evidence:**
  - $76 a stop in Sep to Oct, against $131 to $184 in the other zones.
  - Nine small stops make $262 a week across 13.3 stops.
  - Only 31% of these stops are closed, so what was actually delivered is mostly unknown.
- **Benefit:** fewer low-value trips, or a minimum order.
- **What it takes:**
  - Owner: a commercial decision.
  - Console: a $-per-stop column.

#### 12. Make money status visible and confirm how billing happens. [Owner] [Console now] [Later]
- **Evidence:**
  - 620 confirmed invoice-terms stops ($61,303 billed) have no cash recorded.
  - Only 23 of them are in a billing export.
  - In-app invoicing has never been used.
  - COD turn-ins are not recorded (2 rows, $0). The November COD cash exposure is small: $799 over 13 stops.
- **What it takes:**
  - Owner: say whether invoicing happens outside the app.
  - Console: show ordered value, billed value and cash collected as separate numbers.
  - Later: work in the billing flow.

#### Smaller items
- **Keep a history of standing changes.** Today the system cannot say what standing looked like on a past date or when the Wednesday run changed hands. [Later, needs a schema id]
- **Add a pre-generation health check.** Compare standing against generated stops for the next 7 days, so a gap like 29 Oct to 16 Nov is caught the same day. [Console now]
- **Close the 3 "open" delivery recovery cases as stale.** They are misfiled notes: two sit on delivered stops, and the third's note reads "Entregado". [Console now]
- **Review stops that are never closed:**
  - Never closed at all: 26th and Guerrero 0 of 14, Noe Valley Farmer's Market 0 of 13, Special Market Customer 0 of 13.
  - Marcos's Centro stores: Servwell 6 of 45, Yellowstone 7 of 40, Eddy 10 of 49.
  - [Console now] [Owner]
- **Record which product a store credit is for,** not a generic credit line. [Later]

---

### 5. Data caveats

- **"Not closed" is not "not delivered."** About 60% of past stops (1,980 since Aug) are still pending. 1,900 of those had items on them. Every "what happened" figure covers only closed stops, which lean toward Marcos, Juan and the Sep to mid-Oct period.
- **Recording gap, 29 Oct to 16 Nov.** Orders were created on the day, and Sundays 1 and 8 Nov and Mon 16 Nov have no real orders. Any trailing 4-week comparison crosses this gap. Use 31 Aug to 25 Oct as typical and 17 to 30 Nov as recent.
- **Carry-forward rows look like real orders.** Exclude route_carry_forwards targets (outcome carried or restored) from demand, money and stop counts.
- **The typical baseline includes undelivered orders.** About 22% of pieces in Sep to Oct had no driver.
- **No history of standing orders or standing routes.** Comparisons of past dates use today's plan, so plan edits (such as the Wednesday handoff from Juan to Sergio) look like daily driver swaps.
- **Three different dollar figures.**
  - total_amount and line_total hold ordered value until a stop is closed, then billed value. On closed stops, billed was 64% of ordered.
  - The weekly "flat dollars" some analyses showed were an artifact of mixing the two states. This report uses ordered value (quantity times stored unit price).
- **Delivered per product is mostly estimated.** 83% of delivered line quantities are allocated from the driver's total count.
- **Photo times are upload times.** Sergio often uploads in batches: 116 of his 245 photo gaps are 10 minutes or less. Lateness and route timing for his stops are approximate.
- **Service-time estimates rest on thin samples.** Customers average 4.3 samples. The app accepts a single sample as history (min_service_samples is 1), so use stop counts rather than minutes to judge load.
- **Zones are current, not historical.** Several zone labels are not geographic (see suggestion 9).
- **65 Fairmount has the SF Baker flag** but is a real routed customer. A filter on that flag would drop it and make Wednesday 26 stops instead of 27.
- **Bot accounts** (New Bot and Cursor Agent, users.is_bot=1) made 85 route-log entries and the 19 to 25 Oct fill-blocks. Show them apart from staff actions.
- **Where the analysts disagreed, I re-ran the queries:**
  - Driver close rates: they used different windows.
  - Weekday volume and ordered value for typical, recent and forward.
  - Routed stops per week across the three windows.
  - Monday's standing value ($4,078).
  - The standing route days for Omar, Habibi and 1010 Market.
  - The tables above use those results.
