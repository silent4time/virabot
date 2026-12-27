#!/usr/bin/env bash
# Only disposable GitHub-hosted Actions workers; no server credentials or real bot.
set -euo pipefail
[[ "${GITHUB_ACTIONS:-}" == true && "${RUNNER_ENVIRONMENT:-}" == github-hosted ]] || { echo "Refusing outside disposable GitHub-hosted CI"; exit 1; }
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
SRC=/srv/virabot-ci-src
APP=/srv/virabot-ci-app
OUTSIDE=/srv/virabot-ci-outside
SUPPORT=/usr/local/libexec/virabot-auto-update
LINK=/srv/virabot-ci-link
ROOT_SENTINEL=/srv/virabot-ci-root-executed
BOOTSTRAP=/root/virabot-ci-bootstrap
for dir in "$SRC" "$APP" "$OUTSIDE" "$SUPPORT" "$LINK" "$ROOT_SENTINEL" "$BOOTSTRAP" /etc/virabot /etc/virabot-auto-update /opt/virabot-src /usr/local/bin/virabot; do
  [[ ! -e "$dir" && ! -L "$dir" ]] || { echo "Unexpected existing installation; refusing CI fixture"; exit 1; }
done
# Hosted Actions sometimes gives its tool-cache parent /opt group-write
# permission. The production installer must refuse an unsafe root source path;
# tighten only the disposable runner's root-owned /opt, never relax validation.
stat -c '%A %u:%g %n' / /opt
[[ -d /opt && ! -L /opt ]] || { echo "Hosted runner has a nonstandard /opt symlink"; exit 1; }
sudo chown root:root /opt
sudo chmod go-w /opt
sudo systemctl start mariadb
# Names are fixed and reserved to this disposable runner; refuse existing schema.
[[ -z "$(sudo mariadb -N -e "SHOW DATABASES LIKE 'vb_auto_ci'")" ]] || exit 1
pass="$(openssl rand -hex 12)"
sudo mariadb -e "CREATE DATABASE vb_auto_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; CREATE USER 'vb_auto_ci_user'@'localhost' IDENTIFIED BY '$pass'; GRANT ALL PRIVILEGES ON vb_auto_ci.* TO 'vb_auto_ci_user'@'localhost';"
key="$(printf %s "$APP"|sha256sum|cut -c1-24)"
unit="virabot-app-update-$key"
ci_unit=virabot-ci-integration.service
cleanup() {
  sudo systemctl stop "$ci_unit" "$unit.service" || true
  sudo systemctl disable --now "$unit.timer" "$unit.path" || true
  sudo rm -f "/etc/systemd/system/$ci_unit" "/etc/systemd/system/$unit.service" "/etc/systemd/system/$unit.timer" "/etc/systemd/system/$unit.path" "/etc/systemd/system/$unit-manual.service"
  sudo systemctl daemon-reload || true
  sudo mariadb -e "DROP DATABASE IF EXISTS vb_auto_ci; DROP USER IF EXISTS 'vb_auto_ci_user'@'localhost';" || true
  sudo rm -rf "$SRC" "$APP" "$OUTSIDE" "$SUPPORT" "$LINK" "$ROOT_SENTINEL" "$BOOTSTRAP" /etc/virabot /etc/virabot-auto-update /opt/virabot-src /usr/local/bin/virabot
}
trap cleanup EXIT
sudo mkdir -p "$SRC" "$APP" /etc/virabot/instances
sudo cp -r "$ROOT"/. "$SRC/"
sudo rm -rf "$SRC/.git"
sudo chown -R root:root "$SRC"
sudo chmod -R go-w "$SRC"
sudo cp -r "$SRC/base/." "$APP/"
sudo cp "$SRC/patch/update_channel.php" "$APP/update_channel.php"
printf '5.9.3\n' | sudo tee "$APP/VERSION" >/dev/null
# Bale-only fixture (fake disabled token; external calls never permitted).
sudo python3 - "$SRC" "$APP" "$pass" <<'PY'
import pathlib,sys
src,app,pw=pathlib.Path(sys.argv[1]),pathlib.Path(sys.argv[2]),sys.argv[3]
s=(src/'patch/config.template.php').read_text()
v=dict(DB_HOST='localhost', DB_NAME='vb_auto_ci', DB_USER='vb_auto_ci_user', DB_PASS=pw,
       TELEGRAM_TOKEN='disabled', ADMIN_ID='1234', DOMAIN='ci-fixture.invalid',
       TELEGRAM_USERNAME='disabled', ENABLE_TELEGRAM='false', ENABLE_BALE='true',
       BALE_TOKEN='disabled', BALE_ADMIN_ID='4321', BALE_REPORT_GROUP_ID='', BALE_PROVIDER_TOKEN='',
       WEBHOOK_SECRET='ci-fixture-secret-000000000000', LICENSE_KEY='', LICENSE_API_URL='')
