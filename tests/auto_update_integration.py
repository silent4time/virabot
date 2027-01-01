#!/usr/bin/env python3
"""Hosted CI only: real MariaDB migration + dump, generated systemd sandbox.

App and DB are disposable, fabricated values. No real bot token or HTTP
webhook request; the webhook boundary is deliberately stubbed. All app code
runs as www-data under the service's actual confinement.
"""
import argparse
import gzip
import importlib.util
import json
import os
from pathlib import Path
import pwd
import shutil
import subprocess
import tempfile
import time

SUPPORT = Path("/usr/local/libexec/virabot-auto-update")
spec = importlib.util.spec_from_file_location("installed_worker", SUPPORT / "auto_worker.py")
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)


def php(app, *args, **kwargs):
    result = subprocess.run(["/usr/bin/php", *args], cwd=app, stdin=subprocess.DEVNULL,
                            stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=240, **kwargs)
    if result.returncode:
        # No real or secret-bearing data in this fixture. Limit output regardless.
        raise AssertionError(result.stderr.decode(errors="replace")[-2000:])
    return result.stdout


def db_assertions(app, query, expected):
    fixture = r'''require "config.php";
        if (!($pdo instanceof PDO)) exit(1);
        $r=$pdo->query($argv[1])->fetchColumn();
        echo json_encode($r);'''
    actual = json.loads(php(app, "-r", fixture, query).decode())
    if str(actual) != str(expected):
        raise AssertionError("scratch DB assertion failed")


def enqueue(app, ver, job_id):
    now = int(time.time())
    job = dict(v=1, action="apply_release", id=job_id, version=ver,
               admin_id="1234", created=now, expires=now+86400)
    d = app / "storage/update-queue/pending"
    d.mkdir(parents=True, exist_ok=True)
    (d / (job_id + ".json")).write_text(json.dumps(job))


def check_sandbox(app, outside):
    assert os.geteuid() == pwd.getpwnam("www-data").pw_uid != 0
    fields = {}
    for line in Path("/proc/self/status").read_text().splitlines():
        if ":" in line:
            key, val = line.split(":",1)
            fields[key] = val.strip()
    assert fields["NoNewPrivs"] == "1"
    assert int(fields["CapEff"], 16) == 0
    assert outside.read_text() == "outside-unchanged\n"
    try:
        with outside.open("a") as fp:
            fp.write("blocked-write\n")
    except OSError:
        pass
    else:
        raise AssertionError("generated sandbox allowed writing outside the application")
    assert outside.read_text() == "outside-unchanged\n"
    probe = app / "ci-probe"
    probe.write_text("ok")
    probe.unlink()
    print("Verified actual www-data UID, no new privileges, zero capabilities and scoped write access.")


