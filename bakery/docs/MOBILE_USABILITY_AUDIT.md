# Mobile usability audit

**Date:** 2026-12-03.
**Scope:** the screens people actually use (`docs/PAGE_USAGE.md`), checked on a phone and a tablet as driver, baker, manager, cashier and administrator. The goal was that every tap works, the navigation stays on screen, and pages stay light on older phones and slow data.

## Method

- **Server:** a local copy on the test database (refreshed from the Live snapshot), started with `php -S`, using real role sessions: driver, baker, manager, cashier and administrator.
- **Screen sizes:**
  - 360 × 740 is the main phone size. It matches the small Android phones the drivers use.
  - 768 × 1024 is a tablet.
- **The same in-page check on every screen:**
  - horizontal overflow
  - tap targets under 44 px (40 px inside the bar)
  - targets covered by a fixed or sticky element, tested with `elementFromPoint` at each target's centre
  - text inputs under 16 px, which make iPhone Safari zoom
  - fixed and sticky bars
  - document size, resource size and count, and DOM node count
- **By hand:**
  - opened the More sheet and tapped every item in it
  - switched language and signed out
  - changed the date on each date control
  - switched between the Now and Ruta views
  - opened the Baker Day drawers at the end of each stage
- **Limits:**
  - Sizes are local and uncompressed. Live gzips HTML, CSS and JS, so its numbers are smaller.
  - Local adds a yellow "ENTORNO LOCAL" banner that Live does not have.

## Screen by screen

| Screen (role, size) | What the check found | Status |
|---|---|---|
| driver.php, Now view (driver, phone) | **More sheet opened under the route docks.** The "Indicaciones / Ya llegué" dock and the quick-photo button (z-index 1200) sat over the bottom of the sheet. Language and **Salir** could not be tapped, and a tap on "Salir" pressed "Ya llegué". 22 targets were covered. | **Fixed** |
| | Language buttons in the sheet were 46 × 26 px. | **Fixed** (44 px, the shared touch token) |
| | A tap outside the open sheet also pressed whatever was behind it. | **Fixed** |
| | **About 2 MB on every route load:** HTML 203 KB plus 37 files (scripts 1,400 KB, CSS 372 KB). About 1.1 MB of that is Google Maps (1,023 KB of script) and the Roboto font CSS it pulls in (87 KB). On a phone the map is a small box at the very end of the Now view. | **Fixed:** 862 KB and 21 requests at the top of the Now view. Maps loads when the driver scrolls near the end or opens Ruta. |
| | Small targets: day arrows 36 px wide, "HOY" date 36 px tall, "Agregar / quitar" 32 px tall, calendar label 36 px tall. | Left (driver files belong to the driver train) |
| driver.php (driver, tablet) | Map tools sat under the route dock on the first screen. They are in the page flow and scroll clear. | No change |
| time_clock.php (driver, cashier, phone) | Nothing to fix. The page is 26 KB with 121 nodes. | OK |
| survey.php hub (driver, phone) | **The date field was 14.4 px, so the iPhone zoomed in on every tap.** | **Fixed** (16 px) |
| pack_list.php (driver, phone) | **636 KB of HTML and 4,549 DOM nodes.** That is slow to parse on an old phone. The "Dom" day button is 26 px wide. | Left (needs a pack-list change; driver train) |
| call_headquarters.php, driver_stops.php (driver, phone) | No blocking issue. | OK |
| baker_day.php, all stages (baker, phone) | **Title and date label were dark on the dark green header** (base.css colours every h1), so they were unreadable. | **Fixed** |
| | **The date row broke onto three lines,** pushing the ← and → arrows onto rows of their own. | **Fixed** (the label stacks over the date) |
| | The Forma stage page is 255 KB with 2,041 nodes, and Empaque is 407 KB with 2,587 nodes. | Left |
| | The bottom bar is 117 px tall (two rows with the clock status) over 62 px of page padding. I opened the last drawer and scrolled to the end: no control is covered, because the page reserves its own space. | No change |
| baker_mix.php (as driver) | 403, as designed. | OK |
| manager.php: Hoy, Rutas, Horno (manager, phone) | The "Ir" button is 36 px wide. Nothing is covered; the alert bell has its own reserved strip. | Left (minor) |
| index.php dashboard (administrator, phone) | **The date field was 14.4 px (iPhone zoom).** | **Fixed** (16 px) |
| | **Ten "Dismiss" buttons were 65 × 28 px.** | **Fixed** (44 px) |
| | **The quick-photo button sat under the sticky top bar,** which is two rows tall on a phone. | **Fixed** |
| | "Daily Run →" and the other brief links are 21 px tall. | Left (minor) |
| route_summary.php (manager, phone) | **The date and driver pickers inherited 0.8 rem (iPhone zoom).** | **Fixed** (16 px) |
| login.php, guias.php (signed out) | **The two logos weighed 260 KB and 56 KB,** shown at 324 px and 336 px wide. This is the first page on every new phone. | **Fixed:** 12.5 KB and 11 KB copies at the displayed size (2× for retina) |

No screen scrolls sideways at 360 px.

## What changed

