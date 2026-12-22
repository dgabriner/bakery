#!/usr/bin/env python3
"""
One path to Staging: deploy one git commit of bakery/ to Staging.

GitHub Actions runs this. `.github/workflows/stage-main.yml` deploys `main`
after the test gate passes. `.github/workflows/stage-branch.yml` stages a
named branch or PR on request. Live is never a target: the guard below
refuses anything but the Staging account and root, and the workflows hold
Staging secrets only.

    python3 scripts/ci_stage_deploy.py deploy --site-root=PATH/bakery --commit=SHA \
        --source=main --ref=main [--pr=N] [--skip-migrations] [--dry-run]
    python3 scripts/ci_stage_deploy.py manifest [--commit=HEAD]
    python3 scripts/ci_stage_deploy.py scope --rules-json=rules.json < paths.txt

What a deploy does, in the order scripts/push_sftp_stage.ps1 uses:

1. Lists the commit's deploy files with the rules in scripts/deploy_manifest.ps1.
2. Hashes those files on Staging and uploads only the ones that differ.
3. Removes deploy files that the last staged commit had and this one does not
   (a branch page that main never got).
4. Publishes committed schema files (050 and up) whose copy in the private
   migration vault is missing or different, withdraws schema files the last
   staged commit had and this one does not, then checkpoints the Staging
   database and runs the hosted migrations (scripts/sftp_upload.py
   --run-hosted-stage-migrations).
5. Checks the login page (STAGING banner, bakerysoftware database).
6. Writes stage_version.json in the Staging web root: the commit, the branch or
   PR, the run, and what changed. The next deploy reads it as its base.

Credentials come from the environment only (SFTP_HOST, SFTP_USER,
SFTP_PASSWORD, SFTP_REMOTE_ROOT, SFTP_TARGET). Nothing here prints them.
"""
from __future__ import annotations

import argparse
import datetime as dt
import fnmatch
import hashlib
import json
import os
import posixpath
import re
import shlex
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.request
from pathlib import Path

TOOLS_BAKERY = Path(__file__).resolve().parent.parent
UPLOADER = TOOLS_BAKERY / "scripts" / "sftp_upload.py"
MANIFEST = TOOLS_BAKERY / "scripts" / "deploy_manifest.ps1"

STAGING_ROOT = "staging.sourflour.org"
STAGING_USER = "bakeryOS"
STAGING_TARGET = "dreamhost-stage"
LIVE_ROOT = "bakery.sourflour.org/bake"
VERSION_FILE = "stage_version.json"
VAULT_DIR = ".sourflour-migration-source"
SMOKE_URL = f"https://{STAGING_ROOT}/login.php"
WEB_ROOT_EXTENSIONS = {".php", ".js", ".css", ".html"}
SCHEMA_RE = re.compile(r"^database/schema/(\d{3})_[A-Za-z0-9_]+\.sql$")
SHA_RE = re.compile(r"^[0-9a-f]{40}$")
# Same bounds the Live promotion uses for a Staging file snapshot.
MIN_DEPLOY_FILES = 50
MAX_DEPLOY_FILES = 2000
# More removals than this means the base is not what we think it is.
MAX_REMOVALS = 40


def fail(message: str) -> "NoReturn":  # type: ignore[name-defined]
    print(f"::error::{message}")
    raise SystemExit(1)


def warn(message: str) -> None:
    print(f"::warning::{message}")


# ---------------------------------------------------------------- guard


def staging_bundle() -> dict[str, str]:
    """Parse the one-secret form: STAGING holds KEY=value lines.

    Keys may be SFTP_HOST or STAGING_SFTP_HOST (and the same for USER,
    PASSWORD, REMOTE_ROOT). Blank lines, # comments, "export " and quotes
    are ignored, so a pasted .env block works.
    """
    parsed: dict[str, str] = {}
    for line in (os.environ.get("STAGING_BUNDLE") or "").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        if line.startswith("export "):
            line = line[7:].strip()
        key, value = line.split("=", 1)
        key = key.strip().upper()
        if key.startswith("STAGING_"):
            key = key[8:]
        value = value.strip()
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "\"'":
            value = value[1:-1]
        parsed[key] = value
    return parsed


