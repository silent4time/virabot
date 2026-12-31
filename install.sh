#!/usr/bin/env bash
# Virabot (ویرابات) — one-line / local installer
# ------------------------------------------------------------
#   curl -fsSL https://raw.githubusercontent.com/silent4time/virabot/main/install.sh | sudo bash
#
# Local zip:
#   sudo bash install.sh /root/virabot-update.zip
#
# Any manage.sh command can follow (install, update, migrate, status, ...):
#   sudo bash install.sh /root/virabot-update.zip migrate --dry-run
#
# An old "mirza_vali Pro" install (/home/mirza_vali_pro) is found automatically;
# menu option 10 (or the "migrate" command) moves it to /home/virabot.
# ------------------------------------------------------------
set -euo pipefail

ZIP_NAME="virabot-update.zip"
SRC_DIR="/opt/virabot-src"
WORK=""

LOCAL_ZIP=""
if [[ "${1:-}" == *.zip ]]; then
  LOCAL_ZIP="$1"
  shift
fi

if [[ ${EUID:-$(id -u)} -ne 0 ]]; then
  echo "Please run as root (sudo)."
  exit 1
fi

preview=false
if [[ "${1:-}" == migrate && ( "${2:-}" == --dry-run || "${2:-}" == -n ) ]]; then
  preview=true
  for dep in python3 unzip; do
    command -v "$dep" >/dev/null || { echo "[x] Preview requires $dep. Nothing installed."; exit 1; }
  done
else
  export DEBIAN_FRONTEND=noninteractive
  if [[ "${VIRABOT_UPDATED:-0}" != "1" && "${1:-}" != "update-bootstrap" && "${1:-}" != "update-worker" && "${1:-}" != "update" ]]; then
    echo "[*] Updating the server (apt update && apt upgrade)"
    apt-get update -y
    apt-get upgrade -y
    export VIRABOT_UPDATED=1
  fi
  command -v curl >/dev/null 2>&1 || { apt-get update -y >/dev/null 2>&1; apt-get install -y curl >/dev/null 2>&1; }
  command -v unzip >/dev/null 2>&1 || { apt-get update -y >/dev/null 2>&1; apt-get install -y unzip >/dev/null 2>&1; }
fi

WORK="$(mktemp -d /tmp/virabot-install.XXXXXXXX)"
chmod 700 "$WORK"
trap 'rm -rf "$WORK"' EXIT
ZIP_FILE="$WORK/${ZIP_NAME}"

# Never silently choose a ZIP from a web/app-writable directory. The administrator
# may explicitly supply an offline ZIP from a protected root-owned location.
pick_local_zip() {
  [[ -n "$LOCAL_ZIP" ]] || return 1
  python3 - "$LOCAL_ZIP" << 'PYLOCAL'
import os, pathlib, stat, sys
p=pathlib.Path(sys.argv[1]).absolute()
if p.resolve(strict=True) != p: sys.exit(1)
for f in (p, pathlib.Path(str(p)+".sha256")):
    if not f.is_file() or f.is_symlink(): sys.exit(1)
    st=f.stat()
    if st.st_uid != 0 or st.st_mode & 0o022: sys.exit(1)
for d in p.parents:
    st=d.lstat()
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != 0 or (st.st_mode & 0o022 and not (d == pathlib.Path("/tmp") and st.st_mode & stat.S_ISVTX)): sys.exit(1)
print(p)
PYLOCAL
}

echo "[*] Virabot installer"
echo "    Install path (default): /home/virabot"
echo ""

verify_checksum() {
  local zip="$1" sumf="" line hex
  if [[ -f "${zip}.sha256" ]]; then
    sumf="${zip}.sha256"
  elif [[ -f "$(dirname "$zip")/virabot-update.zip.sha256" ]]; then
    sumf="$(dirname "$zip")/virabot-update.zip.sha256"
  else
    echo "[x] Checksum file is missing. Refusing to install without virabot-update.zip.sha256."
    echo "    That file is an unsigned SHA-256, not a publisher signature."
    return 1
  fi
  line="$(tr -d '\r' < "$sumf" | head -1)"
  hex="$(printf '%s' "$line" | awk '{print $1}')"
  [[ "$hex" =~ ^[a-fA-F0-9]{64}$ ]] || { echo "[x] Checksum file is not a single SHA-256."; return 1; }
  if command -v sha256sum >/dev/null 2>&1; then
    # Verify the staged file, even if the working directory contains a namesake.
    [[ "$(sha256sum "$zip" | awk '{print $1}')" == "${hex,,}" ]]
    return
  fi
  echo "[x] sha256sum is not available."
  return 1
}

