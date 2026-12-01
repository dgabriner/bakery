# Which pages get used

Read on 16 Nov 2026 from the nightly local copy of Live (`bakerysf_local`).

Signed-in screen opens run from 17 Aug 2026 through about 9:12am Pacific on 16 Nov 2026. Work after that morning is not in this copy. Hosted Staging is not in this copy, so a practice session there (the Sandbox, for example) would not show up.

## How a number gets counted

A **page open** is one load of a screen while someone is signed in. A tab left open does not add another open. The once-a-minute heartbeat is not an open. Saving a form often does not reload the screen, so the save shows up in the change log instead.

Two staff accounts are marked as bots (Cursor Agent and New Bot). They produced about 5,000 of the raw opens. Those opens are left out below. They made Bakery Manager, Daily Orders, ingredients, and formulas look like everyday tools. The people on the floor did not open them that way.

Twenty synthetic SF Baker practice customers are also left out (334 of their sign-ins). One real customer account walked through a large part of the staff site on the evening of 23 Aug 2026. That walk is called out where it would otherwise look like staff use.

The sign-in screen and the public bread articles do not write this ledger. Anonymous readers are not counted here.

## What the last month actually looks like

From 17 Oct through the morning of 16 Nov, the people on the floor were:

- 2 drivers (857 sign-ins)
- 2 cashiers (78 sign-ins)
- 1 baker, 1 manager, 1 administrator, and 1 sales account, each signing in only a handful of times
- 2 customer sign-ins

Sessions stay open, so a baker can work all week on Pack List after signing in twice.

Real work sitting behind the screens in that same month:

| What happened | Count | Latest |
|---|---|---|
| Stops marked delivered | 389, across 24 days | 13 Nov |
| Dated orders already on the books | 723 | that window |
| Field changes from confirming a delivery | 2,812 | 13 Nov |
| Field changes posted from Daily Orders | 626 | 6 Nov |
| Time-clock punches | 113, from 5 people | 16 Nov, 5:06am |
| Text messages stored | 6 | 20 Oct |
| Survey rows created | 8 | 30 Oct |
| Lead activity rows | 181 | 23 Oct |
| Square webhook calls | 138 | 14 Nov |
| Special orders, Zazie sheet rows, counter slips, shop photos, invoice sends | 0 | — |

No order in this copy has a Square invoice id. The webhook is alive. Billing Center is not where the month was spent.

The menu still labels a long list of screens “everyday.” The measured week is shorter: My Route, Time Clock, the driver survey, Pack List, Mix Today, and a light pass through Bakery Manager.

## 1. Used on a normal week

These are the screens a person actually lives in.

| Page | What it is | Last month |
|---|---|---|
| `driver.php` | My Route. The driver phone. | 1,592 opens, 28 of 30 days, 4 people. Last open 14 Nov. This is the site. |
| `complete_delivery.php` | The save behind “delivered.” Not a screen anyone browses. | 2,812 field changes. Last 13 Nov. |
| `time_clock.php` | Clock in and out. | 311 opens, 29 days, 6 people. Last open the morning of 16 Nov. 113 punches. |
| `survey.php` | Driver survey: lock stores and set tomorrow’s order. | 108 opens, 10 days, 3 people. Last 9 Nov. |
| `pack_list.php` | What to pack. | 93 opens, 9 days, 1 person. Last 13 Nov. |
| `baker_mix.php` | Mix Today. Starter and dough for the baker. | 28 opens, 8 days, 1 person. Last 13 Nov. |
| `manager.php` | Bakery Manager, including the phone command view. | 71 opens, 11 days, 3 people. Last 13 Nov. Used, and it is not the start of the day. |
| `call_headquarters.php` | Call the bakery from the route. | 174 opens, 9 days, 2 people. Last 7 Nov. |
| `index.php` | Operations Dashboard. | 16 opens, 13 days, 1 person. Last 14 Nov. A light daily glance by one person. |
| `login.php` | Staff sign-in. | Not in the page-open ledger. The sign-in counts above are this door. |

