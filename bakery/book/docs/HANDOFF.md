# Handoff

Another session can continue from `bakery/book` on branch `cursor/sour-flour-book-9b2f` without re-reading the operational PHP.

## Decided

- The Book is a static file beside Bake, not a new root page and not on the deploy manifest.
- Metrics live in one module. Views call it.
- Staging history and live operations stay labeled and are not added together.
- No ingredient margin until the cost page has formulas.
- Standing is the default forecast because it won the backtest. Sunday and Wednesday residuals stay visible.
- Customer names from live invoices are in the built file and in Watch/Ledger, not in these docs.

## Not done, in order

1. A repeatable read-only pull script that writes the live summary from a local login, still with `record=0`, still stripping tokens. The summary used here was built by hand from that login.
2. Per-store daily pieces. The copy has monthly store totals and daily company totals, not both at once. That is why the store table shows October, November, and standing, not the 28-day slicer.
3. Full baskets. Penetration and affinity are limited to the eight leading products and say so.
4. Street routing. Addresses mostly lack ZIP. Do not add a miles claim.
5. Formula costs. Blocked on the cost page, not on the Book.
6. Unconfirmed live orders for November, if Billing can export them without writing, to explain the gap between 207k ordered pieces and 48k confirmed delivered pieces.

## How to test

`node --test bakery/book/tests/metrics.test.mjs`

Rebuild, then open the HTML. The headless check that clicked every section is described in the commit that added the book. Live was not written.

## Agent Homebase

`bakerysf_stage_local` on this machine has no tables, so the Homebase CLI could not take a mission. This work did not edit hot files (`lang`, `nav`, `auth`, deploy manifest).