if [[ -n "$LOCAL_ZIP" && "${SKIP_LOCAL:-0}" != "1" ]]; then
  if ! LOCAL_FOUND="$(pick_local_zip)"; then
    echo "[x] Explicit local package/checksum must be root-owned, protected and not symlinks; refusing."
    exit 1
  fi
  echo "[*] Using explicitly selected protected local package: $LOCAL_FOUND"
  if ! verify_checksum "$LOCAL_FOUND"; then
    exit 1
  fi
  cp -f "$LOCAL_FOUND" "$ZIP_FILE"
  cp -f "${LOCAL_FOUND}.sha256" "${ZIP_FILE}.sha256"
  verify_checksum "$ZIP_FILE" || exit 1
else
  echo "[*] Downloading the public stable release (no GitHub token)..."
  if [[ -n "${GITHUB_TOKEN:-${GH_TOKEN:-}}" ]]; then
    echo "[!] A GitHub token was present and was ignored."
  fi
  if ! command -v python3 >/dev/null 2>&1; then
    echo "[x] python3 is required to download the public release, or place the zip and checksum locally."
    rm -rf "$WORK"
    exit 1
  fi
  if ! python3 - "$ZIP_FILE" << 'PY'
import hashlib, json, re, sys, urllib.request
from urllib.parse import urlparse
dest = sys.argv[1]
api = "https://api.github.com/repos/silent4time/virabot/releases?per_page=100"
pins = {"api.github.com", "release-assets.githubusercontent.com", "objects.githubusercontent.com", "github-releases.githubusercontent.com"}

