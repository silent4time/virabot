#!/usr/bin/env python3
"""Virabot release worker. Installed root-owned, deliberately runs as www-data.

No root operations or app-provided executable paths/URLs. The only external
package input is the official release resolved by the pinned, installed PHP
release helper; a fresh temporary cache is used, never the HTTP app cache.
"""
import argparse
import contextlib
import fcntl
import gzip
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import shutil
import signal
import stat
import subprocess
import tempfile
import time

PHP = "/usr/bin/php"
JOB_KEYS = {"v", "action", "id", "version", "admin_id", "created", "expires"}
VERSION_RE = re.compile(r"(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})$")
JOB_RE = re.compile(r"[a-f0-9]{32}\.json$")
QUEUE = "storage/update-queue"
STATUS = "storage/update-status.json"
MAX_JOB = 2048
MAX_FILE = 64 * 1024 * 1024
BASE_LIBS = "Marzban.php Rebecca.php marzneshin.php x-ui_single.php alireza_single.php s_ui.php hiddify.php WGDashboard.php mikrotik.php ibsng.php mirza_agent.php jdf.php request.php".split()
PATCH_EXCLUDED = {"config.php", "config.template.php", "admin_connectix_snippet.php", "lang-fa.php"}
API_FILES = "miniapp.php panels.php category.php discount.php invoice.php log.php payment.php product.php settings.php statbot.php users.php".split()
SUPPORT = Path(__file__).resolve().parent


class UpdateError(Exception):
    pass


def version(s):
    if not isinstance(s, str) or not VERSION_RE.fullmatch(s):
        raise UpdateError("version")
    return tuple(map(int, s.split(".")))


def validate_job(job, filename, now, installed):
    if not isinstance(job, dict) or set(job) != JOB_KEYS:
        raise UpdateError("schema")
    if type(job["v"]) is not int or job["v"] != 1 or job["action"] != "apply_release":
        raise UpdateError("schema")
    if not isinstance(job["id"], str) or job["id"] + ".json" != filename or not JOB_RE.fullmatch(filename):
        raise UpdateError("schema")
    if not isinstance(job["admin_id"], str) or not re.fullmatch(r"-?[0-9]{1,20}", job["admin_id"]):
        raise UpdateError("schema")
    if type(job["created"]) is not int or type(job["expires"]) is not int:
        raise UpdateError("schema")
    if not (now - 86400 <= job["created"] <= now + 60 and now <= job["expires"] <= job["created"] + 86400):
        raise UpdateError("expired")
    if version(job["version"]) <= version(installed):
        raise UpdateError("version")
    return job["version"]


def path_parts(rel):
    parts = rel.split("/")
    if not rel or any(x in ("", ".", "..") or "\x00" in x or "\\" in x for x in parts):
        raise UpdateError("unsafe_path")
    return parts