| File | Change |
|---|---|
| `css/nav.css` | While a More sheet is open (`body.bakery-nav-more-open`), the bar is lifted to z-index 1250 and the route docks and quick-photo button are hidden. Language buttons in the sheet are at least `--sf-touch-min` (44 px) tall. |
| `includes/shell.js` | Sets `bakery-nav-more-open` while a sheet is open. A tap outside closes it and does nothing else; a tap on another bar tab still goes through. Escape closes it. |
| `driver.php` (map loader only) | Google Maps loads when the map box comes within 600 px of the screen, or when the end of the Now view does. On the Now view the small map stays hidden until Maps loads, so a 1 px marker right after the map's column is watched instead (old Chrome, WebView 51–57, Samsung Internet 5–6 and Edge 15 never report a zero-height box and have no `isIntersecting`, so the ratio is checked too). There is no scroll listener (the touch-tokens rule forbids viewport listeners). Data-saver mode keeps its "Load map" button. While Maps downloads, the "map unavailable" note stays hidden; it shows again on a failure or after 20 s. A failed download (offline) is forgotten: Maps loads again when the phone comes back online, from the "Load map" button, which shows again, or from a Suggest tap. **Suggest order** needs the map, so a tap before the map is ready starts the download, shows "Loading", and runs Suggest once the map is up; after 15 s it reports the failure as before. That guard is a listener on the button inside this loader, so `driver_route.js` is not changed. |
| `css/baker_day.css` | White title and date label on the green header. On a phone the date label stacks over the date. |
| `css/dashboard.css` | 16 px date field; 44 px Dismiss buttons. |
| `css/route_summary.css` | 16 px date and driver pickers. |
| `survey.php` (one CSS line) | 16 px hub date field. |
| `css/store_photo_quick.css` | On a phone, the quick-photo button paints above the 1100 top bar. |
| `login.php`, `guias.php`, `assets/logos/*-336.png`, `*-324.png` | Small logo copies; the width and height attributes match, so nothing shifts while loading. |

Tests: `tests/run_mobile_chrome_tests.php` (41 static checks), listed under the touch-tokens mission in `includes/agent_program_map.php`.

## Visible changes to tell the team about

- **Driver Now view:** the small map at the end appears a moment after the driver scrolls down to it, instead of loading with the page. On the Ruta tab it loads as soon as the tab opens.
- **Suggest order:** tapped before the map has loaded, it shows "Loading" for a moment and then the suggestion, instead of failing.
- **More sheet:** a tap outside it now only closes it.

## Left for the screen owners

These files belong to the driver and pack trains, or are hot files, so they are listed instead of changed here.

1. **pack_list.php weight:** 636 KB of HTML and 4,549 nodes on a phone. Render the store lists collapsed, or one route at a time.
2. **driver.php small targets:** day arrows 36 px wide, the "HOY" date chip 36 px tall, "Agregar / quitar" 32 px tall, calendar label 36 px tall (`css/driver.css`).
3. **pack_list.php "Dom" button:** 26 px wide.
4. **manager.php "Ir" button:** 36 px wide. **Dashboard brief links:** 21 px tall.
5. **route_summary.php:** placeholder text in place of labels, and small inline links.
6. **`bakery_client_build_id()`** walks the asset folders on every request to compute the build stamp. Cache it per deploy.
7. **Staging only:** the quick-photo button overlaps the Staging banner.

After schema 120 is on Live, `php scripts/usage_report.php` shows real load time, page weight, viewport width, device memory and network class per screen. Use it to pick the next screen to slim down.

---

# Round two: phone, Back and navigation (7 Dec 2026)

The owner asked, on 7 Dec, for the site to be "sooooo usable on a mobile phone", including menus, click-throughs and going backwards, and smooth, clean and professional. Admin and manager views that are used on a computer had to be just as easy at full screen. Claim: #162. The Planning Console part (Back keeps the lens, console as the admin home) is its own PR, #163.

## Who uses what, on which device

From the local Live mirror (`bakerysf_local`, read only), page views over the last 60 days by role and device, and sign-ins over the last 90 days by phone type:

| Role | Device | Screens they live in |
|---|---|---|
| Driver | Android phone (1,449 sign-ins), iPhone (262) | My Route, Call HQ, Survey, Time Clock |
| Cashier | iPhone (102), Android (67) | Time Clock, Product Photos |
| Baker | Android (19), iPhone (8) | Pack List, Baker Day, Mix Today |
| Manager | iPhone (23) | My Route, Bakery Manager, Time Clock |
| Sales | iPhone (9) | Leads, Sales Home |
| Administrator | iPhone (47) and a computer (Windows 9, Mac 1) | Phone: Baker Day, Dashboard, Standing Orders, Login History, Text Center, Route Summary. Computer: Route Manager, Delivery Review, Daily Orders, Customer Hub, Standing Orders, Customers, Planning Console, Product Plan, Standing Routes |

Only the administrator works on a computer. Every other role is on a phone, and most office and counter phones are iPhones. That is why the 16 px field rule below matters: iPhone Safari zooms the whole page into any field under 16 px.

## Method