def staging_env() -> dict[str, str]:
    """Read the Staging secrets and refuse anything that is not Staging.

    Either four secrets (STAGING_SFTP_HOST, _USER, _PASSWORD, _REMOTE_ROOT)
    or one STAGING secret with KEY=value lines. Separate secrets win.
    """
    bundle = staging_bundle()
    values = {}
    for name in ("SFTP_HOST", "SFTP_USER", "SFTP_PASSWORD", "SFTP_REMOTE_ROOT"):
        value = (os.environ.get(name) or "").strip() or bundle.get(name, "").strip()
        if not value:
            fail(
                f"Missing {name}. Add the Staging secrets to the repository: four secrets "
                f"(STAGING_SFTP_HOST, STAGING_SFTP_USER, STAGING_SFTP_PASSWORD, STAGING_SFTP_REMOTE_ROOT), "
                f"or one secret named STAGING with one KEY=value line each (see bakery/AGENTS.md)."
            )
        values[name] = value
    target = (os.environ.get("SFTP_TARGET") or "").strip()
    root = values["SFTP_REMOTE_ROOT"].strip("/").replace("\\", "/")
    if LIVE_ROOT in root.lower():
        fail("Refusing: the remote root is Live. This workflow deploys Staging only.")
    if target != STAGING_TARGET:
        fail(f"Refusing: SFTP_TARGET must be {STAGING_TARGET}.")
    if root.lower() != STAGING_ROOT:
        fail(f"Refusing: the remote root must be exactly {STAGING_ROOT}.")
    if values["SFTP_USER"] != STAGING_USER:
        fail("Refusing: the SFTP user is not the Staging account.")
    sys.path.insert(0, str(UPLOADER.parent))
    import sftp_upload  # noqa: E402  (pure guard, no paramiko needed)

    sftp_upload.assert_sftp_target(values["SFTP_USER"], root, target)
    values["SFTP_REMOTE_ROOT"] = root
    values["SFTP_TARGET"] = target
    return values


# ---------------------------------------------------------------- git


def git(repo: Path, *args: str, check: bool = True) -> str:
    proc = subprocess.run(["git", "-C", str(repo), *args], capture_output=True, text=True)
    if check and proc.returncode != 0:
        fail(f"git {' '.join(args)} failed: {proc.stderr.strip()}")
    return proc.stdout


def commit_exists(repo: Path, sha: str) -> bool:
    if not SHA_RE.match(sha or ""):
        return False
    proc = subprocess.run(
        ["git", "-C", str(repo), "cat-file", "-e", f"{sha}^{{commit}}"],
        capture_output=True,
    )
    return proc.returncode == 0


def is_ancestor(repo: Path, older: str, newer: str) -> bool:
    proc = subprocess.run(
        ["git", "-C", str(repo), "merge-base", "--is-ancestor", older, newer],
        capture_output=True,
    )
    return proc.returncode == 0


def tracked_bakery_files(repo: Path, commit: str) -> list[str]:
    """Regular files under bakery/ at a commit, relative to bakery/."""
    out = git(repo, "ls-tree", "-r", "-z", commit, "--", "bakery/")
    files = []
    for entry in out.split("\0"):
        if not entry:
            continue
        meta, _, path = entry.partition("\t")
        mode = meta.split(" ", 1)[0]
        if mode not in ("100644", "100755") or not path.startswith("bakery/"):
            continue
        files.append(path[len("bakery/"):])
    return files


# ---------------------------------------------------------------- manifest


def powershell() -> str:
    for name in ("pwsh", "powershell"):
        found = shutil.which(name)
        if found:
            return found
    fail("PowerShell is required to read scripts/deploy_manifest.ps1 (pwsh is on GitHub's ubuntu runners).")


