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
