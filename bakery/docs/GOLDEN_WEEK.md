# Golden Week

Run this after a merge to see whether one bakery week still adds up. It starts Monday, December 22, 2025, in Los Angeles. That fixed week includes Christmas and stays inside the date range Money Day accepts. The 12 stores, three drivers, manager, five products and formulas are fictional. The existing demo stores take the week off.

## Run it

Use a fixture-only worktree, from its `bakery` directory. **Every run wipes the shared local `bakerysf_test` database.** On the laptop, before each reset or run, check for another PHP test, setup or refresh process. Wait for any such process to finish.

```powershell
Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Select-Object CommandLine
```

If the disposable database does not exist yet, initialize it first.

```powershell
C:\php\php.exe scripts/setup_local_db.php --reset --force-reset --database=bakerysf_test
```

Then run the suite. It checks the local connection, resets from schema and demo data, and checks the connection again. It refuses a worktree with nightly snapshots.

```sh
php tests/run_golden_week_tests.php
```

The first command runs Golden Week and the related suites registered in the work map. The second runs Golden Week alone. In a Windows checkout with CRLF shell scripts, use Git Bash with `bash -o igncr`.

```sh
bash scripts/run_test_gate.sh --files=tests/run_golden_week_tests.php
bash scripts/run_test_gate.sh --suites=run_golden_week_tests --no-reset
```

## What should reach each counter?

| Delivery | Ordered goods | Bake target | Kept by stores | Invoices | Billed | Cash |
|---|---:|---:|---:|---:|---:|---:|
| Mon 22 | 54 | 54 | 54 | 11 | $90.75 | $56.50 |
| Tue 23 | 48 | 57 | 46 | 11 | $75.50 | $46.50 |
| Wed 24 | 48 | 39 | 46 | 10 | $75.50 | $37.50 |
| Thu 25 | 46 | 52 | 45 | 10 | $80.75 | $57.00 |
| Fri 26 | 54 | 48 | 52 | 12 | $97.75 | $55.00 |
| Sat 27 | 17 | 21 | 17 | 4 | $32.25 | $17.50 |
| Sun 28 | 12 | 8 | 9 | 2 | $10.00 | $5.00 |
| **Week** | **279** | **279** | **269** | **60** | **$462.50** | **$275.00** |

- **Orders and demand.** Before generation, only the dated exceptions exist. Store 1 increases conchas on Monday, store 2 cuts them on Tuesday and store 3 zeros its orejas on Wednesday. Other stores keep their standing pieces. Store 4 closes on Christmas. Store 12 has only Friday's one-off. The test checks every product and store before and after generation, after the second run and after credits. Two UTC timestamps bracket local Monday midnight.
- **Baker's sheet.** Bake targets are filed under the first delivery they cover. Cookies have a one-day lead plus one extra day of coverage. Sunday's bake supplies Monday's 6. Monday's bake supplies 6 Tuesday and 9 Wednesday. Wednesday's bake supplies 6 Thursday and 6 Friday. Friday's bake supplies 0 Saturday and 4 Sunday. The sheet must show all 4 even on the day with no cookie orders. Both plan syncs publish the same quantities. The test moves held cookies between dated inventory counts and checks that the shelf ends empty.
- **Ingredients.** A barra uses 200 g flour and 120 g water. A bolillo uses 50 g and 30 g. A concha or oreja uses 50 g flour, 25 g water and 10 g sugar. A cookie uses 20 g, 10 g and 4 g. Tuesday's 57 planned goods therefore take 3,000 g flour, 1,620 g water and 360 g sugar. All seven days are checked against the hand tally in `tests/golden_week/expected.php`.
- **Packing and routes.** Every bag has the right products. Checked lines, van manifests, My Route and the route load report must agree. Driver 3 is archived after Wednesday's stops exist and before Thursday's generation. The suite first checks what dispatch can see. Then the manager moves the work to driver 1 and updates the regular route from Friday. A zero order must have no stop. If it comes back, the test records the failure and uses the manager's one-day removal so the remaining checks can run.
- **Deliveries.** The driver counts barras and bolillos separately from pan dulce. Store 5 is short two conchas and store 7 is short two bolillos. Store 9 returns two conchas and store 8 returns one oreja. Each phone confirmation is retried. Door credits go back to inventory once. The four shorts return with the vans. Store 11's Sunday stop stays open with three orejas. Closing that route and invoicing that stop must both be refused.
- **Money.** Each invoice uses delivered units at booked prices less the credit line. Store 2 pays $1.75 for conchas even when the catalog goes from $2.00 to $2.50 after Wednesday's deliveries. An open Friday order takes the new price. The suite checks the amount marked invoiced, customer copies and statements, cash recorded and turned in by driver, and the outstanding balance. Finally it regenerates a Wednesday invoice's order and compares both the lines and the header again.

The week starts at **$478.50** of orders. Subtract $6.00 short, $5.50 credited and $4.50 still on the van. Of the **$462.50** billed, $275.00 came back as cash and $187.50 remains on account. The final review reads stored orders, inventory, invoices and balances again.

## After a fix

A `FAIL` exits nonzero. A `SKIP  known failure: GW-…` means the check ran and reproduced a specific result already seen on main. Only the exact ID, day, check, expected value and observed value in `tests/golden_week/known_failures.php` qualify. A different wrong value fails. A missing check fails too.

1. Run the suite after merging a fix. Look for the ID with `PASS` and “now passes”.
2. Delete just that ID's array entry in `tests/golden_week/known_failures.php`. Keep the assertion and its ID in the test. Leave the hand tally alone.
3. Run again. The check now fails on any mismatch, including the former result. The gate should report one fewer known failure.

GW-2 and GW-3 track stops hidden from dispatch when the driver is archived after or before generation, respectively. The other five checks fail the suite on any regression. GW-1 protects a dated zero. GW-4 and GW-5 keep credits out of piece counts. GW-6 covers marking the same invoice twice. GW-7 protects historic line prices when orders are regenerated.

The suite calls server-side PHP helpers. It does not exercise the phone interface, proof uploads, authentication, external payments, messages, hosted data or automatic transfers of shelf stock.