for k,x in v.items(): s=s.replace('{{'+k+'}}',x)
s=s.replace('$LICENSE_ENABLED = true;', '$LICENSE_ENABLED = false;')
s=s.replace('<?php', "<?php\nif (function_exists('posix_geteuid') && posix_geteuid() === 0) { file_put_contents('/srv/virabot-ci-root-executed', 'BAD'); exit(99); }",1)
assert '{{' not in s
p=app/'config.php';p.write_text(s);p.chmod(0o600)
PY
sudo chown -R www-data:www-data "$APP"
printf 'outside-unchanged\n' | sudo tee "$OUTSIDE" >/dev/null
sudo chown www-data:www-data "$OUTSIDE"
printf 'INSTALL_DIR="%s"\n' "$APP" | sudo tee /etc/virabot/instances/ci.env >/dev/null
sudo chmod 600 /etc/virabot/instances/ci.env
# Test the real one-time upgrade path from the verified package. No network
# download, no OS upgrade, no application install, no root execution of config.
bash "$ROOT/tools/pack-update-zip.sh" "$RUNNER_TEMP/virabot-ci-dist"
sudo mkdir -m700 "$BOOTSTRAP"
sudo install -m600 "$RUNNER_TEMP/virabot-ci-dist/virabot-update.zip" "$BOOTSTRAP/virabot-update.zip"
sudo install -m600 "$RUNNER_TEMP/virabot-ci-dist/virabot-update.zip.sha256" "$BOOTSTRAP/virabot-update.zip.sha256"
sudo env VIRABOT_UPDATED=1 bash "$SRC/install.sh" "$BOOTSTRAP/virabot-update.zip" update-bootstrap
[[ "$(cat "$APP/VERSION")" == 5.9.3 && ! -e "$ROOT_SENTINEL" ]]
# Distinct root installer path check: a forged registered path pointing to a
# symlink cannot generate a privileged target unit.
sudo ln -s "$APP" "$LINK"
printf 'INSTALL_DIR="%s"\n' "$LINK" | sudo tee /etc/virabot/instances/link.env >/dev/null
sudo chmod 600 /etc/virabot/instances/link.env
if sudo python3 "$SRC/tools/auto_update_install.py" --source "$SRC" --register "$LINK"; then
  echo "Root setup incorrectly accepted a symlinked installation"
  exit 1
fi
sudo rm /etc/virabot/instances/link.env "$LINK"
# Actual root installer and generated systemd service/timer. The idle queue
# causes no GitHub request and no app webhook.
sudo systemd-analyze verify "/etc/systemd/system/$unit.service" "/etc/systemd/system/$unit.timer" "/etc/systemd/system/$unit.path" "/etc/systemd/system/$unit-manual.service"
sudo systemctl is-enabled --quiet "$unit.timer"
sudo systemctl start "$unit.service"
sudo systemctl show -p User -p Group -p NoNewPrivileges -p CapabilityBoundingSet -p ProtectSystem -p ReadWritePaths "$unit.service"
[[ "$(sudo systemctl show --value -p User "$unit.service")" == www-data ]]
sudo systemctl is-enabled --quiet "$unit.path"
# Exercise real event activation independently of the timer, no network:
# a malformed job must be consumed, safely rejected and visibly failed.
sudo systemctl disable --now "$unit.timer"
sudo -u www-data bash -c 'printf "{}" > "$1/storage/update-queue/pending/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.json"' _ "$APP"
for n in $(seq 1 30); do
  sudo test -f "$APP/storage/update-queue/done/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.json" && break
  sleep 0.5
done
sudo test -f "$APP/storage/update-queue/done/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.json"
sudo grep -q '"state": "failed"' "$APP/storage/update-status.json"
sudo systemctl disable --now "$unit.path"
# Duplicate exact sandbox properties but run a CI-only root-owned harness,
# blocking external IP completely; MariaDB uses a Unix socket.
sudo install -m644 "$SRC/tests/auto_update_integration.py" "$SUPPORT/integration.py"
sudo sed -e "s|^ExecStart=.*|ExecStart=/usr/bin/python3 $SUPPORT/integration.py $APP $SRC $OUTSIDE|"   -e '/^RestrictAddressFamilies=/a IPAddressDeny=any' "/etc/systemd/system/$unit.service" | sudo tee "/etc/systemd/system/$ci_unit" >/dev/null
sudo systemd-analyze verify "/etc/systemd/system/$ci_unit"
sudo systemctl daemon-reload
if ! sudo systemctl start "$ci_unit"; then
  sudo journalctl -u "$ci_unit" --no-pager -n 60
  exit 1
fi
sudo journalctl -u "$ci_unit" --no-pager -n 60
