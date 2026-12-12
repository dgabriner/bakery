# Security and production readiness

## What was done to the live bakery

A read-only login, then GET requests: daily status for a handful of dates, the cost CSV, and the November billing CSV with `record=0`. Login is the only POST. No order, price, route, invoice, or customer row was written. Production MySQL was not opened. Nothing was deployed. Staging was not synced.

The login code is not in Git, the docs, or the built page.

## What the built file contains

The staging snapshot includes store names, phones, and addresses. The live summary adds store names and November invoice totals. The file has no authentication. Whoever has the file has that information. It is an artifact for the owner, not a page on `bakery.sourflour.org`.

Do not commit the HTML, the snapshot, or the live summary. `book/.gitignore` ignores `data/`, `dist/`, and JSON other than nothing we currently keep. The tests do not use a customer extract.

## Readiness

The Book is ready to read. It is not ready to be a public site, a phone login, or a writer. It does not authorize a driver, and it does not replace Billing or Production.

Before this is served anywhere:

- Keep it off the deploy zip.
- Do not put the snapshot in the repository.
- If it ever grows a server, it needs the same session and role checks as Billing, and it should stay GET-only.
- Survey tokens and photo URLs from daily status were stripped before the summary was built. A future pull has to keep doing that. The status payload includes them.

## Tie-out before trusting a new pull

`reconcile()` must keep day, customer, month, and product pieces equal. The product-dollar gap must stay visible. November line value must be computed from delivered quantity times saved price, with door credits counted once per order.
