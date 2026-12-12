# Sour Flour — The Book

A read-only intelligence book for the bakery. It sits beside Bake. It does not take orders, change routes, or send invoices.

Open the built file your agent left at `sour-flour-book.html`. That file is not in Git. It contains store names, phones, and addresses from a staging copy, plus a live summary from the evening of December 11, 2026. Do not publish it.

## What you are looking at

Two sources, kept apart:

- **Live Bake**, read Friday, December 11, 2026, at 9:48 p.m. Pacific. Tonight's routes, the cost page, and November's confirmed invoices.
- **Staging copy**, read the same day. Dated orders from June 11, 2025 through December 17, 2026. On staging, delivery rows stay pending. Do not grade a driver from that copy.

Ordered pieces are not delivered pieces. Order dollars are not invoices. Door credits are pieces, not dollars. An open stop is an unconfirmed record, not a missed delivery.

## How to move through it

Picture is the morning page: tonight on the live board, then what the order book did. Every sentence is a button. Ledger separates the three kinds of money. Stores, Products, and Routes drill into a name. Forecast compares the standing template with a weekday average and lets you try a scenario without saving it to Bake. Watch is the short list. Method is the tie-out.

English and Español switch the chrome and the sentences. Product names and store names stay as they are in the data.

Links to Bake open the live site in a new login. They do not assume a staging customer id is the live id. Search the store name there.

## Rebuild

From `bakery/book`:

```text
node scripts/build.mjs <snapshot.html> <live-summary.json> <out.html>
```

The snapshot is the previous Book's embedded JSON. The live summary is produced by a read-only login: day status, `cost_margin.php?export=csv`, and `billing_export.php` with `record=0`. Do not commit either file.

Tests, with no customer file:

```text
node --test book/tests/metrics.test.mjs
```

## Not in this book

Ingredient cost is empty on the live cost page (0 of 63 products). There is no flour, labor, or truck cost, and the book will not invent one. Recipes, batches, and oven loads are not computed. A tray field on Bake asks you for a tray size and labels it as your assumption.