`production.php` (Daily Production) is close to this group and thinner: 9 opens, 4 days, 2 people, last 13 Nov. Across the whole history staff opened it 171 times. The baker’s week has moved to Pack List and Mix Today.

## 2. Used when the week needs it

Opened or saved in the last month, or in the week just before it. Easy to imagine needing again.

| Page | What it is | What the log shows |
|---|---|---|
| `daily_orders.php` | Change one day’s orders. | Last full page load 13 Oct (30 loads all year from staff). Saves kept coming through 6 Nov (626 field changes since 17 Oct). Quiet since that save. |
| `route_summary.php` | The day’s stops as photos. | 9 opens, 6 days, 2 people. Last 14 Nov. |
| `route_manager.php` | Stops and COD cash. | 7 opens, 4 days. Last 3 Nov. Browser errors pile up here (25 of 162 recorded client errors; My Route has 132). |
| `text_comms.php` | Text Command Center. Survey Center is the same file with `?view=surveys`, and the ledger only stores the file name. | 22 opens, 3 days, 2 people. Last 26 Oct. Only 6 texts since 17 Oct. The driver survey page is the one still in weekly use. |
| `driver_assignment.php` | Who drives which stops. | 2 opens, last 23 Oct. 72 opens all year. Routes still ran, so the standing assignment is doing the work between visits. |
| `standing_orders_manager.php` | Recurring orders. | 2 opens and 54 field changes, last 22 Oct. |
| `standing_routes.php` | Recurring customer-to-driver plan. | 2 opens, last 20 Oct. 5 opens all year. |
| `driver_stops.php` | Today’s stop list. | 6 opens, last 31 Oct. |
| `route_photo_journey.php` | Who delivered, in order, with hours and photos. | 5 opens, one evening, 23 Oct. |
| `route_analysis.php` | Planned time versus actual time. | 26 opens, last 13 Oct. |
| `product_photos.php` | Catalog photos. | 209 opens, 5 people, 8 days, last 13 Oct. A burst, then quiet. Zero shop-photo rows. |
| `cashier_add_product.php` | Add an item and photograph it. | 21 opens, last 7 Oct. |
| `counter_orders.php` | Write a pickup slip. | 3 opens, last 13 Nov. Zero slips saved. |
| `leads.php` | Sales leads. | 15 opens, 2 days, last 27 Oct. 197 leads on file. 181 activity rows, last 23 Oct. |
| `sales_home.php` | Sales home. | 11 opens, same two days, last 27 Oct. |
| `users.php` | Staff, roles, sign-in codes. | 3 opens, last 30 Oct. 4 human field changes. |
| `login_history.php` | Who is signed in and which screens they use. | 16 opens, 7 days, 1 person. Last 14 Nov. |
| `customer_record.php` | Customer Hub. | 2 staff opens, last 22 Oct. 18 all year. |
| `customer_portal.php` | Customer home. | 4 real customers, 54 opens, last 4 Nov. |
| `customer_portal_regular.php` | Regular order. | 2 customers, 21 opens, last 4 Nov. |
| `customer_portal_delivery.php` | One delivery. | 2 customers, 13 opens, last 4 Nov. |
| `sfb_batches.php` | A customer’s bake journal list. | 4 real customers, 19 opens, last 9 Nov. |

## 3. Quiet, and still worth keeping

Staff have opened these, mostly in August or September, or one customer walked through them on 23 Aug. The screen is the place the work would happen. The last month did not need it. That is a different claim from “delete it.”

