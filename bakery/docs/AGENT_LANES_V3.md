# Agent lanes — V2 measured, V3 in force

V1 was the prose contract in `AGENTS.md`. All three tools could still take the same schema number, the same file, and Staging, because nothing they all can see reserved the lane. Homebase is on this laptop only. A GitHub issue is not a lock.

## V2

V2 is `bakery_agent_lanes_v2_claim()`. It appends a lane onto `docs/agent_lanes.json` and stops. That is a real upgrade from a paragraph: the claim is a file in git.

Measured hole, kept as a test in `tests/run_agent_lane_tests.php`: two V2 claims can both stay open with schema prefix `117`. The script that prints the next migration id does not read a V2 board, so both tools are also told to create that same file. Overlapping paths and a second Staging writer are accepted too.

## What V3 changes

V3 is the claim the CLI writes.

- One open lane per branch. The same tool may claim that branch again; that replaces its lane. A different tool may not.
- Declared files may not overlap an open lane, after `bakery/` and slashes are normalized. That is the hot-file rule too: `lang/en.php`, `lang/es.php`, the nav, the work map, auth, the deploy manifest, header, and config have one writer because they are files.
- At most one open lane with `staging: true`. Desktop auto-push is that writer unless a claim says otherwise.
- `--schema` reserves the next id from schema files on disk plus open claims. Released claims do not keep the number. A number already used by a file stays used.
- `php scripts/next_schema_migration.php` reads the same open claims, so a tool that only runs the script still skips a reserved id.
- The board is committed with the branch. Two pulls that both add a lane conflict in git. Rebase, run `check`, and only the lane that still fits is claimed. That is the lock Codex and Claude Code can see.

## Commands

```text
php scripts/agent_lane.php claim --tool=claude --branch=claude/the-loop --mission="One sentence" --files=driver.php
php scripts/agent_lane.php claim --tool=codex --branch=codex/note --mission="Reserve SQL" --files=database/schema/NOTE.sql --schema --schema-slug=note
php scripts/agent_lane.php check --tool=grok --branch=grok/loop --mission="..." --files=pack_list.php --json
php scripts/agent_lane.php release --branch=claude/the-loop
php scripts/agent_lane.php list --json
```

`--staging` is only for the named Staging writer. Release the lane when the pull request merges.

## What V3 does not do

It does not stop an agent who edits a file they did not declare. It does not merge two claims by itself. It does not upload to Staging or Live.