def manifest_rules() -> dict:
    """The deploy rules, read from scripts/deploy_manifest.ps1 itself."""
    manifest = str(MANIFEST).replace("'", "''")
    script = (
        "$ErrorActionPreference='Stop'; "
        f". '{manifest}'; "
        "[ordered]@{ "
        "root_files = @(Get-BakeryDeployRootFiles); "
        "directories = @(Get-BakeryDeployDirectories); "
        "exclude = @(Get-BakeryDeployExcludeNamePatterns); "
        "optional = @(Get-BakeryDeployOptionalPaths | ForEach-Object { "
        "[ordered]@{ path = ($_.Path -replace '\\\\', '/'); files = @(if ($_.Files) { $_.Files }) } }) "
        "} | ConvertTo-Json -Depth 5 -Compress"
    )
    proc = subprocess.run(
        [powershell(), "-NoProfile", "-NonInteractive", "-Command", script],
        capture_output=True,
        text=True,
    )
    if proc.returncode != 0:
        fail(f"Could not read scripts/deploy_manifest.ps1: {proc.stderr.strip()}")
    rules = json.loads(proc.stdout)
    for key in ("root_files", "directories", "exclude", "optional"):
        if not isinstance(rules.get(key), list) or not rules[key]:
            fail(f"scripts/deploy_manifest.ps1 gave no {key}.")
    return rules


def deploy_scope(paths: list[str], rules: dict) -> list[str]:
    """Mirror Get-BakeryDeployFileList over a list of bakery-relative paths."""
    patterns = [p.lower() for p in rules["exclude"]]
    whitelist = set(rules["root_files"])
    directories = [d.strip("/") for d in rules["directories"]]
    optional = []
    for opt in rules["optional"]:
        base = str(opt.get("path") or "").replace("\\", "/").strip("/")
        files = [str(f) for f in (opt.get("files") or []) if f]
        if base:
            optional.append((base, files))

    def skip(name: str) -> bool:
        lowered = name.lower()
        return any(fnmatch.fnmatchcase(lowered, p) for p in patterns)

    chosen = set()
    for raw in paths:
        rel = raw.replace("\\", "/").strip("/")
        if not rel:
            continue
        name = posixpath.basename(rel)
        if "/" not in rel:
            if skip(name):
                continue
            ext = posixpath.splitext(name)[1].lower()
            if name == ".htaccess" or ext in WEB_ROOT_EXTENSIONS or name in whitelist:
                chosen.add(rel)
            continue
        matched_dir = False
        for directory in directories:
            if rel.startswith(directory + "/"):
                matched_dir = True
                if not skip(name):
                    chosen.add(rel)
                break
        if matched_dir:
            continue
        for base, files in optional:
            if files:
                if rel in {f"{base}/{f}" for f in files}:
                    chosen.add(rel)
                    break
            elif rel.startswith(base + "/"):
                chosen.add(rel)
                break
    return sorted(chosen)


def schema_files(paths: list[str]) -> list[str]:
    found = []
    for rel in paths:
        m = SCHEMA_RE.match(rel)
        if m and int(m.group(1)) >= 50:
            found.append(rel)
    return sorted(found)


# ---------------------------------------------------------------- remote


