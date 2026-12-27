#!/usr/bin/env python3
"""Root-only installer for the *unprivileged* Virabot application updater.
No application directory is ever executed or written as root by this helper.
"""
import argparse
import hashlib
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import tempfile

SUPPORT = Path("/usr/local/libexec/virabot-auto-update")
TARGETS = Path("/etc/virabot-auto-update/targets")
SYSTEMD = Path("/etc/systemd/system")
STATE = Path("/etc/virabot")
FILES = {"tools/auto_worker.py": "auto_worker.py", "tools/auto-worker-db.php": "auto-worker-db.php",
         "patch/update_channel.php": "update_channel.php", "patch/update_protocol.php": "update_protocol.php",
         "patch/update_progress.php": "update_progress.php", "tools/auto-worker-progress.php": "auto-worker-progress.php"}
SAFE_PATH = re.compile(r"/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*$")


def ident(path):
    return hashlib.sha256(str(path).encode()).hexdigest()[:24]


def validate_path_string(path):
    if not SAFE_PATH.fullmatch(str(path)) or any(p in (".", "..") for p in str(path).split("/")):
        raise ValueError("unsafe install path")
    if len(str(path).split("/")) < 3:
        raise ValueError("installation must be a dedicated application directory")
    return path


def assert_root_dir(path):
    # Root-owned, non-writable ancestors. /tmp is an allowed sticky directory
    # only when the child source staging directory itself is private and root-owned.
    for p in (path, *path.parents):
        meta = p.lstat()
        if not stat.S_ISDIR(meta.st_mode) or meta.st_uid != 0 or (meta.st_mode & 0o022 and not (meta.st_mode & stat.S_ISVTX and p == Path("/tmp"))):
            raise ValueError("unsafe root-owned path")


def validate_app(path):
    validate_path_string(path)
    if path.resolve(strict=True) != path:
        raise ValueError("symlinked installation")
    assert_root_dir(path.parent)
    st = path.lstat()
    uid = pwd.getpwnam("www-data").pw_uid
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != uid or not (st.st_mode & stat.S_IWUSR):
        raise ValueError("application directory must be owned by www-data")
    # Only confirm files exist; never read or execute app code as root.
    for name in ("VERSION", "config.php", "update_channel.php"):
        f = path / name
        mode = f.lstat().st_mode
        if not stat.S_ISREG(mode):
            raise ValueError("missing or unsafe application entry point")
    return path


def render_units(path):
    validate_path_string(path)
    key = ident(path)
    prefix = "virabot-app-update-" + key
    common = f"""[Unit]
Description=Virabot application update ({key})
After=network-online.target mariadb.service
Wants=network-online.target

[Service]
Type=oneshot
User=www-data
Group=www-data
WorkingDirectory=/
ExecStart=/usr/bin/python3 {SUPPORT}/auto_worker.py --app {path}
UMask=0077
NoNewPrivileges=yes
CapabilityBoundingSet=
AmbientCapabilities=
PrivateTmp=yes
PrivateDevices=yes
ProtectSystem=strict
ReadWritePaths={path}
ProtectKernelTunables=yes
ProtectKernelModules=yes
ProtectControlGroups=yes
RestrictSUIDSGID=yes
LockPersonality=yes
RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
TimeoutStartSec=20min
"""
    manual = common.replace("--app " + str(path), "--app " + str(path) + " --manual")
    timer = f"""[Unit]
Description=Check Virabot application update queue ({key})

[Timer]
OnBootSec=45s
OnUnitInactiveSec=60s
AccuracySec=10s
Unit={prefix}.service

[Install]
WantedBy=timers.target
"""
    queue_path = f"""[Unit]
Description=Start Virabot application update when a request arrives ({key})

[Path]
PathExistsGlob={path}/storage/update-queue/pending/*.json
Unit={prefix}.service
TriggerLimitIntervalSec=60s
TriggerLimitBurst=10

[Install]
WantedBy=multi-user.target
"""
    return {prefix+".service": common, prefix+".timer": timer, prefix+".path": queue_path, prefix+"-manual.service": manual}


def write_root(path, data, mode=0o644):
    assert_root_dir(path.parent)
    if path.exists() and not path.is_symlink():
        meta = path.lstat()
        if stat.S_ISREG(meta.st_mode) and meta.st_uid == 0 and not meta.st_mode & 0o022 and path.read_bytes() == data and stat.S_IMODE(meta.st_mode) == mode:
            return False
    fd, temp = tempfile.mkstemp(prefix=".vb-", dir=path.parent)
    try:
        with os.fdopen(fd, "wb") as f:
            f.write(data)
            os.fchmod(f.fileno(), mode)
            f.flush()
            os.fsync(f.fileno())
        os.replace(temp, path)
        return True
    finally:
        if os.path.exists(temp):
            os.unlink(temp)