class SafeTree:
    """Operate relative to open directory descriptors; never follow symlinks."""
    def __init__(self, root):
        if root.resolve(strict=True) != root:
            raise UpdateError("unsafe_path")
        self.root = root
        self.fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)

    def close(self):
        os.close(self.fd)

    @contextlib.contextmanager
    def directory(self, rel="", create=False):
        fd = os.dup(self.fd)
        try:
            for name in path_parts(rel) if rel else ():
                if create:
                    try:
                        os.mkdir(name, mode=0o700 if rel.startswith("storage") else 0o755, dir_fd=fd)
                    except FileExistsError:
                        pass
                nextfd = os.open(name, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=fd)
                os.close(fd)
                fd = nextfd
            yield fd
        finally:
            os.close(fd)

    @contextlib.contextmanager
    def parent(self, rel, create=False):
        parts = path_parts(rel)
        with self.directory("/".join(parts[:-1]), create=create) as fd:
            yield fd, parts[-1]

    def read(self, rel, limit=MAX_FILE):
        with self.parent(rel) as (fd, name):
            f = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
            with os.fdopen(f, "rb") as src:
                meta = os.fstat(src.fileno())
                if not stat.S_ISREG(meta.st_mode) or meta.st_size > limit:
                    raise UpdateError("unsafe_file")
                data = src.read(limit + 1)
                if len(data) > limit:
                    raise UpdateError("unsafe_file")
                return data, stat.S_IMODE(meta.st_mode) & 0o777

    def optional(self, rel, limit=MAX_FILE):
        try:
            return self.read(rel, limit)
        except FileNotFoundError:
            return None

    def write(self, rel, data, mode=0o644):
        with self.parent(rel, create=True) as (fd, name):
            # Reject unusual existing file types. Rename replaces an entry, not its target,
            # even if an adversary swaps the entry after this check.
            try:
                old = os.stat(name, dir_fd=fd, follow_symlinks=False)
                if not stat.S_ISREG(old.st_mode):
                    raise UpdateError("unsafe_file")
            except FileNotFoundError:
                pass
            tmp = ".vb-" + secrets.token_hex(12)
            out = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, mode & 0o777, dir_fd=fd)
            try:
                with os.fdopen(out, "wb") as dst:
                    dst.write(data)
                    os.fchmod(dst.fileno(), mode & 0o777)
                    dst.flush()
                    os.fsync(dst.fileno())
                os.replace(tmp, name, src_dir_fd=fd, dst_dir_fd=fd)
                os.fsync(fd)
            finally:
                try:
                    os.unlink(tmp, dir_fd=fd)
                except FileNotFoundError:
                    pass

    def unlink(self, rel):
        with contextlib.suppress(FileNotFoundError):
            with self.parent(rel) as (fd, name):
                os.unlink(name, dir_fd=fd)

    def move(self, source, dest):
        with self.parent(source) as (sfd, sn), self.parent(dest, True) as (dfd, dn):
            os.rename(sn, dn, src_dir_fd=sfd, dst_dir_fd=dfd)
            os.fsync(dfd)

    def entries(self, rel):
        with self.directory(rel, create=True) as fd:
            return sorted(os.listdir(fd))

    def lock(self, rel, wait=0):
        with self.parent(rel, create=True) as (fd, name):
            lock = os.open(name, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600, dir_fd=fd)
        if not stat.S_ISREG(os.fstat(lock).st_mode):
            os.close(lock)
            raise UpdateError("unsafe_file")
        until = time.monotonic() + wait
        while True:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
                return lock
            except BlockingIOError:
                if time.monotonic() >= until:
                    os.close(lock)
                    return None
                time.sleep(0.1)


def set_status(tree, state, ver="", detail="", rolled=False):
    status = dict(state=state, version=ver, detail=detail, at=int(time.time()), rolled_back=bool(rolled))
    tree.write(STATUS, json.dumps(status).encode(), 0o600)
    return status


def notify_progress(tree, job, status):
    """No arbitrary chat destination or message flood: one job-bound sidecar,
    one edit per actual milestone, with a bounded owner recheck in PHP."""
    try:
        record = tree.optional(QUEUE + "/progress-" + job["id"] + ".json", MAX_JOB)
        if record is None:
            return
        ctx = json.loads(record[0])
        if (not isinstance(ctx, dict) or set(ctx) != {"job_id", "version", "admin_id", "platform", "message_id"}
                or ctx["job_id"] != job["id"] or ctx["version"] != job["version"]
                or ctx["admin_id"] != job["admin_id"] or ctx["platform"] not in ("telegram", "bale")
                or not isinstance(ctx["message_id"], str) or not re.fullmatch(r"[1-9][0-9]{0,12}", ctx["message_id"])):
            return
        subprocess.run([PHP, "-d", "display_errors=0", str(SUPPORT / "auto-worker-progress.php"), str(tree.root)],
                       input=json.dumps(dict(context=ctx, status=status)).encode(),
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=8)
    except (OSError, ValueError, TypeError, KeyError, UpdateError, subprocess.TimeoutExpired):
        pass # A failed edit must never abort an update.
    finally:
        if status["state"] in ("applied", "failed"):
            with contextlib.suppress(OSError, UpdateError, KeyError):
                tree.unlink(QUEUE + "/progress-" + job["id"] + ".json")