def prepare_schema(app, source):
    # Create a baseline scratch app using shipped files. Historical initialization
    # is intentionally non-strict. Suppress its final external webhook in this
    # fixture only; actual update below uses the unmodified strict table.php.
    with tempfile.TemporaryDirectory(prefix="virabot-ci-stage-") as directory:
        plan = worker.stage_plan(source, Path(directory))
        tree = worker.SafeTree(app)
        try:
            for rel, src in plan.items():
                if rel != "VERSION":
                    tree.write(rel, src.read_bytes())
            tree.write("VERSION", b"5.9.3\n")
        finally:
            tree.close()
    script = app / "table.php"
    actual = script.read_text()
    try:
        # The fixture is Bale-only with a deliberately invalid fake token.
        # Normal table initialization does not register a disabled Telegram
        # webhook. External IP is denied and curl_exec is disabled as well.
        script.write_text(actual + '\necho "CI_BASELINE_READY\\n";\n')
        env = dict(os.environ)
        env.pop("VIRABOT_AUTO_UPDATE", None)
        output = php(app, "-d", "disable_functions=curl_exec", str(script), env=env)
        if b"CI_BASELINE_READY" not in output:
            print("Baseline fixture stdout: " + output.decode(errors="replace")[-4000:], flush=True)
            for log in sorted(app.glob("error_log*")):
                if log.is_file() and not log.is_symlink():
                    print(str(log.name) + ": " + log.read_text(errors="replace")[-2000:], flush=True)
            raise AssertionError("baseline schema initialization did not reach completion")
    finally:
        script.write_text(actual)
    db_assertions(app, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='Payment_report'", 1)
    php(app, "-r", '''require "config.php"; $pdo->exec("INSERT INTO card_number (cardnumber,namecard,account_number,iban) VALUES ('6037991234566037','ci-fixture','00012345',NULL)");''')
    db_assertions(app, "SELECT account_number FROM card_number WHERE namecard='ci-fixture'", "00012345")
    print("Initialized scratch MariaDB with actual ViraBot baseline schema and fabricated data.")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("app", type=Path)
    parser.add_argument("source", type=Path)
    parser.add_argument("outside", type=Path)
    args = parser.parse_args()
    assert args.app == Path("/srv/virabot-ci-app")
    assert args.source == Path("/srv/virabot-ci-src")
    assert args.outside == Path("/srv/virabot-ci-outside")
    check_sandbox(args.app, args.outside)
    target = (args.source / 'VERSION').read_text().strip()
    series, patch = target.rsplit('.', 1)
    future = f'{series}.{int(patch) + 1}'
    prepare_schema(args.app, args.source)
    config_before = (args.app / "config.php").read_bytes()
    test_calls = []

    def run_with_stub(app, script, args=(), marker=None, timeout=180):
        if script.name == "ensure_webhook_secret.php":
            assert marker == b"VIRABOT_WEBHOOK_OK"
            test_calls.append("webhook-stub")
            return b"VIRABOT_WEBHOOK_OK"
        assert script.name == "table.php"
        result = worker.run_php(app, script, args=args, marker=marker, timeout=timeout)
        test_calls.append("real-migration")
        return result

    def package_get(work, installed, expected):
        assert installed == "5.9.3" and expected == target
        return args.source

    job_id = "e" * 32
    enqueue(args.app, target, job_id)
    phases = []
    def monitor(tree, job, status):
        assert json.loads((args.app / "storage/update-status.json").read_text()) == status
        phases.append(status["detail"])
    result = worker.process(args.app, package_get=package_get, php_run=run_with_stub, notify=monitor)
    assert phases == ["download", "staging", "backup", "install", "migration", "webhook", "applied"], phases
    status = json.loads((args.app / "storage/update-status.json").read_text())
    if result != 0:
        for log in sorted(args.app.glob("error_log*")):
            if log.is_file() and not log.is_symlink():
                print(str(log.name) + ": " + log.read_text(errors="replace")[-2000:], flush=True)
        raise AssertionError("real MariaDB migration/dump failed: " + str(status))
    assert status["state"] == "applied" and test_calls == ["real-migration", "webhook-stub"]
    assert (args.app / "VERSION").read_text().strip() == target
    db_assertions(args.app, "SELECT enabled FROM card_number WHERE namecard='ci-fixture'", 1)
    php(args.app, "-r", """require 'config.php';
        $pdo->exec("INSERT INTO vb_sessions(sid,owner,client,seen) VALUES (". $pdo->quote(hash("sha256",session_id())) .",712345,1,".time().")");
        $pdo->exec("INSERT INTO admin(id_admin,username,password,rule) VALUES ('712345','fixture-admin','disabled','administrator')");""")
    php(args.app, "-r", """
        require 'config.php';
        $pdo->prepare("UPDATE admin SET password=? WHERE username='fixture-admin'")->execute([password_hash('fixture-pass-6',PASSWORD_DEFAULT)]);
    """)
    login = php(args.app, "-r", """
        ini_set('session.save_path',sys_get_temp_dir());
        session_start();
        $_SESSION=['csrf'=>'fixture'];
        $_SERVER['REQUEST_METHOD']='POST';
        $_SERVER['HTTP_HOST']='example.invalid';
        $_SERVER['SCRIPT_NAME']='/panel/login.php';
        $_POST=['_csrf'=>'fixture','username'=>'fixture-admin','password'=>'fixture-pass-6'];
        register_shutdown_function(function(){
            if(($_SESSION['v6_owner']??'')==='712345' && v6_session_ok($GLOBALS['pdo'],712345))echo 'LOGIN_OK';
            if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
        });
        chdir('panel');
        require 'login.php';
    """)
    assert b'LOGIN_OK' in login, 'new panel login did not register a session'
    for kind in ("marzban","pasarguard","eylan","Manualsale","nvpanel","nexguard"):
        php(args.app, "-d", "disable_functions=curl_exec", "-r", """
            function mv_secure_session() {}
            $_SESSION=['v6_owner'=>'712345','admin_user'=>'fixture-admin','csrf'=>'fixture-csrf'];
            $_SERVER['REQUEST_METHOD']='POST';
            $_SERVER['SCRIPT_NAME']='/panel/network.php';
            $_SERVER['HTTP_HOST']='example.invalid';
            $GLOBALS['nvpanel_transport']=fn()=>['status'=>200,'body'=>'{"ok":true}','error'=>''];
            $_POST=['_csrf'=>'fixture-csrf','action'=>'save','kind'=>$argv[1],
                   'name'=>'fixture-'.$argv[1],'url'=>'https://example.invalid','capacity'=>'12',
                   'inbound'=>'wireguard','login'=>'fixture','password'=>($argv[1]==='nexguard'?'nx_key_fixture':'fixture-token')];
            chdir('panel');
            require 'network.php';
        """, kind)
    db_assertions(args.app, "SELECT COUNT(*) FROM marzban_panel WHERE name_panel LIKE 'fixture-%' AND status='disable'", 6)
    db_assertions(args.app, "SELECT COUNT(*) FROM marzban_panel WHERE name_panel='fixture-nexguard' AND type='marzban' AND version_panel='1' AND username_panel='@nexguard:api'", 1)
    db_assertions(args.app, "SELECT COUNT(*) FROM marzban_panel WHERE name_panel='fixture-nvpanel' AND type='nvpanel' AND password_panel='fixture-token'", 1)
    db_assertions(args.app, "SELECT inboundid FROM marzban_panel WHERE name_panel='fixture-eylan'", "wireguard")
    for field,value in (("priceextravolume","3500"),("maintime","3")):
        php(args.app,"-r","""
            function mv_secure_session() {}
            $_SESSION=['v6_owner'=>'712345','admin_user'=>'fixture-admin','csrf'=>'fixture-csrf'];
            $_SERVER['REQUEST_METHOD']='POST';
            $_SERVER['SCRIPT_NAME']='/panel/network.php';
            $_SERVER['HTTP_HOST']='example.invalid';
            require 'config.php';
            $id=$pdo->query("SELECT id FROM marzban_panel WHERE name_panel='fixture-marzban'")->fetchColumn();
            $_POST=['_csrf'=>'fixture-csrf','id'=>(string)$id,'action'=>'rates','group'=>'n',$argv[1]=>$argv[2]];
            chdir('panel');
            require 'network.php';
        """,field,value)
        db_assertions(args.app,f"SELECT JSON_UNQUOTE(JSON_EXTRACT({field},'$.n')) FROM marzban_panel WHERE name_panel='fixture-marzban'",value)
    db_assertions(args.app,"SELECT JSON_UNQUOTE(JSON_EXTRACT(priceextravolume,'$.f')) FROM marzban_panel WHERE name_panel='fixture-marzban'","4000")
    def catalog_post(page, data):
        php(args.app,"-r","""
            function mv_secure_session() {}
            $_SESSION=['v6_owner'=>'712345','admin_user'=>'fixture-admin','csrf'=>'fixture-csrf'];
            $_SERVER['REQUEST_METHOD']='POST';
            $_SERVER['SCRIPT_NAME']='/panel/'.$argv[1].'.php';
            $_SERVER['HTTP_HOST']='example.invalid';
            require 'config.php';
            $_POST=['_csrf'=>'fixture-csrf']+json_decode($argv[2],true);
            if($argv[1]==='network')$_POST['id']=(string)$pdo->query("SELECT id FROM marzban_panel WHERE name_panel LIKE 'fixture-pasar%'")->fetchColumn();
            if($argv[1]==='categories')$_POST['id']=(string)$pdo->query("SELECT id FROM category WHERE remark='fixture-test'")->fetchColumn();
            chdir('panel');
            require $argv[1].'.php';
        """,page,json.dumps(data))
    php(args.app,"-r","require 'config.php'; $pdo->exec(\"INSERT INTO product (name_product,Location,one_buy_status,hide_panel) VALUES ('rename-test','fixture-pasarguard',0,'{}')\");")
    php(args.app,"-r",'''
        function mv_secure_session() {}
        $_SESSION=['v6_owner'=>'712345','admin_user'=>'fixture-admin','csrf'=>'fixture-csrf'];
        $_SERVER['REQUEST_METHOD']='POST';
        $_SERVER['SCRIPT_NAME']='/panel/network.php';
        $_SERVER['HTTP_HOST']='example.invalid';
        require 'config.php';
        $id=$pdo->query("SELECT id FROM marzban_panel WHERE name_panel='fixture-eylan'")->fetchColumn();
        $_POST=['_csrf'=>'fixture-csrf','id'=>(string)$id,'action'=>'connection','url'=>'https://eylan.invalid','password'=>'new-test-key','inbound'=>'l2tp'];
        chdir('panel');
        require 'network.php';
    ''')
    db_assertions(args.app,"SELECT COUNT(*) FROM marzban_panel WHERE name_panel='fixture-eylan' AND inboundid='l2tp' AND password_panel='new-test-key' AND url_panel='https://eylan.invalid'",1)
    for suffix, fields, expected in [('one',{'unlimited':'on'},'unlimited'),('two',{'capacity':''},'unlimited'),('three',{'capacity':'0'},'0')]:
        name='fixture-pasar-'+suffix
        catalog_post('network',dict(action='save',name=name,**fields))
        db_assertions(args.app,f"SELECT limit_panel FROM marzban_panel WHERE name_panel='{name}'",expected)
        db_assertions(args.app,"SELECT Location FROM product WHERE name_product='rename-test'",name)
    catalog_post('categories',dict(cmd='create',remark='fixture-test',position='5',enabled='on'))
    db_assertions(args.app,"SELECT vb_position FROM category WHERE remark='fixture-test'",5)
    catalog_post('categories',dict(cmd='save',remark='fixture-test',position='2'))
    db_assertions(args.app,"SELECT vb_enabled FROM category WHERE remark='fixture-test'",0)
    catalog_post('categories',dict(cmd='delete'))
    db_assertions(args.app,"SELECT COUNT(*) FROM category WHERE remark='fixture-test'",0)
    php(args.app,"-r","""
        require 'config.php';
        $pdo->exec("INSERT INTO product (name_product,price_product,one_buy_status,hide_panel) VALUES ('bulk-A','9',0,'{}'),('bulk-B','12',0,'{}'),('bulk-C','50',0,'{}')");
    """)
    def bulk_post(operation, **fields):
        php(args.app,"-r","""
            function mv_secure_session() {}
            $_SESSION=['v6_owner'=>'712345','admin_user'=>'fixture-admin','csrf'=>'fixture-csrf'];
            $_SERVER['REQUEST_METHOD']='POST';
            $_SERVER['SCRIPT_NAME']='/panel/product.php';
            $_SERVER['HTTP_HOST']='example.invalid';
            require 'config.php';
            $ids=$pdo->query("SELECT id FROM product WHERE name_product IN ('bulk-A','bulk-C')")->fetchAll(PDO::FETCH_COLUMN);
            $_POST=json_decode($argv[2],true)+['_csrf'=>'fixture-csrf','action'=>'bulk','ids'=>array_map('strval',$ids),'confirmed'=>'2','operation'=>$argv[1]];
            chdir('panel');
            require 'product.php';
        """,operation,json.dumps(fields))
    bulk_post('enabled',enabled='0')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%' AND vb_enabled=1",1)
    bulk_post('enabled',enabled='1')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%' AND vb_enabled=1",3)
    bulk_post('renew_pct',renew_pct='-۲۰')
    db_assertions(args.app,"SELECT renew_price FROM product WHERE name_product='bulk-C'",40)
    db_assertions(args.app,"SELECT price_product FROM product WHERE name_product='bulk-C'",50)
    bulk_post('renew',renew='۳۰۰۰۰')
    bulk_post('price',price='۳۵۰۰۰')
    bulk_post('price_pct',price_pct='10')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%' AND price_product='38500' AND renew_price=30000",2)
    bulk_post('renew_pct',renew_pct='-10')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%' AND renew_price=27000",2)
    bulk_post('renew',renew='0')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%' AND renew_price=0",2)
    bulk_post('inherit')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%' AND renew_price IS NULL",3)
    bulk_post('price',price='۳۵۰۰۰')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%' AND price_product='35000'",2)
    bulk_post('delete',confirmed='1')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%'",3)
    bulk_post('delete')
    db_assertions(args.app,"SELECT COUNT(*) FROM product WHERE name_product LIKE 'bulk-%'",1)
    db_assertions(args.app,"SELECT price_product FROM product WHERE name_product='bulk-B'",'12')
    assert (args.app/"panel/sw.js").is_file()
    assert json.loads((args.app/"panel/manifest.webmanifest").read_text())["display"]=="standalone"
    icon = php(args.app, "panel/favicon.php")
    assert icon.startswith(b"\x89PNG") and icon[16:20] == icon[20:24]
    for page in ("users","invoice","payment","index","categories","discounts","product", "deposit", "gateways", "cards", "receipts", "reports", "team", "network", "messages", "health","service","about","events","search","security"):
        html = php(args.app, "-d", "disable_functions=curl_exec", "-r", """
            function mv_secure_session() {}
            $_SESSION=['v6_owner'=>'712345','admin_user'=>'fixture-admin','flash_success'=>'fixture'];
            $_SERVER['REQUEST_METHOD']='GET';
            $_SERVER['SCRIPT_NAME']='/panel/'.$argv[1].'.php';
            if ($argv[1]==='users') {
                register_shutdown_function(function(){
                    if(safe_date(strtotime('2026-12-31 12:00:00 Asia/Tehran'))!=='1405/10/10')exit(1);
                });
            }
            $_GET=['sort'=>'1','dir'=>'desc'];
            if ($argv[1]==='search') $_GET['q']='fixture';
            $_SERVER['HTTP_HOST']='example.invalid';
            chdir('panel');
            require $argv[1].'.php';
        """, page)
        if page=='product':
            assert b'id="select-products"' in html and b'js/tables.js' in html
        assert b"</html>" in html, f"incomplete HTML for {page}"
        assert b'favicon.php' in html and b'href="deposit.php"' not in html.split(b'</aside>')[0]
        if page == "network":
            assert b'class="edit-open"' in html and b'class="net-facts"' in html and b'class="net-name"' in html
            assert b'fixture-eylan' in html and html.count(b'data-mode=') >= 17
            assert b'nx_key_fixture' not in html and b'fixture-token' not in html and html.index(b'id="create"') < html.index(b'fixture-eylan')
            assert b'href="#create"' not in html
        if page == 'security':
            assert b'value="others"' in html
        if page == 'search':
            assert b'name="q"' in html
        if page == 'index':
            assert b'class="vbars"' in html
        if page == "about":
            assert b'href="about.php"' in html and b'id="installProgress"' in html and b'value="check"' in html
        if page == "health":
            assert b'name="cmd" value="bale"' in html
        if page == "deposit":
            assert b'name="deposit_auto"' in html and b'name="deposit_unique_amount"' not in html
    import time
    about = """
        function mv_secure_session() {}
        $_SESSION=['v6_owner'=>'712345','admin_user'=>'fixture-admin'];
        $_SERVER['SCRIPT_NAME']='/panel/about.php';
        $_SERVER['HTTP_HOST']='example.invalid';
        $_SERVER['REQUEST_METHOD']='GET';
        chdir('panel');
    """
    def request_about(code):
        return php(args.app, "-d", "disable_functions=curl_exec", "-r",
                   about + code + "require 'about.php';")
    snapshot = json.loads(request_about("$_GET['status']=1;"))
    assert snapshot["done"] == snapshot["max"] == 6 and not snapshot["active"]
    check = "$_SERVER['REQUEST_METHOD']='POST'; $_POST['cmd']='check';"
    denied = request_about(check + "register_shutdown_function(function(){echo http_response_code();});")
    assert denied.rstrip().endswith(b"403")
    cache = args.app / "storage/update_release_cache.json"
    previous = cache.read_bytes() if cache.exists() else None
    try:
        for version in (target, "99.99.99"):
            cache.write_text(json.dumps(dict(ok=True, version=version, cached_at=int(time.time()))))
            page_html = request_about(check + "$_SESSION['csrf']=$_POST['_csrf']='fixture';")
            assert (b'value="install"' in page_html) == (version != target)
            assert version.encode() in page_html
    finally:
        if previous is None:
            cache.unlink(missing_ok=True)
        else:
            cache.write_bytes(previous)
    print("Verified sixteen panel routes, network registrations and favicon against MariaDB.")
    assert (args.app / "config.php").read_bytes() == config_before
    db_assertions(args.app, "SELECT account_number FROM card_number WHERE namecard='ci-fixture'", "00012345")
    dump = args.app / "storage/update-backups" / job_id / "database.sql.gz"
    with gzip.open(dump, "rb") as f:
        content = f.read()
    assert b"card_number" in content and b"00012345" in content and b"ci-fixture" in content
    print("Real MariaDB schema migration and mandatory mysqldump succeeded; fabricated row preserved and present in backup.")

    # A second strict migration with webhook failure tests code rollback after
    # actual MariaDB work, while preserving DB (never automatically restored).
    with tempfile.TemporaryDirectory(prefix="virabot-ci-next-") as directory:
        pkg = Path(directory) / "release"
        shutil.copytree(args.source, pkg)
        (pkg / "VERSION").write_text(future + "\n")
        (pkg / "patch/VERSION").write_text(future + "\n")
        index_before = (args.app / "index.php").read_bytes()
        with (pkg / "patch/index.php").open("a") as f:
            f.write("\n// CI future fixture\n")
        def fail_webhook(app, script, args=(), marker=None, timeout=180):
            if script.name == "ensure_webhook_secret.php":
                raise worker.UpdateError("webhook")
            return worker.run_php(app, script, args=args, marker=marker, timeout=timeout)
        enqueue(args.app, future, "f"*32)
        result = worker.process(args.app, package_get=lambda *_:pkg, php_run=fail_webhook)
        status = json.loads((args.app / "storage/update-status.json").read_text())
        assert result == 1 and status["state"] == "failed" and status["rolled_back"] is True, status
        assert (args.app / "VERSION").read_text().strip() == target
        assert (args.app / "index.php").read_bytes() == index_before
        assert (args.app / "config.php").read_bytes() == config_before
        db_assertions(args.app, "SELECT account_number FROM card_number WHERE namecard='ci-fixture'", "00012345")
    print("Real DB second migration and backup + simulated webhook failure: code-only rollback verified.")


if __name__ == "__main__":
    main()