class Staging:
    def __init__(self, env: dict[str, str]):
        try:
            import paramiko
        except ImportError:
            fail("paramiko is required: pip install paramiko")
        self.env = env
        self.web_root = f"/home/{env['SFTP_USER']}/{env['SFTP_REMOTE_ROOT']}"
        self.vault = f"/home/{env['SFTP_USER']}/{VAULT_DIR}"
        self.client = paramiko.SSHClient()
        self.client.set_missing_host_key_policy(paramiko.AutoAddPolicy())
        self.client.connect(
            hostname=env["SFTP_HOST"],
            username=env["SFTP_USER"],
            password=env["SFTP_PASSWORD"],
            timeout=45,
            allow_agent=False,
            look_for_keys=False,
        )
        self.sftp = self.client.open_sftp()

    def close(self) -> None:
        try:
            self.sftp.close()
        finally:
            self.client.close()

    def run(self, command: str, timeout: int = 180) -> tuple[int, str, str]:
        _in, out, err = self.client.exec_command(command, timeout=timeout)
        text = out.read().decode("utf-8", "replace")
        error = err.read().decode("utf-8", "replace")
        return out.channel.recv_exit_status(), text, error

    def hashes(self, directory: str, rels: list[str]) -> dict[str, str]:
        """sha256 of each path that exists under directory; missing paths are absent."""
        found: dict[str, str] = {}
        line_re = re.compile(r"^\\?([0-9a-f]{64}) [ *](.+)$")
        for start in range(0, len(rels), 150):
            chunk = rels[start:start + 150]
            quoted = " ".join(shlex.quote(r) for r in chunk)
            code, out, err = self.run(
                f"cd {shlex.quote(directory)} 2>/dev/null && sha256sum -- {quoted} 2>/dev/null; true"
            )
            if code != 0:
                fail(f"Could not hash files on Staging: {err.strip()}")
            for line in out.splitlines():
                m = line_re.match(line.strip())
                if m:
                    found[m.group(2)] = m.group(1)
        return found

    def read_record(self) -> dict | None:
        try:
            with self.sftp.open(f"{self.env['SFTP_REMOTE_ROOT']}/{VERSION_FILE}", "r") as handle:
                return json.loads(handle.read().decode("utf-8"))
        except (IOError, OSError, ValueError):
            return None

    def write_record(self, record: dict) -> None:
        remote = f"{self.env['SFTP_REMOTE_ROOT']}/{VERSION_FILE}"
        temporary = remote + ".tmp"
        with self.sftp.open(temporary, "w") as handle:
            handle.write(json.dumps(record, indent=2) + "\n")
        try:
            self.sftp.posix_rename(temporary, remote)
        except (IOError, OSError):
            try:
                self.sftp.remove(remote)
            except (IOError, OSError):
                pass
            self.sftp.rename(temporary, remote)

    def remove(self, rel: str) -> bool:
        try:
            self.sftp.remove(f"{self.env['SFTP_REMOTE_ROOT']}/{rel}")
            return True
        except (IOError, OSError):
            return False


def uploader(site_root: Path, env: dict[str, str], *extra: str) -> None:
    child_env = dict(os.environ)
    child_env.update(env)
    cmd = [sys.executable, str(UPLOADER), "--local-root", str(site_root), *extra]
    proc = subprocess.run(cmd, env=child_env)
    if proc.returncode != 0:
        fail(f"scripts/sftp_upload.py {' '.join(extra[:1])} failed (exit {proc.returncode}).")


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def php_lint(site_root: Path, rels: list[str]) -> None:
    php = shutil.which("php")
    if not php:
        fail("php is required for the lint gate.")
    for rel in rels:
        if not rel.endswith(".php"):
            continue
        proc = subprocess.run([php, "-l", str(site_root / rel)], capture_output=True, text=True)
        if proc.returncode != 0:
            fail(f"PHP lint failed for {rel}: {(proc.stdout + proc.stderr).strip()}")


def smoke() -> None:
    last = ""
    for attempt in range(4):
        if attempt:
            time.sleep(5)
        try:
            req = urllib.request.Request(SMOKE_URL, headers={"User-Agent": "SourFlour-StageDeploy/1"})
            with urllib.request.urlopen(req, timeout=45) as resp:
                body = resp.read().decode("utf-8", "replace")
                missing = [m for m in ("staging-env-banner", "bakerysoftware", "STAGING") if m not in body]
                if resp.status == 200 and not missing:
                    print(f"Smoke OK: {SMOKE_URL} (STAGING + bakerysoftware)")
                    return
                last = f"HTTP {resp.status}, missing {', '.join(missing) or 'nothing'}"
        except Exception as exc:  # noqa: BLE001
            last = str(exc)
    fail(f"Staging smoke check failed: {last}")


# ---------------------------------------------------------------- summary


def summary(lines: list[str]) -> None:
    path = os.environ.get("GITHUB_STEP_SUMMARY")
    text = "\n".join(lines) + "\n"
    print(text)
    if path:
        with open(path, "a", encoding="utf-8") as handle:
            handle.write(text)


def listed(title: str, items: list[str], limit: int = 60) -> list[str]:
    if not items:
        return []
    out = [f"**{title}** ({len(items)})", ""]
    out += [f"- `{item}`" for item in items[:limit]]
    if len(items) > limit:
        out.append(f"- ... and {len(items) - limit} more")
    out.append("")
    return out


