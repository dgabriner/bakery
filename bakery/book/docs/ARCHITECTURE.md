# Architecture

The Book is a static page. Bake remains the operational system. Nothing in this folder is on the deploy manifest (`scripts/deploy_manifest.ps1` allow-list is root PHP plus `includes`, `css`, `assets`, and `lang`). Building the HTML does not deploy it. Live was not modified. The November export was requested with `record=0`, so Bake did not log an export row.

## Pieces

- `src/metrics.mjs` — pure functions. Periods, standing, forecast, segments, watch rules, scenarios, reconciliation. No DOM, no network.
- `src/i18n.mjs` — chrome strings in English and Spanish. Longer sentences live next to the view that shows them, in both languages, so a number cannot drift between a sentence and a table.
- `src/app.mjs` — draws one view at a time from those functions. Hash routing. No second copy of a formula.
- `src/styles.css` — the ledger. Cream paper, green navigation, serif titles.
- `scripts/build.mjs` — inlines the snapshot JSON, the live summary JSON, the CSS, and the scripts into one file that opens from disk. JSON `<` is escaped so a name cannot close the script.
- `tests/metrics.test.mjs` — fixture data only. No customer extract.

## Why a file, not a new Bake module

Bake already has Planning, Billing, Production, and the cost page. Those are where people change the day. The Book reads them and the staging history. A new root PHP page would have to join the deploy allow-list, the nav, and the language files, and it would risk the operating loop. The intelligence stays beside that loop.

The same functions are the future tool surface: `createModel`, `measurePeriod`, `briefingFacts`, `findings`, `forecastWeek`, `scenarioImpact`, `peerSuggestions`, `routePlan`, `reconcile`. A later model should call them. It should not invent a dollar.

## Live summary shape

A gitignored JSON file, not a dump of invoices. Day boards are counts and blocker titles. November customers are name, ordered pieces, delivered pieces, line dollars, order count, and delivery rate. The cost catalog is product name, catalog price, 90-day delivered count, and the cost-page flag. No phones, no photo URLs, no survey tokens.

## Scenarios

Price, lost store, added stores, and a typed piece-cost run in the browser and disappear on refresh except for language and dismissed notes, which sit in `localStorage`. They do not post to Bake.
