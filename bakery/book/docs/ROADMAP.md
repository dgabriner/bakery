# Roadmap

## Correctness, still open

- Pull unconfirmed November orders read-only and show them next to confirmed invoices, so the $135k versus $30k gap has one more split: never confirmed, versus confirmed but not delivered.
- Count door credits on the invoice the same way Billing does when a stop is re-confirmed, and add that as a tie-out next to `reconcile()`.
- Refresh the live board from Bake on demand. The page you have is the evening of December 11, 2026.

## High value, data is ready

- Store page: join the live invoice row by name, which already happens, and add the October invoice export the same way so delivery rate has two months.
- Price review: November's confirmed unit prices, by store and product, instead of the lifetime average in the copy.
- Saturday board: keep the live three-driver day next to the staging two-driver template whenever the pull is fresh.

## Later, still no fiction

- Formulas, once someone fills the cost page. The Book should read that page, not grow its own recipe file.
- A real route study only after addresses geocode inside Bake. The map already lives there.
- An assistant that calls `measurePeriod`, `findings`, `forecastWeek`, and `scenarioImpact` and quotes them. Not a chat that sums in prose.

## Leave alone

- Do not add a Bake module for this.
- Do not invent labor, diesel, or flour.
- Do not treat an open stop as a failed stop.
- Do not publish the HTML.
