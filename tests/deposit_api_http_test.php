<?php
/**
 * Real HTTP test of patch/deposit_api.php under `php -S` (ViraPay 2.2.4 routes /hook and /inquiry + legacy ?action=).
 * The bot bootstrap files (config.php, function.php …) are stubbed in a temp dir; the DB is a temp SQLite file.
 * No network beyond 127.0.0.1; tokens are generated here and never printed.
 */
declare(strict_types=1);

$fail = 0;
$pass = 0;
function check(bool $ok, string $name): void
{
    global $fail, $pass;
    if ($ok) {
        $pass++;
        echo "ok  $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name\n";
}

$root = dirname(__DIR__);
if (!function_exists('proc_open')) {
    echo "skip: proc_open unavailable\n0 passed, 0 failed\n";
    exit(0);
}
$dir = sys_get_temp_dir() . '/vbdephttp_' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
register_shutdown_function(function () use ($dir) {
    foreach (scandir($dir) ?: [] as $f) {
        if (is_file("$dir/$f")) {
            @unlink("$dir/$f");
        }
    }
    foreach (['vendor'] as $d) {
        @unlink("$dir/$d/autoload.php");
        @rmdir("$dir/$d");
    }
    @rmdir($dir);
});
foreach (['deposit_api.php', 'deposit.php', 'vp1.php', 'vp_match.php', 'vision.php', 'lang-fa.php', 'VERSION'] as $f) {
    copy("$root/patch/$f", "$dir/$f");
}
$dbFile = "$dir/db.sqlite";
file_put_contents("$dir/config.php", "<?php\n\$pdo = new PDO('sqlite:$dbFile');\n\$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);\n\$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);\n\$pdo->exec('PRAGMA busy_timeout=5000');\n");
file_put_contents("$dir/botapi.php", "<?php\nfunction sendmessage(\$a,\$b=null,\$c=null,\$d=null,\$e=null){return ['ok'=>true,'result'=>['message_id'=>1]];}\nfunction telegram(\$a,\$b=[],\$c=null,\$d=null){return ['ok'=>true];}\nfunction Editmessagetext(){return ['ok'=>true];}\nfunction deletemessage(){}\nfunction step(){}\nfunction update(){}\n");
file_put_contents("$dir/panels.php", "<?php\nclass ManagePanel {}\n");
file_put_contents("$dir/function.php", "<?php\nfunction select(\$t,\$f='*',\$a=null,\$b=null,\$c=null){return ['Channel_Report'=>'-1'];}\nfunction languagechange(){return require __DIR__.'/lang-fa.php';}\nfunction virabot_payment_lock(\$o,\$t=10){return true;}\nfunction DirectPayment(\$o,\$i='images.jpg'){return null;}\n");
file_put_contents("$dir/keyboard.php", "<?php\n");
mkdir("$dir/vendor");
file_put_contents("$dir/vendor/autoload.php", "<?php\n");
file_put_contents("$dir/jdf.php", "<?php\n");

// ---- DB fixture (same tables the bot has + the deposit migration)
require_once "$root/patch/deposit.php";
$pdo = new PDO("sqlite:$dbFile");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE Payment_report (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user TEXT, id_order TEXT, time TEXT, at_updated TEXT, price TEXT, dec_not_confirmed TEXT, Payment_Method TEXT, payment_Status TEXT, bottype TEXT, message_id INT, remind_sent TEXT, id_invoice TEXT)');
$pdo->exec('CREATE TABLE PaySetting (NamePay TEXT PRIMARY KEY, ValuePay TEXT NOT NULL)');
$pdo->exec("INSERT INTO PaySetting VALUES ('chashbackcart','0'),('autoconfirmcart','offauto')");
$pdo->exec('CREATE TABLE user (id TEXT PRIMARY KEY, username TEXT, Balance TEXT, step TEXT, Processing_value TEXT, Processing_value_one TEXT, Processing_value_tow TEXT, Processing_value_four TEXT)');
$pdo->exec('CREATE TABLE admin (id_admin TEXT, rule TEXT)');
$pdo->exec('CREATE TABLE card_number (cardnumber TEXT, namecard TEXT)');
$pdo->exec("INSERT INTO card_number VALUES ('6037991234566037','A')");
$pdo->exec('CREATE TABLE topicid (idreport TEXT, report TEXT)');
$pdo->exec('CREATE TABLE service_other (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, value TEXT, id_user TEXT, type TEXT, status TEXT)');
vb_dep_migrate($pdo);
$S = vb_dep_settings($pdo, true);
$tok = (string) $S['deposit_api_token'];
$store = (string) $S['deposit_store_id'];
vb_dep_set($pdo, 'deposit_api_enabled', 'on');
vb_dep_set($pdo, 'deposit_shadow', 'on');
vb_dep_set($pdo, 'deposit_auto', 'off');
vb_dep_set($pdo, 'deposit_match_mode', 'single');
$now = time();
$pdo->prepare('INSERT INTO Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,id_invoice,created_ts,shown_last4) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute(['90', 'abc0123456', '1405/09/14 10:00:00', '200000', 'cart to cart', 'Unpaid', '0|0', $now - 60, '6037']);

// ---- start the server
$sock = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
$port = (int) substr(strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$errLog = "$dir/php-error.log";
$proc = proc_open([PHP_BINARY, '-d', 'error_log=' . $errLog, '-S', "127.0.0.1:$port", '-t', $dir], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($proc) {
    @proc_terminate($proc);
});
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
    if ($c) {
        fclose($c);
        $up = true;
    } else {
        usleep(100000);
    }
}
check($up, 'php -S started');

function http(int $port, string $path, ?string $body, array $o = []): array
{
    global $tok;
    $ts = (string) ($o['ts'] ?? time());
    $id = $o['id'] ?? bin2hex(random_bytes(16));
    $t = $o['token'] ?? $tok;
    $h = ['Content-Type: application/json; charset=utf-8'];
    if (empty($o['noauth'])) {
        $h[] = 'Authorization: Bearer ' . $t;
        $h[] = 'X-ViraPay-Timestamp: ' . $ts;
        $h[] = 'X-ViraPay-Id: ' . $id;
        $h[] = 'X-ViraPay-Signature: ' . ($o['sig'] ?? 'sha256=' . hash_hmac('sha256', $ts . '.' . $id . '.' . (string) $body, $tok));
    }
    $ctx = stream_context_create(['http' => ['method' => $o['method'] ?? 'POST', 'header' => implode("\r\n", $h), 'content' => $body ?? '', 'ignore_errors' => true, 'timeout' => 10]]);
    $raw = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $code = 0;
    foreach (($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $code = (int) $m[1];
        }
    }
    return [$code, (string) $raw, json_decode((string) $raw, true), $id];
}
$counts = function () use ($pdo) {
    return [(int) $pdo->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM deposit_shadow')->fetchColumn(), (int) $pdo->query('SELECT COUNT(*) FROM deposit_api_events')->fetchColumn()];
};
$J = fn(array $a) => json_encode($a, JSON_UNESCAPED_UNICODE);

// ---- security on the new routes
[$c] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping']), ['noauth' => true]);
check($c === 401, '/hook without auth ⇒ 401');
[$c] = http($port, '/deposit_api.php/inquiry', $J(['event' => 'inquiry']), ['noauth' => true]);
check($c === 401, '/inquiry without auth ⇒ 401');
[$c] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping']), ['token' => 'vbdep_' . str_repeat('0', 32)]);
check($c === 401, '/hook with a wrong bearer ⇒ 401');
[$c] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping']), ['sig' => 'sha256=' . str_repeat('0', 64)]);
check($c === 401, '/hook with a bad signature ⇒ 401');
[$c] = http($port, '/deposit_api.php/inquiry', $J(['event' => 'inquiry']), ['ts' => time() - 400]);
check($c === 401, '/inquiry with a timestamp 400 s old ⇒ 401');
[$c] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping', 'pad' => str_repeat('x', 17000)]));
check($c === 413, '/hook body over 16 KiB ⇒ 413');
[$c] = http($port, '/deposit_api.php/hook', null, ['method' => 'GET', 'noauth' => true]);
check($c === 405, '/hook GET ⇒ 405');
[$c] = http($port, '/deposit_api.php/nope', $J(['event' => 'ping']));
check($c === 404, 'unknown path ⇒ 404');
[$c] = http($port, '/deposit_api.php', $J(['event' => 'ping']));
check($c === 404, 'no path and no action ⇒ 404');

// ---- ping
[$c, $raw, $j] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping', 'store' => 'تست']));
check($c === 200 && $raw === '{"ok":true,"features":["inquiry"]}', '/hook ping with a display name ⇒ 200 with features:[inquiry]');
[$c, $raw, $j] = http($port, '/deposit_api.php/hook', $J(['event' => 'bogus']));
check($c === 400, '/hook unknown event ⇒ 400');
[$c, $raw, $j] = http($port, '/deposit_api.php?action=ping', $J(['store' => $store]));
check($c === 200 && ($j['ok'] ?? false) === true && count($j) > 1, 'legacy ?action=ping still works');
[$c] = http($port, '/deposit_api.php?action=ping', $J(['store' => 'تست']));
check($c === 403, 'legacy ?action=ping with a foreign store ⇒ 403');

// ---- inquiry: read-only
$before = $counts();
$Q = ['event' => 'inquiry', 'source' => 'sms', 'store' => '', 'rial' => 2000000, 'toman' => 200000, 'sms_id' => '31', 'sender' => 'Bank', 'card_last4' => '', 'occurred_at' => $now - 30, 'sms_card_last4' => '6037'];
[$c, $raw, $j, $iid] = http($port, '/deposit_api.php/inquiry', $J($Q));
check($c === 200 && $raw === '{"ok":true,"match":"yes"}', '/inquiry matching an open invoice ⇒ 200 match yes');
[$c, $raw] = http($port, '/deposit_api.php/inquiry', $J(array_merge($Q, ['rial' => 9900000])));
check($c === 200 && $raw === '{"ok":true,"match":"no"}', '/inquiry without a matching invoice ⇒ match no');
[$c, $raw] = http($port, '/deposit_api.php/inquiry', $J($Q), ['id' => $iid]);
check($c === 200 && $raw === '{"ok":true,"match":"yes"}', '/inquiry repeated with the same id is answered again');
check($counts() === $before, '/inquiry wrote nothing to deposit_events / deposit_shadow / deposit_api_events');
check($pdo->query("SELECT payment_Status FROM Payment_report WHERE id_order = 'abc0123456'")->fetchColumn() === 'Unpaid', '/inquiry left the invoice untouched');

// ---- payment (shadow on, auto off ⇒ stored) and replay
$P = ['event' => 'payment', 'source' => 'sms', 'store' => 'فروشگاه', 'rial' => 2000000, 'toman' => 200000, 'sms_id' => '32', 'sender' => 'Bank', 'card_last4' => '6037', 'occurred_at' => $now - 20, 'sms_card_last4' => '6037'];
$b0 = $counts();
[$c, $raw, $j, $pid] = http($port, '/deposit_api.php/hook', $J($P));
check($c === 200 && ($j['result'] ?? '') === 'stored' && $counts() === [$b0[0] + 1, $b0[1] + 1, $b0[2] + 1], '/hook payment ⇒ 200 stored, deposit + shadow row + event id recorded');
[$c, $raw] = http($port, '/deposit_api.php/hook', $J($P), ['id' => $pid]);
check($c === 200 && $raw === '{"ok":true,"result":"duplicate"}' && $counts() === [$b0[0] + 1, $b0[1] + 1, $b0[2] + 1], 'same X-ViraPay-Id again ⇒ 200 duplicate, nothing changes');
[$c, $raw, $j] = http($port, '/deposit_api.php/hook', $J($P));
check($c === 200 && ($j['result'] ?? '') === 'duplicate' && $counts()[0] === $b0[0] + 1, 'same SMS with a new id ⇒ duplicate (dedup key)');
// disabled ⇒ 403 after auth, 401 without auth even when disabled
vb_dep_set($pdo, 'deposit_api_enabled', 'off');
[$c, $raw] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping']));
check($c === 403 && strpos($raw, 'disabled') !== false, 'deposit_api_enabled=off ⇒ 403 disabled on /hook');
[$c] = http($port, '/deposit_api.php/inquiry', $J($Q));
check($c === 403, 'deposit_api_enabled=off ⇒ 403 on /inquiry');
[$c] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping']), ['noauth' => true]);
check($c === 401, 'disabled API still answers 401 to unauthenticated calls');
vb_dep_set($pdo, 'deposit_api_enabled', 'on');
// DB failure ⇒ 503
$pdo->exec('ALTER TABLE deposit_events RENAME TO deposit_events_x');
[$c] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping']));
check($c === 503, 'DB problem ⇒ 503 (never 2xx)');
$pdo->exec('ALTER TABLE deposit_events_x RENAME TO deposit_events');

// ---- ping amount_mode (v5.9.2)
$uqGet = function () use ($pdo) { $q = $pdo->prepare("SELECT ValuePay FROM PaySetting WHERE NamePay = 'deposit_unique_amount'"); $q->execute(); $v = $q->fetchColumn(); return $v === false ? 'off' : $v; };
check($uqGet() === 'off', 'unique amount is off by default');
[$c, $raw] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping', 'store' => 'تست', 'amount_mode' => 'unique']));
check($c === 200 && $raw === '{"ok":true,"features":["inquiry"]}' && $uqGet() === 'on', 'signed ping amount_mode=unique ⇒ on');
[$c, $raw] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping', 'store' => 'تست']));
check($c === 200 && $uqGet() === 'on', 'signed ping without amount_mode ⇒ unchanged');
[$c, $raw] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping', 'store' => 'تست', 'amount_mode' => 'fixed']));
check($c === 200 && $uqGet() === 'off', 'signed ping amount_mode=fixed ⇒ off');
[$c] = http($port, '/deposit_api.php/hook', $J(['event' => 'ping', 'amount_mode' => 'unique']), ['noauth' => true]);
check($c === 401 && $uqGet() === 'off', 'unauthenticated ping cannot change amount mode');

$log = (string) @file_get_contents($errLog);
check($log === '' || (strpos($log, $tok) === false && strpos($log, (string) $S['deposit_sms_secret']) === false && strpos($log, 'sha256=') === false && strpos($log, 'Bearer') === false), 'server error log contains no token, secret or signature');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
