# Data quality

## Sources

| Source | Read | What it is good for |
|---|---|---|
| Live Bake | December 11, 2026, 9:48 p.m. Pacific | That night's board, the cost page, November confirmed invoices |
| Staging copy inside the previous Book | December 11, 2026 | Long order history, standing templates, zones, the eight leading products |

The local databases on this machine are not the operating book. `bakerysf_stage_local` has no tables. `bakerysf_test` has the schema and a handful of fixture rows, not the wholesale history.

## What ties in the staging copy

Day pieces, customer pieces, customer-month pieces, and product pieces are the same number: 1,031,325. Day dollars and customer dollars are both $647,641.56. Day credits and customer credits are both 21,264.

## What does not tie, and is labeled

- Product dollars $655,902.54 versus order dollars $647,641.56. Gap $8,260.98.
- Assigned-stop pieces 877,259 versus order pieces 1,031,325.
- Customer `delivered_pieces` does not tie to delivered stop pieces. The book does not use that field as a headline.
- Leading-product lists cover far fewer pieces than the order total.

## Staging versus live

Staging leaves delivery status pending. That is a property of the staging database, not a driver's night.

Live is not fully confirmed either. On the evening of December 11:

- Friday: 15 stops delivered, 11 still open, 7 orders with no driver.
- Thursday December 10: 14 delivered, 13 open, 24 unassigned.
- Saturday November 28: 7 delivered, 48 open.

An open stop means the system has no confirmation. It is not counted as a failed delivery. One failed stop exists in the whole staging copy.

November's confirmed invoices cover 291 orders and 24 dates. The staging order book for November has 975 orders and 27 dates. Confirmed line value is about $30,000. Staging order dollars for the month are about $135,000. The book shows both and does not call either one revenue.

November 1, November 8, and November 16 are absent from both the staging order days and the live invoice export. They are treated as dates with no rows, not as invented zeroes. Two of them are Sundays.

## Cost

The live cost page lists 63 products. 46 are flagged `missing_price`. 17 are flagged `empty_formula`. None has an ingredient cost. Delivered counts for the last 90 days are still usable. Margins are not.

## Geography

Most active addresses in the staging copy have no ZIP. The book does not draw a route map or claim miles. Zones and the few ZIPs that parse are listed as address facts, not as a solved routing problem.

## Credits

Door-credit pieces on the copy (21,264) and the Store credit product (7,716 pieces, negative dollars) are different things. November's confirmed invoices carry 4,782 door-credit pieces, counted once per order because the export repeats that number on every line.