def release_package(work, installed, expected):
    # PHP helper installed alongside this script by root. It downloads exclusively
    # via the GitHub API pinned to the official repository and the two asset names.
    cache = work / "trusted-cache"
    cache.mkdir(mode=0o700)
    (cache / "VERSION").write_text(installed + "\n")
    dest = work / "download"
    dest.mkdir(mode=0o700)
    rc = subprocess.run([PHP, str(SUPPORT / "update_channel.php"), "fetch-into", str(dest), str(cache)],
                        stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                        stderr=subprocess.DEVNULL, timeout=300)
    if rc.returncode:
        raise UpdateError("download")
    package = dest / "tree"
    actual = (package / "VERSION").read_text().strip()
    if (expected is not None and actual != expected) or version(actual) < version(installed):
        raise UpdateError("version")
    if (package / "patch/VERSION").read_text().strip() != actual:
        raise UpdateError("version")
    return package


def apply_plan(package):
    """Same deployed application overlays as the manual installer; exclude secrets,
    user data, installer scripts, root infrastructure and arbitrary package paths."""
    plan = {}
    def one(src, rel):
        if not src.exists():
            return
        if not src.is_file() or src.is_symlink() or src.stat().st_size > MAX_FILE:
            raise UpdateError("unsafe_path")
        path_parts(rel)
        if any(x in {"storage", ".env", "github_token.php"} for x in PurePosixPath(rel).parts):
            raise UpdateError("unsafe_path")
        plan[rel] = src
    def overlay(src, prefix):
        if not src.is_dir() or src.is_symlink():
            return
        for p in sorted(src.rglob("*")):
            if p.is_symlink():
                raise UpdateError("unsafe_path")
            if p.is_file():
                one(p, prefix + "/" + p.relative_to(src).as_posix())
    for f in BASE_LIBS:
        one(package / "base" / f, f)
    overlay(package / "base/ibsng", "ibsng")
    for d in ("base", "patch"):
        for p in sorted((package / d / "cronbot").glob("*.php")):
            one(p, "cronbot/" + p.name)
    for p in sorted((package / "patch").glob("*.php")):
        if p.name not in PATCH_EXCLUDED:
            one(p, p.name)
    one(package / "patch/version", "version")
    one(package / "patch/lang-fa.php", "lang/fa.php")
    overlay(package / "base/panel", "panel")
    overlay(package / "panel", "panel")
    overlay(package / "base/app", "app")
    for f in API_FILES:
        one(package / "base/api" / f, "api/" + f)
    one(package / "theme/virabot.css", "theme/virabot.css")
    one(package / "VERSION", "VERSION")
    for required in ("index.php", "function.php", "botapi.php", "admin.php", "keyboard.php", "table.php",
                     "update_channel.php", "update_protocol.php", "ensure_webhook_secret.php", "VERSION"):
        if required not in plan:
            raise UpdateError("incomplete")
    if "config.php" in plan:
        raise UpdateError("unsafe_path")
    return plan


def stage_plan(package, work):
    # Existing compatibility hooks patch shipped base code. Run them only in a
    # fresh staging tree with NO live configuration/DB; then lint the result.
    # Their generated .bak files are not installation targets.
    plan = apply_plan(package)
    stage = work / "application"
    stage.mkdir(mode=0o700)
    staged = {}
    for rel, src in plan.items():
        dst = stage / rel
        dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(src, dst)
        staged[rel] = dst
    for helper in ("apply_eylan_panels.php", "apply_connectix_panels.php", "apply_fixes.php", "apply_branding.php"):
        if helper not in staged:
            continue
        result = subprocess.run([PHP, str(staged[helper])], cwd=stage,
                                stdin=subprocess.DEVNULL, stdout=subprocess.PIPE,
                                stderr=subprocess.DEVNULL, timeout=60)
        if result.returncode or re.search(rb"(?m)^FAIL", result.stdout):
            raise UpdateError("staging")
    return staged


def run_php(app, script, args=(), marker=None, timeout=180):
    e = dict(os.environ, VIRABOT_AUTO_UPDATE="1")
    result = subprocess.run([PHP, "-d", "display_errors=0", str(script), *args],
                            cwd=app, env=e, stdin=subprocess.DEVNULL,
                            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                            timeout=timeout)
    if result.returncode or (marker is not None and marker not in result.stdout.splitlines()):
        raise UpdateError("migration" if script.name == "table.php" else "webhook")
    return result.stdout