- **Two servers, same test data.** `main` (e637535) for "before" and this branch for "after", both `php -S` on `bakerysf_test`, refreshed from the 3 Dec Live snapshot. Sessions come from a scratch router that signs in as each role. It is not in the repo.
- **Headless Chrome driven over the DevTools protocol** with an Android user agent and touch:
  - phones at 360 × 740 and 390 × 844
  - computers at 1280 × 800, 1440 × 900 and 1920 × 1080
- **The same in-page check on every used screen:**
  - tap targets under 40 px
  - fields under 16 px or with the wrong keyboard
  - sideways scroll
  - text under WCAG AA contrast (4.5:1, or 3:1 for large text)
  - fixed bars
  - page weight, DOM size
  - console errors and failed requests
- **A scripted Back test** (31 checks) for every kind of overlay, run in a fresh tab so history length can be measured. Each one is opened, then closed with Back, Escape, an outside tap and its own button. The test checks history length, `history.state` and where focus lands after each step.
- **A form-lock test** that pauses the save request, to see the lock, the progress bar, a second submit and a back-forward-cache restore.
- **Throttled 3G** (1.6 Mbps down, 750 kbps up, 562 ms latency, CPU slowed 4×), cold cache, on the main screen of each role.
- **A click-through crawl** for each role: it opens every link two levels deep from the role's home and nav, and records 4xx/5xx, permission bounces, PHP warnings and pages with no way back.
- **Screenshots** are anonymized: every customer, staff and driver name, address, phone and email from the test database is swapped for a placeholder (for example "Customer 12"), and photos are blurred, because this repository is public.

## Navigation windows and Back

**Before.** No sheet, drawer or dialog listened to the phone's Back button. Back always left the page:
- with the Bakery Manager More sheet open
- with the staff menu drawer open
- with a Bakery Manager sheet open (Move stop, Change quantity, Skip stop, Close route)
- with the quick store-photo sheet open

Bakery Manager's sheets were the worst. Each one is its own URL (`manager.php?sheet=move`), and its Close button was a link back. So:
- **opening and closing a sheet added two history entries**, and Back then **reopened the sheet**
- **saving in a sheet did the same**
- the four Bakery Manager views (Hoy, Rutas, Horno, Faltó) each added an entry, so Back stepped through every view before leaving

**After.** One small helper in `includes/shell.js`. No hot file changed, and `nav.php` was not edited.