class Pin(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        parts = urlparse(newurl)
        host = parts.hostname
        if parts.scheme != "https" or parts.username or parts.password or parts.port not in (None,443) or host not in pins:
            raise RuntimeError("redirect rejected")
        return urllib.request.Request(newurl, headers={"User-Agent": "VirabotInstall", "Accept": "application/octet-stream"})

opener = urllib.request.build_opener(Pin)
def get(url, accept):
    req = urllib.request.Request(url, headers={"User-Agent": "VirabotInstall", "Accept": accept})
    with opener.open(req, timeout=60) as r:
        return r.read()

def ver(tag):
    tag = tag[1:] if tag.startswith("v") else tag
    if not re.fullmatch(r"(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)",tag):
        return None
    return tuple(int(x) for x in tag.split("."))
required = {"virabot-update.zip", "virabot-update.zip.sha256"}
best = None
page = 1
while True:
    rels = json.loads(get(f"{api}&page={page}", "application/vnd.github+json"))
    for rel in rels:
        if rel.get("draft") or rel.get("prerelease"):
            continue
        v = ver(rel.get("tag_name") or "")
        if not v or (best and v <= best[0]):
            continue
        assets = {a["name"]: a for a in rel.get("assets") or []
                  if a.get("name") in required and a.get("state") == "uploaded"
                  and a.get("id") and (a.get("size") or 0) > 0}
        if not required.issubset(assets):
            print("[!] Skipping incomplete release", rel["tag_name"], file=sys.stderr)
            continue
        best = (v, assets)
    if len(rels) < 100:
        break
    page += 1
if not best:
    print("[x] No stable release with both ZIP and checksum.", file=sys.stderr)
    sys.exit(2)
print("[*] Selected stable release", ".".join(map(str, best[0])))
def asset(aid):
    return get(f"https://api.github.com/repos/silent4time/virabot/releases/assets/{aid}", "application/octet-stream")
raw = asset(best[1]["virabot-update.zip.sha256"]["id"]).decode().replace("\r\n", "\n").strip().split("\n")
if len([ln for ln in raw if ln.strip()]) != 1:
    sys.exit(3)
m = re.fullmatch(r"([A-Fa-f0-9]{64})(?:[ \t]+\*?virabot-update\.zip)?", raw[0].strip())
if not m: sys.exit(3)
hexpart = m.group(1)
blob = asset(best[1]["virabot-update.zip"]["id"])
if hashlib.sha256(blob).hexdigest() != hexpart.lower():
    sys.exit(4)
with open(dest, "wb") as output:
    output.write(blob)
PY
  then
    echo "[x] Public release download failed or the checksum did not match."
    rm -rf "$WORK"
    exit 1
  fi
fi

if [[ ! -s "$ZIP_FILE" ]] || ! unzip -t "$ZIP_FILE" >/dev/null 2>&1; then
  echo "[x] Package is missing or not a valid zip."
  rm -rf "$WORK"
  exit 1
fi

echo "[*] Checking archive entries..."
python3 - "$ZIP_FILE" << 'PY'
import sys, zipfile
z = zipfile.ZipFile(sys.argv[1])
seen=set()
total=0
for i in z.infolist():
    name = i.filename.replace("\\", "/")
    if name.startswith("/") or name.startswith("../") or "/../" in name or name == ".." or "\x00" in name:
        sys.exit(2)
    mode = (i.external_attr >> 16) & 0o170000
    if mode not in (0,0o100000,0o040000):
        sys.exit(3)
    if name in seen:
        sys.exit(3)
    seen.add(name)
    total += i.file_size
    if len(seen)>16000 or total>536870912:
        sys.exit(3)
PY
echo "[*] Extracting..."
mkdir -p "$WORK/out"
unzip -qo "$ZIP_FILE" -d "$WORK/out"
rm -rf "$WORK/out/update-server"

FOUND=""
if [[ -f "$WORK/out/manage.sh" && -d "$WORK/out/patch" ]]; then
  FOUND="$WORK/out"
else
  FOUND="$(find "$WORK/out" -type f -name manage.sh 2>/dev/null | head -1 || true)"
  [[ -n "$FOUND" ]] && FOUND="$(dirname "$FOUND")"
fi

if [[ -z "$FOUND" || ! -f "$FOUND/manage.sh" || ! -f "$FOUND/patch/botapi.php" ]]; then
  echo "[x] This zip is not a Virabot package (manage.sh / patch/ missing)."
  rm -rf "$WORK"
  exit 1
fi
if ! grep -q 'PROJECT_NAME="virabot"' "$FOUND/manage.sh"; then
  echo "[x] This package is not Virabot."
  rm -rf "$WORK"
  exit 1
fi

if [[ "$preview" == true ]]; then
  if ! grep -qx '# VIRABOT_READ_ONLY_MIGRATION' "$FOUND/manage.sh"; then
    echo "[x] This package predates read-only migration previews. Use a newer package."
    exit 1
  fi
  bash "$FOUND/manage.sh" migrate --dry-run
  exit 0
fi

rm -rf "$FOUND/update-server"
rm -f "$FOUND/config.php" "$FOUND/.env"
echo "[*] Installing source to $SRC_DIR ..."
# Root-owned management source is separated from the www-data application.
# Stage a verified release under root-owned /opt; do not follow a symlink or
# replace a source directory owned by the web/app user.
python3 - "$SRC_DIR" << 'PYROOT'
import pathlib,stat,sys
p=pathlib.Path(sys.argv[1])
for d in p.parents:
    st=d.lstat()
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != 0 or st.st_mode & 0o022:
        sys.exit(f"[x] Management source parent is not root-owned and protected: {d}")
if p.exists() or p.is_symlink():
    st=p.lstat()
    if not stat.S_ISDIR(st.st_mode) or st.st_uid != 0 or st.st_mode & 0o022:
        sys.exit(f"[x] Existing management source is not a protected root-owned directory: {p}")
PYROOT
STAGED="$(mktemp -d /opt/.virabot-src-new.XXXXXXXX)"
cp -a "$FOUND"/. "$STAGED/"
chmod 755 "$STAGED"
chmod +x "$STAGED/manage.sh" "$STAGED/install.sh" 2>/dev/null || true
OLD=""
if [[ -d "$SRC_DIR" ]]; then
  OLD="$(mktemp -d /opt/.virabot-src-old.XXXXXXXX)"
  rmdir "$OLD"
  mv "$SRC_DIR" "$OLD"
fi
if ! mv "$STAGED" "$SRC_DIR"; then
  [[ -z "$OLD" ]] || mv "$OLD" "$SRC_DIR"
  exit 1
fi
[[ -z "$OLD" ]] || rm -rf "$OLD"
ln -sf "$SRC_DIR/manage.sh" /usr/local/bin/virabot
rm -rf "$WORK"

echo "[*] Source OK — command: sudo virabot"
cd "$SRC_DIR"
if [[ $# -eq 0 && -e /dev/tty ]]; then
  exec bash ./manage.sh < /dev/tty
else
  exec bash ./manage.sh "$@"
fi