def mkdir_root(path):
    if not path.exists():
        path.mkdir(mode=0o755, parents=True)
    assert_root_dir(path)


def unitcmd(*args, check=True):
    return subprocess.run(["/usr/bin/systemctl", *args], check=check)


def install_support(source):
    source = source.resolve(strict=True)
    assert_root_dir(source)
    mkdir_root(SUPPORT)
    mkdir_root(TARGETS)
    assert_root_dir(SYSTEMD)
    for rel, target in FILES.items():
        src = source / rel
        assert_root_dir(src.parent)
        meta = src.lstat()
        if not stat.S_ISREG(meta.st_mode) or meta.st_uid != 0 or meta.st_mode & 0o022:
            raise ValueError("untrusted updater source")
        write_root(SUPPORT / target, src.read_bytes())


def register(path):
    validate_app(path)
    units = render_units(path)
    changed = False
    for name, data in units.items():
        changed = write_root(SYSTEMD / name, data.encode()) or changed
    if changed:
        unitcmd("daemon-reload")
    for suffix in (".timer", ".path"):
        unit = next(n for n in units if n.endswith(suffix))
        if unitcmd("is-enabled", "--quiet", unit, check=False).returncode != 0:
            unitcmd("enable", "--now", unit)
        elif unitcmd("is-active", "--quiet", unit, check=False).returncode != 0:
            unitcmd("start", unit)
    # Only announce automatic mode after the root timer is actually enabled.
    write_root(TARGETS / (ident(path) + ".path"), (str(path) + "\n").encode())
    write_root(TARGETS / (ident(path) + ".progress"), (str(path) + "\n").encode())
    print("Automatic application updates enabled: " + str(path))


def paths_from_state():
    assert_root_dir(STATE)
    instances = STATE / "instances"
    files = []
    if instances.is_dir():
        assert_root_dir(instances)
        files.extend(sorted(instances.glob("*.env")))
    files.append(STATE / "install.env")
    paths = set()
    for p in files:
        if not p.exists():
            continue
        meta = p.lstat()
        if not stat.S_ISREG(meta.st_mode) or meta.st_uid != 0 or meta.st_mode & 0o022:
            raise ValueError("unsafe installation registry")
        # Never source the state file; only the path from the root-owned registry.
        matches = re.findall(r'^INSTALL_DIR="([^"\n]+)"$', p.read_text(), flags=re.M)
        if len(matches) != 1:
            raise ValueError("invalid installation registry")
        paths.add(Path(matches[0]))
    return sorted(paths)


def unregister(path):
    validate_path_string(path)
    units = render_units(path)
    for suffix in (".timer", ".path"):
        unit = next(n for n in units if n.endswith(suffix))
        unitcmd("disable", "--now", unit, check=False)
    for name in units:
        if name.endswith(".service"):
            unitcmd("stop", name, check=False)
        (SYSTEMD / name).unlink(missing_ok=True)
    (TARGETS / (ident(path) + ".path")).unlink(missing_ok=True)
    (TARGETS / (ident(path) + ".progress")).unlink(missing_ok=True)
    unitcmd("daemon-reload")


def main():
    if os.geteuid() != 0:
        raise SystemExit("Root permission is required only to configure the system timer.")
    p = argparse.ArgumentParser()
    p.add_argument("--source", type=Path, default=Path(__file__).resolve().parent.parent)
    action = p.add_mutually_exclusive_group(required=True)
    action.add_argument("--all", action="store_true")
    action.add_argument("--register", type=Path)
    action.add_argument("--unregister", type=Path)
    action.add_argument("--start", action="store_true")
    action.add_argument("--manual", type=Path)
    a = p.parse_args()
    if a.unregister:
        unregister(a.unregister)
        return
    install_support(a.source)
    if a.register:
        if a.register not in paths_from_state():
            raise ValueError("installation not registered")
        register(a.register)
    elif a.manual:
        if a.manual not in paths_from_state():
            raise ValueError("installation not registered")
        register(a.manual)
        unitcmd("start", "virabot-app-update-" + ident(a.manual) + "-manual.service")
    else:
        paths = paths_from_state()
        if not paths:
            raise ValueError("no registered installations")
        for path in paths:
            register(path)
            if a.start:
                unitcmd("start", "virabot-app-update-" + ident(path) + ".service")
        if not a.start:
            print("Use the bot's update menu for this and future application releases.")


if __name__ == "__main__":
    try:
        main()
    except (OSError, ValueError, subprocess.CalledProcessError) as e:
        raise SystemExit("Automatic updater setup failed: " + str(e))
