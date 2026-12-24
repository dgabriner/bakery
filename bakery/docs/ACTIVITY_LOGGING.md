# Screen use logging (schema 139)

**Date:** 2026-12-24. **Claim:** #302. **Goal:** after one or two weeks of real use, see which screens each person uses, how long, and how they move through each screen, then pick the next upgrades from that.

## What was already logged

| Table | One row per | Since |
|---|---|---|
| `login_audit` | sign-in session (device, last seen, page count) | 027 |
| `login_audit_activity` | page view (path, title, time) | 036 |
| `login_audit_actions` | named step a page reports (`data-usage-action`, form `action`) | 117 |
| `request_log` | server request (page, view, status, server and load time, phone class) | 120 |
| `client_errors` | browser error with file and line | 077 |

What was missing: how long a screen was really used, what was tapped when the control had no named action, whether taps did anything, slow taps on old phones, forms started and dropped, screens that did not fit the phone, and trips to Maps or the phone app.

## What this change adds

`includes/login_audit.js` (already on every staff and portal page) keeps a running summary of each page view and queues the taps inside it. It sends one `ui_batch` post to `login_audit_api.php` when the page is hidden or left, and every 30 seconds while taps are queued. No other new requests.

**`ui_page_views`**, one row per page view, updated in place:

- `visible_ms`: time on screen. `active_ms`: time someone was tapping, typing or scrolling (gaps over 15 s not counted).
- `max_scroll_pct`, `taps`, `form_starts`, `form_submits`, `invalid_fields`, `js_errors`.
- Friction: `rage_taps` (3 taps within 0.8 s and 30 px), `dead_taps` (no DOM change, focus, scroll, input or navigation within 1 s), `slow_taps` and `worst_tap_ms` (Event Timing, 300 ms or more; Chrome and Samsung Internet only).
- Phone fit: `overflow_px` (sideways scroll), `zoom_pct` (pinch zoom), `viewport_w`/`viewport_h`, `orientation`, `dark`, `standalone` (installed app).
- Movement: `nav_type` (navigate, reload, back_forward, restore), `from_page`, `exit_kind` (link, form, hidden, leave), `exit_to`, `hidden_count` (trips to another app, for example a driver opening Maps), `offline_ms`.

**`ui_events`**, the steps inside a page view, in order (`at_ms` from page open): `tap`, `dead`, `rage`, `slow`, `form_start`, `submit`, `invalid`, `change`, `offline`, `error`, `zoom`.

- `target` names the control the way developers wrote it: `act:<data-usage-action or form action>`, `#id`, `name:<field name>`, or `tag.class`. Digit runs become `n`, so `#stop-123` and `#stop-456` count as one control.
- `region` is the nearest `data-usage-region`, element id, or landmark.
- `label_hash` is a 32-bit FNV-1a hash of the visible button label after lower-casing and removing digits and symbols. The report hashes every string in `lang/en.php` and `lang/es.php` the same way and shows the matching UI text. A label that is data, such as a store name on a button, stays an unreadable number.
- `to_page` is the page key a link opens, or `ext:tel`, `ext:sms`, `ext:mailto`, `ext:maps`, `ext:web`.
- `x_pct`, `y_pct`: where on the screen the tap landed, as a share of the viewport.

**Never stored:** typed text, field values, quantities, names, phone numbers, query strings, IP address, the user agent string. The server takes the person and role from the session, never from the browser, and rejects anything that is not a short slug, clamped number or same-site path. Each session is limited to 40 posts and 600 events a minute.

## Where to read it

- **Login History → Screen use** (administrators): totals, people, screens, most used controls, dead, angry and slow taps, forms started but not sent, phone fit, moves between screens, calls and maps opened. The page's date range, Person and Role filters apply. Tapping a person or screen narrows everything below.
- **CLI:** `php scripts/usage_report.php --screens --days=14` (add `--user=ID`, `--role=driver`, `--page=driver`, `--json`). Without `--screens` it prints the request-log summary first.

## Retention

`scripts/log_retention.php` prunes both tables after 180 days. Inserts also prune at random (1 in 400) in small batches.

## Turning it on

Local and Staging create the tables on first use. **Live needs `139_ui_activity_log` applied** (one migration per `--queue-live` call), like 117 and 120 before it. Until then the beacon is accepted and nothing is written.

## The two-week review

After 7–14 days on Live, run the CLI report for 14 days and read, per role:

1. **Screens nobody opens** (zero views): candidates to retire or hide from that role's menu.
2. **Long screens with low active time** (high `visible_ms`, low `active_ms`): people are waiting or reading. Check load time in `request_log`.
3. **Dead and angry taps by control:** things that look tappable and are not, or buttons that answer too slowly.
4. **Slow taps by phone width and browser:** which screens are heavy on the oldest phones.
5. **Forms started but not sent:** steps people abandon.
6. **Sideways scroll and pinch zoom by screen and width:** layout fixes for that width.
7. **Moves between screens and Back counts:** missing shortcuts (people bouncing through a hub to reach a screen) and dead ends.
8. **Trips to Maps and phone calls per stop:** how drivers actually work a route.