| Page | What it is | Last real sign of life |
|---|---|---|
| `daily_run.php` | Operating checklist and closeout. | Staff use trails off 10 Sep. The 23 Aug customer walk accounts for many of the 56 opens. |
| `daily_brief.php` | One-page shift handoff. | 1 open, 24 Aug. |
| `daily_route.php` | Route plan by day or month. | Last staff opens 24 Aug. |
| `billing_center.php` | Invoices, pay links, statements. | One evening, 23 Aug, staff plus that customer walk. Zero invoice sends. |
| `production_center.php` | Plan one delivery day and commit it. | One staff person, last 20 Sep. |
| `production_manager.php` | Dough, week volume, plan versus actual. | Last 20 Sep. 5 opens. |
| `product_manager_plan.php` | Standards and finished goods for the bake horizon. | Last 31 Aug, plus the 23 Aug customer walk. |
| `driver_load.php` | Pickup quantities before the van leaves. | Last 24 Aug. |
| `inventory.php` | Finished goods for a day. | Last 24 Aug. |
| `route_closeout.php` | Loaded versus delivered versus waste. The menu treats this as required before Daily Run closeout. | Last 14 Sep. 9 opens. The floor is not running that ritual. |
| `drivers.php` | Driver records. | No staff page-open in the cleaned ledger. |
| `customers.php` | Customer list. | 6 opens, last 13 Oct. One field change, 19 Oct. |
| `customer_schedule.php` | Delivery days by customer. | Mostly the 23 Aug walk. |
| `customer_pricing.php` | Custom prices. | Last 5 Oct. 3 opens. |
| `customer_routes.php` | One customer’s route. | 1 open, 6 Sep. |
| `customer_overview.php` | Customers by zone. | No staff open in the cleaned ledger. |
| `products.php` | Product catalog. | 4 opens, last 25 Aug. |
| `formulas.php` | Dough formulas. | 3 staff opens, last 25 Aug. The big raw count was the bot accounts. |
| `ingredients.php` | Ingredient catalog. | 1 staff open, 21 Aug. Same bot distortion. |
| `dough_types.php` | Dough types and lines. | No staff open in the cleaned ledger. |
| `ingredient_requirements.php` | Planner from the bake plan to stock. | 3 opens, 23 Aug. |
| `pan_dulce_pricing.php` | Zone prices. | Last 5 Oct. 2 opens. |
| `pan_dulce_quantities.php` | Default quantities. | Last 25 Aug. 5 opens. |
| `product_distribution.php` | Expected quantities across customers. | Last 25 Aug. 2 opens. |
| `zones.php` | Delivery zones. | No staff open in the cleaned ledger. |
| `map.php` | Customer map. | 1 open, 18 Aug. |
| `service_issues.php` | Delivery problems. | 1 issue row, 7 Aug. The staff screen itself is absent from the cleaned open list. |
| `operational_timeline.php` | Who did what. | 1 open, 6 Sep. |
| `module_guide.php` | What each role is for. | 1 open, 24 Aug. |
| `historical_navigation.php` | The old full menu. | 5 opens, last 6 Sep. |
| `walkthroughs.php` | In-app usage videos. | No staff open in the cleaned ledger. |
| `guias.php` | Spanish driver videos, meant to be texted. Public. No sign-in, so this ledger cannot see it. | Unknown. |
| `qr_login.php` | Customer portal QR for a store. | 1 open, 30 Sep. |
| `cashier_shop_photos.php` | Window and tray photos. | 42 opens, 3 people, last 23 Sep. Zero photos stored. |
| `audit_log.php` | Who changed a field. | The screen has no staff opens. The trail under it is alive: 3,833 human field-audit rows, last 13 Nov, almost all from confirming deliveries. |
| `agent_homebase.php` | Agent studio. For Cursor sessions, not the bake. | 16 opens on 23 Aug, overlapping that customer walk. |

Production plan commits: 4 total, last one 1 Sep. COD turn-ins: 2, last 13 Oct.

## 4. On the menu or in the repo, and not opened by staff

These are the “might get used” and “possibly unneeded” piles. A few are new tools waiting for a first click. A few are older editors sitting beside the screen people actually use. Nothing here has a staff page-open in the cleaned ledger.

### Ready, and reasonable to need later

