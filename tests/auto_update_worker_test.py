#!/usr/bin/env python3
import importlib.util
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parent.parent
def module(name, path):
    spec = importlib.util.spec_from_file_location(name, path)
    obj = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(obj)
    return obj

worker = module("worker", ROOT / "tools/auto_worker.py")
installer = module("installer", ROOT / "tools/auto_update_install.py")
worker.PHP = os.environ.get("TEST_PHP", "/usr/bin/php")

class Tests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = Path(self.tmp.name).resolve()
        self.app = self.root / "virabot"
        self.app.mkdir()
        (self.app / "storage/update-queue/pending").mkdir(parents=True)
        (self.app / "VERSION").write_text("5.9.3\n")
        (self.app / "config.php").write_text("<?php /* private fixture */")
        (self.app / "index.php").write_text("<?php /* old */")
        self.package = self.root / "package"
        (self.package / "patch").mkdir(parents=True)
        (self.package / "VERSION").write_text("5.9.4\n")
        (self.package / "patch/VERSION").write_text("5.9.4\n")
        for name in ("index.php", "function.php", "admin.php", "keyboard.php", "botapi.php", "update_channel.php", "update_protocol.php", "new.php"):
            (self.package / "patch" / name).write_text("<?php /* new */")
        (self.package / "patch/table.php").write_text('<?php echo "VIRABOT_MIGRATION_OK\\n";')
        (self.package / "patch/ensure_webhook_secret.php").write_text('<?php echo "VIRABOT_WEBHOOK_OK\\n";')
        (self.package / "patch/config.php").write_text("<?php /* should never copy */")
        self.pkg_calls = []
        self.db_calls = []

    def tearDown(self):
        self.tmp.cleanup()

    def package_get(self, work, installed, expected):
        self.pkg_calls.append((installed, expected))
        return self.package

    def backup_db(self, app, work, tree, backup):
        self.db_calls.append(app)
        tree.write(backup + "/database.sql.gz", b"synthetic backup", 0o600)

    def job(self, **changes):
        now = int(time.time())
        job = dict(v=1, action="apply_release", id="a"*32, version="5.9.4", admin_id="9",
                   created=now, expires=now+86400)
        job.update(changes)
        path = self.app / "storage/update-queue/pending" / (job["id"] + ".json")
        path.write_text(json.dumps(job))
        return job

    def run_worker(self, manual=False, backup_db=None, package_get=None):
        return worker.process(self.app, package_get or self.package_get,
                              backup_db or self.backup_db, worker.run_php, manual=manual)

    def status(self):
        return json.loads((self.app / "storage/update-status.json").read_text())

    def test_end_to_end_queued_upgrade(self):
        self.job()
        self.assertEqual(self.run_worker(), 0)
        self.assertEqual(self.status()["state"], "applied")
        self.assertEqual((self.app / "VERSION").read_text(), "5.9.4\n")
        self.assertEqual((self.app / "config.php").read_text(), "<?php /* private fixture */")
        self.assertEqual((self.app / "index.php").read_text(), "<?php /* new */")
        self.assertTrue((self.app / "storage/update-backups" / ("a"*32) / "database.sql.gz").exists())
        self.assertTrue((self.app / "storage/update-backups" / ("a"*32) / "manifest.json").exists())
        self.assertFalse((self.app / "storage/update-backups" / ("a"*32) / "rollback.json").exists())
        self.assertEqual(self.pkg_calls, [("5.9.3", "5.9.4")])
        self.assertEqual(self.run_worker(), 0)
        self.assertEqual(len(self.pkg_calls), 1)

    def test_milestone_progress_errors_do_not_abort(self):
        self.job()
        phases=[]
        def notify(tree, job, status):
            self.assertEqual(self.status(),status)
            phases.append(status["detail"])
            raise RuntimeError("offline API fixture")
        self.assertEqual(worker.process(self.app,self.package_get,self.backup_db,worker.run_php,notify=notify),0)
        self.assertEqual(phases,["download","staging","backup","install","migration","webhook","applied"])

    def test_subscription_bound_to_job(self):
        job=self.job()
        path=self.app/"storage/update-queue"/("progress-"+job["id"]+".json")
        ctx=dict(job_id=job["id"],version=job["version"],admin_id=job["admin_id"],platform="telegram",message_id="12")
        path.write_text(json.dumps(ctx))
        tree=worker.SafeTree(self.app)
        try:
            status=dict(state="running",version=job["version"],detail="download")
            with patch.object(worker.subprocess,"run") as run:
                worker.notify_progress(tree,job,status)
                self.assertEqual(run.call_count,1)
                data=json.loads(run.call_args.kwargs["input"])
                self.assertEqual(data["context"],ctx)
                ctx["admin_id"]="777"
                path.write_text(json.dumps(ctx))
                worker.notify_progress(tree,job,status)
                self.assertEqual(run.call_count,1)
        finally:
            tree.close()

    def test_migration_failure_rolls_back(self):
        self.job()
        (self.package / "patch/table.php").write_text('<?php exit(0);')  # even exit 0 without sentinel fails
        self.assertEqual(self.run_worker(), 1)
        self.assertEqual(self.status()["detail"], "migration")
        self.assertTrue(self.status()["rolled_back"])
        self.assertEqual((self.app / "VERSION").read_text(), "5.9.3\n")
        self.assertEqual((self.app / "index.php").read_text(), "<?php /* old */")
        self.assertFalse((self.app / "new.php").exists())

    def test_webhook_failure_rolls_back(self):
        self.job()
        (self.package / "patch/ensure_webhook_secret.php").write_text('<?php exit(1);')
        self.assertEqual(self.run_worker(), 1)
        self.assertEqual(self.status()["detail"], "webhook")
        self.assertTrue(self.status()["rolled_back"])
        self.assertEqual((self.app / "VERSION").read_text(), "5.9.3\n")

    def test_backup_failure_never_applies(self):
        self.job()
        def fail(*args):
            raise worker.UpdateError("backup")
        self.assertEqual(self.run_worker(backup_db=fail), 1)
        self.assertEqual((self.app / "index.php").read_text(), "<?php /* old */")
        self.assertEqual(self.status()["detail"], "backup")

    def test_malformed_or_downgrade_job_never_fetches(self):
        for bad in ({"command":"rm -rf /"}, {"url":"https://bad.example"}, {"version":"5.9.2"},
                    {"version":"5.9.3"}, {"expires":int(time.time())-1}, {"version":"5.9.4-rc1"},
                    {"created":int(time.time())+3600}, {"action":"shell"}):
            with self.subTest(bad=bad):
                self.job(**bad)
                self.assertEqual(self.run_worker(), 1)
                self.assertEqual(self.pkg_calls, [])
                self.assertEqual((self.app / "VERSION").read_text(), "5.9.3\n")

    def test_exact_package_version_and_cache_rejection(self):
        self.job()
        (self.package / "VERSION").write_text("5.9.5\n")
        (self.app / "storage/update_release_cache.json").write_text('{"version":"5.9.4"}')
        self.assertEqual(self.run_worker(),1)
        self.assertEqual(self.status()["detail"],"version")
        self.assertEqual((self.app / "VERSION").read_text(),"5.9.3\n")
        self.assertFalse((self.app / "storage/update_release_cache.json").exists())

    def test_storage_http_protection_required(self):
        self.job()
        (self.app / "storage/.htaccess").write_text("Require all granted")
        self.assertEqual(self.run_worker(),1)
        self.assertEqual(self.status()["state"],"failed")
        self.assertEqual(self.pkg_calls,[])
        self.assertFalse((self.app / "storage/update-backups").exists())

    def test_root_entry_refusal(self):
        with patch.object(worker.os,"geteuid",return_value=0), patch.object(worker,"process") as method, patch("sys.argv",["worker","--app",str(self.app)]):
            self.assertEqual(worker.main(),1)
            method.assert_not_called()

    def test_same_lock_as_bot_prevents_repeat(self):
        self.job()
        tree = worker.SafeTree(self.app)
        lock = tree.lock("storage/update.lock")
        try:
            self.assertEqual(self.run_worker(), 0)
            self.assertEqual(self.pkg_calls, [])
        finally:
            os.close(lock)
            tree.close()
        self.assertEqual(self.run_worker(), 0)

    def test_symlink_job_and_app_destination_do_not_follow(self):
        outside = self.root / "outside"
        outside.write_text("must remain")
        slot = self.app / "storage/update-queue/pending" / ("b"*32 + ".json")
        slot.symlink_to(outside)
        self.assertEqual(self.run_worker(), 1)
        self.assertEqual(outside.read_text(), "must remain")
        self.assertEqual(self.pkg_calls, [])
        self.job()
        (self.app / "index.php").unlink()
        (self.app / "index.php").symlink_to(outside)
        self.assertEqual(self.run_worker(), 1)
        self.assertEqual(outside.read_text(), "must remain")
        self.assertEqual((self.app / "VERSION").read_text(), "5.9.3\n")

    def test_interrupted_journal_restores_before_next_job(self):
        job = self.job()
        tree = worker.SafeTree(self.app)
        name = job["id"]
        try:
            tree.move("storage/update-queue/pending/"+name+".json","storage/update-queue/running/"+name+".json")
            tree.write("storage/update-backups/"+name+"/files/index.php", b"<?php /* old */", 0o600)
            tree.write("storage/update-backups/"+name+"/rollback.json", json.dumps({"index.php":0o644}).encode(),0o600)
            tree.write("index.php", b"<?php /* partial */")
            self.assertEqual(self.run_worker(), 1)
            self.assertTrue(self.status()["rolled_back"])
            self.assertEqual((self.app / "index.php").read_text(),"<?php /* old */")
            self.assertEqual(self.pkg_calls, [])
        finally:
            tree.close()

    def test_explicit_manual_cli_same_unprivileged_path(self):
        self.assertEqual(self.run_worker(manual=True), 0)
        self.assertEqual(self.status()["state"], "applied")
        self.assertEqual(self.pkg_calls, [("5.9.3",None)])
        self.assertEqual((self.app / "VERSION").read_text(),"5.9.4\n")

    def test_installed_package_plan_covers_all_existing_patch_files(self):
        plan=worker.apply_plan(ROOT)
        ms=(ROOT/"manage.sh").read_text()
        listed=re.search(r"^PATCH_FILES=\(([^)]*)\)",ms,re.M).group(1).split()
        self.assertTrue(all(f in plan for f in listed))
        self.assertTrue(all("cronbot/"+p.name in plan for p in (ROOT/"patch/cronbot").glob("*.php")))
        self.assertNotIn("config.php",plan)
        self.assertFalse(any(k.startswith("storage/") or k.startswith("tools/") for k in plan))
        self.assertIn("panel/deposit.php",plan)

    def test_actual_ship_hooks_only_stage_no_config(self):
        with tempfile.TemporaryDirectory() as t:
            plan=worker.stage_plan(ROOT,Path(t))
            self.assertIn("panels.php",plan)
            self.assertFalse((Path(t)/"application/config.php").exists())
            self.assertEqual(plan["VERSION"].read_text().strip(),(ROOT/"VERSION").read_text().strip())

    def test_generated_units_sandbox_and_lifecycle(self):
        app=Path("/home/virabot")
        units=installer.render_units(app)
        service=next(v for k,v in units.items() if k.endswith(".service"))
        timer=next(v for k,v in units.items() if k.endswith(".timer"))
        self.assertIn("User=www-data\nGroup=www-data\n",service)
        self.assertIn("NoNewPrivileges=yes",service)
        self.assertIn("CapabilityBoundingSet=\n",service)
        self.assertIn("ProtectSystem=strict",service)
        self.assertIn("ReadWritePaths=/home/virabot",service)
        self.assertIn("PrivateTmp=yes",service)
        self.assertIn("/usr/local/libexec/virabot-auto-update/auto_worker.py",service)
        self.assertIn("OnBootSec=45s",timer)
        self.assertIn("OnUnitInactiveSec=60s",timer)
        pathunit=next(v for k,v in units.items() if k.endswith(".path"))
        self.assertIn("PathExistsGlob=/home/virabot/storage/update-queue/pending/*.json",pathunit)
        self.assertIn("TriggerLimitBurst=10",pathunit)
        for bad in ("/etc","/home/foo/../../etc","/home/virabot\nUser=root","/home/foo bar"):
            with self.assertRaises(ValueError):
                installer.render_units(Path(bad))
        # Installer calls real systemctl only when carried out by root. Simulate
        # freshly enabled and already enabled service without touching host.
        with patch.object(installer,"validate_app"),patch.object(installer,"write_root",return_value=True) as writer,patch.object(installer,"unitcmd") as cmd:
            cmd.return_value.returncode=1
            installer.register(app)
            self.assertTrue(any(call.args[:2]==("enable","--now") for call in cmd.call_args_list))
            self.assertTrue(any(str(call.args[0]).endswith(".path") for call in writer.call_args_list))
        with patch.object(installer,"validate_app"),patch.object(installer,"write_root",return_value=False),patch.object(installer,"unitcmd") as cmd:
            cmd.return_value.returncode=0
            installer.register(app)
            self.assertFalse(any(call.args[0] in ("daemon-reload","enable","start") for call in cmd.call_args_list))
        ms=(ROOT/"manage.sh").read_text()
        self.assertIn('auto_update_setup --register "$INSTALL_DIR"',ms)
        self.assertIn('auto_update_setup --manual "$INSTALL_DIR"',ms)
        self.assertIn("update-bootstrap) do_update_bootstrap",ms)
        self.assertIn("auto_update_setup --start",ms)
        self.assertNotIn('php "$dir/update_channel.php" fetch-job',ms)


if __name__=="__main__":
    unittest.main(verbosity=2)