# ---------------------------------------------------------------- commands


def cmd_deploy(args: argparse.Namespace) -> int:
    env = staging_env()
    site_root = Path(args.site_root).resolve()
    repo = site_root.parent
    commit = args.commit.strip().lower()
    if not SHA_RE.match(commit):
        fail("--commit must be a full 40-character SHA.")
    head = git(repo, "rev-parse", "HEAD").strip().lower()
    if head != commit:
        fail(f"The checkout is at {head}, not {commit}.")
    if git(repo, "status", "--porcelain", "--", "bakery/").strip():
        fail("The checkout has local changes under bakery/. Only committed files deploy.")

    rules = manifest_rules()
    tracked = tracked_bakery_files(repo, commit)
    scope = deploy_scope(tracked, rules)
    if not (MIN_DEPLOY_FILES <= len(scope) <= MAX_DEPLOY_FILES):
        fail(f"The deploy list has {len(scope)} files, outside {MIN_DEPLOY_FILES}-{MAX_DEPLOY_FILES}.")
    target_schema = schema_files(tracked)

    staging = Staging(env)
    try:
        record = staging.read_record()
        base = str((record or {}).get("commit") or "").lower()
        base_known = commit_exists(repo, base)
        if record and not base_known:
            warn(f"Staging's last commit {base or '(none)'} is not in this clone; nothing will be removed this time.")
        if (
            args.source == "main"
            and record
            and record.get("source") == "main"
            and base_known
            and base != commit
            and is_ancestor(repo, commit, base)
        ):
            summary([f"Staging already runs a newer `main` commit (`{base[:12]}`). Nothing deployed."])
            return 0

        # Files.
        remote = staging.hashes(staging.web_root, scope)
        to_upload = [rel for rel in scope if remote.get(rel) != sha256_file(site_root / rel)]
        removed: list[str] = []
        removed_schema: list[str] = []
        schema_touched = False
        if base_known:
            base_tracked = tracked_bakery_files(repo, base)
            removed = sorted(set(deploy_scope(base_tracked, rules)) - set(scope))
            removed_schema = sorted(set(schema_files(base_tracked)) - set(target_schema))
            changed = git(repo, "diff", "--name-only", "--diff-filter=AMR", base, commit, "--", "bakery/database/schema/")
            schema_touched = bool(schema_files([p[len("bakery/"):] for p in changed.splitlines() if p.startswith("bakery/")]))
        skipped_removals: list[str] = []
        if len(removed) > MAX_REMOVALS:
            warn(f"{len(removed)} files would be removed from Staging; more than {MAX_REMOVALS}, so none were.")
            skipped_removals, removed = removed, []

        # Schema.
        vault = staging.hashes(staging.vault, [posixpath.basename(p) for p in target_schema])
        not_in_vault = [p for p in target_schema if vault.get(posixpath.basename(p)) != sha256_file(site_root / p)]
        to_publish = [] if args.skip_migrations else not_in_vault
        run_migrations = (not args.skip_migrations) and bool(to_publish or schema_touched)

        php_lint(site_root, to_upload)

        label = args.ref + (f" (PR #{args.pr})" if args.pr else "")
        lines = [
            f"### Staging {'dry run' if args.dry_run else 'deploy'}: `{label}` at `{commit[:12]}`",
            "",
            f"- Previous: `{(base or 'none')[:12]}` from `{(record or {}).get('ref', 'unknown')}`",
            f"- Deploy files in this commit: {len(scope)}; differ on Staging: {len(to_upload)}",
            f"- Removed from Staging: {len(removed)}",
            f"- Schema files published: {len(to_publish)}; hosted migrations: {'yes' if run_migrations else 'no'}",
            "",
        ]
        lines += listed("Uploaded", to_upload)
        lines += listed("Removed", removed)
        lines += listed("Not removed (too many, check by hand)", skipped_removals)
        lines += listed("Schema published", to_publish)
        lines += listed("Schema withdrawn from the vault", removed_schema)
        if args.skip_migrations and not_in_vault:
            lines += listed("Schema NOT applied (migrations skipped for this run)", not_in_vault)

        if args.dry_run:
            lines.append("Dry run: nothing uploaded, removed, migrated or recorded.")
            summary(lines)
            return 0

        if to_upload:
            with tempfile.NamedTemporaryFile("w", suffix=".txt", delete=False, encoding="utf-8") as handle:
                handle.write("\n".join(to_upload) + "\n")
                list_path = handle.name
            try:
                uploader(site_root, env, "--list", list_path)
            finally:
                os.unlink(list_path)
        for rel in removed:
            print(("Removed " if staging.remove(rel) else "Already gone ") + rel)
        for rel in removed_schema:
            uploader(site_root, env, "--withdraw-migration-file", posixpath.basename(rel))
        for rel in to_publish:
            uploader(site_root, env, "--migration-file", rel)
        if run_migrations:
            print("Checkpointing the Staging database, then running hosted migrations...")
            uploader(site_root, env, "--run-hosted-stage-migrations")

        smoke()

        staging.write_record({
            "commit": commit,
            "source": args.source,
            "ref": args.ref,
            "pr": int(args.pr) if args.pr else None,
            "deployed_at": dt.datetime.now(dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
            "run_url": args.run_url or None,
            "files_uploaded": len(to_upload),
            "files_removed": removed,
            "schema_published": [posixpath.basename(p) for p in to_publish],
            "migrations_ran": run_migrations,
            "migrations_skipped": args.skip_migrations,
            "previous": {"commit": base or None, "ref": (record or {}).get("ref")},
            "note": "Set by GitHub Actions. A deploy from main replaces a staged branch.",
        })
    finally:
        staging.close()

    lines.append(f"Recorded in `{VERSION_FILE}` on Staging. Live was not targeted.")
    summary(lines)
    return 0


def cmd_manifest(args: argparse.Namespace) -> int:
    repo = TOOLS_BAKERY.parent
    commit = git(repo, "rev-parse", args.commit).strip()
    scope = deploy_scope(tracked_bakery_files(repo, commit), manifest_rules())
    print(json.dumps({"commit": commit, "count": len(scope), "files": scope}, indent=1))
    return 0


def cmd_scope(args: argparse.Namespace) -> int:
    rules = json.loads(Path(args.rules_json).read_text(encoding="utf-8"))
    paths = [line.strip() for line in sys.stdin.read().splitlines() if line.strip()]
    print(json.dumps({"files": deploy_scope(paths, rules), "schema": schema_files(paths)}))
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description="Deploy one commit of bakery/ to Staging.")
    sub = parser.add_subparsers(dest="command", required=True)

    deploy = sub.add_parser("deploy", help="Deploy a checked-out commit to Staging")
    deploy.add_argument("--site-root", default=str(TOOLS_BAKERY), help="bakery/ folder of the checkout to deploy")
    deploy.add_argument("--commit", required=True, help="Full SHA the checkout must be at")
    deploy.add_argument("--source", choices=("main", "branch"), required=True)
    deploy.add_argument("--ref", required=True, help="Branch name shown in the record")
    deploy.add_argument("--pr", default="", help="PR number, when staging a PR")
    deploy.add_argument("--skip-migrations", action="store_true", help="Do not publish or apply schema files")
    deploy.add_argument("--dry-run", action="store_true", help="Compare with Staging, change nothing")
    deploy.add_argument("--run-url", default="", help="Link to the Actions run")
    deploy.set_defaults(func=cmd_deploy)

    manifest = sub.add_parser("manifest", help="Print the deploy file list for a commit")
    manifest.add_argument("--commit", default="HEAD")
    manifest.set_defaults(func=cmd_manifest)

    scope = sub.add_parser("scope", help="Apply deploy rules (JSON) to paths on stdin; no PowerShell")
    scope.add_argument("--rules-json", required=True)
    scope.set_defaults(func=cmd_scope)

    args = parser.parse_args()
    if getattr(args, "pr", "") and not str(args.pr).isdigit():
        fail("--pr must be a number.")
    return args.func(args)


if __name__ == "__main__":
    raise SystemExit(main())
