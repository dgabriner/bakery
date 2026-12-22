# Bakery Manager views: living design spec

Status: living spec, first written 2026-12-01. Base: GitHub `main` @ `9918b64`. Every `file:line` below was checked against that commit; line numbers drift, so trust the function name first and the line second.

The packets are claimed in GitHub issue #144 ("Claim: Bakery Manager views P1-P4 (Claude Code)"). P5 to P8 need their own claim before anyone edits for them.

How to use this page:
- **To follow:** read the Packet log (section 10). Each packet has a checkbox and, once it lands, a PR link and a date.
- **To design:** edit a row in the Card registry (section 4), for example its question, its order or its status. Then ask an agent to "make the code match the spec row".
- **To keep it honest:** `tests/run_manager_phone_tests.php` reads the Card registry table. It fails if a live or fix card's source function is renamed or missing, if two cards share an id, if a card has no "not recorded" rule, if a status is outside the vocabulary, or if the Packet log loses a packet.

---

## 1. Goal

The manager views already have plenty of screens. The real problem is that they show numbers that contradict each other. Several builders compute "the state of today" in their own ways (the command center, Daily Run, Daily Brief, the manager page's own inline maths, the bell, the Today list, the production workflow strip), and they treat "nobody recorded this step" as "zero done". As a result:
- the phone's Next card says "Release the bake plan" almost every day, because nobody commits a plan for most dates;
- Kitchen shows `0 / N` made and `0%` packed when nobody recorded production or packing;
- the bell raises a critical finished-goods shortfall every day;
- Routes offers "Close route" with negative van math when no load was recorded;
- COD cash mixes recorded cash with estimates, and the turn-in box is pre-filled with that mix.

The goal, in order:
1. **Simplify.** Compute the day once per request, and give every number a recording state (recorded / not recorded / not available). "Not recorded" never displays as 0 and never becomes a to-do or an alarm.
2. **Integrate.** Manager, Daily Brief and Daily Run read the same build. The Next card and Kitchen use one ladder. The manager who drives gets one tap each way between My Route and Bakery Manager.
3. **Make it easy to follow and change.** Keep one spec (this page) and, later, one card registry in code with a test that keeps the two matched. Each person can hide or reorder cards that are not critical.

What this plan does not do: add pages, modules, nav items or schema. Each packet ships alone and can be reverted alone. URLs, role homes, permissions and printouts stay the same.

## 2. How the manager's day works after this

Laura is the manager who also drives. Everything below is planned behaviour; the packet that delivers each part is in brackets.

- **5:40, login.** She still lands on My Route (`driver.php?me=1`, from `bakery_staff_login_home`, `includes/staff_driver_profile.php:135-146`). A one-line strip above her stops reads "Gerente: 2 paradas sin chofer". The strip carries the date, and one tap opens the Bakery Manager view the ladder picked, here Routes [P4]. She can fold it away with one tap on "Gerente". Before P4 she reached Bakery Manager only through More > Manager tools.
- **Today tab.** The cards are, from the top:
  - The Next card: "Asignar 2 paradas", with a short "why" line under it [P3]. It no longer says "Release the bake plan" or "bake N" when nobody has committed a plan or recorded production for the date [P3].
  - "Tu ruta · 3 / 17", then "quedan 14 · Siguiente: Café X", with one tap back to her route for that date [P4]. It sits under the Next card, in Card registry order.
  - Scores. Missed matches what the Missed tab lists. It stays quiet before routes are built [P3].
- **Midday, between stops.** The strip turns amber: "Fallidas: 1". One tap opens Missed. A real failed stop is at the top. The standing "process not used" alarms (FG shortfall, load incomplete, routes not closed) first collapse into one grey row, "No se registra aquí (4)" [P3]. Later they are replaced at the source by a single info line [P5, waiting for owner decision].
- **2 pm, Routes tab.** Each driver card reads "Cobrado registrado $84 · 3 paradas sin registrar". Prepaid stops are excluded, the turn-in box starts empty, and the card says "Turn-in recorded 12:41 by Laura" once she saves it [P6]. "Close route" appears only when a load row exists [P6].
- **Evening, laptop.** The Kitchen header reads "Entregas mar 2 dic · horneado lun 1 dic". On Friday it shows "Viernes cubre sáb/dom/lun". Made and Packed say "no registrado", not 0. The button opens the right bake date [P7]. The same cards lay out as a two-column grid at 900px and wider [P8]. She hides Tomorrow with "Personalizar" [P8].
- **Owner, any time.** He opens `manager.php?annotate=1`, which is read-only and admin-only. Each card shows its id and its row in this spec [P8]. To move Kitchen above Routes, he edits the row here and an agent moves one line in the registry.

## 3. The shared today model

**One build per request.** `bakery_daily_run_build(PDO $db, string $date, bool $fresh = false)` (`includes/daily_run.php:380`) is the product's declared spine. It runs the command center once inside itself (`includes/daily_run.php:1072`) and returns it as `command_center`. Before P2, `manager.php` ran the command center twice (directly at `manager.php:156`, then inside Daily Run at `:161`) and Daily Brief did the same (`includes/daily_brief.php:36` and `:47`). Since P2 both read it through `bakery_daily_run_command_center` (`manager.php:167`, `includes/daily_brief.php:46`). Other builders on main: the bell (`bakery_ops_exceptions_for_date`, `includes/operational_exceptions.php:681`, called from `includes/staff_alerts.php:178`), `includes/today_list.php:420` and `includes/production_workflow_strip.php:16`.

Packet 2 added two things in `includes/daily_run.php` (no `*_v2` helper):
- **An opt-in per-request memo,** keyed by connection and date. Main had no memo helper to copy (there is none in `includes/demand_review.php` on main), so P2 added a small static-array memo: `bakery_daily_run_memo_enable`, `_disable` (also forgets what it held), `_clear`, `_enabled` and `_stats` (`includes/daily_run.php:67-127`). `manager.php` switches it on as the first line inside its read-model `try` and off as the first line inside its POST `try`, before `bakery_require_csrf()`. Tests leave it off unless they enable it. Builds that gate a write pass `$fresh = true`, which neither reads nor fills the memo: `bakery_daily_run_close_day` does (`includes/daily_run.php:154`), and close and reopen clear the memo after their write.
- **A `command_center` key on the build result,** plus one accessor, `bakery_daily_run_command_center($db, $date, $dailyRun)` (`includes/daily_run.php:135`). It returns the build's command center for that date, or builds the command center directly when Daily Run failed (null). `manager.php` and the Brief read the command center through it; no page calls `bakery_dashboard_command_center(` for that day a second time.

**PR #102 brings a second memo, on purpose.** `cursor/delivery-review-brief` (#102, not on main yet) adds `bakery_demand_review_memo_enable`, `_disable`, `_clear` and `_enabled` in `includes/demand_review.php`, built the same way, and switches them in `manager.php` just above the same two `try` lines (next to a GET-only `session_write_close()`). The two memos are layers, not copies: the demand-review memo holds `bakery_demand_review_build` results, and Daily Run calls that build (`includes/daily_run.php:428`), so the daily-run memo sits on top of it. Keep both. Two rules follow:
- **Merge.** P2 puts its calls inside the `try` blocks so they do not touch the lines #102 adds; `git merge-tree` of this stack with #102 merges `manager.php` cleanly. If a later edit brings the conflict back, keep both sides: the daily-run enable next to the demand-review enable, the daily-run disable next to the demand-review disable, both before `bakery_require_csrf()`. Dropping the daily-run disable fails "manager.php switches the memo off at the top of the POST block" in `run_daily_run_core_tests.php`. If #102 merges first, rebase this stack onto it.
- **Fresh builds.** `$fresh = true` skips only the daily-run memo. Inside a request that also has the demand-review memo on, a fresh Daily Run still reads the memoized demand review. `manager.php` turns both off at the top of its POST block, so its writes see fresh data. Any other page that turns both on must turn both off before a write. Once both are on main, the next packet that touches these lines may fold them into one per-request switch; do not add a new helper file for it.

**Recording state on every number.** The cell shape is the command center's own metric cell, `bakery_dashboard_metric($value, $state, $note)` (`includes/dashboard_command_center.php:73`). It keeps its state all the way to the screen, and the state set gains `not_recorded`. Recording is decided by whether a ledger row exists, never by its value:

| Step | Recorded when | Otherwise shows |
|---|---|---|
| Plan released | a `production_plan_commits` row exists for the date and `bakery_production_plan_commits_ready()` (`includes/production_plan.php:27`) is true | label "Horneando con pedidos" (the bake list falls back to live demand, `bakery_production_bake_list`, `includes/production_plan.php:384`) |
| Made | any `inventory_movements` row with `movement_type='production'` for the delivery date (written by `bakery_inventory_record_production`, `includes/product_inventory.php:420`) | "Producción: no registrada" |
| Packed | any `pack_progress` row for `pack_date` (read at `manager.php:436-442`) | "Empaque: no registrado" |
| Loaded | any `driver_loads` row for the date | "Cargas: no registradas" |
| Cash | per stop, `amount_collected` is set (`route_manager_compute_cash_summary`, `includes/route_manager_cash.php:33`) | "N paradas sin registrar"; estimates labelled as estimates |
| Any metric | the command-center cell state is `unavailable` (missing table or failed query) | "No disponible" with a dash |

**Display rule:** only rows that cover the requirement render green. `not_recorded` is neutral grey with a null value. Since P3 the pure, table-tested helper is `bakery_manager_phone_stage_state` (`includes/manager_phone.php:204`). The ledger flags come from `bakery_manager_phone_recording` (`:172`), and command-center cells are read with `bakery_manager_phone_metric_cell` (`:138`), which keeps `unavailable` as a null value.

**One primitive per fact** (things that are consolidated move to these):
- Planned: `bakery_production_bake_list` (`includes/production_plan.php:384`): committed plan, otherwise live demand. Saved drafts are not the bake target.
- Made / packed / loaded per delivery date: on main this is still inline maths in `manager.php:325-415` (production) and `manager.php:417-491` (packing), reading `product_inventory_days` and `pack_progress`. P3 adds the recording flags in place; P7 moves the maths into one helper in `includes/production_plan.php`.
- Bake date and covered days: `bakery_production_cadence_bake_date_for_delivery` (`includes/production_cadence.php:150`) and `bakery_production_cadence_cover_dates` (`:126`); Production Manager uses `bakery_pmd_bake_cover_dates` (`includes/production_manager_dashboard.php:1159`).
- Finished-goods coverage: `bakery_inventory_finished_goods_coverage` (`includes/product_inventory.php:211`), returning null coverage when nothing is recorded (P5).
- Unassigned: `bakery_unassigned_for_date` (`includes/driver_assignments.php:2017`), which is origin-filtered. The command-center `unassigned` metric (`includes/dashboard_command_center.php:747-787`) is not, so scores must not use it.
- Per-driver stops: `bakery_manager_phone_driver_stops` (`includes/manager_phone.php:516`), widened to cash, credit and proof columns in P6. Since P3 the phone scores and the ladder count stops from these rows (`bakery_manager_phone_apply_stop_counts`), not from the command center.
- Next step: one ladder, `bakery_manager_phone_next_action` (`includes/manager_phone.php:419`). Since P3 `bakery_manager_phone_kitchen_action` (`:1500`) is the same ladder filtered to the kitchen steps (`bakery_manager_phone_kitchen_steps`).
- Exceptions: Daily Run blockers (which already merge the command center) feed the manager queue. The switch of `manager.php:159` from command-center exceptions to Daily Run blockers is scheduled in P8.

**Cheap read for driver.php.** The My Route strip must never trigger a command-center or Daily Run build on the most-used page. Since P4 it uses `bakery_manager_phone_pulse($db, $date)` (`includes/manager_phone.php:811`): two SELECTs that count failed stops and unassigned stops with the same origin filter and joins as the Missed tab (`bakery_manager_phone_missed` and `bakery_manager_route_plan`), so the strip and the tab always agree. It does not call `bakery_unassigned_for_date`, which also sums pieces per order and treats a `driver_id = 0` row as unassigned, so its count can differ from the tab. `driver.php` (`:795-797`) checks the manager role and driving as self before it requires `includes/manager_phone.php` or runs a query, and wraps both in try/catch. On any error it prints nothing.

## 4. Card registry

Edit this table to propose a change. Column meanings:
- `tab` is one of `today`, `routes`, `kitchen`, `missed`, `sheet` (bottom sheets and the adjust bar), `my_route` (the strip on `driver.php?me=1`) or `admin`.
- `source` is `file::function`, or `file::inline` for maths still written inside a page (to be consolidated). Paths are relative to the `bakery/` folder.
- `status` is `live`, `fix (Pn)` (live, but its rule changes in packet n), `planned (Pn)`, `retire (Pn)`, or `fix (next)` / `planned (next)` for a change not yet given a packet.

The test checks `source` only for `live` and `fix` rows: the file must exist and declare `function <name>(`; for `::inline` only the file must exist. Keep `|` out of cells.

<!-- cards:start -->
| id | tab | question it answers | source | not recorded rule | action link | roles | default | critical | status |
|---|---|---|---|---|---|---|---|---|---|
| next | today | What should I do next, and why? | includes/manager_phone.php::bakery_manager_phone_next_action | Skips release, bake and pack when no commit, production row or pack check exists for the date; never shows a count built from unrecorded steps | the view the step names | manager, administrator | yes | yes | live |
| morning_brief | today | How did yesterday go, and what is still open this morning? | includes/morning_brief.php::bakery_morning_brief_card | A driver with stops and no recorded outcome says nothing recorded, never 0 of 0; cash is recorded COD only; bake says not recorded when no production movement exists; the 14-day store list is not the 56-day Account Health list | each line opens the screen that fixes it; a quiet store opens its customer record | manager, administrator | yes | no | live |
| my_route | today | How is my own route going? | includes/manager_phone.php::bakery_manager_phone_own_route_card | Hidden when the viewer has no driver profile; a profile with no stops for the date says No stops assigned, never 0 / 0 | driver.php?me=1&date | manager | yes | no | live |
| pickups | today | Are counter pickups waiting? | includes/manager_phone.php::bakery_manager_phone_counter_pending | Hidden when none are pending | counter_orders.php?view=pending&date | manager, administrator | yes | no | live |
| scores | today | How many orders, assigned, on the road, missed? | includes/manager_phone.php::bakery_manager_phone_render_today | An unavailable cell shows a dash and No disponible, never 0; Missed uses the Missed tab buckets and is quiet before any assignment exists | manager.php?view=routes or missed | manager, administrator | yes | no | live |
| tomorrow | today | Is tomorrow's demand ready? | includes/demand_confirmation.php::bakery_demand_readiness | Hidden when readiness is unavailable or there is no demand | daily_orders.php?date=tomorrow | manager, administrator | yes | no | live |
| unassigned | routes | Which stops have no driver? | includes/manager_mode.php::bakery_manager_route_plan | Assignment rows are always recorded; empty means all assigned | Move sheet or driver_assignment.php?filter=unassigned | manager, administrator | yes | no | live |
| driver_missions | routes | Where is each driver, done and left? | includes/manager_phone.php::bakery_manager_phone_mission_from_stops | Idle driver with zero stops is neutral, not alarm-bordered | driver.php?driver_id&date | manager, administrator | yes | no | live |
| driver_cash | routes | What cash came back from each driver? | includes/manager_phone.php::bakery_manager_phone_driver_cash | Recorded and estimated shown apart; prepaid excluded; no COD stops means no panel; turn-in box starts empty; turn-in shows who and when or Entrega de efectivo no registrada | phone_cod_turnin form | manager, administrator | yes | no | live |
| driver_closeout | routes | Can this route be closed? | includes/product_inventory.php::bakery_inventory_closeout_board | Close route only when a load row exists; otherwise Cargas no registradas and no van math | route_closeout.php | manager, administrator | yes | no | live |
| driver_proof | routes | Which delivered stops lack a proof photo? | includes/manager_phone.php::bakery_manager_phone_driver_proof | Counts delivered stops only, by the confirm rule, and says so; shows No disponible if the photo table is missing | delivery_manager_review.php?date | manager, administrator | yes | no | live |
| kitchen_head | kitchen | Which bake feeds this delivery date, and what changed from standing? | includes/manager_phone.php::bakery_manager_phone_kitchen_cadence | A covered day with no dated orders says so, never 0 changes | daily_orders.php?date | manager, administrator | yes | no | live |
| kitchen_plan | kitchen | Which plan are the bakers baking from? | includes/production_plan.php::bakery_production_plan_state | No commit for the date shows the label Horneando con pedidos, not a loud chip | production_center.php?date | manager, administrator | yes | no | live |
| kitchen_bake | kitchen | How much is made against planned? | includes/production_plan.php::bakery_production_kitchen_state | No production movement for the date shows Producción no registrada, no bar, no to-make count, no who-and-when | production.php?date or production_center.php?date | manager, administrator | yes | no | live |
| kitchen_pack | kitchen | How far along is packing? | includes/production_plan.php::bakery_production_kitchen_state | No pack_progress row for the date shows Empaque no registrado, no percentage, no who-and-when | pack_list.php?view=product&date | manager, administrator | yes | no | live |
| short_products | kitchen | Which products are short? | includes/manager_phone.php::bakery_manager_phone_short_products | Hidden with a note when production is not recorded | pack_list.php?view=product&date | manager, administrator | yes | no | live |
| bakers | kitchen | Are bakers working in the app? | manager.php::inline | Counts Baker Day opens too; Not in the app only when the audit table exists | none | manager, administrator | yes | no | live |
| exception_desk | missed | What needs a decision now? | includes/exception_desk.php::bakery_exception_desk_manager_markup | Untracked-process exceptions grouped in one No se registra aquí row; nothing hidden | each exception's fix link | manager, administrator | yes | yes | live |
| missed_buckets | missed | Who did not get bread? | includes/manager_phone.php::bakery_manager_phone_missed | Pending labelled still out until the run is finished, never confirmed after | driver.php?driver_id&date | manager, administrator | yes | yes | live |
| adjust_bar | sheet | Can I move, change or skip a stop from here? | includes/manager_phone.php::bakery_manager_phone_render | Links only; it never shows a count | ?sheet=move, qty or skip | manager | yes | no | live |
| sheet_move | sheet | Which open stop do I move to another driver? | includes/manager_phone.php::bakery_manager_phone_movable_stops | Assignment rows are always recorded; the list loads only when the sheet is open | phone_move POST | manager | yes | no | live |
| sheet_qty | sheet | What does this store get on this date? | includes/manager_phone.php::bakery_manager_phone_customer_items | A store with no dated order shows no lines, never standing quantities as 0 | phone_qty POST | manager | yes | no | live |
| sheet_skip | sheet | Which stop do I skip today? | includes/manager_phone.php::bakery_manager_phone_skip_stops | Assignment rows are always recorded; the list loads only when the sheet is open | phone_skip POST | manager | yes | no | live |
| sheet_close | sheet | What came back in this van? | includes/manager_phone.php::bakery_manager_phone_driver_load_state | No load row means no Loaded 0, no balance and no default returned count; shows Cargas no registradas | route_closeout.php POST | manager | yes | no | live |
| manager_pulse | my_route | Is anything on fire while I drive? | includes/manager_phone.php::bakery_manager_phone_pulse | Shows nothing on error; never builds the command center; counts only failed and unassigned stops, so nothing found is a neutral line, never green | manager.php?date&view=chosen | manager | yes | no | live |
| exception_workshop | admin | Bulk triage of exceptions | includes/exception_workshop.php::bakery_exception_workshop_render | Completing work never hides a still-true fact | manager.php filters | administrator | yes | no | live |
| recovery | admin | Failed-stop recovery cases | manager.php::inline | Same as missed_buckets | recovery forms | administrator | yes | no | live |
| route_planning | admin | Unassigned by zone and driver load | includes/manager_mode.php::bakery_manager_route_plan | Capacity column retired (it is a constant string) | driver_assignment.php | administrator | yes | no | live |
| driver_board | admin | Stops, open, delivered and failed per driver, with the route tools | manager.php::inline | Counts assignment rows, which are always recorded; a driver with no stops says No route | driver.php?driver_id&date and the route tool links | administrator | yes | no | live |
| baker_activity | admin | Which baker pages were opened, and when? | manager.php::inline | Not recorded when the login audit has no row; the section says so when the audit tables are missing | none | administrator | yes | no | live |
| workflow_audit | admin | What was recorded today? | manager.php::inline | Lists recorded events only; an empty day says so | operational_timeline.php?context=day&date | administrator | yes | no | live |
| deploy_board | admin | Staging to Live promotion | manager.php::inline | Not a day metric | approve_live POST | administrator | collapsed | no | live |
<!-- cards:end -->

Where each live card renders (after P4): Today is `bakery_manager_phone_render_today` (`includes/manager_phone.php:1114`), Routes is `bakery_manager_phone_render_routes` (`:1259`), Kitchen is `bakery_manager_phone_render_kitchen` (`:1522`), Missed is `bakery_manager_phone_render_missed` (`:1694`) and the sheets are `bakery_manager_phone_render_sheet` (`:1773`). The manager strip on her own route is `bakery_manager_phone_pulse_html` (`:851`), printed by `driver.php:795-797`. The workshop renderer is `bakery_exception_workshop_render` (`includes/exception_workshop.php:639`). The idle-driver loud border is `$loud` at `includes/manager_phone.php:1319`.

**Retiring in P8** (not cards; listed so they are not forgotten): the desktop scorecard, the handoff cards, "What is going to production", "Packing readiness", the "Production -> packing -> dispatch" tiles, "Manager tool suite", "What the manager owns", and the 720px-and-below mobile exception desk fallback (`manager.php:1142`).

## 5. Packets in order

The order follows the judges' graft: the driving-manager bridge comes before the large engine change. Every packet must:
- be claimed in a GitHub issue first (files, hot files, suites, schema: none). P1 to P4 are claimed in #144;
- work in a `claude/...` worktree, not the watched folder. Every save in the watched `bakery/` folder ships to Staging within 20 seconds;
- run one local test gate at a time;
- tick its line in the Packet log and update its Card registry rows in the same PR.

**Undo for every packet:** `git revert` of that packet's single commit. No schema means nothing to roll back in the database. Cookies left by P8 are ignored once the code is gone.

### P1. Living spec plus spec check (no app change)
- **On screen:** nothing. The owner gets this page.
- **Files:** `docs/MANAGER_MODE_DEEP_DIVE.md`, `tests/run_manager_phone_tests.php`.
- **Hot files:** none. The check goes inside an existing suite, so `includes/agent_work_map.php` does not need a new registration.
- **Tests:** `run_manager_phone_tests.php` (no DB for this part) parses the Card registry between the markers. It splits lines with `\R` and strips `\r`, because `core.autocrlf=true` checks this file out with CRLF. It checks:
  - the header row and ten cells per row;
  - ids are unique and every tab is in the vocabulary;
  - every row has a non-empty question, not-recorded rule and action link;
  - every status is in the vocabulary of section 4, including `fix (next)`;
  - every `live` or `fix` row's source file exists and declares `function <name>(`, or for `::inline` rows, that the file exists;
  - the current phone cards are all listed, including `driver_cash`, `driver_closeout`, `kitchen_plan` and `sheet_close`;
  - the Packet log has P1 to P8.
- **Keep green:** `run_manager_phone_tests`, `run_manager_mode_tests`, `run_i18n_tests`.
- **Acceptance:** renaming any live source function fails the suite.

### P2. One day-state per request
- **On screen:** a faster Bakery Manager. Brief and Manager can no longer disagree. No number changes.
- **Files:** `includes/daily_run.php`, `manager.php`, `includes/manager_phone.php`, `includes/daily_brief.php`, `tests/run_daily_run_core_tests.php`, this doc.
- **Not in scope:** `index.php`. It only builds the command center (`index.php:67`) and would get slower if moved onto Daily Run. `bakery_dashboard_ops_snapshot` (`includes/common_functions.php:587`) is NOT dead on main: `includes/closeout_radar.php:18` calls it. Leave it.
- **Changes:**
  - Add the memo and the `command_center` key plus its accessor (section 3).
  - `manager.php` reads the command center through the accessor; no direct `bakery_dashboard_command_center(` call is left in it.
  - In `includes/daily_brief.php`, move the `$links` block (`:37`) after the Daily Run build (`:44-50`) and keep the direct command-center fallback inside the accessor when Daily Run fails.
  - Move the handoff board (`manager.php:165`) and the timeline (`manager.php:566-573`) below the role branch (`manager.php:579`). Keep the per-driver query (`manager.php:276-308`) on the phone path: the phone reads it as `$ctx['driverRows']` (`includes/manager_phone.php:815`, `:826`, `:1336`), passed in at `manager.php:597`.
  - Query `movable_stops` and `skip_stops` (`includes/manager_phone.php:143-144`) only when `?sheet=move` or `?sheet=skip`.
- **Memo safety:** every read model is built at `manager.php:155-171`, before the POST block at `:173`, so clearing the memo in the catch does not change what the error path renders. The real risk is a build that gates a write: `bakery_daily_run_close_day` and the workshop mutations (`bakery_exception_workshop_handle_post`, `includes/exception_workshop.php:527-634`) must bypass or clear the memo. Clear and disable it at the top of the POST block too.
- **Tests:** memo on means one command-center build for two calls; memo off means a mutation is visible; `close_day` ignores an enabled memo; `command_center` equals a direct call; the phone ctx still carries `driverRows`; `manager.php` has no direct `bakery_dashboard_command_center(` call. These go in the already-mapped `run_daily_run_core_tests.php` so no hot-file registration is needed. (That suite has one pre-existing failure on main, the empty-order guard in its fixture; do not make it worse.)
- **Keep green:** daily_run_core, daily_run_close_exact, daily_status, today, staff_alert, manager_phone, manager_mode, golden_day_qa, exception_connection, i18n.
- **Done (P2):** the Changes and Tests above landed as written. Two notes for later packets. (1) If Daily Run throws, `manager.php` now shows its error and still builds the command center through the accessor, so the queue, route plan and recovery lists still load; before, they were skipped. (2) Line numbers in P3 to P8 were taken from main before P2. P2 adds about 90 lines near the top of `includes/daily_run.php` (for example the command-center call moved from `:979` to `:1072`) and moves the handoff board and timeline in `manager.php` to `:620-641`, after the phone branch at `:581`. Re-check any line reference in those files before relying on it.

### P3. "Not recorded" is never zero, plus one next-step ladder
- **On screen:**
  - Kitchen: "Producción: no registrada" and "Empaque: no registrado" instead of `0 / N` and 0%.
  - Unavailable scores show a dash.
  - The Next card stops saying release, bake or pack for unrecorded steps, and gets a one-line "why".
  - Unassigned is not loud before any assignment exists.
  - Missed score = failed + unassigned (+ pending once the run is finished), counted from the route plan and Missed buckets, not the command-center `unassigned` metric.
  - The Orders tile shows its missing-daily count.
  - Baker presence counts `baker_day.php` (today only `production.php` and `pack_list.php`, `manager.php:539-543`).
  - The Missed tab groups untracked-process exceptions in one collapsed row. They are still listed.
- **Files:** `includes/daily_run.php`, `includes/dashboard_command_center.php`, `manager.php`, `includes/manager_phone.php`, `includes/exception_desk.php`, `css/manager_phone.css`, `css/exception_desk.css`, `tests/run_manager_phone_tests.php`, `tests/run_exception_desk_tests.php`, `lang/en.php`, `lang/es.php`, this doc.
- **Hot files:** `lang/en.php`, `lang/es.php`. Append a `ux.manager.*` run at the very end of each file. `ux.*` must stay the last contiguous block (`tests/run_i18n_tests.php:115` and `:142`), and Spanish must differ from English.
- **Daily Run:** replace the `(int)(... ?? 0)` casts on command-center metrics (`includes/daily_run.php:1001-1005`, `:1113-1117`, `:1215-1217`) with reads that keep the cell state.
- **Admin desktop:** exempt until P8. Its handoff tiles and production table (`manager.php:1070-1139`, `:1211-1256`) keep their current numbers until they retire.
- **Draft wording** (the owner may edit):

| key | English | Spanish |
|---|---|---|
| ux.manager.not_recorded | Not recorded | No registrado |
| ux.manager.production_not_recorded | Production: not recorded | Producción: no registrada |
| ux.manager.pack_not_recorded | Packing: not recorded | Empaque: no registrado |
| ux.manager.loads_not_recorded | Loads: not recorded | Cargas: no registradas |
| ux.manager.unavailable | Not available | No disponible |
| ux.manager.missing_daily_count | :n stores without a dated order | :n tiendas sin pedido para este día |
| ux.manager.untracked_group | Not tracked here (:n) | No se registra aquí (:n) |
| ux.manager.why_missed | A driver reported a stop that did not get bread. | Un chofer reportó una parada que se quedó sin pan. |
| ux.manager.why_unassigned | These stores have no driver yet. | Estas tiendas todavía no tienen chofer. |
| ux.manager.why_in_progress | :n stops are still on the road. | :n paradas siguen en ruta. |
| ux.manager.why_clear | Nothing recorded needs you right now. | Nada de lo registrado necesita tu atención ahora. |
| ux.manager.why_skipped | Steps nobody records are skipped. | Se omiten los pasos que nadie registra. |

- **Tests:**
  - Rewrite the release-first assertions in `run_manager_phone_tests.php` (next action around `:44-135`, kitchen action around `:212-247`) in the same PR; they pin today's behaviour.
  - New ladder cases: not_recorded production does not give `bake`; untracked pack does not give `pack`; no commit and no saved items does not give `release`; failed still wins; kitchen_action equals next_action filtered to kitchen steps.
  - Render capture: no `>0 / N` for a not-recorded ctx.
  - A pure stage-state table test where only covered rows count as done.
- **Acceptance:** the `$metric` closure (`manager.php:261-264`) and its `(int)` reads (`:266-274`), which fall back to 0, are replaced by a reader that keeps the state. The spec rows above flip from `fix (P3)` to `live`.
- **Done (P3):** landed as written, with these notes for later packets.
  - Recording is ledger-based and date-level: `bakery_manager_phone_recording` checks for a production `inventory_movements` row, a `pack_progress` row and a `driver_loads` row for the date. `manager.php` computes it once (`:346`) and passes it to the phone. Kitchen shows the not-recorded label with no bar and no count, hides short products, and adds the "steps nobody records are skipped" line under the bake card.
  - The `$metric` closure is gone. `manager.php:274` builds `$metricCells` with `bakery_manager_phone_metric_cell`. The administrator desktop still derives whole numbers from those cells until P8 retires its tiles. Daily Run reads cells with `bakery_daily_run_cc_value` (`includes/daily_run.php:135`) and shows a dash for an unavailable metric; its stage logic is unchanged.
  - The phone scores now come from the phone's own origin-filtered rows: Assigned is assigned over assigned plus unassigned, In progress is pending plus in transit, Missed is `bakery_manager_phone_missed_score` over the Missed tab buckets. Orders still uses the command-center count (not origin-filtered) and now shows the missing-daily count and a link to the missing review.
  - Release needs commits enabled, no commit and saved plan items for the date. Before any assignment exists, unassigned is still the next step once the kitchen steps are done, but its card is neutral grey, and the Assigned and Missed tiles stay quiet until then. When any step was skipped, in progress and clear are neutral too, and clear reads "Nothing recorded needs you right now" instead of "The day looks on track", so a day built from unrecorded steps is never green.
  - The Missed desk groups `production_fg_shortfall` (no production movement), `load_incomplete` and `route_unreconciled` (no driver load) in one collapsed row through a new `untracked_types` option on `bakery_exception_desk_manager_markup`. `production_plan_uncommitted` is not grouped; it still shows as a critical card every day nobody commits (see section 9, item 1).
  - Baker presence counts `baker_day.php` opens and labels pages through the lang files.

### P4. The manager who drives
- **On screen:**
  - A "Tu ruta" card on Today.
  - A one-line manager strip on `driver.php?me=1`. It is dismissable with `<details>`, carries the date, and opens the view the ladder chose.
  - "Open route" on her own Routes card uses `bakery_staff_my_route_href` (`includes/staff_driver_profile.php:119`).
  - The bell footer (`includes/staff_alerts.php:104`) and the overflow alert (`:252`) open the viewer's role home instead of `index.php`.
- **Files:** `includes/manager_phone.php`, `driver.php`, `includes/staff_alerts.php`, `css/manager_phone.css`, tests (`run_manager_phone_tests`, `run_driver_route_ux_tests`, `run_staff_alert_tests`), `lang/en.php`, `lang/es.php`, this doc. (`tests/run_driver_staff_mode_tests.php` does not exist on main.)
- **Include cost:** `includes/manager_phone.php` requires `product_inventory.php`, `route_manager_cash.php` and `cod_turnins.php` at load (`:15-17`). `driver.php` must require it only inside the manager-and-driving-as-self guard, so plain drivers pay nothing.
- **Lang keys** (about 5): Tu ruta / Your route; :n left / quedan :n; the strip label; Abrir modo gerente / Open Manager Mode. A new key is needed for the footer because `alerts.view_all` says "Open Operations Dashboard" (`lang/en.php:105`).
- **Acceptance:**
  - The strip uses only `bakery_manager_phone_pulse`, never the command center or Daily Run.
  - It is gated on role `manager` and driving as self (`bakery_staff_driving_as_self`, `includes/staff_driver_profile.php:109`) before any query.
  - Plain drivers see byte-identical output.
  - No `nav.php` change.
- **Done (P4):**
  - "Your route" on Today comes from `bakery_manager_phone_own_route_card` (`includes/manager_phone.php:754`), fed by `bakery_manager_phone_own_driver_id` (`:737`, manager role only, through `bakery_staff_own_driver_id`). It counts her stops from the phone's own stop rows and links `bakery_staff_my_route_href` with the date. It sits under the Next card. Her own "Open route" on the Routes tab uses the same link.
  - The strip on `driver.php` is one PHP block at column 0 (`driver.php:795-797`), so it adds no literal HTML. `run_driver_route_ux_tests` checks that the inline HTML of `driver.php` is identical with and without that block, that the role check comes before the include and the query, and that `manager_phone.php` is required nowhere else in `driver.php`. The view follows the first two ladder steps (`bakery_manager_phone_pulse_from_counts`, `:781`): Missed when a stop failed, Routes when stops have no driver once any assignment exists, otherwise Today, where the full ladder runs. Its styles are inline in the strip, because `css/manager_phone.css` restyles `body.workspace-manager`.
  - `run_driver_workflow_tests` checks on the test database that the pulse counts equal the Missed tab buckets for a failed, a pending and an unassigned stop.
  - The bell footer and the overflow alert use `bakery_staff_alerts_home_path` (`includes/staff_alerts.php:80`, through `bakery_role_home`). A manager gets `manager.php` and the new key "Open Manager Mode" (her login home may be her own route, so the label names the page, not "home"); the overflow line says "more situations in Manager Mode". An administrator's home is still `index.php`, so the footer keeps "Open Operations Dashboard" and the overflow keeps its dashboard wording.
  - New keys, appended at the end of the `ux.*` block: `ux.manager.my_route_title`, `my_route_left`, `pulse_label`, `pulse_failed`, `pulse_unassigned`, `pulse_quiet`, `open_home`, `overflow_home`.

### P5. Quiet the perpetual alarms at the source (waiting for owner decision)
- **On screen:**
  - The bell, Today, Daily Run and the Missed desk stop raising FG shortfall, load incomplete and routes not closed on dates with no production, pack or load rows. One info row replaces them.
  - Daily Run stages show "Not tracked".
  - Daily Run can close when the only gaps are untracked steps. This widens a write gate (`bakery_daily_run_close_day`, `includes/daily_run.php:70-111`, writes the closeout row and carries pan forward), so it needs explicit owner sign-off.
- **Rule:** date-level and ledger-based. Any recorded row for the date turns the check back on for every driver. `needs_closeout` requires a load only when the date has zero `driver_loads` rows (today it is per driver, `includes/product_inventory.php:1056-1062`).
- **Code changes:**
  - The `needs_closeout` rule above.
  - Coverage returns null when nothing is recorded. Its callers on main are `includes/daily_run.php:924` and `includes/dashboard_command_center.php:416`.
  - `bakery_exception_desk_product_shortages` (`includes/exception_desk.php:121`, used by `production.php:618` and `includes/today_list.php:244`) uses the shared coverage helper.
  - The Daily Brief FG maths (`includes/daily_brief.php:596-645`, inside `bakery_daily_brief_production`) uses it too.
  - Severity is aligned: `route_unreconciled` is `warning` in the command center (`includes/dashboard_command_center.php:692-693`) but `critical` in Daily Run (`includes/daily_run.php:1162-1163`); `production_fg_shortfall` is raised by both (`dashboard_command_center.php:428`, `daily_run.php:947`) and must dedupe.
- **Files:** `includes/product_inventory.php`, `includes/dashboard_command_center.php`, `includes/daily_run.php`, `includes/exception_desk.php`, `includes/daily_brief.php`, `includes/operational_exceptions.php`, `includes/manager_phone.php`, tests (daily_run_core, daily_run_close_exact, exception_desk), `lang/en.php`, `lang/es.php`, this doc.
- **Verified test impact:** the incomplete-load scenario in `tests/run_daily_run_core_tests.php` relies on zero `driver_loads` rows. The fixture deletes them at `:121-127`, then seeds orders and assignments with no load at `:359-367`. It asserts 2 incomplete loads and a `load_incomplete` blocker at `:377-394`.
  - `bakery_inventory_load_progress` can stay raw, so `:377` stays green.
  - The Daily Run metric and blocker assertions at `:384-394` will change. That needs explicit owner sign-off in the claim issue.
  - Add a case with one loaded and one unloaded delivering driver, and a case that closes an untracked-only day and checks the stored closeout row and pan carry.
- **Keep green:** the full gate (daily_run_core, close_exact, staff_alert, today, exception_desk/workshop/connection, daily_status, golden_day_qa, production_plan_commit, pack_list_coverage, pack_list, production_manager_dashboard, manager_phone).

### P6. Routes tab tells the cash and proof truth
- **Depends on:** P2 and P3 (it uses `ux.manager.loads_not_recorded`).
- **On screen:**
  - Cash shows "Cobrado registrado $X · N paradas sin registrar". Prepaid stops are excluded.
  - The turn-in box starts empty (today it is pre-filled with collected cash, `includes/manager_phone.php:977`). No COD stops means no panel.
  - Credits taken back are shown only for stops with `delivery_confirmed_at` set (`daily_orders.credits_taken_back` defaults to 0, `database/schema/001_baseline.sql` and `013_delivery_confirmation.sql`).
  - A proof-photo count uses the confirm-gate rule and is labelled with it, because Delivery Review and Route Health (`includes/route_stop_proof.php`) and Route Summary (`bakery_route_summary_is_pod_photo`, `includes/route_summary.php:128`) count proof differently. Unifying them is an owner decision.
  - "Turn-in recorded 12:41 by Laura" comes from `cod_turnins.recorded_by_user_id`.
  - Close route appears only with a load row, and the close sheet (`?sheet=close`, `includes/manager_phone.php:1331-1385`) shows "Cargas no registradas" with no van math when there is none.
  - Idle drivers are neutral.
  - Delivery review links carry the date (today `includes/manager_phone.php:811` has none).
  - The Route Health and Driver Reports links (`includes/manager_phone.php:810` and `:813`) are dropped.
  - Route Manager fix: after a successful turn-in save, `includes/route_manager.js:1592-1593` calls `renderDeliveryList()` and `updateStatusPanel()`, which do not exist. The page then shows a false "Could not record COD turn-in". The fix calls `updateDeliveryList` (`:1403`) and `updateStatistics` (`:461`).
- **Cash rows:** `route_manager_compute_cash_summary` reads the derived keys `square_prepaid` and `cod_override_reason` (`includes/route_manager_cash.php:54-55`), which Route Manager builds in PHP (`includes/route_manager.php:174-175`, via `bakery_stop_square_prepaid`, `includes/cod_square_guard.php:15`). The phone rows (`bakery_manager_phone_driver_stops`) must go through the same row shaping: those keys, the `bakery_payment_terms_pan_dulce_collection_sql` CASE (`includes/route_manager.php:48`) and the delivered normalization (`:65-67`). Extract a shared row normalizer into `includes/route_manager_cash.php` rather than copy it.
- **Files:** `includes/manager_phone.php`, `includes/route_manager_cash.php`, `includes/route_manager.js`, `css/manager_phone.css`, tests (`run_route_manager_cash_tests`, `run_manager_phone_tests`, `run_route_health_tests`, `run_driver_reports_tests`), `lang/en.php`, `lang/es.php`, this doc. `run_route_health_tests.php:155` and `run_driver_reports_tests.php:70` pin the dropped links and are rewritten in the same PR.
- **Acceptance:** a prepaid row is excluded through the phone path (tested, not just present in the SELECT). Route Manager's own numbers are unchanged apart from the bug fix; whether its cash panel also splits recorded and estimated is an owner decision. Check the JS in a browser on Staging after the push.

- **Done (P6):**
  - Phone stop rows (`bakery_manager_phone_driver_stops`) select the same cash columns as Route Manager, column-guarded: the Square fields, `cod_square_override_reason`, `credits_taken_back`, `delivery_confirmed_at`, the `bakery_payment_terms_pan_dulce_collection_sql` CASE, `order_total_estimate` and `customer_id`. Each row goes through `bakery_manager_phone_shape_stop`, which calls the shared `route_manager_cash_shape_row` (`includes/route_manager_cash.php`). Route Manager now shapes its rows with the same function and builds its delivered status with the shared `route_manager_cash_delivered_status_sql`. The phone keeps the raw assignment status in `delivery_status` (the scores and the Missed tab count it) and carries Route Manager's delivered rule in `cash_delivery_status` for cash and proof. On the snapshot, phone cash equals Route Manager's cash summary for every driver on four dates.
  - `route_manager_compute_cash_summary` gains `collected_recorded` and `collected_estimated`; every existing key is unchanged. Route Manager's panel is unchanged (whether it also splits recorded and estimated stays an owner decision).
  - The cash panel (`bakery_manager_phone_driver_cash`) shows "Cobrado registrado $X · N paradas sin registrar", a separate labelled estimate line, the Square-prepaid exclusion, and "Entrega registrada a las 12:41 por Laura: $X" from `cod_turnins.recorded_at` and `recorded_by_user_id`, or "Entrega de efectivo: no registrada". The turn-in box starts empty and is required. No COD stops and no recorded turn-in means no panel.
  - Credits taken back (`bakery_manager_phone_driver_credits`) sum confirmed stops only and show only when above 0. The proof line (`bakery_manager_phone_driver_proof`) counts delivered stops with a Before, After or Receipt photo for that store and date, and names the confirm rule.
  - Close route needs a load row for that driver (`load_id` on the closeout board). Without one, the card says "Cargas: no registradas". The close sheet checks the same thing (`bakery_manager_phone_driver_load_state`, computed in the build when `?sheet=close`) and shows only that line, with no van math and no default returned count.
  - Idle drivers are neutral; only failed stops make a card loud. The Delivery review link carries the date. The Route Health and Driver Reports links are gone from the phone (both pages stay in the manager nav), and `run_route_health_tests` and `run_driver_reports_tests` now assert they are gone.
  - The closeout board, turn-ins and proof photos load once, only for the Routes tab (`bakery_manager_phone_route_facts`).
  - Route Manager: a successful turn-in save calls `updateDeliveryList` and `updateStatistics`, so it no longer shows "Could not record COD turn-in". This is read-checked only (no node on the laptop); confirm it in a browser on Staging.
  - Side effect: the phone rows now carry `customer_id`, so the per-stop store photo buttons on the mission timeline (added in `adda2e8` but never shown, because the column was missing) now appear.

### P7. Kitchen on the bake day
- **On screen:**
  - Header "Entregas :fecha · horneado :fecha_horneado", using the cadence helpers (section 3). Friday lists Sat, Sun and Mon.
  - Plan source label: "Liberado 3:10 pm por Danny" (from the commit row's `committed_by_user_id`) or "Horneando con pedidos".
  - The target is the committed plan, otherwise live demand. Today Kitchen uses saved draft plan items as the target (`manager.php:373-375`), which breaks decided rule 8.
  - Per-cover changes against standing.
  - Made and Packed with who and when, or "no registrado".
  - The button opens the bake-date page. Today it opens Production Center or Daily Production for the delivery date (`bakery_manager_phone_kitchen_action`, `includes/manager_phone.php:1011-1037`).
  - The wrong cadence sentence (`manager_phone.cadence`, `lang/en.php:2423`, "The bake sheet uses the same date") is replaced by a new key. The old key stays unused.
- **Link target:** `production_manager.php` still prints 0 and "Not started" when nothing is recorded (`includes/production_manager_dashboard.php:493` and `:1758`, Made at `production_manager.php:515` and `:1019`). Either add `production_manager.php` and `includes/production_manager_dashboard.php` to P7 with the same not-recorded flags, or keep the Kitchen link on a not-recorded-safe page until they are fixed.
- **Files:** `includes/manager_phone.php`, `manager.php`, `includes/production_plan.php`, `css/manager_phone.css`, `tests/run_manager_phone_tests.php`, `lang/en.php`, `lang/es.php`, this doc (plus the two Production Manager files if chosen above).
- **Acceptance:** Kitchen never writes. Release stays on the existing POSTs (Production Center through `includes/production_center_actions.php:497`; Baker Day through `includes/baker_day.php:892`).
- **Keep green:** production_cadence, production_manager_dashboard, production_plan_commit, manager_phone.

- **Done (P7):**
  - The made, packed and bake-target maths moved out of `manager.php` into `bakery_production_kitchen_state` (`includes/production_plan.php`). The target is `bakery_production_bake_list`: the committed plan, otherwise live demand. Saved drafts are no longer the target; the helper still counts them as `planned_products`, because the release step asks whether there is something to commit. The administrator desktop reads the same helper, so its production table now shows the bake-list target too. Its "below demand" badge applies only to a committed plan, and a draft-only product no longer appears.
  - The helper also returns who and when: the latest production movement (`inventory_movements.created_by_user_id`, `created_at`) and the latest pack check. Kitchen prints "Producción registrada 5:40 a. m. por Ana" and "Último empaque marcado 7:05 a. m. por Beto" only when that step is recorded.
  - The Kitchen header comes from `bakery_manager_phone_kitchen_cadence`, a pure wrapper on `bakery_production_cadence_delivery_legs`: "Entregas sáb 5 dic · horneado vie 4 dic". When the bake covers more than one day, it adds "Este horneado cubre sáb 5 dic, dom 6 dic, lun 7 dic". When Pan Dulce and Sour Flour bake on different days, it shows one `production_cadence.day_chip` line per family. The old `manager_phone.cadence` sentence is replaced by `ux.manager.kitchen_cadence`; the old key stays in the lang files, unused.
  - Plan source: "Liberado 3:10 p. m. por Danny" from the commit row's `committed_by_user_id`, or a quiet "Horneando con pedidos" chip. The loud "not committed" chip and its helper are gone. The build reads the plan state once; `render_kitchen` no longer calls `bakery_production_plan_state` or `bakery_production_produce_targets_by_product`.
  - Changes from standing for each covered day come from the demand review summary (`bakery_manager_phone_cover_changes`, Kitchen tab only, at most three days). A covered day with no dated orders says "todavía sin pedidos fechados", never "0 changes".
  - **Link target, decided:** the Kitchen buttons stay on Production Center and Daily Production for the delivery date. `production_manager.php` still prints 0 and "Not started" when nothing is recorded, so Kitchen does not send the manager there until a later packet gives Production Manager the same not-recorded flags. The header shows the bake date instead.

### P8. Card registry: one manager page for both roles
- **On screen:**
  - `bakery_manager_card_registry()` in `includes/manager_phone.php` renders the same cards for manager and administrator, plus admin-only cards.
  - An in-page Today / Routes / Kitchen / Missed tab strip, shown only when `!bakery_manager_is_phone_workspace()`, reusing the `nav.manager_*` keys. Today the tabs exist only in the manager branch of `includes/nav.php` (`:448-464`), a hot file this packet does not touch.
  - Two-column grid at 900px and wider, chosen by screen width, not role.
  - "Personalizar" cookie to hide or collapse non-critical cards and pick a default tab. It follows the workshop-cookie pattern (`includes/exception_workshop.php:15-151`) and writes no DB row.
  - `?annotate=1` (admin-only, read-only) prints each card's id and spec anchor.
  - The deploy board (`manager.php:698-922`) moves to the bottom in a collapsed `<details>`. Its POST handlers stay byte-identical. A `?view=deploy` URL would not work: `bakery_manager_phone_view` (`includes/manager_phone.php:30`) only whitelists today, routes, kitchen and missed, and the POST redirect at `manager.php:244-246` runs through it.
  - The manager exception queue reads Daily Run blockers instead of command-center exceptions (`manager.php:159`), so Daily-Run-only blockers become ownable.
  - The duplicate desktop sections retire.
  - `manager.php` is added to the admin workspace-mode allowlists (`bakery_admin_workspace_mode_pages`, `includes/admin_workspace_mode.php:57-130`) so the admin can preview it in focused modes.
- **Files:** `manager.php`, `includes/manager_phone.php`, `includes/manager_mode.php`, `includes/exception_desk.php`, `includes/admin_workspace_mode.php`, `css/manager.css`, `css/manager_phone.css`, tests (manager_mode, manager_phone), this doc, `lang/en.php`, `lang/es.php`.
- **Tests:**
  - Rewrite `run_manager_mode_tests.php:47-59` against registry ids, including the `.manager-handoff-board` CSS pin at `:59`.
  - Output-buffer snapshots of each phone view from a fixed stub ctx, taken before and after the change.
  - Registry-to-spec parity on id, order and default.
  - The admin render contains all four view links.
  - The preference parser rejects unknown ids and never hides critical cards.
- **Acceptance:**
  - `bakery_manager_is_phone_workspace()` decides only the nav shell; the in-page tabs cover the admin.
  - `?date`, `?view` and `?sheet` behave as before.
  - The deploy suites mapped to `manager.php` stay green.

- **Done (P8):**
  - `bakery_manager_card_registry()` (`includes/manager_phone.php`) lists every row of the Card registry, in order, with tab, roles, default, critical and the render function. `run_manager_phone_tests` fails when the registry and this table differ on id, order, tab, roles, default or critical, or when a render function is missing. Each tab (`bakery_manager_phone_render_today`, `_routes`, `_kitchen`, `_missed`) now prints its cards through `bakery_manager_phone_render_cards`, one `bakery_manager_phone_card_<id>` function per top-level card, with shared values from `bakery_manager_phone_<tab>_vars`. To reorder a card, move its row here and its line in the registry. The manager's four views render the same as before (whitespace-normalized output from P7 and P8 is identical on the snapshot), apart from the new Personalizar row at the bottom.
  - Both roles render the same cards. `bakery_manager_is_phone_workspace()` decides only the nav shell and the viewer role. Administrators get an in-page Today / Routes / Kitchen / Missed strip (`bakery_manager_phone_tabs_html`, `nav.manager_*` keys), Daily Run and Daily Brief links in the header, and no manager adjust bar. Their own cards print below the view, in registry order and gated by the registry: attention queue (`exception_workshop`), recovery, route planning (Capacity column retired), driver board, baker app activity and workflow audit. The Staging to Live board is last, inside a collapsed `<details>` that opens after a promotion is queued. Its markup and the POST block are byte-identical to before. The driver board, baker activity and workflow audit were not on the retire list, so they stay as administrator cards with their own rows.
  - Retired from the administrator page: the scorecard, the bake-to-dispatch handoff cards, the 720px desk fallback (the desk now comes from the Missed tab), "What is going to production", "Packing readiness", "Manager tool suite", the "Production → packing → dispatch" tiles with `bakery_manager_handoff_board` (it read draft plans as production), and "What the manager owns".
  - Personalizar is a GET form at the bottom of the page. It sets the `bakery_manager_cards` cookie and redirects back to the same date and view (`bakery_manager_card_prefs_handle_request`, before any output). It writes no database row. `bakery_manager_card_prefs_parse` drops unknown ids and never hides or folds a critical card or the deploy board. Cards printed inside another card (driver cash, route close, proof photos, plan source) can be hidden but not folded. A saved default tab applies only when the URL names no view; `?view`, `?date` and `?sheet` behave as before.
  - `?annotate=1` prints each card's id and its place in this spec above the card, for administrators only. It adds no form and changes nothing else. The manager role ignores it.
  - At 900px and wider the cards lay out in two columns; the header, tabs, alerts, Next card, driver board, adjust bar and administrator section span both. `manager.php` is in both administrator focused-mode allowlists.
  - **Not done in P8, on purpose:**
    - The queue still reads command-center exceptions, not Daily Run blockers. Daily Run adds blockers without an exception `type` (for example "Production still in progress"). Feeding them to the desk would put new cards on the Missed tab and the bell, and that overlaps P5, which still waits for the owner.
    - The `$options` pass-through to the exception desk (section 6) is not done either.
    - The per-driver count query in `manager.php` still feeds `driverRows`.

## 6. What gets consolidated or retired

| Item | Where (main) | Packet |
|---|---|---|
| Second command-center build | manager.php:156, includes/daily_brief.php:36 | P2 (done) |
| Always-on movable/skip stop queries | includes/manager_phone.php:143-144 | P2 (done) |
| Handoff board and timeline on the phone path | manager.php:165, manager.php:566-573 | P2 (done) |
| `$metric` closure that falls back to 0 | manager.php:261-274 | P3 (done) |
| Daily Run int casts that flatten unavailable to 0 | includes/daily_run.php:1001-1005, 1113-1117, 1215-1217 | P3 (done) |
| Two next-step ladders | includes/manager_phone.php:189 and :1011 | P3 (done) |
| Inline production and packing maths | manager.php:325-491 | P3 (flags, done) and P7 (moved to one helper, done) |
| Three FG-shortfall formulas reduced to one | includes/product_inventory.php:211, includes/exception_desk.php:121, includes/daily_brief.php:596-645 | P5 |
| Duplicate production_fg_shortfall rows and mismatched route_unreconciled severity | dashboard_command_center.php:428 and 692, daily_run.php:947 and 1162 | P5 |
| Exception desk re-queries | includes/exception_desk.php:554-563 (pass `$options`) | P5 or P8 |
| Route Health and Driver Reports links on the phone | includes/manager_phone.php:810, 813 | P6 (done) |
| `bakery_manager_handoff_board` (reads draft plans as production) | includes/manager_mode.php:237-275 | P8 (done) |
| Per-driver count query | manager.php:276-308 (replaced by `bakery_manager_phone_driver_stops`) | P8 |
| Desktop duplicate sections | manager.php:1027-1060, 1070-1139, 1211-1256, 1257-1290, 1318-1335, 1390-1398, 1473 onward | P8 (done) |
| Constant Capacity column | includes/manager_mode.php:223 | P8 (done) |

**Out of scope, recorded so they are not forgotten:**
- The bell runs the command center for today, tomorrow and assigned dates on every admin or manager page (`bakery_ops_exceptions_for_date`, `includes/operational_exceptions.php:681-687`). It is a separate request, so the P2 memo does not help it. P5 makes its content honest; its cost is not addressed.
- `includes/today_list.php:420` and `includes/production_workflow_strip.php:16` build Daily Run on their own.

**Candidates, not scheduled:**
- `today.php` could fold into the Missed tab after P5.
- Route Health, Driver Reports and Route Summary nav entries could be removed. That is a `nav.php` / `navigation_catalog.php` decision for their single writer.

## 7. How to update a view later

1. **Change the wording:** edit the draft wording table in the packet, then the lang writer appends new `ux.manager.*` keys to both files. Never edit existing keys in place.
2. **Change what a card shows or where it links:** edit its Card registry row and set its status to `fix (next)` (or `fix (Pn)` once a packet claims it). An agent changes only that card's render function and keeps the row and code matched. The test enforces the source and status.
3. **Reorder, hide or retire a card for everyone (after P8):** edit the row, then move, flag or delete one line in `bakery_manager_card_registry()`. The parity test fails until both match.
4. **Hide a card just for yourself (after P8):** use Personalizar. Next step and Missed cannot be hidden.
5. **Add a card:** add a spec row (question, source, not-recorded rule, action link) with status `planned (next)`, then one registry line and one render function, both inside `includes/manager_phone.php`. No new page, module or nav item.
6. **See what is on screen (after P8):** open `manager.php?annotate=1` as administrator.

Rules every change must keep:
- "Not recorded" is never 0 and never green.
- Views never write, except the existing POST forms.
- Completing exception work never hides a still-true fact.
- Dated beats standing.
- i18n goes in both lang files, with no en or em dashes.

## 8. Decided rules (with sources)

1. The manager role gets the phone-first `manager.php` (Today, Routes, Kitchen, Missed). Administrators keep Daily Run, Dashboard and Brief as the desktop spine. Source: BAKERY_PRODUCT_CONTEXT.md:56; includes/manager_phone.php:19-22.
2. Extend the Dashboard pattern: honest zero versus unavailable. Source: BAKERY_PRODUCT_CONTEXT.md:87-90.
3. Daily Run is the spine; strengthen its stages rather than routing around them. Source: BAKERY_PRODUCT_CONTEXT.md:91-94.
4. Keep runtime-degradation honesty (`table_exists`, unavailable states). Source: BAKERY_PRODUCT_CONTEXT.md:222-224, 391-392.
5. Completing exception work never hides a still-true fact. Source: BAKERY_PRODUCT_CONTEXT.md:318-321; includes/staff_alerts.php:13-15.
6. No new top-level page, nav item or second manager OS. Source: includes/agent_work_map.php:821-839 (manager-phone invariants).
7. One mutation path. Phone route close reuses route_closeout.php. Source: docs/AGENT_DEVELOPMENT_MANUAL.md:42; tests/run_manager_phone_tests.php:254-257.
8. Bake target is the committed plan, otherwise live demand; drafts are not the bake target. Source: includes/production_plan.php:384 (`bakery_production_bake_list`). Kitchen and the administrator desktop follow it since P7 (`bakery_production_kitchen_state`).
9. Do not reopen shipped loops. Source: docs/AGENT_DEVELOPMENT_MANUAL.md:76.
10. i18n goes into both lang files in the same change, with a real Spanish translation and no dashes.
11. Manager, baker and driver screens default to Spanish; administrators default to English. Source: tests/run_i18n_tests.php:36-39.
12. Hot files have one writer, and language edits are append-only.
13. Run one local test gate at a time. Settlement stays computed-only.
14. Never price historical invoices from live catalog prices.

## 9. Decisions for the owner

Each item says what is being asked and the default this series uses until the owner says otherwise.

1. **Release policy.** Is committing the bake plan a daily step someone must do? Default: no. When nobody commits, the bakers bake from live orders, the screens say "Horneando con pedidos", and the Next card does not ask for a release.
2. **P5 operating policy.** Should Daily Run, the bell and the Missed desk stop alarming about production, packing, loads and route closeout on days when nobody records those steps, and should Daily Run be allowed to close such a day? Default: P5 waits. Until the owner signs off, the alarms stay at the source and P3 only groups them in one grey row on the Missed tab.
3. **Baker Day access for managers.** Should managers be able to open Baker Day? Today only bakers and administrators can (`includes/navigation_catalog.php:465`, a hot file). Default: no change; Kitchen links to pages managers can already open.
4. **Missed score.** What counts as "missed"? Default: failed stops plus unassigned stops, plus stops still pending once the run is finished; quiet before any route is built.
5. **Personal layout storage.** Where do "Personalizar" choices live? Default: a browser cookie, like the workshop filters. No database table, so they do not follow a person to another device.
6. **Deploy board.** Where does the Staging to Live promotion board sit on the admin page? Default: bottom of the page, collapsed, same buttons and POSTs.
7. **Nav date fix.** The manager nav opens Production Manager with the delivery date (`includes/nav.php:420`) while that page works by bake date. Default: no change in this series (nav.php is a hot file); Kitchen's own button carries the bake date from P7.
8. **Admin who drives.** Should an administrator who also drives get the My Route strip and the "Tu ruta" card? Default: no. Only the manager role gets them.
9. **Laura's landing.** Should Laura still land on My Route after login? Default: yes, unchanged (`includes/staff_driver_profile.php:135-146`); the P4 strip gives her one tap to Bakery Manager.
10. **Lazy-fill contradiction.** BAKERY_PRODUCT_CONTEXT.md:273 says page views lazy-fill a 7-day horizon of dated orders; :340 says page views do not fill the horizon. Default: this series does not touch order generation or lazy-fill. The owner decides which sentence is true and the doc is fixed separately.
11. **Baker shortage flags.** A baker's "flag shortage" note (`bakery_exception_desk_flag_shortage`, `includes/exception_desk.php:212`, posted from `production.php:256` and `pack_list.php:44`) is saved as exception work under a key the manager desk may never show. Default: leave as is in this series; record it for a later packet (re-key it to the aggregate shortfall or list orphan notes on the desk).

## 10. Packet log

- [x] P1 Living spec plus spec check (branch `claude/manager-p1-spec`, claimed in #144; PR link added when pushed)
- [x] P2 One day-state per request (branch `claude/manager-p2-day-state`, claimed in #144; PR link added when pushed)
- [x] P3 Not recorded is never zero, one ladder (branch `claude/manager-p3-not-recorded`, claimed in #144; PR link added when pushed)
- [x] P4 The manager who drives (branch `claude/manager-p4-driving-manager`, claimed in #144; PR link added when pushed)
- [ ] P5 Quiet the perpetual alarms (waiting for owner decision)
- [x] P6 Routes cash and proof truth (branch `claude/manager-p6-routes-truth`, stacked on P4; PR link added when pushed)
- [x] P7 Kitchen on the bake day (branch `claude/manager-p7-kitchen-bake-day`, stacked on P6; PR link added when pushed)
- [x] P8 Card registry, both roles (branch `claude/manager-p8-card-registry`, stacked on P7; PR link added when pushed)

## 11. Background (kept from the old deep dive)

`manager.php` is the management front door for an operating date. The manager role (Laura) gets a phone-first focused workspace: Today, Routes, Kitchen, Missed, and a More drawer. Administrators keep the desktop command center (workshop, attention queue, recovery forms) and the ops menu. It centers the work a floor manager has to own: are dated orders ready, does every stop have a route and driver, what is happening across drivers right now, and what must be reconciled before the day can close.

Responsibility boundaries:
- **Bakery Manager:** triage, supervision, production and packing handoff, baker workflow visibility and day-level navigation. It is a read-first command surface, not another source of truth.
- **Daily Orders:** the dated commercial commitment and demand corrections.
- **Driver Assignment:** dated route ownership and route shaping.
- **Route Manager / My Route:** stop-level route work and delivery execution.
- **Route Closeout:** loaded versus delivered, returned and waste reconciliation.
- **Daily Run:** the authoritative operating-day checklist and final closeout gate.

Bakery Manager points to the established workflow rather than recreating it, so the route tools do not grow a second set of competing edits.

Known limits that still hold:
- Exception acknowledgement, owner, note and completion live in `manager_exception_work`. Completing that row never suppresses the live operational exception.
- Driver progress is based on recorded assignment status, not a live location or communication signal.
- Production, packing, finished goods and pickup loads remain canonical linked modules. The phone Kitchen board is read-only; edits stay on their own pages.
- Day-of phone sheets (move one stop, dated quantity, skip, close route) call existing helpers. Driver Assignment remains the canonical wide route board.