def database_backup(app, work, tree, backup):
    cnf = work / "client.cnf"
    try:
        db = run_php(app, SUPPORT / "auto-worker-db.php", (str(app), str(cnf)), timeout=30).decode().strip()
    except (Exception, UnicodeError):
        raise UpdateError("backup") from None
    if not re.fullmatch(r"[A-Za-z0-9_]{1,64}", db):
        raise UpdateError("backup")
    dump = next((p for p in ("/usr/bin/mariadb-dump", "/usr/bin/mysqldump") if os.path.isfile(p)), None)
    if dump is None:
        raise UpdateError("backup")
    # Keep the temporary dump inside the sandbox and copy to app-private storage
    # only if the dump command succeeded. Never print database credentials.
    tmp = work / "database.sql.gz"
    with gzip.open(tmp, "wb") as out:
        pr = subprocess.Popen([dump, "--defaults-extra-file=" + str(cnf), "--single-transaction",
                               "--quick", "--no-tablespaces", "--skip-lock-tables", db],
                              stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        try:
            # Streaming avoids storing SQL in memory or logging it.
            shutil.copyfileobj(pr.stdout, out)
            if pr.wait(timeout=300) != 0:
                raise UpdateError("backup")
        finally:
            if pr.poll() is None:
                pr.kill()
                pr.wait()
    cnf.unlink()
    # A very large DB requires a supervised maintenance window; no partial update.
    if tmp.stat().st_size <= 0 or tmp.stat().st_size > MAX_FILE:
        raise UpdateError("backup")
    tree.write(backup + "/database.sql.gz", tmp.read_bytes(), 0o600)


def restore(tree, backup, manifest):
    ok = True
    for rel, meta in reversed(list(manifest.items())):
        try:
            path_parts(rel)
            # Never restore configuration, storage or arbitrary paths from a journal.
            if not allowed_target(rel):
                raise UpdateError("unsafe_path")
            if meta is None:
                tree.unlink(rel)
            else:
                old, _ = tree.read(backup + "/files/" + rel)
                tree.write(rel, old, int(meta) & 0o777)
        except (OSError, UpdateError, ValueError, TypeError):
            ok = False
    return ok


def allowed_target(rel):
    path_parts(rel)
    parts = rel.split("/")
    if any(x in {"storage", ".env", "github_token.php", "config.template.php"} for x in parts):
        return False
    if len(parts) == 1:
        return rel in ("VERSION", "version") or (rel.endswith(".php") and rel != "config.php")
    return parts[0] in ("ibsng", "cronbot", "lang", "panel", "app", "api", "theme")


def run_job(tree, installed, requested, job_id, package_get=release_package,
            backup_db=database_backup, php_run=run_php, progress=lambda stage: None):
    backup = "storage/update-backups/" + job_id
    manifest = {}
    try:
        with tempfile.TemporaryDirectory(prefix="virabot-auto-", dir="/tmp") as tmp:
            work = Path(tmp)
            progress("download")
            package = package_get(work, installed, requested)
            if (package / "VERSION").read_text().strip() != requested or version(requested) <= version(installed):
                raise UpdateError("version")
            if (package / "patch/VERSION").read_text().strip() != requested:
                raise UpdateError("version")
            progress("staging")
            plan = stage_plan(package, work)
            # Lint all PHP from the trusted release BEFORE touching the installed tree.
            for rel, src in plan.items():
                if not allowed_target(rel):
                    raise UpdateError("unsafe_path")
                if rel.endswith(".php"):
                    result = subprocess.run([PHP, "-l", str(src)], stdout=subprocess.DEVNULL,
                                            stderr=subprocess.DEVNULL, timeout=20)
                    if result.returncode:
                        raise UpdateError("lint")
            progress("backup")
            for rel in sorted(plan):
                old = tree.optional(rel)
                manifest[rel] = old[1] if old is not None else None
                if old is not None:
                    tree.write(backup + "/files/" + rel, old[0], 0o600)
            backup_db(tree.root, work, tree, backup)
            tree.write(backup + "/manifest.json", json.dumps(manifest).encode(), 0o600)
            tree.write(backup + "/rollback.json", json.dumps(manifest).encode(), 0o600)
            # A persisted journal precedes all code writes. VERSION is the commit
            # marker and is changed only after migrations + webhook checks pass.
            progress("install")
            for rel, src in plan.items():
                if rel != "VERSION":
                    tree.write(rel, src.read_bytes(), manifest[rel] if manifest[rel] is not None else 0o644)
            progress("migration")
            php_run(tree.root, tree.root / "table.php", marker=b"VIRABOT_MIGRATION_OK", timeout=240)
            progress("webhook")
            php_run(tree.root, tree.root / "ensure_webhook_secret.php", args=("--reregister",),
                    marker=b"VIRABOT_WEBHOOK_OK", timeout=90)
            tree.write("VERSION", plan["VERSION"].read_bytes(), manifest["VERSION"] or 0o644)
            tree.unlink(backup + "/rollback.json")
            return "applied", "applied", False
    except (Exception, KeyboardInterrupt) as error:
        detail = str(error) if isinstance(error, UpdateError) else "failed"
        if not re.fullmatch(r"[a-z_]{1,40}", detail):
            detail = "failed"
        journal = tree.optional(backup + "/rollback.json")
        rolled = bool(journal) and restore(tree, backup, manifest)
        if rolled:
            tree.unlink(backup + "/rollback.json")
        return "failed", detail, rolled


def process(app, package_get=release_package, backup_db=database_backup, php_run=run_php, manual=False, notify=notify_progress):
    tree = SafeTree(app)
    lock = None
    try:
        if tree.optional("config.php", 1024 * 1024) is None:
            raise UpdateError("incomplete")
        # The app's Apache configuration enables .htaccess. Fail closed before
        # storing private backups if that storage protection is not present.
        lock = tree.lock("storage/update.lock", wait=5)
        if lock is None:
            return 0
        guard = tree.optional("storage/.htaccess", 4096)
        if guard is None:
            tree.write("storage/.htaccess", b"Require all denied\n", 0o644)
        elif guard[0].strip() != b"Require all denied":
            raise UpdateError("storage_protection")
        for d in ("pending", "running", "done"):
            tree.entries(QUEUE + "/" + d)
        installed = tree.read("VERSION", 64)[0].decode().strip()
        version(installed)
        for name in tree.entries(QUEUE + "/running"):
            if not JOB_RE.fullmatch(name):
                continue
            running = QUEUE + "/running/" + name
            try:
                job = json.loads(tree.read(running, MAX_JOB)[0])
                requested = job.get("version", "") if isinstance(job, dict) else ""
                version(requested)
                # Validate the original protocol and binding before any notice;
                # recovered installed version may already equal the requested one.
                if set(job) != JOB_KEYS or job["id"] + ".json" != name or job["action"] != "apply_release":
                    job = None
            except (OSError, ValueError, UnicodeError, UpdateError):
                requested = ""
                job = None
            backup = "storage/update-backups/" + name.removesuffix(".json")
            journal = tree.optional(backup + "/rollback.json", MAX_FILE)
            rolled = False
            if journal:
                try:
                    manifest = json.loads(journal[0])
                    rolled = isinstance(manifest, dict) and restore(tree, backup, manifest)
                except (ValueError, OSError, UpdateError):
                    rolled = False
                if not rolled:
                    set_status(tree, "failed", requested, "rollback", False)
                    return 1
                tree.unlink(backup + "/rollback.json")
            tree.move(running, QUEUE + "/done/" + name)
            if not journal and requested and requested == installed:
                status = set_status(tree, "applied", requested, "applied")
                if job is not None:
                    with contextlib.suppress(Exception):
                        notify(tree, job, status)
            else:
                status = set_status(tree, "failed", requested, "interrupted", rolled)
                if job is not None:
                    with contextlib.suppress(Exception):
                        notify(tree, job, status)
                if not manual:
                    return 1
                installed = tree.read("VERSION", 64)[0].decode().strip()
        for n in tree.entries(QUEUE + "/pending"):
            if n.endswith(".json") and not JOB_RE.fullmatch(n):
                tree.move(QUEUE + "/pending/" + n, QUEUE + "/done/invalid-" + secrets.token_hex(16) + ".json")
                set_status(tree, "failed", "", "schema")
        pending = [n for n in tree.entries(QUEUE + "/pending") if JOB_RE.fullmatch(n)]
        with tempfile.TemporaryDirectory(prefix="virabot-auto-manual-", dir="/tmp") as manual_tmp:
            getter = package_get
            if not pending and manual:
                # Explicit root CLI invocation, but still in exactly the same
                # unprivileged sandbox as the ordinary scheduler.
                try:
                    package = package_get(Path(manual_tmp), installed, None)
                    requested = (package / "VERSION").read_text().strip()
                    if version(requested) == version(installed):
                        print("Already current: " + installed)
                        return 0
                    if version(requested) < version(installed):
                        raise UpdateError("version")
                except Exception:
                    set_status(tree, "failed", "", "download")
                    return 1
                now = int(time.time())
                job_id = secrets.token_hex(16)
                job = dict(v=1, action="apply_release", id=job_id, version=requested,
                           admin_id="0", created=now, expires=now + 86400)
                pending = [job_id + ".json"]
                tree.write(QUEUE + "/pending/" + pending[0], json.dumps(job).encode(), 0o600)
                getter = lambda *_: package
            if not pending:
                return 0
            name = pending[0]
            path = QUEUE + "/pending/" + name
            job = None
            try:
                job = json.loads(tree.read(path, MAX_JOB)[0])
                requested = validate_job(job, name, int(time.time()), installed)
            except (ValueError, UnicodeError, OSError, UpdateError) as exc:
                tree.move(path, QUEUE + "/done/" + name)
                detail = str(exc) if isinstance(exc, UpdateError) else "schema"
                requested = job.get("version", "") if isinstance(job, dict) else ""
                if not isinstance(requested, str) or not VERSION_RE.fullmatch(requested):
                    requested = ""
                status = set_status(tree, "failed", requested, detail)
                if isinstance(job, dict) and set(job) == JOB_KEYS and job.get("id") == name.removesuffix(".json"):
                    with contextlib.suppress(Exception):
                        notify(tree, job, status)
                if detail == "version":
                    tree.unlink("storage/update_release_cache.json")
                return 1
            tree.move(path, QUEUE + "/running/" + name)
            def emit(stage):
                status = set_status(tree, "running", requested, stage)
                with contextlib.suppress(Exception):
                    notify(tree, job, status)
            state, detail, rolled = run_job(tree, installed, requested, name.removesuffix(".json"),
                                             getter, backup_db, php_run, emit)
            # If rollback itself failed, leave journal and running job for
            # recovery, blocking another update over potentially mixed code.
            journal = tree.optional("storage/update-backups/" + name.removesuffix(".json") + "/rollback.json")
            if journal is None:
                tree.move(QUEUE + "/running/" + name, QUEUE + "/done/" + name)
            status = set_status(tree, state, requested, detail, rolled)
            with contextlib.suppress(Exception):
                notify(tree, job, status)
            if state == "failed" and detail == "version":
                tree.unlink("storage/update_release_cache.json")
            if state == "applied":
                print("Update done: " + installed + " -> " + requested, flush=True)
            else:
                print("Update failed (" + detail + "); see private update status.", flush=True)
            return 0 if state == "applied" else 1
    except (OSError, UpdateError, ValueError, UnicodeError):
        if lock is not None:
            with contextlib.suppress(Exception):
                set_status(tree, "failed", "", "blocked")
        return 1
    finally:
        if lock is not None:
            os.close(lock)
        tree.close()


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--app", type=Path, required=True)
    ap.add_argument("--manual", action="store_true")
    args = ap.parse_args()
    # Explicitly fail if invoked as root, even manually. Systemd sets User=www-data.
    if os.geteuid() == 0:
        print("Refusing to execute application updates as root", flush=True)
        return 1
    signal.signal(signal.SIGTERM, lambda *_: (_ for _ in ()).throw(KeyboardInterrupt()))
    try:
        return process(args.app, manual=args.manual)
    except (Exception, KeyboardInterrupt):
        print("Automatic update blocked; check application update status", flush=True)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