| Behaviour | How |
|---|---|
| Back closes what is open | Opening any overlay adds one history entry (`history.state.sfOverlay`), right after the tap or key press that opened it. Back closes it and stays on the page. Nothing adds an entry without a gesture: Chrome skips such entries on Back, which would make Back leave the page. |
| No double Back | Closing it another way (its own button, an outside tap, Escape) takes that entry back off. Only a newly opened overlay adds the entry, so one whose page code refuses to close (an upload in progress) can never trap Back. |
| Links and forms while an overlay is open | A link tapped while something is open, inside it or a bottom-bar tab outside it, replaces the overlay's entry. Back from the next page comes straight back with the sheet closed. A form sent while an overlay entry is on top (Sign out from More, or Daily Production's save right after its confirm dialog closes) waits for the entry to come off, then sends. Once a page is leaving, closing an overlay never calls Back, so it cannot cancel the navigation the same tap started. |
| Sheets that are their own page | Bakery Manager's `?sheet=` pages open as an ordinary page, so the phone's Back goes to Bakery Manager under the sheet. Close, the backdrop and Escape go back the same way. A sheet opened directly from a link elsewhere closes in place instead. A save posts in the background, then lands on the result in place of the sheet. Back from the result leaves Bakery Manager, with no sheet or old copy in between. A save that fails on the network is shown as an error and is **never sent again by itself**, because it may have reached the server. |
| Tabs | Bakery Manager's tabs (admin) and bottom-bar views (manager), and Baker Day's stage tabs, replace the page instead of adding history, so Back leaves the screen. |
| Focus | Focus moves into a sheet when it opens. It goes to the panel, not the first field, so the phone keyboard does not jump up. When the sheet closes, focus returns to what opened it. |
| Escape | Closes a sheet that its own script left open, or a sheet page. |
| Coming back from the back-forward cache | No open sheet, locked button, spinner or progress bar is left behind. Pages can also listen for `sf:restored` to reset their own spinners. |
| Driver mode | Untouched. The driver train (#136, inside #138) brings its own Back handling for driver sheets. The helper stays off on driver pages and on the route page a manager opens with Open route (`#driverRouteRoot`), so nobody has to press Back twice. |

**Scripted Back test on the branch: 31 of 31 pass, no script errors.** It covers:
- **More sheet (manager):** each check moves history length 3→4→3, focus goes in and comes back to the More button, and four open/close rounds leave history unchanged.
- **Link inside More:** one Back returns to Bakery Manager closed, and the next Back leaves.
- **Three bottom-bar tab switches:** history stays at 3, and Back leaves.
- **Bakery Manager sheets:** opening one is a single ordinary history step with no gesture-less entry. Back, Close and Escape each close it, and the next Back leaves Bakery Manager with no sheet in between. A sheet opened directly closes in place. A Skip-stop save lands on the result, and Back from there leaves Bakery Manager.
- **Staff menu drawer:** Back and Escape both close it.
- **Quick store-photo sheet:** Back closes it.
- **Scroll position:** on Route Summary, scrolled to 900 px, then a link and Back. It comes back at 900 px.

## Forms on a slow phone

**Before.** Only forms marked `data-sf-loading` locked their button, and very few were. On 3G a second tap sent the save again.

**After.** Any POST form that really submits (one that no page script took over) locks its submit buttons, puts a spinner on the button that sent it, and runs a thin bar along the top of the screen. A second submit while the first is on its way is refused. A server that never answers unlocks after 20 s.
- GET forms (filters, searches, the Billing export download) are not locked.
- `<form method="dialog">` close buttons are not locked either.
- `data-sf-no-lock` opts a form out.
- On old Safari (iOS 12 to 15.3) and Chrome before 81, which do not report the pressed button, the helper uses the submit button last clicked.

Lock test on Bakery Manager (save request paused): locked, bar on, spinner on, second submit refused. After a back-forward-cache restore: unlocked, and the bar is gone. The same test on the Staff page's Deactivate form also locks with no script error. That form has hidden fields named `action` and `id`, which shadow the form's own `action` and `id` properties, so the helper reads attributes instead.

**Post, redirect, get.** Every save on the used screens either goes through `fetch` or redirects afterwards. The one exception was the **Staff page** (`users.php`), which rendered the result straight from the POST, so Back or reload offered to send the form again. It now redirects with a one-time message. The role-change review step and errors still render in place, with what was typed.

### Independent review fixes (8 Dec)

An independent review of the first push (b0cfaa2) found eight defects. All are fixed and checked in headless Chrome over the DevTools protocol:

1. **Closing an overlay cancelled the navigation the same tap started.** Reproduced first:
   - With More open, tapping the Time Clock tab stayed on Bakery Manager.
   - Daily Production's save dialog aborted its own POST (`net::ERR_ABORTED`).

   Now a link replaces the overlay entry, a form waits for the entry to come off, and a page that is leaving never calls Back. Both cases now go through (`production.php?...&saved=1`).
2. **Close Route without the pressed button.** iOS 12–15.3 and Chrome before 81 lack `event.submitter`. Close Route now carries `action=close_route` in a hidden field, and the helper falls back to the last-clicked submit button. Checked with `event.submitter` hidden: the pressed button still gets its spinner.
3. **Sticky headers inside `.sf-table-wrap`** slid over the first rows. They stay in place now: 0 sticky and 0 covering on Delivery Review, Bakery Manager, Route Health and Account Health.
4. **`<form method="dialog">` buttons** locked for 20 s. They are skipped; Production Center's dialog closes with nothing locked and no bar.
5. **Sheet pages added a history entry on load without a gesture,** which Chrome skips on Back. The in-app browser here did not skip it, so I fixed the cause rather than the symptom: no entry is ever added without a gesture, and sheet pages open as ordinary pages (see the table above).
6. **A manager on the route page** got two Back handlers. The helper is now off when `#driverRouteRoot` is present: opening More there adds no entry of its own.
7. **The waiting-submit fallback** now also clears the overlay entry.
8. **GET downloads** (Billing export) locked for 20 s. Only POST forms lock now; the export form stays free.

## Phone best practices

| Practice | Before | After |
|---|---|---|
| 16 px fields (no iPhone zoom) | Many page styles set fields to 12–14 px: Time Clock, Login History, Bakery Manager notes, Counter Orders and more. | 16 px on any phone or touch screen. It wins over page styles, because most office phones are iPhones. |
| 44 px targets | Undersized: Time Clock's "This week" and "Fix" links (21 px tall), the Staff page's Deactivate and Edit buttons (21 px), Login History's chips (32 px), Route Summary's filters (36 px), the Planning Console's links (32 px), Bakery Manager's Go button (36 px wide), Sales Home's "All" link (22 px), and the dashboard's brief links (21 px). The staff top bar on a phone had the brand link at 22 px tall and the menu and mode buttons at 38–39 px wide. | All 44 px (`--sf-touch-min`). |
| Hover-only controls | Customer Schedule's Remove button and zone hint only appeared on mouse hover. | Always shown on touch screens, and on keyboard focus. |
| Contrast (AA) | The muted text token was **4.2:1** on the page background and the warning text token was **4.35:1**, so all text using them failed. The active bottom tab was 4.1:1, and white on Route Summary's "Pending" badges was 4.3:1. | The palette from #171 (on `main` since 8 Dec) replaces both tokens and meets AA everywhere: muted text 5.7:1 on the page, warning 5.9:1. The static suite now calculates the contrast of each token pair instead of pinning values. The active tab and badges sit on the darker accent. Page styles that kept their own low-contrast greys and greens get AA overrides on top of the new palette. |
| Focus ring | A box-shadow ring, hidden by any control with its own shadow. | A 3 px outline with 2 px offset. Pages with their own focus style keep it. |
| Reduced motion | Not honoured. | Animations and transitions are cut for people who ask for less motion. |
| `touch-action: manipulation` | Not set. | On every control, so there is no double-tap zoom wait. |
| Sheets scroll inside themselves | The page behind could scroll. | `overscroll-behavior: contain` on sheets, dialogs and the drawer. |
| Keyboard hints | The search fields on Daily Orders and Login History showed a Return key. The sign-in code field was already right: numeric keypad, current-password autocomplete, Done key. | The search fields show a Search key and do not autofill. |

**Measured on the used phone screens at 390 px** (35 role and screen pairs; `main` → branch):

| Role | Screen | Small targets | Small fields | Low contrast |
|---|---|---|---|---|
| administrator | `/index.php` | 17 → 10 | 0 → 0 | 18 → 7 |
| administrator | `/baker_day.php` | 0 → 0 | 0 → 0 | 0 → 0 |
| administrator | `/standing_orders_manager.php` | 249 → 246 | 1 → 0 | 13 → 1 |
| administrator | `/login_history.php` | 53 → 45 | 10 → 0 | 36 → 0 |
| administrator | `/text_comms.php` | 14 → 11 | 0 → 0 | 0 → 0 |
| administrator | `/route_summary.php` | 27 → 2 | 0 → 0 | 40 → 19 |
| administrator | `/time_clock.php` | 9 → 5 | 15 → 0 | 0 → 0 |
| administrator | `/daily_orders.php` | 5 → 2 | 5 → 0 | 1 → 1 |
| administrator | `/users.php` | 69 → 2 | 0 → 0 | 11 → 0 |
| administrator | `/planning_console.php` | 58 → 11 | 0 → 0 | 8 → 0 |
| administrator | `/manager.php` | 49 → 46 | 0 → 0 | 4 → 0 |
| manager | `/manager.php` | 27 → 26 | 0 → 0 | 1 → 0 |
| manager | `/manager.php?view=routes` | 29 → 26 | 0 → 0 | 1 → 0 |
| manager | `/manager.php?view=kitchen` | 27 → 26 | 0 → 0 | 1 → 0 |
| manager | `/manager.php?view=missed` | 27 → 26 | 5 → 0 | 1 → 0 |
| manager | `/time_clock.php` | 6 → 0 | 15 → 0 | 1 → 0 |
| manager | `/route_manager.php` | 10 → 10 | 1 → 0 | 0 → 0 |
| manager | `/driver_assignment.php` | 70 → 70 | 82 → 0 | 286 → 236 |
| manager | `/route_summary.php` | 24 → 2 | 0 → 0 | 40 → 19 |
| manager | `/planning_console.php` | 55 → 11 | 0 → 0 | 8 → 0 |
| baker | `/baker_day.php` | 0 → 0 | 0 → 0 | 1 → 0 |
| baker | `/pack_list.php` | 0 → 0 | 0 → 0 | 1 → 0 |
| baker | `/baker_mix.php` | 0 → 0 | 0 → 0 | 1 → 0 |
| baker | `/production.php` | 0 → 0 | 0 → 0 | 1 → 0 |
| baker | `/counter_orders.php` | 0 → 0 | 1 → 0 | 2 → 0 |
| cashier | `/time_clock.php` | 0 → 0 | 0 → 0 | 1 → 0 |
| cashier | `/product_photos.php` | 0 → 0 | 0 → 0 | 3 → 2 |
| sales | `/sales_home.php` | 1 → 1 | 0 → 0 | 1 → 0 |
| sales | `/leads.php` | 0 → 0 | 0 → 0 | 1 → 0 |
| sales | `/manager.php` | 1 → 1 | 0 → 0 | 1 → 0 |
| driver | `/driver.php` | 4 → 4 | 0 → 0 | 0 → 0 |
| driver | `/call_headquarters.php` | 0 → 0 | 0 → 0 | 8 → 7 |
| driver | `/survey.php` | 0 → 0 | 1 → 0 | 1 → 0 |
| driver | `/time_clock.php` | 0 → 0 | 0 → 0 | 0 → 0 |
| driver | `/driver_stops.php` | 0 → 0 | 0 → 0 | 3 → 3 |
| **All** | | **831 → 583** | **136 → 0** | **495 → 295** |

The administrator's Baker Day row is a 403 page: Baker Day is open only to the owner's own admin account (`bakery_admin_craft_preview_allowed()`), and the test sign-in is a different admin. The baker's Pack List, Mix and Production rows land on Baker Day's stages, by design.

**Throttled 3G, cold cache, 390 px:**

| Role | Screen | First paint | Page ready (DOMContentLoaded) | Transfer (local, not gzipped) |
|---|---|---|---|---|
| driver | `/driver.php` | 2.5 s → 2.5 s | 5.4 s → 5.6 s | 739 KB → 761 KB |
| cashier | `/time_clock.php` | 2.0 s → 2.0 s | 2.7 s → 2.8 s | 157 KB → 179 KB |
| baker | `/baker_day.php` | 2.0 s → 1.9 s | 2.6 s → 2.7 s | 144 KB → 165 KB |
| manager | `/manager.php` | 2.0 s → 2.0 s | 2.8 s → 2.8 s | 205 KB → 228 KB |

First paint does not move. Page ready is 0.06–0.15 s later, the cost of the shared helper: `shell.js` grew from 2.2 KB to 6.9 KB gzipped, and the shared CSS by about 1.7 KB gzipped. Local transfers are not gzipped, which is why they show about 22 KB. On throttled 3G, My Route is the slow screen at 5.4 s, and it is Cursor's (the Maps loader from round one already cut it from about 2 MB). The admin and sales screens are not in this table: the 3G harness stalled on them, and a first pass on `main` alone put Dashboard and Sales Home under 5 s.

**Click-throughs:** six roles, 943 pages opened, two links deep from each role's home and nav (capped at 260 per role). There was no 404, no 500 and no PHP warning, and every page has the staff bar or a back link. Two flags were false: a script key named `emptyOrderWarning`, and Login History listing recorded browser errors. The 302s are the language switch returning to the same page. **One dead end:** as a driver, Pack List links to 25 pages a driver cannot open, all 403: 22 customer hubs, Daily Run and Daily Production. Pack List belongs to the driver train (#134, #142), so it is listed for them.

Login History also shows that Live recorded **57 `SyntaxError`s on Route Manager** between 14 Oct and 30 Nov. Route Manager is the admin's most-used computer screen. Ten came from the Cursor agent's own browser, and the rest from Chrome on Windows. They did not reproduce on `main` here, on today's date or on 29 Nov, 30 Nov or 1 Dec, and the recorded stack is empty. The next step is to open Route Manager on Live with the console open. It is listed as a follow-up.

**Screenshots (390 × 844, before → after):**

| Before | After |
|---|---|
| ![Bakery Manager bottom bar, before](img/usability/phone-bakery-manager-bar-before.webp) | ![Bakery Manager bottom bar, after](img/usability/phone-bakery-manager-bar-after.webp) |
| Bakery Manager (manager): the active tab was cream on the light accent (4.1:1), and the two links under the card were 20 px tall. | Darker active tab (5.7:1), and 44 px links. |
| ![Time Clock team view, before](img/usability/phone-time-clock-team-before.webp) | ![Time Clock team view, after](img/usability/phone-time-clock-team-after.webp) |
| Time Clock (manager): "Esta semana" and each "Corregir" link were 21 px tall. | 44 px. |
| ![Staff page, before](img/usability/phone-staff-page-before.webp) | ![Staff page, after](img/usability/phone-staff-page-after.webp) |
| Staff page (admin): Deactivate was a 21 px button, and the dates were grey at 3.5:1. | 44 px buttons, dates at 6:1, and the save now redirects. |
| ![Login History, before](img/usability/phone-login-history-before.webp) | ![Login History, after](img/usability/phone-login-history-after.webp) |
| Login History (admin): 32 px range chips, and 12 px filters that make an iPhone zoom. | 44 px chips, 16 px filters. |

## What changed in round two

| File | Change |
|---|---|
| `includes/shell.js` | The overlay and Back helper; form lock and progress; the back-forward-cache reset; `data-sf-replace` and same-screen bottom tabs; `--sf-nav-h` for sticky headers. |
| `css/base.css` (appended) | Outline focus ring, `touch-action`, 16 px phone fields, progress bar and busy spinner, overscroll containment, reduced motion, the `.sf-form-error` notice, sticky table headers on a computer, and print rules. |
| `css/tokens.css` | No change left after merging #171's palette, which already meets AA; the static suite checks it by calculation. |
| `css/nav.css` (appended) | Active bottom tab at AA; 44 px top-bar controls on a phone; sheets contain their scroll. |
| `includes/manager_phone.php` | Tabs marked `data-sf-replace`. Sheet buttons marked `data-sf-sheet-open`, Close and the backdrop `data-sf-sheet-close`, and the sheet `data-sf-page-sheet`. Close Route carries `action=close_route` in a hidden field. |
| `includes/store_photo_quick.php` | The quick-photo sheet closes with Back. |
| `users.php` | Post, redirect, get; 44 px action buttons on phones; AA grey. |
| `daily_orders.php`, `login_history.php` | Search fields get `enterkeyhint="search"` and `autocomplete="off"`. |
| `css/time_clock.css`, `css/login_history.css`, `css/route_summary.css`, `css/planning_console.css`, `css/manager_phone.css`, `css/sales_home.css`, `css/dashboard.css` (appended) | 44 px targets and AA labels as listed above. |
| `css/customer_schedule.css` (appended) | No hover-only controls. |
| `tests/run_mobile_chrome_tests.php` | 92 static checks (41 from round one, 51 new). |

## Visible changes to tell the team about (round two)

- **Back closes menus and sheets** instead of leaving the page: More, the staff menu, Bakery Manager's sheets and the store-photo sheet. Driver mode gets the same from the driver train.
- **Bakery Manager:** switching between Hoy, Rutas, Horno and Faltó no longer fills up Back. One Back leaves Bakery Manager.
- **Saving:** the button shows a small spinner and a thin bar runs along the top until the page answers. A second tap does nothing.
- **Text fields on phones are a little larger** (16 px), so an iPhone no longer zooms in when you tap one.
- **The selected bottom tab** is a deeper shade of the accent, and a few page labels that stayed pale under the new palette are darker.
- **Printing** any staff page leaves out the menu bar and the photo button.

## Driver mode: the open Cursor PRs

Cursor owns driver mode through the PRs below, so I checked each against `main` (e637535) instead of changing driver files. The merge check (a scratch worktree, `git merge --no-commit` per PR head) is in the session notes. Driver-mode findings from this round that no PR covers are listed after the table.

| PR | State against main | Recommendation |
|---|---|---|
| **#138** driver QA train (contains #132–#137) | Conflicts in 6 files (16 hunks): `driver.css`, `nav.css`, `driver.php`, `driver_delivery.js`, `driver_route.js` and the UX test. | **Fix, then land.** Resolve once, on the train:<br>- **Maps loader:** keep #161's retry and back-online reload, and add #136's `gm_authFailure` and `DriverRouteMap.fail()`.<br>- **More sheet:** keep #161's approach (docks hidden while More is open). Drop #135's permanent z-index 1400, unless a phone check shows a gap.<br>- **Stop-row tap:** main closes the open delivery and re-renders, #135 opens the delivery. The owner picks one.<br>- **#137's amount edit:** check it against main's "invoiced stops cannot be re-confirmed" guard.<br>- **Back handling:** keep #136's for driver sheets. The shell helper here stays off on driver pages. |
| #132, #133, #134, #135, #136, #137 | Every commit is inside #138. | **Close** in favour of #138. |
| #139 → #140 → #142 (stacked on #138) | Same conflicts as #138. #140 adds two more: `complete_delivery.php`, where both sides lock the same order row at the same point, and `lang/es.php`. | **Land after #138, in order.**<br>- #140: merge the two row locks by hand.<br>- #140: drop its 44 px language-button rule, which #161 already has. |
| #106 staff Photo 2 / driving mode | About 97% of its lines are already on main (via #131 and #152). Main has since changed the Photo 2 flow on purpose. | **Close.** |
| #113 one proof classifier | Conflicts in 8 files. **Schema 117 is taken on main** (`117_login_audit_actions.sql`). It adds the same `driver_photos` capture columns as #78. | **Fix:** take a new id from `next_schema_migration.php`, and give the capture columns to one PR only. |
| #78 closeout photo proof | Conflicts in 7 files, including `agent_work_map.php` and both language files. It collides with #113 on the capture columns. | **Fold into #113** (or #139's closeout) and close, or rebase once #113 decides the columns. |
| #83 Android capped camera | Conflicts in 4 files, including a 53-line block that moved in both language files. The server-side memory guard is already on main; the capped camera is not. | **Fix after #138** (both edit `driver_delivery.js`), then land. |
| **#125** hearth look | Already on main through #131 (24 Nov). Every hunk is present unchanged. | **Close.** Nothing to land first. Round two builds on its tokens. |

Several of these PRs change existing language values (for example `common.log_out_short` "Out" → "Log out"). The append-only rule says the integrator decides those at merge.

**Driver findings with no PR, left for the driver train:**
- Day arrows 36 px wide, "HOY" chip 36 px tall, calendar label 36 px tall, and the "Sí" button 38 × 40 (`driver.php`, `css/driver.css`).
- Call HQ's step numbers at 4.0:1 contrast (`call_headquarters.php`).

## Computer: the admin views, at 1280, 1440 and 1920

**Which views.** Only the administrator uses a computer. Over the last 60 days of the mirror, the screens the admin opened on one were:

| Views | Screens |
|---|---|
| 10 or more | Route Manager (51), Delivery Review (48), Daily Orders (21), Customer Hub (20), Standing Orders (16), Dashboard (13), Customers (11), Product Plan (11), Standing Routes (10) |
| 5 to 9 | Planning Console (9), Customer Schedule (8), Driver Reports (8), Customer Routes (7), Route Summary (7), Pack List (6), Route Health (6), Journey (6), Driver Assignment (5), Bakery Manager (5), Daily Production (5), Staff (5) |

All 21 were checked at 1280 × 800, 1440 × 900 and 1920 × 1080.

**What `main` showed:**
- **Width:** nothing scrolls sideways except Standing Orders at 1280. Its eight header buttons did not wrap, so the header was 1,369 px wide.
- **Contrast:** most failures came from Bootstrap greys and blue that never moved to the app tokens, plus the muted token itself (4.2:1). Low-contrast text counts at 1440: Driver Assignment 289, Standing Routes 203, Customer Routes 164, Product Plan 67, Route Summary 40.
- **One button system, mostly.** `base.css` already has one hierarchy (primary, secondary, outline, quiet, danger). Standing Orders overrode it with its own Bootstrap palette, where white text was about 3:1.
- **Long tables** lost their column names on scroll. Customers was the only exception, with its own sticky header.
- **Printing:** only Pack List had print rules. Every other staff page printed the menu bar and the quick-photo button.
- **Hover-only:** Customer Schedule hid its Remove buttons and zone hint until the mouse was over the row.
- **Keyboard:** the focus ring was a box-shadow, so any control with its own shadow (cards, primary buttons) showed none.

**What changed:**
- **Standing Orders:** the header wraps, so there is no sideways scroll at 1280. Its buttons use the app palette (primary, success, info, warning, outline from `tokens.css`).
- **Contrast:** Standing Routes, Delivery Review, Driver Assignment, Route Summary and Product Plan moved to tokens. With the muted and warning tokens fixed, every page that uses them passes.
- **Sticky headers:** any `.sf-table` (Route Health, Delivery Review, Bakery Manager, Account Health) and the Staff tables keep their column headers in view at 900 px and wider. They sit just below the sticky top bar, whose height `shell.js` measures into `--sf-nav-h`.
- **Print** (every staff page): no menu bar, sheets, dialogs, progress bar or photo button; a white page; table headers repeated on every sheet; rows kept whole.
- **Keyboard:** the outline focus ring, Escape on every overlay, and focus returning to the control that opened a sheet.
- **Hover:** Customer Schedule's controls show on keyboard focus and on touch screens.

**One page-header pattern.** Dashboard, Bakery Manager, the Planning Console and Delivery Review already share one shape:
1. an eyebrow
2. the title
3. a date line
4. the date controls, with the primary action on the right

A page opened from another shows "Back to …" through `return=`, which #163 extends to the console. Standing Orders, Standing Routes, Customer Routes and Product Plan still use older headers. Moving them to the shared shape is a markup change on each page, and is listed as a follow-up.

**Measured on the 21 computer views** (`main` → branch):

| Screen | Low-contrast text at 1440 | Sideways scroll at 1280 |
|---|---|---|
| `/planning_console.php` | 8 → 0 | none → none |
| `/index.php` | 18 → 7 | none → none |
| `/route_manager.php` | 0 → 0 | none → none |
| `/delivery_manager_review.php` | 5 → 0 | none → none |
| `/daily_orders.php` | 1 → 1 | none → none |
| `/customer_record.php?customer_id=5` | 1 → 1 | none → none |
| `/standing_orders_manager.php` | 12 → 1 | 1369 px → none |
| `/customers.php` | 13 → 13 | none → none |
| `/product_manager_plan.php` | 67 → 0 | none → none |
| `/standing_routes.php` | 203 → 0 | none → none |
| `/customer_schedule.php` | 10 → 10 | none → none |
| `/driver_reports.php` | 0 → 0 | none → none |
| `/customer_routes.php` | 164 → 164 | none → none |
| `/route_summary.php` | 40 → 19 | none → none |
| `/pack_list.php` | 31 → 31 | none → none |
| `/route_health.php` | 0 → 0 | none → none |
| `/route_photo_journey.php` | 9 → 9 | none → none |
| `/driver_assignment.php` | 289 → 239 | none → none |
| `/manager.php` | 4 → 0 | none → none |
| `/production.php` | 2 → 2 | none → none |
| `/users.php` | 11 → 0 | none → none |
| **All 21** | **888 → 497** | **1 → 0 screens** |

What is left at 1440:
- Driver Assignment (239), which is mostly its drag board.
- Customer Routes (164), whose zone legend colours come from the zone palette.
- Pack List (31), which is Cursor's.
- Customers (13) and Customer Schedule (10), from older Bootstrap greys.

No script exceptions on any computer view, before or after.

**Screenshots (before → after):**

| Before | After |
|---|---|
| ![Standing Orders at 1280, before](img/usability/computer-standing-orders-1280-before.webp) | ![Standing Orders at 1280, after](img/usability/computer-standing-orders-1280-after.webp) |
| Standing Orders at 1280 × 800: the header buttons ran off the right edge (1,369 px), and "Check Performance" was 3:1. | The buttons wrap beside the title, with the app's palette. |
| ![Standing Routes at 1440, before](img/usability/computer-standing-routes-1440-before.webp) | ![Standing Routes at 1440, after](img/usability/computer-standing-routes-1440-after.webp) |
| Standing Routes at 1440 × 900: the usual driver, the reasons and the "Set" buttons were 4.3–4.4:1. | Secondary text and primary-coloured actions at AA. |
| ![Delivery Review grid at 1440, before](img/usability/computer-delivery-review-1440-before.webp) | ![Delivery Review grid at 1440, after](img/usability/computer-delivery-review-1440-after.webp) |
| Delivery Review at 1440 × 900: white on the "Landed" green was 4.25:1, and "Not out" and "Paused" were 3.3:1. | A darker green (6:1); the labels at 5:1. |

## Left for owners and follow-ups

1. **Standing Orders is 30 MB of HTML on a phone** (632 KB gzipped on Live): 91,637 DOM nodes and 15,876 quantity inputs. Every customer's full week grid is rendered, even though all of them start collapsed. Admin opened it 24 times on a phone and 16 on a computer, and it is Production Manager's home. The fix is to render a customer's grid when it opens. That is a change to a 1,450-line script, so it is its own loop. The page also shows a "DEBUG: Large Dataset Performance Mode" box to users.
2. **Driver Assignment on a phone** (manager, 5 opens): 236 low-contrast labels, 70 small targets, and 80 small fields remain. Its drag-and-drop board is built for a computer.
3. **Customer Routes legend:** white text on light zone colours (2.1:1 to 4:1). The colours come from the zone palette.
4. **Pack List** (Cursor) is still 636 KB of HTML and 4,549 nodes. As a driver it also links to 25 pages drivers cannot open.
5. **Route Manager on Live:** 57 recorded `SyntaxError`s (14 Oct to 30 Nov) that do not reproduce locally. Check it on Live with the console open.
6. **Older page headers:** Standing Orders, Standing Routes, Customer Routes and Product Plan still use their own header shapes. Moving them to the shared one (eyebrow, title, date line, date controls with the primary action on the right) is a small markup change per page.