| Page | Why it exists | Judgment |
|---|---|---|
| `route_health.php` | Delivered stops, missing photos, clock-ins, whether overnight orders were built. The menu calls it everyday. | No opens. Worth a first real look before calling it extra. |
| `driver_reports.php` | End-of-day sheet per driver, and tomorrow’s plan. The menu calls it everyday. | No staff opens. Same judgment as Route Health. |
| `account_health.php` | Which wholesale accounts are quiet or shrinking. Opened from the customer list, not the main menu. | No opens. The raw “16 opens” were a bot account. |
| `today.php` | What needs a person today and tomorrow. | 2 raw opens, both from a bot. No staff use. |
| `zazie_weekly_sheet.php` | Upload Zazie’s weekly file onto dated orders. | Never opened. The product map table is empty. Keep until someone decides Zazie’s orders arrive another way. |
| `special_orders.php` | One-off items that are not pan dulce. | Never opened by staff. Zero special orders stored. The door is ready the week someone has one. |
| `catalog_gaps.php` | Missing weights, prices, formulas, costs. | Never opened. |
| `cost_margin.php` | Cost and margin from formulas. Read only. | Never opened. |
| `sandbox.php` | Staging practice map. Links into screens that already exist. | No Live opens. It belongs on Staging. |
| `deploy_status.php`, `migration_status.php`, `schema_status.php`, `build_id.php` | Staging-to-Live promotion and build identity. | Operator tools. Not a bakery day. |

### Customer doors with little or no use

Real customers have a small portal habit (section 2). These siblings were barely touched, or only on the 23 Aug walk and a few later peeks.

| Page | What it is | Opens by a real customer |
|---|---|---|
| `customer_login.php` | Customer sign-in and new account. | 42 successful customer sign-ins all year. Last 9 Nov. |
| `customer_portal_login.php` | Old sign-in URL. Redirects to `customer_login.php`. | Keep the redirect. |
| `customer_portal_calendar.php` | Delivery calendar. | 7 opens, 1 person, last 15 Oct. |
| `customer_portal_notifications.php` | Notification settings. | 9 opens, 1 person, last 13 Oct. |
| `customer_portal_account.php` | Account. | 1 open, 6 Sep. |
| `customer_portal_history.php` | Past deliveries. | 1 open, 23 Aug. |
| `customer_upcoming_edit.php` | Change an upcoming delivery. | 4 opens, last 15 Oct. |
| `customer_catalog.php` | What they can order. | 4 opens, last 24 Aug. |
| `customer_upcoming.php` | Old upcoming-deliveries link. Redirect only. | Keep the redirect. |
| `customer_billing.php` | Old billing URL. Redirects to portal billing. | Keep the redirect. |
| `customer_portal_billing.php` | Invoices and statements. | No opens in the ledger. |
| `customer_portal_statement.php`, `customer_statement.php` | Printable statement. | No opens. |
| `customer_portal_deliveries.php` | Upcoming deliveries list. | No opens. |
| `customer_portal_issue.php` | Report a problem. | No opens. One issue exists from 7 Aug, not from this screen’s ledger. |
| `customer_portal_tip.php` | $1 Square tip link. POST only. | No ledger row expected unless they land back on the portal. |
| `customer_invoice.php` | One invoice document. | No page-open row. |
| `customer_portal_delivery_photo.php` | A delivery photo for the store. | No opens. |
| `customer_qr_login.php` | QR sign-in landing. | No opens. |
| `starter.php` | Buy a starter jar, pickup or ship. | No sign-in row. 3 offering purchases exist, none paid, last 25 Aug. |
| `sfb_join.php` | Public door into bread education: preview, join, or sign back in. | Public, so this ledger misses anonymous visits. |

### SF Baker screens

154 of 159 journal batches belong to the 20 synthetic practice customers. 5 batches belong to real customers. The latest real batch is 6 Sep 2026. Zero intensive enrollments. One course row exists. Purchases: 3, none paid.

