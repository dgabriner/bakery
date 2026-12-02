# Sour Flour OS — agent instructions

This is a flat PHP + MariaDB bakery operations app. Canonical product manual: `BAKERY_PRODUCT_CONTEXT.md`. Development craft: `docs/AGENT_DEVELOPMENT_MANUAL.md`.

**Program handoff (2026-09):** `docs/AGENT_PROGRAM_HANDOFF.md` — remaining build order for missions 30–64.

**Doc trust:** product context → Homebase **Decided** / bugs → development manual → data-environment plan → `docs/prompts/` for ownership → `docs/archive/` is historical.

```text
php scripts/agent_homebase.php brief --agent=YOUR-MISSION --json
php scripts/agent_homebase.php tests-for --files="a.php,b.php" --json
php scripts/agent_homebase.php craft --json
php scripts/agent_homebase.php start --agent=YOUR-MISSION --mission="..."
php scripts/agent_homebase.php nag-check
php scripts/agent_homebase.php handoff --agent=YOUR-MISSION --summary="1. ... 8. ..." --files="..."
```

The handoff reminder is manual. Run `php scripts/agent_homebase.php nag-check` (or handoff) yourself before ending a session. Cursor does not post that reminder into chat.

The CLI hops onto `bakerysf_stage_local` (durable ledger). Tests use `bakerysf_test` (wiped by the test gate). Never write craft to the nightly mirror.

Prefer canonical `--agent=` slugs from `canonical_slugs`. Use `mission_packet`. Do not reopen shipped loops.

Skills: `.cursor/skills/agent-homebase/SKILL.md`, `test-gate`, `close-a-loop`, `sfb-agent`, `live-ops-login`.

**Live ops login:** when the owner asks who is signed in or how live routes are doing, use `.cursor/skills/live-ops-login/SKILL.md` with env secrets `BAKERY_LIVE_AGENT_CODE` (manager) and `BAKERY_LIVE_ADMIN_CODE` (admin / Login History). Never commit the codes.

Close loops. Do not add modules. Dated beats standing per customer. Never price historical invoices from live catalog prices. i18n in both `lang/en.php` and `lang/es.php`. Local/test database only unless the owner explicitly authorizes production. Staging auto-push must never target `bakery.sourflour.org/bake`. New schema files take the next unused `NNN` (`php scripts/next_schema_migration.php --name=slug`). 114 and 115 are Live-only ledger rows. 116 is the floor, not a reservation. Do not reuse 062, 114, or 115, and do not rename applied migrations. Never change a user's role with a migration. Role changes go through the Staff page.

## Sync — every Cursor surface (desktop, cloud, mobile)

Always-on rule: `.cursor/rules/git-staging-live-sync.mdc`.

| Layer | Truth for | Updates via |
|---|---|---|
| **GitHub** `dgabriner/bakery` | Application code shared by all agents | `commit` / `push` / `pull` |
| **Hosted Staging** | Phone / acceptance files | Desktop SFTP auto-push, `python3 scripts/cloud_agent_stage.py`, or an explicit Staging sync — **not** implied by a Git push |
| **Live** `bakery.sourflour.org/bake/` | Real bakery | Owner Staging Manager → **Next** only. Cloud may queue hosted Live workers (`--queue-live`), never SFTP `/bake` |

- **Desktop:** pull cloud/PR work before continuing; use staging auto-push / Sync for phone; commit so others stay aligned.
- **Cloud / mobile:** clone **`https://github.com/dgabriner/bakery.git` on `main`**. Follow [docs/GROK_AND_CLOUD_AGENT_DEPLOY.md](docs/GROK_AND_CLOUD_AGENT_DEPLOY.md). Injected secrets are **staging** SFTP only. Do not use `SheepMiner/Bakery`. Say in the handoff whether Staging was actually updated.

## Three agents (Grok, Codex, Claude Code)

Grok (Cursor), Codex, and Claude Code share `dgabriner/bakery`. They do not share one working folder, one Staging upload, or one schema number. Do not give all three the same loop. Claim the loop in a GitHub issue or draft PR before editing. Homebase on the laptop is not visible to the other two.

- **Checkout.** Cursor stays in this folder. Claude Code on this laptop uses a worktree: `git worktree add ..\bakery-claude -b claude/the-loop`. Codex stays in its cloud VM. Pull `main` before starting. Never force-push a shared branch.
- **Branch prefix.** `grok/…`, `cursor/…`, `codex/…`, or `claude/…`. One loop per branch. Do not use `SheepMiner/Bakery`.
- **Who writes Staging.** One Staging writer. Desktop auto-push stays that writer unless the owner names someone else for the day. The other two push Git only. Do not run `scripts/push_sftp_stage.ps1` or `scripts/cloud_agent_stage.py` unless you are the named writer. Never SFTP `bakery.sourflour.org/bake`. Live is owner Staging Manager → **Next**, or an explicit queue of the hosted workers.
- **Tests.** Only one local test gate at a time. Worktrees share MariaDB, and the gate wipes `bakerysf_test`. A Codex VM database can run in parallel.
- **Schema.** Run `php scripts/next_schema_migration.php --name=slug` and claim that full id in the issue before writing the file. Two branches that both see the same latest file will both take the same next number. Ignore a frozen number in a doc. `docs/AGENT_DEVELOPMENT_MANUAL.md` used to say the next file was `068`; that sentence is retired, and the script is the authority. Do not reuse 062, 114, or 115. 116 is the floor, not a reservation. Do not rename applied migrations. Do not change a user's role in SQL.
- **Hot files, one writer.** `lang/en.php`, `lang/es.php`, `includes/agent_work_map.php`, `includes/nav.php`, `includes/navigation_catalog.php`, `includes/auth.php`, `scripts/deploy_manifest.ps1`, `includes/header.php`, `includes/config.php`. Language edits stay append-only. If two loops need strings, the integrator adds the keys at merge.
- **No second path.** Edit the canonical file named in the task. Do not add a root page or a `*_v2` helper. A new root PHP page must be listed in `scripts/deploy_manifest.ps1`.

Grok integrates: merge, Homebase, and the one Staging push. Codex takes a written file allowlist and the test that must stay green. Claude Code reads one fat page in its own worktree and keeps that page's existing test green.

## Model usage (Ox Alpha Free window, ends ~2026-08-27)

- Default model is pinned in `.opencode/opencode.json`; `.cursor/rules/*.mdc` load into opencode too — one rulebook, both harnesses.
- Reasoning variants: `max` for multi-step homebase mission loops; `high`/`low` while iterating a single file or re-running tests.
- Congestion: retry stalled streams or drop a variant; batch bigger work units per session instead of many small round trips.
- Big context is free — read the whole module set plus `BAKERY_PRODUCT_CONTEXT.md` for scoped loops instead of grep-slices.
- The window closes: complete every handoff (all eight §10 fields), pin decisions, and log learnings to Homebase before switching models. Nothing durable lives only in model memory.
- Secrets stay out of context: `.env*` files are read-denied by config; never paste credentials, dumps, or customer data into any provider.
