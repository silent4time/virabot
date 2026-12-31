"""Offline regression checks for the release selector and migration preview."""
import hashlib
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

root = Path(__file__).resolve().parents[1]
install = (root / "install.sh").read_text(encoding="utf8")
manage = (root / "manage.sh").read_text(encoding="utf8")
bash = os.environ.get("BASH_EXE", "bash")


def release(version, **flags):
    assets = [dict(name="virabot-update.zip" + ext, id=i, size=8, state="uploaded")
              for i, ext in enumerate(["", ".sha256"], 1)]
    return dict(tag_name=version, assets=assets, **flags)


class Installer(unittest.TestCase):
    def download(self, pages, blob=b"archive"):
        start = install.index("def ver(tag):")
        code = install[start:install.index("\nPY\n", start)]
        digest = hashlib.sha256(b"archive").hexdigest().encode()

        def get(url, accept):
            if "&page=" in url:
                return json.dumps(pages[int(url.split("=")[-1]) - 1])
            return digest if url.endswith("/2") else blob

        with tempfile.TemporaryDirectory() as d:
            env = dict(get=get, api="test", dest=str(Path(d) / "out"))
            exec("import hashlib, json, re, sys\n" + code, env)
            self.assertEqual(Path(env["dest"]).read_bytes(), blob)
            return env["best"][0]

    def test_fallback(self):
        missing = release("v6.0.0")
        missing["assets"].pop()
        partial = release("5.11.0")
        partial["assets"][0]["state"] = "starter"
        pages = [[missing, partial, release("7.0.0", draft=True),
                  release("8.0.0", prerelease=True)] + [{}] * 96,
                 [release("v5.9.9"), release("5.10.0")]]
        self.assertEqual(self.download(pages), (5, 10, 0))

    def test_stop(self):
        for pages, blob, expected in [([[{}]], b"", 2),
                                      ([[release("6.0.0"), release("5.0.0")]], b"bad", 4)]:
            with self.assertRaises(SystemExit) as error:
                self.download(pages, blob)
            self.assertEqual(error.exception.code, expected)

    def test_preview(self):
        for script in [install, manage]:
            subprocess.run([bash, "-n"], input=script.encode(), check=True)
        setup = install[install.index("preview=false"):install.index('WORK="$(mktemp')]
        stubs = """
set -eu
apt-get() { echo "$*"; }
python3() { :; }
unzip() { :; }
curl() { :; }
unset VIRABOT_UPDATED
"""
        for arg in ["--dry-run", "-n", "install"]:
            args = ["install"] if arg == "install" else ["migrate", arg]
            out = subprocess.check_output([bash, "-s", "--", *args], input=(stubs+setup).encode())
            if arg == "install":
                self.assertIn(b"upgrade -y", out)
            else:
                self.assertEqual(out, b"")
        hooks = """
need_root() { :; }
legacy_instances() { :; }
_bootstrap_source() { exit 81; }
install_command() { exit 82; }
probe_install() { exit 83; }
main migrate --dry-run
legacy_instances() { echo ./legacy.env; }
site_files() { echo example.conf; }
is_enabled() { return 1; }
main migrate -n
"""
        with tempfile.TemporaryDirectory() as d:
            Path(d, "legacy.env").write_text("INSTALL_DIR=./old\n", encoding="utf8")
            Path(d, "old").mkdir()
            script = manage.rsplit('main "$@"', 1)[0] + hooks
            out = subprocess.check_output([bash, "-s"], input=script.encode(), cwd=d)
            self.assertIn(b"skipping Apache probe", out)


if __name__ == "__main__":
    unittest.main()