| Page | What it is | Real use |
|---|---|---|
| `sfb_dashboard.php` | Baker home. | 8 opens, 2 people, last 6 Sep. |
| `sfb_batch.php` | One bake. | 42 opens, 2 people, last 7 Sep. |
| `sfb_batches.php` | Bake list. | Still opened 9 Nov. See section 2. |
| `sfb_resources.php` | Reading. | 21 opens, 1 person, last 25 Aug. |
| `sfb_offerings.php` | Classes and jars for sale. | 8 opens, 2 people, last 13 Oct. |
| `sfb_starters.php` | Starter log. | 2 opens, last 3 Sep. |
| `sfb_formulas.php`, `sfb_ingredients.php` | Their own formulas and ingredients. | No opens in the ledger. |
| `sfb_community.php`, `sfb_community_topic.php`, `sfb_shared_batch.php` | Community bakes. | Community home: 1 open, 23 Aug. |
| `sfb_lesson.php`, `sfb_intensive.php` | A course step, and the full-week intensive. | No customer opens. Intensive has no enrollments. |
| `sfb_media.php` | Course media. | A file the player calls. |
| `sfb_admin_overview.php` | Staff view of baker batches. | 25 opens, last 6 Sep, mixed with the 23 Aug walk. |
| `sfb_admin_batch.php` | One baker’s batch, for staff. | Last 6 Sep. |
| `sfb_admin_learn.php` | Author courses. | 1 open, 13 Oct. |
| `sfb_admin_studio.php`, `sfb_admin_studio_baker.php` | Synthetic baker clock. | 23 Aug. Practice machinery. |
| `sfb_admin_intensive.php` | Enroll someone in the intensive. | No opens. |
| `sfb_admin_impersonate.php` | Staff opens the site as a baker. | A tool, not a destination. |

These pages might get used the week a person bakes with the journal again. They are not part of the wholesale week.

## 5. Public bread library

`sourflour.html` only forwards to `breadeducation/`. There are 76 HTML files under `breadeducation/`. `TEMPLATE.html` is a blank pattern. The other 75 are public articles. This login history does not record anonymous reading. Google Analytics is loaded on some public pages; those numbers are not in this note.

| Folder | Pages |
|---|---|
| Top | `index.html` |
| `start/` | `your-first-dutch-oven-bake.html`, `starter-day-one.html`, `first-loaf-shopping.html` |
| `sourdough/` | `sourdough.html`, `sf-sourdough.html`, `starter-science.html`, `starter-ready-to-mix.html`, `revive-a-starter.html`, `levain-vs-starter-vs-discard.html`, `how-much-starter.html`, `fermentation.html`, `sourdough-myths.html`, `traveling-with-starter.html` |
| `technique/` | `formula.html`, `flour-for-this-formula.html`, `water-for-dough.html`, `salt-percentage.html`, `salt-timing.html`, `autolyse.html`, `mix-order.html`, `mix-and-folds.html`, `hydration-by-feel.html`, `dough-temperature.html`, `banneton-and-proofing.html`, `shaping-batards.html`, `scoring-patterns.html`, `cold-retard.html`, `steam-without-dutch-oven.html`, `bake.html`, `yeasted.html`, `whole-grain.html` |
| `breads/` | `sandwich-loaf.html`, `baguettes.html`, `ciabatta.html`, `focaccia.html`, `pizza-at-home.html`, `bagels.html`, `pretzels.html`, `english-muffins.html`, `rye.html`, `crackers-and-discard.html` |
| `pan-dulce/` | `index.html`, `conchas.html`, `cuernos.html`, `orejas.html`, `empanadas.html`, `picon.html` |
| `reference/` | `troubleshooting.html`, `fresh-loaf.html`, `keeping-and-reheating-bread.html`, `baking-glossary-printable.html`, and `fixes/` for burnt-bottom, dense-loaf, gummy-crumb, loaf-spreads-flat, no-oven-spring, overproofed-vs-underproofed, pale-crust, starter-not-rising, sticky-dough, too-sour |
| `classes/` | `classes.html`, `visit-plan.html`, `private-events.html`, `corporate-workshops.html` |
| `journal/` | `sf-baker.html`, `home-oven-to-market.html` |
| `sell/` | `find-our-bread.html`, `wholesale.html` |
| `es/` | `index.html`, `primer-horneado.html`, `masa-madre-en-siete-dias.html`, `conchas.html`, `glosario-panadero.html` |

