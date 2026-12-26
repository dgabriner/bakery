# Bakery Watcher

Claim #304 · schema 140 · screen `watcher.php` (administrators and managers, Workday menu)

The Watcher is a background reviewer. It reads what the app already records,
such as orders, standing orders, routes, stops and photos, invoices and cash,
production, customers and leads, texts, the request log, sign-ins and the time
clock. From that it writes running notes for the owner and managers:

| Kind | What it is |
|---|---|
| **Today** (activity) | What is happening right now: deliveries so far, who is working, order changes, money in today. |
| **Risk** | Something is wrong or about to go wrong: a store not billed, a route nobody closed, a page erroring. |
| **Question** | The data alone cannot decide. For example: is this store closed for good, or paused? The owner can type an answer. |
| **Idea / Improvement** | A way to do better, with the numbers behind it. For example: bake to what sells, a lower standing order, a screen nobody opens. |
| **Tip** | Something worth knowing. |

Every note says **what** it saw, with the numbers, **why it matters** for this
bakery, and **what to try**. Under "How the Watcher knows" it shows the
routine that found it, when, how many times, and the raw numbers.

There is no AI service on the server. Every routine is plain SQL plus a few
lines of PHP, so it is cheap, predictable and testable. The thinking happens
in two places:

1. **In the app, all the time.** The routines run on their own schedule. The
   owner's votes steer them: a routine marked "Not useful" five times, with
   no "Useful", quiets itself.
