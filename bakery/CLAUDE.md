# Sour Flour OS — Claude Code

Read [AGENTS.md](AGENTS.md) before editing. That file is the shared contract for Grok, Codex, and Claude Code. Cursor rules under `.cursor/rules/` do not load in Claude Code. When this file and `AGENTS.md` disagree, `AGENTS.md` wins.

You are one of three writers on `https://github.com/dgabriner/bakery.git`. Do not share a working folder, a Staging upload, or a schema number with the other two. Do not take the same loop they already claimed.

- Work in your own checkout. On the laptop, use a git worktree (`git worktree add ..\bakery-claude -b claude/the-loop`). Do not edit the folder Cursor has open. Branch prefix is `claude/…`. Pull `main` first. Never force-push. Do not use `SheepMiner/Bakery`.
- Claim the loop in a GitHub issue or draft PR before editing: files you may touch, hot files you must not touch, the test suite, and the schema id if you need one. A Homebase pin on the laptop is not visible to you.
- Push Git only. Do not run `scripts/push_sftp_stage.ps1` or `scripts/cloud_agent_stage.py` unless the owner names you the Staging writer for that day. Never SFTP `bakery.sourflour.org/bake`.
- Only one local test run at a time. Worktrees share MariaDB, and the gate wipes `bakerysf_test`. Suites and gates take a database lock and stop with BUSY when another run holds it; `BAKERY_TEST_DB_LOCK_WAIT=900` queues instead.
- Schema id: `php scripts/next_schema_migration.php --name=slug`, then claim that full id in the issue before writing the file. Ignore a frozen number in a doc. Do not reuse 062, 114, or 115. Do not rename applied migrations. Do not change a user's role in SQL.
- Hot files have one writer: `lang/en.php`, `lang/es.php`, `includes/agent_work_map.php`, `includes/nav.php`, `includes/navigation_catalog.php`, `includes/auth.php`, `scripts/deploy_manifest.ps1`, `includes/header.php`, `includes/config.php`. Language edits stay append-only.
- Edit the canonical file named in the task. Do not add a root page or a `*_v2` helper.

Close loops. Do not add modules. Dated beats standing per customer. Never price historical invoices from live catalog prices. i18n goes in both `lang/en.php` and `lang/es.php`.