`domain_root/index.html` only forwards to `/bake/`.

## 6. Workers, not pages

The app calls these. People do not choose them from the menu. Zero page-opens is the normal state. Removing one because it is “unused” would break the screen that calls it.

| File | Called by |
|---|---|
| `complete_delivery.php` | My Route, when a stop is confirmed. The heaviest write on the site. |
| `upload_driver_photo.php`, `driver_photo.php` | Route photos. |
| `get_driver_orders.php`, `get_customer_order_details.php` | My Route, loading a stop. |
| `driver_session_ping.php`, `global_gps_handler.php` | The phone, while a route is open. |
| `login_audit_api.php` | Every signed-in screen, for this history. |
| `client_error_api.php` | The browser, when a page throws. |
| `daily_orders_api.php`, `standing_orders_manager_api.php`, `driver_assignment_api.php` | Those three screens. |
| `production_center_api.php`, `daily_run_api.php`, `daily_status_api.php` | Production Center, Daily Run, and the today list. |
| `billing_api.php`, `billing_export.php` | Billing Center. |
| `text_comms_api.php`, `text_media.php`, `twilio_webhook.php` | Texts in and out. |
| `sales_leads_api.php` | Sales leads. |
| `service_issues_api.php`, `staff_alerts_api.php` | Issues and staff alerts. |
| `upload_product_photo.php`, `upload_shop_photo.php` | Catalog photos and shop photos. |
| `square_webhook.php` | Square. 138 events, last 14 Nov. |
| `oauth_callback.php` | OAuth return. |
| `customer_portal_api.php` | The portal. |
| `customer_billing_export.php` | A statement download. |
| `ai_photo_text.php` | Photo-to-text experiment. Not part of the day. |
| `auto_push_api.php`, `ping.php` | Deploy and health pings. |
| `logout.php` | Every role’s sign-out. |

## 7. Old doors and leftovers

These are the files that look unneeded as a place to work. Several should stay as a redirect so an old bookmark still lands somewhere real.

| File | Situation |
|---|---|
| `invoice_center.php` | Redirects to Billing Center. Keep the redirect. |
| `generate_invoice.php`, `generate_invoice_simple.php`, `simple_invoice.php` | Already retired. They refuse the old “price it from today’s catalog” path. |
| `baker.php` | Old baker entry. Sends a signed-in baker to Daily Production. |
| `driver_list.php` | Old route list. Drivers are sent to My Route. |
| `orders.php` | Older order editor. One raw open in the unfiltered log. Standing Orders Manager and Daily Orders replaced it. |
| `bread_distribution.php` | Older quantity grid. No staff opens. |
| `standing_orders.php` | Older standing-order editor, beside Standing Orders Manager. |
| `products_new.php` | Second product editor, beside Products. |
| `driver_overview.php` | Older assignment view, beside Driver Assignment. |
| `get_customers_no_address.php` | Turned off on purpose. It answers 503. |
| `health_local.php`, `health_prod.php`, `health_driver.php`, `health_deploy.php` | Developer checks. The deploy list skips them. |
| `driver_pages_probe.php`, `trace_driver_list.php`, `oauth_setup.php`, `setup_directories.php` | One-off setup and tracing. Deploy skips them. |

## Menu labels versus the month

The navigation catalog’s “everyday” tag matches the month for My Route, Time Clock, Pack List, Mix Today, and Bakery Manager.

It does not match the month for Daily Run, Daily Brief, Text Command Center, Daily Production as a home screen, Production Manager, Production Center, Product Manager Plan, finished goods, driver pickup loads, Billing Center, Driver Assignment as a daily stop, Daily Route, Route Health, driver reports, or Route Closeout.

Those screens can still be the right tool on the week they are needed. The label “everyday” is the part that has drifted.

## What this does not prove

- A quiet screen can still be the only safe place to do a rare job. Zazie, special orders, staff roles, and the audit trail are in that group.
- Staging use is invisible here.
- Public article traffic is invisible here.
- A long-lived tab can save for days after the last counted page open. Daily Orders did that through 6 Nov.