2. **On the laptop, every week.** A scheduled Claude Code review reads what
   the Watcher found, the owner's votes and answers, and what changed in the
   code. It then proposes new or better routines as a pull request. See
   [Self-review](#self-review).

## How it runs without cron

Live has no cron (`cron_run` has only ever recorded `self_heal`). A pass
starts in one of three ways:

- `login_audit_api.php`, the heartbeat every staff page sends on load and
  every 4 minutes while visible. After the response is released, it calls
  `bakery_watcher_maybe_tick()`. That costs one `filemtime()` when nothing is
  due, and starts at most one pass every 5 minutes.
- Opening `watcher.php` (0.8 s budget), and its once-a-minute refresh while
  open (`?view=poll`, logged as a quiet view, 1.5 s budget).
- `php scripts/watcher_run.php` on the laptop or any server with cron.

A pass:

- takes the MySQL lock `bakery_watcher_pass:<database>`, so passes never
  overlap, even with Staging and Live on one server;
- pins the connection to Pacific time;
- runs only the routines that are due: live every 5 min, hourly, daily after
  5 AM, weekly. A routine whose `version` went up runs at once.
- runs the most overdue first, measured against each routine's own cadence;
- stops starting new routines when its time budget is spent;
- on web passes, caps each SELECT at the remaining budget (at least 2 s);
- releases the person's PHP session lock before the heartbeat pass runs.

Each routine's hits are merged into its notes:

| What happened | Status |
|---|---|
| A new subject appears | new note, open |
| The numbers changed | updated |
| The condition went away | cleared ("went away") |
| A cleared note comes back | open again ("back again") |
| The owner marked it Done | stays done until the problem goes away *and* comes back, then reopens |
| Not useful | dismissed for good |
| Later | snoozed for 7 days, even if the condition blinks off and back in between |

Each routine shows at most its limit of notes (12 unless set). Notes already
on screen keep their place while their condition lasts. New subjects fill
free places, most severe first. Done and dismissed notes never take a place.

Administrators and managers both see the Watcher and vote. Only
administrators can quiet or restore a routine and run **Check everything
now**, and the server enforces this. After an administrator turns an
auto-quieted routine back on, only votes cast after that count again.

Every check, finding and change is written to `watcher_journal`, which the
**Reasoning** tab shows.

## Tables (schema 140)

| Table | Holds |
|---|---|
| `watcher_notes` | One row per (routine, subject). Numbers in `params_json`, status, the owner's vote and answer. No text: words come from the lang files at view time, in English or Spanish. |
| `watcher_rule_state` | Per routine: last run, ms, hits, last error, runs/fires/errors, muted (1 by hand, 2 by votes). |
| `watcher_runs` | One row per pass. |
| `watcher_journal` | The reasoning log. Routine "checked" lines are pruned after 14 days, everything else after 90. |

The Watcher writes only these four tables. The test suite checks that.

## Adding or changing a routine

Routines live in `includes/bakery_watcher_rules_<area>.php`. The area is one
of orders, production, delivery, money, customers, people, system or cross.
The format is documented at the top of `includes/bakery_watcher_rules.php`.
In short:

```php
'orders_customer_stopped' => [
    'kind' => 'question', 'cadence' => 'daily', 'severity' => 2,
    'version' => 1, 'since' => '2026-12-25',
    'requires' => ['daily_orders', 'customers'],
    'sql' => 'SELECT ... WHERE o.order_date >= :d28ago ...',   // read-only, :today etc. bound in bakery time
    'hit' => static fn(array $r, array $ctx): array => [
        'subject' => 'customer:' . (int)$r['id'],
        'params' => ['store' => $r['name'], 'last_day' => $r['last_date']],
        'link' => 'customer_record.php?id=' . (int)$r['id'],
    ],
],
```

Text goes in both `lang/en.php` and `lang/es.php`, in the `watcher.*` block
just before the `ux.*` block: `watcher.r.<id>.name`, `.title`, `.why` and
`.do` (activity routines have no `.do`). Placeholders are `:param`, and a
param named `*_day` holding `Y-m-d` is written out as a date in the reader's
language.

When you change a routine's logic or words:

- bump `version`;
- set `changed` to one plain line, which the Routines tab shows;
- if the subject key changes, old notes clear by themselves.

Try it on the laptop mirror:

```
php scripts/watcher_run.php --dry-run --rule=orders_customer_stopped
php scripts/watcher_run.php --dry-run --all          # every routine: hits, ms, sample sentences
php tests/run_bakery_watcher_tests.php
```

Rules for every routine:

- **Read only.** One `SELECT` or `WITH`, nothing else.
- **Portable.** Valid on both MySQL 8 and MariaDB.
- **Fast.** Under 100 ms on Live-sized data. Live-cadence routines stay under 30 ms.
- **Dates.** Use `:today`, never `CURDATE()`.
- **Clean data.**
  - Exclude synthetic customers and bot accounts.
  - Dated orders beat standing orders.
  - Never price history from live catalog prices.
  - Holidays are not closed days.
  - 15 stops is a driver's upper limit.
  - Don't re-raise steps the owner chose not to record (`bakery_operating_floor_untracked_types()`).

## Self-review

A scheduled task on the owner's laptop, **Bakery Watcher weekly review**,
runs every Monday morning. It:

1. Pulls `main` into its own worktree and reads `docs/WATCHER.md`.
2. Reads the Watcher's export from the Live mirror (`bakerysf_local`, refreshed
   nightly):
   ```
   php scripts/watcher_run.php --export=14
   ```
   It then runs every routine dry against the same data:
   ```
   php scripts/watcher_run.php --dry-run --all --json
   ```
3. Judges each routine:
   - noisy (many "Not useful");
   - dead (never fires);
   - broken (errors) or slow;
   - answered (the owner's answers settle a question);
   - stale (the code it reads changed).
4. Reads `git log` since the last review for new tables, pages and migrations
   (new things worth watching).
5. Makes the changes on a `claude/watcher-review-<date>` branch:
   - retune thresholds;
   - fix or retire routines;
   - add routines for new features, with both lang files, a version bump, a
     `changed` line and the tests.
6. Opens a pull request without merging it, and appends a dated entry to
   `docs/WATCHER_REVIEWS.md`. The entry gives counts and routine ids only. The
   repository is public, so no store names and no customer data.

The owner sees the result in two places: the pull request, and the Routines
tab, where version numbers and "changed" lines move once it merges.

## Open owner questions

- How long to keep notes the owner never touched. The current choice is 180
  days after they clear.
- Whether drivers' leads or bakers should see a filtered Watcher. It is
  administrators and managers today.
