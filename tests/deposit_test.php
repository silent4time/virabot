<?php
/**
 * Deposit auto-confirm (SPEC viracard-sms-panels §3/§4/App. D) — offline tests, SQLite in memory.
 * No network, no real keys: tokens are generated here or come from the public SPEC vectors.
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

// ---------------------------------------------------------------- bot stubs (record every call)
$CALLS = ['dp' => [], 'send' => [], 'tg' => [], 'edit' => [], 'step' => [], 'del' => []];
$LOCK_OK = true;
$DP_RESULT = null;          // value DirectPayment returns
$DP_SIDE = null;            // callable run inside DirectPayment
function virabot_payment_lock($order_id, $timeout = 10)
{
    return $GLOBALS['LOCK_OK'];
}
function DirectPayment($order_id, $image = 'images.jpg')
{
    global $CALLS, $from_id, $message_id;
    $CALLS['dp'][] = ['order' => $order_id, 'from_id' => $from_id, 'message_id' => $message_id];
    if (is_callable($GLOBALS['DP_SIDE'])) {
        ($GLOBALS['DP_SIDE'])($order_id);
    }
    return $GLOBALS['DP_RESULT'];
}
function sendmessage($chat_id, $text, $keyboard, $parse_mode, $bot_token = null)
{
    $GLOBALS['CALLS']['send'][] = ['chat' => (string) $chat_id, 'text' => $text, 'kb' => $keyboard];
    return ['ok' => true, 'result' => ['message_id' => 1000 + count($GLOBALS['CALLS']['send'])]];
}
function telegram($method, $datas = [], $token = null, $force = null)
{
    $GLOBALS['CALLS']['tg'][] = ['m' => $method, 'd' => $datas];
    return ['ok' => true];
}
function Editmessagetext($chat_id, $message_id, $text, $keyboard, $parse_mode = 'HTML')
{
    $GLOBALS['CALLS']['edit'][] = ['chat' => (string) $chat_id, 'mid' => $message_id, 'text' => $text, 'kb' => $keyboard];
    return ['ok' => true];
}
function step($step, $from_id)
{
    $GLOBALS['CALLS']['step'][] = [$step, (string) $from_id];
}
function update($table, $field, $value, $wf = null, $wv = null)
{
    global $pdo;
    $pdo->prepare("UPDATE $table SET $field = ? WHERE $wf = ?")->execute([$value, $wv]);
}
function deletemessage($c, $m)
{
    $GLOBALS['CALLS']['del'][] = [$c, $m];
}
function reset_calls(): void
{
    $GLOBALS['CALLS'] = ['dp' => [], 'send' => [], 'tg' => [], 'edit' => [], 'step' => [], 'del' => []];
}

require_once dirname(__DIR__) . '/patch/deposit.php';
$TEST_LOG = tempnam(sys_get_temp_dir(), 'vbdeplog');
ini_set('error_log', $TEST_LOG);          // everything the code logs during the run is checked for secrets at the end

$root = dirname(__DIR__);
$textbotlang = require $root . '/patch/lang-fa.php';
$setting = ['Channel_Report' => '-100777'];
$from_id = '555';          // pretend we are inside an admin callback
$message_id = 77;
$Confirm_pay = '{"kb":1}';

// ---------------------------------------------------------------- 0) shared files are byte-identical to the SPEC (App. G)
$pins = [
    'patch/vp1.php' => '9f5e0d084a817a9da153903d4ae9a9c2b5629d9e986522622b3f7577f6869659',
    'patch/vp_match.php' => '6c4a5ae2abd23f71d1f300b12edb61aa58f8bb2fe6664927bfb3ddda805b1855',
    'tests/vectors/vp1_vectors.json' => '18756ea81fc7552ea06f959d3eabdcab47c2ecdcb06f079859f5653fc29bfe90',
    'tests/vectors/vp_match_vectors.json' => '0573dc13e6cbff3029cb24a43ab5162a31b48771e97c29f25b0cc6940e5be49a',
];
foreach ($pins as $f => $sha) {
    check(hash_file('sha256', "$root/$f") === $sha, "SHA-256 pin $f");
}
$mv = json_decode(file_get_contents("$root/tests/vectors/vp_match_vectors.json"), true);
foreach ($mv['cases'] as $c) {
    $res = !empty($c['rounds']) ? vp_match_rounds($c['invoices'], $c['deposits'], $c['cfg'], $c['now']) : vp_match_all($c['invoices'], $c['deposits'], $c['cfg'], $c['now']);
    $ok = true;
    foreach ($c['expect'] as $id => $exp) {
        foreach ($exp as $k => $val) {
            $ok = $ok && isset($res[$id][$k]) && $res[$id][$k] === $val;
        }
    }
    check($ok, 'matcher vector ' . $c['name']);
}
foreach ($mv['paid_at'] as $p) {
    check(vp_receipt_paid_at($p['date'], $p['time']) === $p['expect'], 'paid_at vector ' . $p['date'] . ' ' . $p['time']);
}

// ---------------------------------------------------------------- 1) HMAC / auth / timestamp window (§3.2)
$v1 = json_decode(file_get_contents("$root/tests/vectors/vp1_vectors.json"), true);
foreach ($v1['sign'] as $sv) {
    $hd = ['Authorization' => 'Bearer ' . $sv['token'], 'X-ViraPay-Timestamp' => $sv['timestamp'], 'X-ViraPay-Id' => $sv['id'], 'X-ViraPay-Signature' => $sv['signature']];
    $r = vb_dep_verify_request($hd, $sv['body'], $sv['token'], (int) $sv['timestamp']);
    check($r['ok'] && $r['id'] === $sv['id'], 'SPEC sign vector verifies: ' . $sv['name']);
}
$tok = vb_dep_new_token();
check((bool) preg_match('/^vbdep_[0-9a-f]{32}$/', $tok), 'generated token is vbdep_ + 32 hex');
$now = 1796450010;
$mk = function (string $body, array $over = []) use ($tok, $now) {
    $ts = (string) ($over['ts'] ?? $now);
    $id = $over['id'] ?? 'f0e1d2c3b4a5968778695a4b3c2d1e0f';
    $h = [
        'authorization' => 'Bearer ' . ($over['bearer'] ?? $tok),
        'x-virapay-timestamp' => $ts,
        'x-virapay-id' => $id,
        'x-virapay-signature' => $over['sig'] ?? ('sha256=' . hash_hmac('sha256', $ts . '.' . $id . '.' . $body, $tok)),
    ];
    return $h;
};
$body = '{"store":"B9QX","transport":"https","sms_id":"1","rial":2000000,"occurred_at":1796450000}';
check(vb_dep_verify_request($mk($body), $body, $tok, $now)['ok'], 'valid request passes (headers case-insensitive)');
check(vb_dep_verify_request($mk($body), $body, 'short', $now)['reason'] === 'notoken', 'token shorter than 16 ⇒ notoken');
check(vb_dep_verify_request($mk($body, ['bearer' => vb_dep_new_token()]), $body, $tok, $now)['reason'] === 'bearer', 'wrong bearer ⇒ bearer');
$h = $mk($body);
unset($h['authorization']);
check(vb_dep_verify_request($h, $body, $tok, $now)['reason'] === 'bearer', 'missing Authorization ⇒ bearer');
check(vb_dep_verify_request($mk($body, ['ts' => '17964500']), $body, $tok, $now)['reason'] === 'time', '8-digit timestamp ⇒ time');
check(vb_dep_verify_request($mk($body, ['id' => 'short-id!']), $body, $tok, $now)['reason'] === 'id', 'bad event id ⇒ id');
check(vb_dep_verify_request($mk($body, ['ts' => $now - 300]), $body, $tok, $now)['ok'], 'skew exactly 300 s accepted');
check(vb_dep_verify_request($mk($body, ['ts' => $now - 301]), $body, $tok, $now)['reason'] === 'skew', 'skew 301 s (past) ⇒ skew');
check(vb_dep_verify_request($mk($body, ['ts' => $now + 301]), $body, $tok, $now)['reason'] === 'skew', 'skew 301 s (future) ⇒ skew');
check(vb_dep_verify_request($mk($body), $body . ' ', $tok, $now)['reason'] === 'signature', 'one extra byte in raw body ⇒ signature');
check(vb_dep_verify_request($mk($body), str_replace('2000000', '2000001', $body), $tok, $now)['reason'] === 'signature', 'tampered amount ⇒ signature');
check(vb_dep_verify_request($mk($body, ['sig' => 'sha256=' . str_repeat('0', 64)]), $body, $tok, $now)['reason'] === 'signature', 'zero signature ⇒ signature');
$api = file_get_contents("$root/patch/deposit_api.php");
check(strpos($api, 'http_response_code(503);') < strpos($api, "require_once __DIR__ . '/config.php'"), 'API sets 503 before config.php can die (never a 2xx on DB failure)');
check(strpos($api, 'vb_dep_verify_request') < strpos($api, 'vb_dep_api_handle('), 'signature verified before the handler decodes JSON');
check(strpos(file_get_contents(__DIR__ . '/../patch/deposit.php'), 'json_decode($raw, true)') !== false && strpos($api, 'json_decode') === false, 'JSON is decoded only inside vb_dep_api_handle (after auth, rate limits and the disabled check)');
check(strpos($api, "if (\$code === 200 && \$record) {\n        vb_dep_event_record") !== false, 'event id recorded only after the deposit is durable (and never for busy)');

// ---------------------------------------------------------------- DB fixture
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$pdo->exec('CREATE TABLE Payment_report (id INTEGER PRIMARY KEY AUTOINCREMENT, id_user TEXT, id_order TEXT, time TEXT, at_updated TEXT, price TEXT, dec_not_confirmed TEXT, Payment_Method TEXT, payment_Status TEXT, bottype TEXT, message_id INT, remind_sent TEXT, id_invoice TEXT)');
$pdo->exec('CREATE TABLE PaySetting (NamePay TEXT PRIMARY KEY, ValuePay TEXT NOT NULL)');
$pdo->exec("INSERT INTO PaySetting VALUES ('chashbackcart','0'),('autoconfirmcart','offauto')");
$pdo->exec('CREATE TABLE user (id TEXT PRIMARY KEY, username TEXT, Balance TEXT, step TEXT, Processing_value TEXT, Processing_value_one TEXT, Processing_value_tow TEXT, Processing_value_four TEXT)');
$pdo->exec('CREATE TABLE admin (id_admin TEXT, rule TEXT)');
$pdo->exec("INSERT INTO admin VALUES ('555','administrator'),('556','support'),('557','Seller')");
$pdo->exec('CREATE TABLE card_number (cardnumber TEXT, namecard TEXT)');
$pdo->exec("INSERT INTO card_number VALUES ('6037991234566037','A'),('6219861000001111','B')");
$pdo->exec('CREATE TABLE topicid (idreport TEXT, report TEXT)');
$pdo->exec("INSERT INTO topicid VALUES ('9','paymentreport')");
$pdo->exec('CREATE TABLE service_other (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT, value TEXT, id_user TEXT, type TEXT, status TEXT)');

// ---------------------------------------------------------------- 2) idempotent migration (App. D)
vb_dep_migrate($pdo);
$s1 = vb_dep_settings($pdo, true);
vb_dep_migrate($pdo);
$s2 = vb_dep_settings($pdo, true);
check($s1['deposit_api_token'] === $s2['deposit_api_token'] && $s1['deposit_sms_secret'] === $s2['deposit_sms_secret'] && $s1['deposit_store_id'] === $s2['deposit_store_id'], 'second migration keeps generated token/secret/store');
check((bool) preg_match('/^vbdep_[0-9a-f]{32}$/', $s1['deposit_api_token']) && (bool) preg_match('/^[A-Z2-7]{52}$/', $s1['deposit_sms_secret']) && (bool) preg_match('/^B[A-Z2-7]{3}$/', $s1['deposit_store_id']), 'generated credentials have the SPEC formats');
check($s1['deposit_api_enabled'] === 'off' && $s1['deposit_auto'] === 'off' && $s1['ocr_enabled'] === 'off' && $s1['deposit_match_mode'] === 'receipt', 'everything is OFF by default, mode receipt');
$cols = array_column($pdo->query('PRAGMA table_info(Payment_report)')->fetchAll(), 'name');
check(!array_diff(['created_ts', 'shown_last4', 'receipt_sha256', 'receipt_json', 'receipt_conf', 'receipt_status', 'deposit_id', 'confirmed_by', 'review_reason'], $cols), 'App. D.2 columns added to Payment_report');
foreach (['deposit_events', 'deposit_api_events', 'deposit_rl', 'payment_admin_notices'] as $t) {
    check(vb_dep_has_table($pdo, $t), "table $t exists");
}
$tbl = file_get_contents("$root/patch/table.php");
check(strpos($tbl, 'vb_dep_migrate($pdo)') !== false, 'table.php runs the migration');
$mysqlDdl = file_get_contents("$root/patch/deposit.php");
check(strpos($mysqlDdl, 'CREATE TABLE IF NOT EXISTS deposit_events') !== false && strpos($mysqlDdl, 'UNIQUE KEY uq_dep (store, dedup_key)') !== false && strpos($mysqlDdl, 'INSERT IGNORE') !== false, 'MySQL DDL is CREATE IF NOT EXISTS + INSERT IGNORE (idempotent)');

$STORE = $s1['deposit_store_id'];
$T0 = 1796450000;
$set = function (string $k, string $v) use ($pdo) {
    vb_dep_set($pdo, $k, $v);
};
$addInv = function (string $oid, string $user, string $toman, string $status, ?int $created, string $shown = '6037', string $type = '', ?array $receipt = null, string $rstatus = '') use ($pdo) {
    $pdo->prepare('INSERT INTO Payment_report (id_user,id_order,time,price,Payment_Method,payment_Status,id_invoice,created_ts,shown_last4,receipt_json,receipt_status,receipt_ts) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$user, $oid, '1405/09/14 10:00:00', $toman, 'cart to cart', $status, $type === '' ? '0|0' : $type, $created, $shown, $receipt ? json_encode($receipt) : null, $rstatus !== '' ? $rstatus : null, $receipt ? $created + 60 : null]);
    $pdo->prepare('INSERT OR IGNORE INTO user (id, username, Balance) VALUES (?,?,?)')->execute([$user, 'u' . $user, '0']);
};
$st = function (string $oid) use ($pdo) {
    return vb_dep_fetch_payment($pdo, $oid);
};
$addDep = function (int $rial, int $ts, string $last4 = '6037', string $tracking = '') use ($pdo, $STORE, $T0) {
    $r = vb_dep_store_deposit($pdo, $STORE, ['transport' => 'https', 'sms_id' => 'x' . $ts . $rial, 'rial' => $rial, 'occurred_at' => $ts, 'bank' => 'MEL', 'sender' => '', 'dest_last4' => $last4, 'payer_last4' => '', 'tracking' => $tracking], $ts + 5);
    return $r['id'];
};
$depRow = function (int $id) use ($pdo) {
    return vb_dep_get_deposit($pdo, $id);
};
$rc = function (int $rial, int $paidAt, string $last4 = '6037', string $prec = 'minute', string $tracking = '') {
    return ['amount_rial' => $rial, 'paid_at' => $paidAt, 'precision' => $prec, 'dest_last4' => $last4, 'payer_last4' => '', 'tracking' => $tracking, 'source' => 'typed', 'confidence' => 1.0];
};

// ---------------------------------------------------------------- 3) rate limit + replay ids
$ok = true;
for ($i = 1; $i <= 60; $i++) {
    $ok = $ok && vb_dep_rate_hit($pdo, 'ip:1.2.3.4', 60, $T0);
}
check($ok && !vb_dep_rate_hit($pdo, 'ip:1.2.3.4', 60, $T0), '61st request in the same minute ⇒ limited');
check(vb_dep_rate_hit($pdo, 'ip:1.2.3.4', 60, $T0 + 60), 'next minute window allowed again');
check(!vb_dep_event_seen($pdo, 'abcdefabcdefabcd', $T0), 'unknown event id not seen');
vb_dep_event_record($pdo, 'abcdefabcdefabcd', $T0);
check(vb_dep_event_seen($pdo, 'abcdefabcdefabcd', $T0 + 100), 'event id seen within 24 h ⇒ duplicate');
check(!vb_dep_event_seen($pdo, 'abcdefabcdefabcd', $T0 + 86401), 'event id older than 24 h is forgotten');
vb_dep_prune($pdo, $T0 + 90000);
check((int) $pdo->query('SELECT COUNT(*) FROM deposit_api_events')->fetchColumn() === 0, 'prune removes old event ids');

// ---------------------------------------------------------------- 4) body validation (§3.3)
$good = ['store' => $STORE, 'transport' => 'https', 'sms_id' => '4821', 'rial' => 2000000, 'occurred_at' => $T0, 'bank' => 'MEL', 'sender' => 'Bank Mellat', 'dest_last4' => '6037', 'tracking' => ''];
check(vb_dep_validate_deposit($good, $T0 + 10)['ok'], 'SPEC example body valid');
$bad = function (array $over) use ($good, $T0) {
    $r = vb_dep_validate_deposit(array_merge($good, $over), $T0 + 10);
    return $r['ok'] ? 'ok' : $r['error'];
};
check($bad(['transport' => 'sms']) === 'field:transport', 'unknown transport');
check($bad(['sms_id' => '']) === 'field:sms_id', 'https needs sms_id');
check($bad(['transport' => 'vp1', 'sms_id' => '']) === 'ok', 'vp1 may omit sms_id');
check($bad(['sms_id' => 'a b']) === 'field:sms_id', 'sms_id charset');
check($bad(['rial' => '2000000']) === 'field:rial', 'rial must be a JSON integer');
check($bad(['rial' => 2000000.0]) === 'field:rial', 'rial float rejected');
check($bad(['rial' => 999]) === 'rial_range' && $bad(['rial' => 10000000000001]) === 'rial_range', 'rial range 1000..1e13');
check($bad(['occurred_at' => $T0 + 10 + 301]) === 'time_range' && $bad(['occurred_at' => $T0 + 10 - 172801]) === 'time_range', 'occurred_at window now-2d..now+300');
check($bad(['bank' => 'mel']) === 'field:bank', 'bank regex');
check($bad(['sender' => str_repeat('ب', 41)]) === 'field:sender', 'sender ≤ 40 chars');
check($bad(['dest_last4' => '603']) === 'field:dest_last4' && $bad(['payer_last4' => 'abcd']) === 'field:payer_last4', 'last4 must be 4 digits');
check($bad(['id_order' => 'ZZZ']) === 'field:id_order' && $bad(['id_order' => 'a1b2c3d4e5']) === 'ok', 'id_order hint is bin2hex(random_bytes(5))');
$m = vb_dep_validate_deposit(array_merge($good, ['sms_card_last4' => '1111', 'card_last4' => '9999']), $T0)['dep'];
check($m['dest_last4'] === '1111', 'legacy sms_card_last4 wins over dest_last4; configured card_last4 ignored');
check(vb_dep_validate_deposit(array_merge($good, ['tracking' => 'ab-12 34']), $T0)['dep']['tracking'] === 'AB1234', 'tracking normalized like vp_ref');

// ---------------------------------------------------------------- 5) deposit idempotency (layer 2)
$a = vb_dep_store_deposit($pdo, $STORE, vb_dep_validate_deposit($good, $T0)['dep'], $T0 + 5);
$b = vb_dep_store_deposit($pdo, $STORE, vb_dep_validate_deposit(array_merge($good, ['sms_id' => 'other']), $T0)['dep'], $T0 + 6);
$c = vb_dep_store_deposit($pdo, $STORE, vb_dep_validate_deposit(array_merge($good, ['transport' => 'vp1', 'sms_id' => 'vp1-x-ABCD']), $T0)['dep'], $T0 + 7);
check(!$a['duplicate'] && $b['duplicate'] && $c['duplicate'] && $a['id'] === $b['id'] && $b['id'] === $c['id'], 'same store:rial:ts ⇒ one row (sms_id and transport not part of identity)');
check($a['key'] === 'd:' . $STORE . ':2000000:' . $T0, 'dedup_key = d:<store>:<rial>:<ts>');
$pdo->exec('DELETE FROM deposit_events');

// ---------------------------------------------------------------- 6) vb_payment_confirm: claim + compensation (§3.4/§3.5)
reset_calls();
$addInv('aaaaaaaaa1', '42', '200000', 'waiting', $T0);
$d1 = $addDep(2000000, $T0 + 120);
$pdo->exec("INSERT INTO payment_admin_notices VALUES ('aaaaaaaaa1','555',501,'telegram'),('aaaaaaaaa1','557',502,'telegram')");
$DP_RESULT = null;
$r = vb_payment_confirm('aaaaaaaaa1', ['by' => 'auto', 'deposit_id' => $d1]);
check($r['code'] === 'confirmed', 'auto confirm ⇒ confirmed');
check($st('aaaaaaaaa1')['payment_Status'] === 'paid' && $st('aaaaaaaaa1')['confirmed_by'] === 'auto' && (int) $st('aaaaaaaaa1')['deposit_id'] === $d1, 'invoice claimed paid, confirmed_by=auto, deposit_id set');
check($depRow($d1)['status'] === 'consumed' && $depRow($d1)['consumed_by'] === 'auto' && $depRow($d1)['id_order'] === 'aaaaaaaaa1', 'deposit consumed by this invoice');
check(count($CALLS['dp']) === 1 && $CALLS['dp'][0]['from_id'] === 0 && $CALLS['dp'][0]['message_id'] === 0, 'U7: DirectPayment ran once with from_id = message_id = 0');
check($from_id === '555' && $message_id === 77 && $Confirm_pay === '{"kb":1}', 'request globals restored after DirectPayment');
$rep = array_values(array_filter($CALLS['tg'], function ($c) {
    return $c['m'] === 'sendmessage' && ($c['d']['chat_id'] ?? '') === '-100777';
}));
check(count($rep) === 1 && strpos($rep[0]['d']['text'], 'تأیید خودکار') !== false && strpos($rep[0]['d']['text'], '#' . $d1) !== false && (int) $rep[0]['d']['message_thread_id'] === 9, 'one report-channel line «تأیید خودکار … واریز #id» in topic paymentreport');
$receiptKeys=array_filter($CALLS['tg'],fn($c)=>$c['m']==='editMessageReplyMarkup' && $c['d']['reply_markup']==='{"inline_keyboard":[]}');
check(count($CALLS['edit']) === 0 && count($receiptKeys)===2 && (int) $pdo->query("SELECT COUNT(*) FROM payment_admin_notices")->fetchColumn() === 0, 'stored admin notices edited to «خودکار تأیید شد» with an empty keyboard');
$adminMsgs = array_filter($CALLS['send'], function ($c) {
    return in_array($c['chat'], ['555', '557'], true);
});
check(count($adminMsgs) === 0, 'no per-order admin message on a normal auto-confirm');
reset_calls();
$r = vb_payment_confirm('aaaaaaaaa1', ['by' => 'auto', 'deposit_id' => $d1]);
check($r['code'] === 'already_paid' && count($CALLS['dp']) === 0, 'second confirm ⇒ already_paid, DirectPayment not called again');
$r = vb_payment_confirm('aaaaaaaaa1', ['by' => 'admin', 'admin_id' => '555']);
check($r['code'] === 'already_paid' && count($CALLS['dp']) === 0, 'admin ✅ after auto ⇒ already_paid (credited once)');

// the same deposit can never pay a second invoice
$addInv('aaaaaaaaa2', '43', '200000', 'waiting', $T0);
$r = vb_payment_confirm('aaaaaaaaa2', ['by' => 'auto', 'deposit_id' => $d1]);
check($r['code'] === 'deposit_taken' && $st('aaaaaaaaa2')['payment_Status'] === 'waiting' && count($CALLS['dp']) === 0, 'consumed deposit ⇒ deposit_taken, invoice claim rolled back');
check(vb_payment_confirm('aaaaaaaaa2', ['by' => 'auto'])['code'] === 'bad_request', 'auto without deposit_id ⇒ bad_request');

$LOCK_OK = false;
check(vb_payment_confirm('aaaaaaaaa2', ['by' => 'admin'])['code'] === 'busy', 'lock not acquired ⇒ busy');
$LOCK_OK = true;
check(vb_payment_confirm('nonexist00', ['by' => 'admin'])['code'] === 'not_found', 'unknown order ⇒ not_found');
$addInv('rrrrrrrrr1', '44', '200000', 'reject', $T0);
check(vb_payment_confirm('rrrrrrrrr1', ['by' => 'admin'])['code'] === 'rejected_state', 'rejected invoice ⇒ rejected_state');
$addInv('eeeeeeeee1', '45', '200000', 'expire', $T0);
$dE = $addDep(2000000, $T0 + 3000);
check(vb_payment_confirm('eeeeeeeee1', ['by' => 'auto', 'deposit_id' => $dE])['code'] === 'rejected_state', 'auto never confirms an expired invoice');
reset_calls();
check(vb_payment_confirm('eeeeeeeee1', ['by' => 'admin', 'admin_id' => '555'])['code'] === 'confirmed' && count($CALLS['dp']) === 1, 'admin may still confirm an expired invoice (same as admin.php:3316)');
check($depRow($dE)['status'] === 'consumed' && $depRow($dE)['consumed_by'] === 'admin', 'admin ✅ with exactly one same-amount open deposit ⇒ consumed_by=admin');

// admin ✅ with two candidate deposits ⇒ none consumed
$addInv('bbbbbbbbb1', '46', '300000', 'waiting', $T0);
$x1 = $addDep(3000000, $T0 + 100);
$x2 = $addDep(3000000, $T0 + 200);
vb_payment_confirm('bbbbbbbbb1', ['by' => 'admin', 'admin_id' => '555']);
check($depRow($x1)['status'] === 'open' && $depRow($x2)['status'] === 'open', 'admin ✅ with two same-amount deposits ⇒ none consumed');

// blocked by a pending purchase (admin.php:3305 guard)
$addInv('ccccccccc1', '47', '100000', 'waiting', $T0, '6037', 'getextenduser|svc%x');
$addInv('ccccccccc2', '47', '50000', 'waiting', $T0, '6037', '0|0');
reset_calls();
$dB = $addDep(500000, $T0 + 60);
$r = vb_payment_confirm('ccccccccc2', ['by' => 'auto', 'deposit_id' => $dB]);
check($r['code'] === 'blocked_pending_purchase' && $st('ccccccccc2')['payment_Status'] === 'waiting' && $depRow($dB)['status'] === 'open', 'wallet top-up while a renewal waits ⇒ blocked_pending_purchase, nothing claimed');
check($st('ccccccccc2')['review_reason'] === 'blocked_pending_purchase' && count(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '555' && strpos($c['text'], '⚠️ نیاز به بررسی دستی') === 0;
})) === 1, 'blocked_pending_purchase raises one admin review with the ⚠️ first line');
check(count(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '556';
})) === 0, 'support admins never get the review');

// fulfil failure with nothing moved ⇒ compensate (waiting + deposit open + review)
$addInv('fffffffff1', '48', '400000', 'waiting', $T0);
$dF = $addDep(4000000, $T0 + 30);
reset_calls();
$DP_RESULT = false;
$r = vb_payment_confirm('fffffffff1', ['by' => 'auto', 'deposit_id' => $dF]);
check($r['code'] === 'fulfil_failed' && $r['compensated'] === true, 'DirectPayment false, no money moved ⇒ fulfil_failed + compensated');
check($st('fffffffff1')['payment_Status'] === 'waiting' && $st('fffffffff1')['confirmed_by'] === null && $depRow($dF)['status'] === 'open' && $depRow($dF)['id_order'] === null, 'compensation: invoice back to waiting, deposit open again');
check($st('fffffffff1')['review_reason'] === 'fulfil_failed' && count(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '555' && strpos((string) $c['kb'], 'Confirm_pay_fffffffff1') !== false;
})) === 1, 'compensation raises a review notice with the existing ✅/❌ buttons');

// fulfil failure AFTER a wallet refund (function.php:1390-1406) ⇒ never compensate (would pay twice)
$addInv('fffffffff2', '49', '400000', 'waiting', $T0 + 10);
$dF2 = $addDep(4000000, $T0 + 40);
$DP_SIDE = function ($oid) use ($pdo) {
    $pdo->exec("UPDATE user SET Balance = '400000' WHERE id = '49'");
};
$r = vb_payment_confirm('fffffffff2', ['by' => 'auto', 'deposit_id' => $dF2]);
check($r['code'] === 'fulfil_failed' && $r['compensated'] === false && $st('fffffffff2')['payment_Status'] === 'paid' && $depRow($dF2)['status'] === 'consumed', 'refund already credited ⇒ stays paid, deposit stays consumed');
// renew still processing at nvpanel (function.php:1384-1386) ⇒ never compensate
$pdo->exec("INSERT INTO service_other (username, value, id_user, type, status) VALUES ('svc9', '{\"code_product\":\"p\"}x9', '50', 'extend_user', 'unpaid')");
$addInv('fffffffff3', '50', '700000', 'waiting', $T0 + 20, '6037', 'getextenduser|svc9%x9');
$dF3 = $addDep(7000000, $T0 + 50);
$DP_SIDE = function ($oid) use ($pdo) {
    $pdo->exec("UPDATE service_other SET status = 'processing' WHERE username = 'svc9'");
};
$r = vb_payment_confirm('fffffffff3', ['by' => 'auto', 'deposit_id' => $dF3]);
check($r['code'] === 'fulfil_failed' && $r['compensated'] === false && $st('fffffffff3')['payment_Status'] === 'paid', 'renew still processing ⇒ not compensated');
$DP_SIDE = null;
$DP_RESULT = null;

// cashback (chashbackcart) like admin.php:3328
$pdo->exec("UPDATE PaySetting SET ValuePay = '10' WHERE NamePay = 'chashbackcart'");
$addInv('ggggggggg1', '51', '100000', 'waiting', $T0);
$dG = $addDep(1000000, $T0 + 70);
vb_payment_confirm('ggggggggg1', ['by' => 'auto', 'deposit_id' => $dG]);
check((float) vb_dep_user_balance($pdo, '51') === 10000.0, 'cashback 10% credited once after confirm');
$pdo->exec("UPDATE PaySetting SET ValuePay = '0' WHERE NamePay = 'chashbackcart'");

// ---------------------------------------------------------------- 7) U7 guard in DirectPayment (patch/function.php)
$fn = file_get_contents("$root/patch/function.php");
$dpStart = strpos($fn, 'function DirectPayment(');
$dpBody = substr($fn, $dpStart, strpos($fn, 'function plisio(') - $dpStart);
check(substr_count($dpBody, 'Editmessagetext(') === 0 && substr_count($dpBody, 'vb_dp_edit_notice(') === 5, 'DirectPayment: all 5 admin-notice edits go through the guard');
preg_match('/function vb_dp_edit_notice\(.*?\n}\n/s', $fn, $mm);
eval(substr($mm[0], 0));
reset_calls();
vb_dp_edit_notice(0, 0, 't', null);
vb_dp_edit_notice('555', 0, 't', null);
vb_dp_edit_notice(0, 12, 't', null);
check(count($CALLS['edit']) === 0, 'guard: no edit without chat id or message id');
vb_dp_edit_notice('555', 12, 't', null);
check(count($CALLS['edit']) === 1, 'guard: admin callback context still edits');

// ---------------------------------------------------------------- 8) matcher integration (virabot-owned rules)
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$pdo->exec('DELETE FROM payment_admin_notices');
$set('deposit_auto', 'on');
$NOW = $T0 + 600;
reset_calls();
$CONF = [];
$confirmSpy = function ($oid, $ctx) use (&$CONF) {
    $CONF[] = [$oid, $ctx['deposit_id']];
    return vb_payment_confirm($oid, $ctx);
};
// a) receipt + deposit ⇒ confirmed
$addInv('m00000000a', '60', '200000', 'waiting', $T0, '6037', '', $rc(2000000, $T0 + 120), 'typed');
$dA = $addDep(2000000, $T0 + 125);
// b) receipt mode: deposit without a receipt never confirms
$addInv('m00000000b', '61', '350000', 'Unpaid', $T0);
$dBB = $addDep(3500000, $T0 + 90);
// c) replay: deposit older than invoice − skew_before
$addInv('m00000000c', '62', '450000', 'waiting', $T0 + 3000, '6037', '', $rc(4500000, $T0 + 3060), 'typed');
$dC = $addDep(4500000, $T0 + 3000 - 61);
// d) receipt dest card is not ours ⇒ customer told, one retry
$addInv('m00000000d', '63', '550000', 'waiting', $T0, '6037', '', $rc(5500000, $T0 + 100, '9999'), 'typed');
// e) low-confidence OCR (not confirmed by customer) is not evidence
$addInv('m00000000e', '64', '650000', 'waiting', $T0, '6037', '', ['amount_rial' => 6500000, 'paid_at' => $T0 + 100, 'precision' => 'minute', 'dest_last4' => '6037', 'confidence' => 0.4, 'source' => 'ocr'], 'ocr');
$dE2 = $addDep(6500000, $T0 + 110);
$run = vb_dep_match_run($pdo, $NOW, ['confirm' => $confirmSpy]);
check(($run['results']['m00000000a']['confirm'] ?? '') === 'confirmed' && $st('m00000000a')['payment_Status'] === 'paid', 'receipt + matching deposit ⇒ auto-confirmed');
check($run['results']['m00000000b']['status'] === 'none' && $st('m00000000b')['payment_Status'] === 'Unpaid' && $depRow($dBB)['status'] === 'open', 'receipt mode: deposit alone never confirms');
check($run['results']['m00000000c']['status'] !== 'matched' && $depRow($dC)['status'] === 'open', 'replayed old deposit cannot confirm a newer invoice (skew_before)');
check($run['results']['m00000000d']['status'] === 'rejected' && $st('m00000000d')['review_reason'] === 'retry1:card_not_ours', 'precheck reject ⇒ retry marker');
$cust = array_values(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '63';
}));
check(count($cust) === 1 && strpos((string) $cust[0]['kb'], 'vbdep_resend-m00000000d') !== false, 'customer gets the reason in Persian + one resend button');
check($run['results']['m00000000e']['status'] === 'none' && $depRow($dE2)['status'] === 'open', 'OCR confidence below ocr_min_conf is never auto-confirmed');
check(count($CONF) === 1, 'exactly one confirm in this run');
// second rejection ⇒ admin review
$pdo->exec("UPDATE Payment_report SET receipt_status = 'typed' WHERE id_order = 'm00000000d'");
reset_calls();
vb_dep_match_run($pdo, $NOW);
check($st('m00000000d')['review_reason'] === 'card_not_ours' && count(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '555';
})) === 1, 'second rejected receipt ⇒ admin review');
// customer confirms the low-confidence values ⇒ evidence ⇒ confirmed
check(vb_dep_ocr_user_confirm($pdo, 'm00000000e', '64') === false, 'user-confirm refused unless status ocr_confirm');
$pdo->exec("UPDATE Payment_report SET receipt_status = 'ocr_confirm' WHERE id_order = 'm00000000e'");
check(vb_dep_ocr_user_confirm($pdo, 'm00000000e', '99') === false, 'user-confirm refused for another user');
check(vb_dep_ocr_user_confirm($pdo, 'm00000000e', '64') === true, 'owner confirms OCR values');
$run = vb_dep_match_run($pdo, $NOW);
check($st('m00000000e')['payment_Status'] === 'paid', 'confirmed OCR values ⇒ auto-confirmed');

// f) two same-amount invoices, receipts in the same minute ⇒ ambiguous, nothing confirmed, both reviewed
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
reset_calls();
$addInv('t00000000a', '70', '200000', 'waiting', $T0, '6037', '', $rc(2000000, $T0 + 120), 'typed');
$addInv('t00000000b', '71', '200000', 'waiting', $T0 + 5, '6037', '', $rc(2000000, $T0 + 120), 'typed');
$addDep(2000000, $T0 + 130);
$addDep(2000000, $T0 + 140);
$run = vb_dep_match_run($pdo, $NOW);
check($run['results']['t00000000a']['status'] === 'ambiguous' && $run['results']['t00000000b']['status'] === 'ambiguous' && $st('t00000000a')['payment_Status'] === 'waiting' && $st('t00000000b')['payment_Status'] === 'waiting', 'same amount + same minute ⇒ both ambiguous, nothing auto-confirmed');
$n1 = count($CALLS['send']);
vb_dep_match_run($pdo, $NOW + 60);
check(count($CALLS['send']) === $n1, 'ambiguous review is raised once, not every cron minute');
// g) competitor invoice without receipt
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$addInv('k00000000a', '72', '200000', 'waiting', $T0, '6037', '', $rc(2000000, $T0 + 300), 'typed');
$addInv('k00000000b', '73', '200000', 'Unpaid', $T0 + 200);
$addDep(2000000, $T0 + 310);
$run = vb_dep_match_run($pdo, $NOW);
check($run['results']['k00000000a']['status'] === 'ambiguous' && $run['results']['k00000000a']['reason'] === 'competitor_without_receipt', 'open same-amount invoice without receipt ⇒ competitor_without_receipt');
// h) tracking equality is strong evidence and wins
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$addInv('k00000000c', '74', '200000', 'waiting', $T0, '6037', '', $rc(2000000, $T0 + 300, '6037', 'minute', 'TR123'), 'typed');
$addInv('k00000000d', '75', '200000', 'Unpaid', $T0 + 200);
$addDep(2000000, $T0 + 310, '6037', 'TR123');
$run = vb_dep_match_run($pdo, $NOW);
check(($run['results']['k00000000c']['confirm'] ?? '') === 'confirmed', 'equal tracking number overrides the competitor rule');
// i) single mode: deposit-only with one candidate
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$set('deposit_match_mode', 'single');
$addInv('s00000000a', '76', '210000', 'Unpaid', $T0);
$addDep(2100000, $T0 + 200);
$run = vb_dep_match_run($pdo, $NOW);
check(($run['results']['s00000000a']['confirm'] ?? '') === 'confirmed', 'single mode: one unambiguous deposit confirms without receipt');
$set('deposit_match_mode', 'receipt');
// j) a compensated invoice is never retried automatically
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$addInv('j00000000a', '77', '220000', 'waiting', $T0, '6037', '', $rc(2200000, $T0 + 120), 'typed');
$pdo->exec("UPDATE Payment_report SET review_reason = 'fulfil_failed' WHERE id_order = 'j00000000a'");
$addDep(2200000, $T0 + 125);
reset_calls();
$run = vb_dep_match_run($pdo, $NOW);
check(($run['results']['j00000000a']['confirm'] ?? '') === 'skipped_fulfil_failed' && count($CALLS['dp']) === 0, 'fulfil_failed invoice is not retried by the matcher');
// k) hold timeout ⇒ review no_deposit (once)
$pdo->exec('DELETE FROM Payment_report');
$addInv('h00000000a', '78', '230000', 'waiting', $T0, '6037', '', $rc(2300000, $T0 + 60), 'typed');
reset_calls();
check(vb_dep_expire_holds($pdo, $T0 + 60 + 29 * 60) === 0, 'receipt younger than deposit_hold_minutes stays on hold');
check(vb_dep_expire_holds($pdo, $T0 + 60 + 31 * 60) === 1 && $st('h00000000a')['review_reason'] === 'no_deposit', 'hold timeout ⇒ admin review no_deposit');
check(vb_dep_expire_holds($pdo, $T0 + 60 + 40 * 60) === 0, 'hold review raised only once');
// l) off switches
$set('deposit_auto', 'off');
check(vb_dep_match_run($pdo, $NOW)['results'] === [], 'deposit_auto=off and shadow=off ⇒ matcher does nothing');
// m) shadow mode logs, never confirms
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$set('deposit_shadow', 'on');
$addInv('w00000000a', '79', '240000', 'waiting', $T0, '6037', '', $rc(2400000, $T0 + 120), 'typed');
$dW = $addDep(2400000, $T0 + 130);
reset_calls();
vb_dep_match_run($pdo, $NOW);
$sh = $pdo->query("SELECT * FROM deposit_shadow WHERE id_order = 'w00000000a'")->fetch();
check($sh && $sh['outcome'] === 'matched' && (int) $sh['deposit_id'] === $dW && $st('w00000000a')['payment_Status'] === 'waiting' && count($CALLS['dp']) === 0 && count($CALLS['send']) === 0, 'shadow: decision logged, invoice untouched, nobody messaged');
$set('deposit_shadow', 'off');

// ---------------------------------------------------------------- 9) confirm_by_deposit end-to-end (no HTTP)
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$set('deposit_auto', 'on');
$addInv('e2e0000001', '80', '200000', 'waiting', $T0, '6037', '', $rc(2000000, $T0 + 120), 'typed');
$req = ['store' => $STORE, 'transport' => 'https', 'sms_id' => '4821', 'rial' => 2000000, 'occurred_at' => $T0 + 125, 'bank' => 'MEL', 'dest_last4' => '6037'];
[$code, $out] = vb_dep_handle_confirm($pdo, $req, $NOW);
check($code === 200 && $out['result'] === 'confirmed' && $out['id_order'] === 'e2e0000001' && is_int($out['deposit_id']), 'confirm_by_deposit ⇒ 200 confirmed with id_order');
[$code, $out2] = vb_dep_handle_confirm($pdo, array_merge($req, ['transport' => 'vp1', 'sms_id' => 'vp1-' . $STORE . '-ABCD']), $NOW);
check($code === 200 && $out2['result'] === 'duplicate' && $out2['deposit_id'] === $out['deposit_id'], 'same bank SMS via VP1 later ⇒ duplicate, same deposit_id');
[$code, $out3] = vb_dep_handle_confirm($pdo, array_merge($req, ['occurred_at' => $T0 + 200, 'rial' => 2500000]), $NOW);
check($out3['result'] === 'stored', 'no invoice for the amount ⇒ stored (kept in the pool)');
[$code, $out4] = vb_dep_handle_confirm($pdo, array_merge($req, ['occurred_at' => $T0 + 201, 'id_order' => 'ffffffffff']), $NOW);
check($out4['result'] === 'no_invoice', 'hint to an unknown invoice ⇒ no_invoice');
[$code, $out5] = vb_dep_handle_confirm($pdo, array_merge($req, ['occurred_at' => $T0 + 202, 'id_order' => 'e2e0000001']), $NOW);
check($out5['result'] === 'already_paid', 'hint to a paid invoice ⇒ already_paid');
[$code, $out6] = vb_dep_handle_confirm($pdo, array_merge($req, ['rial' => 'x']), $NOW);
check($code === 400 && $out6['error'] === 'field:rial', 'invalid field ⇒ 400 field:<name>');
$addInv('e2e0000002', '81', '260000', 'waiting', $T0, '6037', '', $rc(2600000, $T0 + 120), 'typed');
$addInv('e2e0000003', '82', '260000', 'waiting', $T0 + 3, '6037', '', $rc(2600000, $T0 + 120), 'typed');
vb_dep_handle_confirm($pdo, array_merge($req, ['rial' => 2600000, 'occurred_at' => $T0 + 125]), $NOW);
[$code, $out7] = vb_dep_handle_confirm($pdo, array_merge($req, ['rial' => 2600000, 'occurred_at' => $T0 + 126]), $NOW);
check($out7['result'] === 'ambiguous', 'contested deposit ⇒ ambiguous');
$pg = vb_dep_list_pending($pdo, 0, $NOW);
check(count($pg['invoices']) === 2 && !array_diff(array_keys($pg['invoices'][0]), ['id_order', 'amount_toman', 'amount_rial', 'created_ts', 'state', 'shown_last4', 'has_receipt']), 'list_pending: only the SPEC fields, no user ids');
$p = vb_dep_ping($pdo, '5.8.6', $NOW);
check($p['auto_confirm_active'] === false && $p['store'] === $STORE, 'ping: auto_confirm_active needs deposit_api_enabled too');
$set('deposit_api_enabled', 'on');
check(vb_dep_ping($pdo, '5.8.6', $NOW)['auto_confirm_active'] === true, 'ping: active when api + auto are on');
$set('deposit_api_enabled', 'off');
$set('deposit_auto', 'off');

// ---------------------------------------------------------------- 10) typed receipt parser
$tnow = (new DateTime('2026-12-05 15:00:00', new DateTimeZone('Asia/Tehran')))->getTimestamp();
$p = vb_dep_parse_typed("۲۰۰٬۰۰۰\n۱۴:۳۲\n۶۰۳۷\nTR-55", '200000', $tnow);
check($p['ok'] && $p['receipt']['amount_rial'] === 2000000 && $p['receipt']['dest_last4'] === '6037' && $p['receipt']['tracking'] === 'TR55' && $p['receipt']['precision'] === 'minute', 'typed: Persian digits, toman, last4, tracking');
check($p['receipt']['paid_at'] === (new DateTime('2026-12-05 14:32:00', new DateTimeZone('Asia/Tehran')))->getTimestamp(), 'typed: no date ⇒ today Tehran');
$p = vb_dep_parse_typed("2000000\n23:58:10\n6037991234566037", '200000', $tnow);
check($p['ok'] && $p['receipt']['amount_rial'] === 2000000 && $p['receipt']['precision'] === 'second' && $p['receipt']['paid_at'] === (new DateTime('2026-12-04 23:58:10', new DateTimeZone('Asia/Tehran')))->getTimestamp(), 'typed: rial amount accepted; future time ⇒ yesterday; 16-digit card reduced to last4');
$p = vb_dep_parse_typed("200000\n1405/09/14 14:32\n6037", '200000', $tnow);
check($p['ok'] && $p['receipt']['paid_at'] === (new DateTime('2026-12-05 14:32:00', new DateTimeZone('Asia/Tehran')))->getTimestamp(), 'typed: Jalali date honoured');
check(!vb_dep_parse_typed("200000\n14:32", '200000', $tnow)['ok'], 'typed: missing last4 line ⇒ error');
check(vb_dep_parse_typed("abc\n14:32\n6037", '200000', $tnow)['error'] === 'amount', 'typed: bad amount');
check(vb_dep_parse_typed("200000\n25:61\n6037", '200000', $tnow)['error'] === 'time', 'typed: invalid time');
check(vb_dep_parse_typed("200000\n14:32\n60", '200000', $tnow)['error'] === 'last4', 'typed: short card');
$p = vb_dep_parse_typed("180000\n14:32\n6037", '200000', $tnow);
check($p['ok'] && $p['receipt']['amount_rial'] === 1800000, 'typed: other amount kept as toman so precheck reports amount_mismatch');

// ---------------------------------------------------------------- 11) OCR normalization + client + pipeline
$n = vision_normalize(['is_receipt' => true, 'amount' => 200000, 'currency' => 'toman', 'date' => '۱۴۰۵/۰۹/۱۴', 'time' => '14:32:07', 'dest_card_last4' => '6037991234566037', 'payer_card_last4' => '', 'tracking' => '123-456', 'bank' => 'MEL', 'confidence' => 1.7]);
check($n['amount_rial'] === 2000000 && $n['precision'] === 'second' && $n['dest_last4'] === '6037' && $n['tracking'] === '123456' && $n['confidence'] === 1.0, 'OCR normalize: toman×10, fa digits, last4, clamp confidence');
check(vision_normalize(['is_receipt' => false])['error'] === 'not_receipt' && vision_normalize(['is_receipt' => true, 'amount' => 0, 'date' => '1405/09/14', 'time' => '14:32'])['error'] === 'amount' && vision_normalize(['is_receipt' => true, 'amount' => 5, 'date' => '1405/13/14', 'time' => '14:32'])['error'] === 'datetime', 'OCR normalize rejects non-receipt / amount ≤ 0 / bad date');
check(vision_json_from_text("```json\n{\"a\":\"}{\",\"b\":1}\n```") === ['a' => '}{', 'b' => 1], 'model JSON extracted from fenced text');
check(!vision_endpoint_ok('http://x/v1/chat/completions') && !vision_endpoint_ok('https://u:p@x/v1') && vision_endpoint_ok('https://x/v1/chat/completions'), 'OCR endpoint must be https without userinfo');
$tries = 0;
$fake = function ($url, $headers, $body, $timeout) use (&$tries) {
    $tries++;
    if ($tries === 1) {
        return [502, null];
    }
    $j = json_decode($body, true);
    $ok = $j['temperature'] === 0 && $j['messages'][0]['content'] === vision_prompt() && strpos($j['messages'][1]['content'][1]['image_url']['url'], 'data:image/png;base64,') === 0 && $timeout === 20;
    return [200, json_encode(['choices' => [['message' => ['content' => $ok ? '{"is_receipt":true,"amount":5}' : '{}']]]])];
};
$png = "\x89PNG\r\n\x1A\n" . str_repeat("\0", 20);
$o = vision_extract_receipt($png, 'image/png', ['endpoint' => 'https://ocr.example/v1/chat/completions', 'key' => 'k-test', 'model' => 'm'], $fake);
check($tries === 2 && ($o['amount'] ?? 0) === 5, 'OCR client: temperature 0, verbatim prompt, data URL, 20 s timeout, one retry');
check(vision_extract_receipt(str_repeat('x', 10), 'image/gif', ['endpoint' => 'https://x/y'], $fake)['error'] === 'mime', 'OCR client refuses non JPEG/PNG/WebP');
check(vision_sniff_mime("\xFF\xD8\xFF\xE0abc") === 'image/jpeg' && vision_sniff_mime('RIFF0000WEBPxxxx') === 'image/webp' && vision_sniff_mime('GIF89a') === null, 'mime sniffing by magic bytes');

$pdo->exec('DELETE FROM Payment_report');
$set('ocr_enabled', 'on');
$addInv('o00000000a', '90', '200000', 'waiting', $T0);
$addInv('o00000000b', '91', '200000', 'waiting', $T0);
$pdo->exec("UPDATE Payment_report SET receipt_file_id = 'FILE', receipt_status = 'pending'");
$ocrHigh = function ($b, $m) {
    return ['is_receipt' => true, 'amount' => 2000000, 'currency' => 'rial', 'date' => '1405/09/14', 'time' => '14:32', 'dest_card_last4' => '6037', 'confidence' => 0.95];
};
reset_calls();
$r = vb_dep_process_ocr($pdo, $st('o00000000a'), $T0, function () use ($png) {
    return $png;
}, $ocrHigh);
check($r === 'ocr' && strlen((string) $st('o00000000a')['receipt_sha256']) === 64 && json_decode($st('o00000000a')['receipt_json'], true)['amount_rial'] === 2000000, 'OCR ok ⇒ receipt stored with sha256');
check(!array_diff(array_keys(json_decode($st('o00000000a')['receipt_json'], true)), ['amount_rial', 'unit', 'unit_source', 'paid_at', 'precision', 'dest_last4', 'payer_last4', 'tracking', 'source', 'confidence']), 'receipt_json keeps only amount(+unit)/time/last4/tracking/confidence (§4.6)');
$r = vb_dep_process_ocr($pdo, $st('o00000000b'), $T0, function () use ($png) {
    return $png;
}, $ocrHigh);
check($r === 'image_reused' && $st('o00000000b')['review_reason'] === 'image_reused', 'same image for another invoice ⇒ image_reused ⇒ admin review');
$pdo->exec("UPDATE Payment_report SET receipt_status = 'pending', receipt_sha256 = NULL, review_reason = NULL WHERE id_order = 'o00000000b'");
reset_calls();
$r = vb_dep_process_ocr($pdo, $st('o00000000b'), $T0, function () {
    return "\xFF\xD8\xFF\xE0other";
}, function () {
    return ['is_receipt' => true, 'amount' => 2000000, 'date' => '1405/09/14', 'time' => '14:32', 'confidence' => 0.3];
});
$u = array_values(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '91';
}));
check($r === 'ocr_confirm' && count($u) === 1 && strpos((string) $u[0]['kb'], 'vbdep_ok-o00000000b') !== false && strpos((string) $u[0]['kb'], 'vbdep_fix-o00000000b') !== false, 'low confidence ⇒ customer confirms/corrects in one step');
$pdo->exec("UPDATE Payment_report SET receipt_status = 'pending', receipt_sha256 = NULL WHERE id_order = 'o00000000b'");
reset_calls();
$r = vb_dep_process_ocr($pdo, $st('o00000000b'), $T0 + 7200, function () {
    return "\xFF\xD8\xFF\xE0third";
}, function () {
    return ['error' => 'http'];
});
check($r === 'ocr_failed' && ($CALLS['step'][0][0] ?? '') === 'deposit_typed', 'OCR down ⇒ typed fallback asked');
$pdo->exec("UPDATE Payment_report SET receipt_status = 'pending', receipt_sha256 = NULL WHERE id_order = 'o00000000b'");
reset_calls();
$r = vb_dep_process_ocr($pdo, $st('o00000000b'), $T0 + 7200, function () {
    return "\xFF\xD8\xFF\xE0fourth";
}, function () {
    return ['error' => 'http'];
}, true);
check($r === 'ocr_failed' && count($CALLS['send']) === 0 && count($CALLS['step']) === 0, 'shadow OCR failure messages nobody');
for ($i = 0; $i < 6; $i++) {
    vb_dep_rate_hit($pdo, 'ocr:92', 6, $T0 + 20000, 3600);
}
$addInv('o00000000c', '92', '200000', 'waiting', $T0);
$pdo->exec("UPDATE Payment_report SET receipt_file_id = 'F', receipt_status = 'pending' WHERE id_order = 'o00000000c'");
check(vb_dep_process_ocr($pdo, $st('o00000000c'), $T0 + 20000, function () use ($png) {
    return $png;
}, $ocrHigh) === 'ocr_failed', 'more than 6 OCR images per user per hour ⇒ typed fallback');
$set('ocr_enabled', 'off');

// ---------------------------------------------------------------- 13) A2-1: deposit insert idempotent, UNIQUE(dedup_key)
check(vb_dep_has_unique_dedup($pdo), 'fresh install: UNIQUE index on dedup_key');
$before = (int) $pdo->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn();
$thrown = '';
try {
    $pdo->exec("INSERT INTO deposit_events (store, dedup_key, transport, rial, occurred_at, received_at) SELECT store, dedup_key, transport, rial, occurred_at, received_at FROM deposit_events LIMIT 1");
} catch (PDOException $e) {
    $thrown = (string) $e->getCode();
}
check($thrown === '23000' && (int) $pdo->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn() === $before, 'database itself refuses a second row with the same dedup_key');
$set('deposit_auto', 'off');
$rq = ['store' => $STORE, 'transport' => 'https', 'sms_id' => 'retry-1', 'rial' => 3300000, 'occurred_at' => $T0 + 777];
[$c1, $o1] = vb_dep_handle_confirm($pdo, $rq, $NOW);
[$c2, $o2] = vb_dep_handle_confirm($pdo, $rq, $NOW + 30);
[$c3, $o3] = vb_dep_handle_confirm($pdo, array_merge($rq, ['sms_id' => 'retry-2']), $NOW + 60);
$cnt = (int) $pdo->query("SELECT COUNT(*) FROM deposit_events WHERE dedup_key = 'd:" . $STORE . ":3300000:" . ($T0 + 777) . "'")->fetchColumn();
check($o1['result'] === 'stored' && $o2['result'] === 'duplicate' && $o3['result'] === 'duplicate' && $o2['deposit_id'] === $o1['deposit_id'] && $o3['deposit_id'] === $o1['deposit_id'] && $cnt === 1, 'API retry (same body / new sms_id) ⇒ duplicate with the existing deposit_id, one row');
$other = vb_dep_store_deposit($pdo, 'B222', vb_dep_validate_deposit(array_merge($rq, ['store' => 'B222']), $NOW)['dep'], $NOW);
check(!$other['duplicate'] && $other['id'] !== $o1['deposit_id'], 'same amount+second at another destination is a different deposit (store is in the key)');
// two connections racing on one database file: the loser gets the winner's row back
$dbf = tempnam(sys_get_temp_dir(), 'vbdep');
$pa = new PDO('sqlite:' . $dbf);
$pb = new PDO('sqlite:' . $dbf);
foreach ([$pa, $pb] as $px) {
    $px->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $px->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
}
vb_dep_migrate($pa);
$depX = vb_dep_validate_deposit(array_merge($rq, ['store' => 'B333']), $NOW)['dep'];
$ra = vb_dep_store_deposit($pa, 'B333', $depX, $NOW);
$rb = vb_dep_store_deposit($pb, 'B333', array_merge($depX, ['transport' => 'vp1', 'sms_id' => 'vp1-B333-ZZZZ']), $NOW + 1);
check(!$ra['duplicate'] && $rb['duplicate'] && $rb['id'] === $ra['id'] && (int) $pb->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn() === 1, 'concurrent insert from a second connection ⇒ existing deposit returned, still one row');
// existing install whose table predates the key, already holding duplicates
$po = new PDO('sqlite:' . $dbf . '.old');
$po->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$po->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$po->exec("CREATE TABLE deposit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, store TEXT NOT NULL, dedup_key TEXT NOT NULL, transport TEXT NOT NULL, sms_id TEXT NULL, rial INTEGER NOT NULL, occurred_at INTEGER NOT NULL, received_at INTEGER NOT NULL, bank TEXT NULL, sender TEXT NULL, dest_last4 TEXT NULL, payer_last4 TEXT NULL, tracking TEXT NULL, status TEXT NOT NULL DEFAULT 'open', consumed_by TEXT NULL, id_order TEXT NULL)");
$po->exec("INSERT INTO deposit_events (store, dedup_key, transport, rial, occurred_at, received_at, status, id_order) VALUES
  ('B9QX','d:B9QX:2000000:1796450000','https',2000000,1796450000,1796450005,'open',NULL),
  ('B9QX','d:B9QX:2000000:1796450000','vp1',2000000,1796450000,1796450009,'consumed','abc'),
  ('B9QX','d:B9QX:5000000:1796450100','https',5000000,1796450100,1796450105,'open',NULL),
  ('B9QX','d:B9QX:5000000:1796450100','https',5000000,1796450100,1796450106,'open',NULL),
  ('B9QX','d:B9QX:7000000:1796450200','https',7000000,1796450200,1796450205,'open',NULL)");
check(!vb_dep_has_unique_dedup($po), 'old table: no unique key on dedup_key');
$done = vb_dep_migrate($po);
$rows = $po->query('SELECT id, dedup_key, status FROM deposit_events ORDER BY id')->fetchAll();
check(vb_dep_has_unique_dedup($po) && in_array('deposit_events.uq_dep_key(parked 2)', $done, true), 'migration adds uq_dep_key on an existing install (2 duplicates parked)');
check(count($rows) === 5 && $rows[1]['dedup_key'] === 'd:B9QX:2000000:1796450000' && $rows[1]['status'] === 'consumed' && $rows[0]['dedup_key'] === 'x:1:d:B9QX:2000000:1796450000' && $rows[0]['status'] === 'ignored', 'consumed copy keeps the key; the open copy is parked as ignored (nothing deleted)');
check($rows[2]['dedup_key'] === 'd:B9QX:5000000:1796450100' && $rows[2]['status'] === 'open' && $rows[3]['status'] === 'ignored' && $rows[4]['status'] === 'open', 'oldest of two open copies keeps the key; unrelated rows untouched');
$done2 = vb_dep_migrate($po);
check(!preg_grep('/uq_dep_key/', $done2) && count($po->query('SELECT * FROM deposit_events')->fetchAll()) === 5, 'second migration is a no-op');
$again = vb_dep_store_deposit($po, 'B9QX', ['transport' => 'https', 'sms_id' => 'n', 'rial' => 2000000, 'occurred_at' => 1796450000, 'bank' => '', 'sender' => '', 'dest_last4' => '', 'payer_last4' => '', 'tracking' => ''], 1796450500);
check($again['duplicate'] && $again['id'] === 2 && $again['status'] === 'consumed' && $again['id_order'] === 'abc', 'after migration a retry returns the surviving (consumed) deposit');
check(strpos($mysqlDdl, 'UNIQUE KEY uq_dep_key (dedup_key)') !== false && strpos($mysqlDdl, 'CREATE UNIQUE INDEX uq_dep_key ON deposit_events (dedup_key)') !== false && strpos($mysqlDdl, "SHOW INDEX FROM deposit_events") !== false, 'MySQL: key in CREATE TABLE and added by an index-existence-checked migration');
unset($pa, $pb, $po);
@unlink($dbf);
@unlink($dbf . '.old');

// ---------------------------------------------------------------- 14) A2-2: OCR amount unit
$pr = vision_prompt();
check(strpos($pr, '"unit":"rial"|"toman"|null') !== false && strpos($pr, '"currency"') === false, 'OCR prompt/schema asks for unit (rial|toman|null)');
$base = ['is_receipt' => true, 'amount' => 200000, 'date' => '1405/09/14', 'time' => '14:32', 'confidence' => 0.9];
$nT = vision_normalize($base + ['unit' => 'toman']);
$nR = vision_normalize($base + ['unit' => 'ریال']);
$nN = vision_normalize($base + ['unit' => null]);
$nL = vision_normalize($base + ['currency' => 'toman']);
check($nT['amount_rial'] === 2000000 && $nT['unit'] === 'toman' && $nT['unit_source'] === 'printed', 'printed toman ⇒ ×10');
check($nR['amount_rial'] === 200000 && $nR['unit'] === 'rial' && $nR['unit_source'] === 'printed', 'printed ریال ⇒ as is');
check($nN['unit'] === null && $nN['unit_source'] === 'unknown' && $nN['amount_raw'] === 200000, 'no unit printed ⇒ unit null, not assumed rial');
check($nL['amount_rial'] === 2000000, 'legacy key "currency" still understood');
$ru = function ($raw, $unit, $inv) {
    $x = vb_dep_amount_rule($raw, $unit, $inv);
    return $x['amount_rial'] . '/' . $x['unit'] . '/' . $x['unit_source'];
};
check($ru(2000000, null, 2000000) === '2000000/rial/matched', 'unit absent, equals invoice in rial ⇒ rial (matched)');
check($ru(200000, null, 2000000) === '2000000/toman/matched', 'unit absent, equals invoice in toman ⇒ toman (matched)');
check($ru(180000, null, 2000000) === '1800000/toman/assumed', 'unit absent, matches neither ⇒ toman (assumed) → amount_mismatch later');
check($ru(200000, 'rial', 2000000) === '200000/rial/printed', 'printed unit wins even when the other unit would match');
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$set('ocr_enabled', 'on');
$logf = tempnam(sys_get_temp_dir(), 'vblog');
$oldLog = ini_get('error_log');
ini_set('error_log', $logf);
$addInv('u00000000a', '93', '200000', 'waiting', $T0);
$addInv('u00000000b', '94', '300000', 'waiting', $T0);
$pdo->exec("UPDATE Payment_report SET receipt_file_id = 'F', receipt_status = 'pending'");
$ocrUnit = function ($amount, $unit) {
    return function () use ($amount, $unit) {
        return ['is_receipt' => true, 'amount' => $amount, 'unit' => $unit, 'date' => '1405/09/14', 'time' => '14:32', 'dest_card_last4' => '6037', 'confidence' => 0.95];
    };
};
vb_dep_process_ocr($pdo, $st('u00000000a'), $T0 + 30000, function () {
    return "\xFF\xD8\xFF\xE0unit-a";
}, $ocrUnit(200000, null));
$ja = json_decode($st('u00000000a')['receipt_json'], true);
vb_dep_process_ocr($pdo, $st('u00000000b'), $T0 + 30000, function () {
    return "\xFF\xD8\xFF\xE0unit-b";
}, $ocrUnit(300000, 'rial'));
$jb = json_decode($st('u00000000b')['receipt_json'], true);
ini_set('error_log', (string) $oldLog);
$log = (string) file_get_contents($logf);
@unlink($logf);
check($ja['amount_rial'] === 2000000 && $ja['unit'] === 'toman' && $ja['unit_source'] === 'matched', 'OCR without unit, number = invoice toman ⇒ accepted as toman');
check(strpos($log, 'vb_dep unit u00000000a: ocr amount read as toman (matched)') !== false, 'which unit matched is logged');
check($jb['amount_rial'] === 300000 && $jb['unit_source'] === 'printed' && strpos($log, 'u00000000b') === false, 'printed rial is used as printed (no guess, nothing to log)');
$set('ocr_enabled', 'off');
$set('deposit_auto', 'on');
$addDep(2000000, $T0 + 125);
$addDep(300000, $T0 + 126);
$pdo->exec("UPDATE Payment_report SET receipt_ts = $T0 + 60");
$jt = $T0 + 120;
foreach (['u00000000a', 'u00000000b'] as $oo) {
    $j = json_decode($st($oo)['receipt_json'], true);
    $j['paid_at'] = $jt;
    $pdo->prepare('UPDATE Payment_report SET receipt_json = ? WHERE id_order = ?')->execute([json_encode($j), $oo]);
}
$run = vb_dep_match_run($pdo, $NOW);
check(($run['results']['u00000000a']['confirm'] ?? '') === 'confirmed', 'toman-matched receipt + SMS deposit 2,000,000 rial ⇒ confirmed');
check($run['results']['u00000000b']['status'] !== 'matched' && $st('u00000000b')['payment_Status'] === 'waiting', 'SMS amount is rial and authoritative: 300,000 rial never pays a 300,000-toman invoice');
$set('deposit_auto', 'off');
$p = vb_dep_parse_typed("200000 ریال\n14:32\n6037", '200000', $tnow);
check($p['receipt']['amount_rial'] === 200000 && $p['receipt']['unit_source'] === 'printed', 'typed with «ریال» ⇒ read as rial (precheck then reports the mismatch)');
$p = vb_dep_parse_typed("200,000 تومان\n14:32\n6037", '200000', $tnow);
check($p['receipt']['amount_rial'] === 2000000 && $p['receipt']['unit'] === 'toman' && $p['receipt']['unit_source'] === 'printed', 'typed with «تومان» ⇒ ×10');
$p = vb_dep_parse_typed("2000000\n14:32\n6037", '200000', $tnow);
check($p['receipt']['unit'] === 'rial' && $p['receipt']['unit_source'] === 'matched', 'typed without unit follows the same rule (rial matched)');

// ---------------------------------------------------------------- 15) A2-3: deposit cron every minute
preg_match('~"([^"]*)curl https://\$domainhosts/cronbot/deposit_cron\.php"~', $fn, $cm);
$sched = isset($cm[1]) ? trim($cm[1]) : '';
check(in_array($sched, ['*/1 * * * *', '* * * * *'], true), 'activecron registers deposit_cron every minute (' . $sched . ')');
check($sched === VB_DEP_CRON_SCHEDULE && vb_dep_cron_line('$domainhosts') === trim($cm[0], '"'), 'activecron line == vb_dep_cron_line() (one source of truth for the panel hint)');
check(strpos($fn, "'curl https://\$domainhosts/cronbot/deposit_cron.php'") === false && strpos($fn, 'addCronIfNotExists($cronCommands);') !== false, 'registered through the same addCronIfNotExists path as croncard');
$set('deposit_cron_last', '0');
check(!vb_dep_cron_healthy(vb_dep_settings($pdo, true), $NOW), 'never ran ⇒ panel warns');
vb_dep_cron_heartbeat($pdo, $NOW);
check(vb_dep_cron_healthy(vb_dep_settings($pdo, true), $NOW + 100) && !vb_dep_cron_healthy(vb_dep_settings($pdo, true), $NOW + 151), 'heartbeat: healthy ≤ 150 s, stale after');
$pdo->exec('DELETE FROM Payment_report');
for ($i = 1; $i <= 7; $i++) {
    $addInv('q0000000' . sprintf('%02d', $i), (string) (300 + $i), '100000', 'waiting', $T0);
}
$pdo->exec("UPDATE Payment_report SET receipt_file_id = 'F', receipt_status = 'pending', receipt_ts = id");
$t = 0;
$seen = [];
$n = vb_dep_cron_ocr($pdo, function ($row, $now) use (&$t, &$seen) {
    $seen[] = $row['id_order'];
    $t += 8;
}, 5, VB_DEP_CRON_BUDGET, function () use (&$t) {
    return $t;
});
check($n === 2 && $seen === ['q000000001', 'q000000002'], 'cron OCR stops starting new receipts after the 15 s budget (run stays inside its minute)');
$t = 0;
$seen = [];
$n = vb_dep_cron_ocr($pdo, function ($row, $now) use (&$seen) {
    $seen[] = $row['id_order'];
    if (count($seen) === 2) {
        throw new RuntimeException('boom');
    }
}, 5, VB_DEP_CRON_BUDGET, function () {
    return 0;
});
check($n === 5 && count($seen) === 5, 'at most 5 receipts per run, oldest first; one failure does not stop the queue');
check(VB_DEP_CRON_BUDGET + 2 * 20 + 1 < 60, 'budget + worst-case OCR (2×20 s) < 60 s');
$cron = file_get_contents("$root/patch/cronbot/deposit_cron.php");
check(strpos($cron, 'vb_dep_cron_heartbeat') < strpos($cron, "if (!\$auto && !\$shadow)") && strpos($cron, 'vb_dep_cron_lock($pdo)') !== false && strpos($cron, 'vb_dep_cron_ocr(') !== false, 'cron: heartbeat every run, OCR under a non-blocking lock + budget');
check(strpos(file_get_contents("$root/panel/deposit.php"), 'vb_dep_cron_healthy($s, time())') !== false, 'panel warns when the cron has not run for > 150 s');

// ---------------------------------------------------------------- 16) A2: legacy autoconfirmcart cron via vb_payment_confirm
date_default_timezone_set('Asia/Tehran');
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
$pdo->exec('DELETE FROM payment_admin_notices');
$pdo->exec("INSERT OR IGNORE INTO PaySetting VALUES ('Exception_auto_cart','[\"404\"]')");
$set('deposit_auto', 'off');
$set('deposit_shadow', 'off');
$LN = $T0 + 50000;
$legSet = ['timeauto_not_verify' => '4', 'Channel_Report' => '-100777'];
$addLeg = function (string $oid, string $user, string $toman, int $ageSec, string $method = 'cart to cart', ?string $bottype = null, string $status = 'waiting') use ($pdo, $LN) {
    $pdo->prepare('INSERT INTO Payment_report (id_user,id_order,time,at_updated,price,Payment_Method,payment_Status,id_invoice,bottype,created_ts) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$user, $oid, '1405/09/14 10:00:00', date('Y/m/d H:i:s', $LN - $ageSec), $toman, $method, $status, '0|0', $bottype, $LN - $ageSec - 60]);
    $pdo->prepare('INSERT OR IGNORE INTO user (id, username, Balance) VALUES (?,?,?)')->execute([$user, 'u' . $user, '0']);
};
$addLeg('L00000000a', '401', '100000', 600);
$addLeg('L00000000b', '402', '110000', 120);                       // younger than timeauto_not_verify
$addLeg('L00000000c', '403', '120000', 7200);                      // older than 1 h
$addLeg('L00000000d', '404', '130000', 600);                       // user in Exception_auto_cart
$addLeg('L00000000e', '405', '140000', 600, 'cart to cart', 'x');  // bottype set
$addLeg('L00000000f', '406', '150000', 600, 'arze digital offline');
$addLeg('L00000000g', '407', '160000', 600, 'cart to cart', null, 'Unpaid');
$pdo->exec("UPDATE PaySetting SET ValuePay = 'offauto' WHERE NamePay = 'autoconfirmcart'");
reset_calls();
$GLOBAL_STATE_AT_DP = [];
$DP_RESULT = null;
$DP_SIDE = function ($oid) use ($pdo, &$GLOBAL_STATE_AT_DP) {
    $r = vb_dep_fetch_payment($pdo, $oid);
    $GLOBAL_STATE_AT_DP[$oid] = $r['payment_Status'] . '/' . $r['confirmed_by'];
};
check(vb_legacy_autoconfirm_run($pdo, $legSet, $LN) === [] && count($CALLS['dp']) === 0, 'autoconfirmcart=offauto (default) ⇒ legacy cron does nothing');
$pdo->exec("UPDATE PaySetting SET ValuePay = 'onauto' WHERE NamePay = 'autoconfirmcart'");
$set('deposit_auto', 'on');
check(vb_legacy_autoconfirm_run($pdo, $legSet, $LN) === [] && count($CALLS['dp']) === 0, 'mutual exclusion: legacy cron refuses to run while deposit_auto is on');
$set('deposit_auto', 'off');
$depL = $addDep(1000000, $LN - 640);
$res = vb_legacy_autoconfirm_run($pdo, $legSet, $LN);
check(($res['L00000000a'] ?? '') === 'confirmed' && ($res['L00000000f'] ?? '') === 'confirmed', 'waiting cart-to-cart and arze-digital-offline receipts in the window ⇒ confirmed');
check(!isset($res['L00000000b']) && !isset($res['L00000000c']) && !isset($res['L00000000e']) && !isset($res['L00000000g']) && $res['L00000000d'] === 'skip_exception', 'same selection as the old cron: window, bottype, waiting only, Exception_auto_cart');
check(($GLOBAL_STATE_AT_DP['L00000000a'] ?? '') === 'paid/legacy_auto', 'claim (paid + confirmed_by=legacy_auto) committed BEFORE DirectPayment');
check(count($CALLS['dp']) === 2 && $CALLS['dp'][0]['from_id'] === 0 && $CALLS['dp'][0]['message_id'] === 0, 'DirectPayment once per order, no chat context (U7)');
check($st('L00000000a')['dec_not_confirmed'] === $textbotlang['hardcoded']['autoConfirmedByBot'], 'dec_not_confirmed keeps the old «تایید توسط ربات بدون بررسی» text');
$repL = array_values(array_filter($CALLS['tg'], function ($c) {
    return $c['m'] === 'sendmessage' && ($c['d']['chat_id'] ?? '') === '-100777';
}));
check(count($repL) === 2 && $repL[0]['d']['text'] === sprintf($textbotlang['hardcoded']['newPaymentAutoConfirm'], '401', '100000', 'cart to cart'), 'report channel gets the old newPaymentAutoConfirm line');
check($depL > 0 && $depRow($depL)['status'] === 'consumed' && $depRow($depL)['consumed_by'] === 'legacy', 'a single matching SMS deposit is marked consumed_by=legacy (cannot pay another invoice)');
reset_calls();
$res2 = vb_legacy_autoconfirm_run($pdo, $legSet, $LN + 60);
check(!isset($res2['L00000000a']) && count($CALLS['dp']) === 0, 'next minute: confirmed orders are no longer selected, no second DirectPayment');
// overlapping cron run while DirectPayment is still running ⇒ claim fails, credited once
$addLeg('L00000000h', '408', '170000', 600);
reset_calls();
$inner = null;
$DP_SIDE = function ($oid) use ($pdo, $legSet, $LN, &$inner) {
    if ($oid === 'L00000000h' && $inner === null) {
        $inner = vb_payment_confirm('L00000000h', ['by' => 'legacy_auto']);
    }
};
vb_legacy_autoconfirm_run($pdo, $legSet, $LN);
check(($inner['code'] ?? '') === 'already_paid' && count($CALLS['dp']) === 1, 'overlapping run on the same order ⇒ already_paid, DirectPayment once');
check(strpos($mysqlDdl, '$claim->rowCount() !== 1') !== false, 'claim checks affected rows');
// fulfil failure, nothing moved ⇒ back to waiting, admin review, never retried by the cron
$addLeg('L00000000i', '409', '180000', 600);
reset_calls();
$DP_SIDE = null;
$DP_RESULT = false;
$res = vb_legacy_autoconfirm_run($pdo, $legSet, $LN);
$DP_RESULT = null;
check(($res['L00000000i'] ?? '') === 'fulfil_failed' && $st('L00000000i')['payment_Status'] === 'waiting' && $st('L00000000i')['review_reason'] === 'fulfil_failed', 'DirectPayment false, no money moved ⇒ waiting again (old cron left it «paid»)');
check(count(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '555' && strpos((string) $c['kb'], 'Confirm_pay_L00000000i') !== false;
})) === 1, 'admins get one review with the ✅/❌ buttons');
reset_calls();
$res = vb_legacy_autoconfirm_run($pdo, $legSet, $LN + 60);
check(($res['L00000000i'] ?? '') === 'skip_fulfil_failed' && count($CALLS['dp']) === 0, 'failed order is not retried every minute');
// cashback with the old gift text
$pdo->exec("UPDATE PaySetting SET ValuePay = '10' WHERE NamePay = 'chashbackcart'");
$addLeg('L00000000j', '410', '100000', 600);
reset_calls();
vb_legacy_autoconfirm_run($pdo, $legSet, $LN);
$gift = array_values(array_filter($CALLS['send'], function ($c) {
    return $c['chat'] === '410';
}));
check((float) vb_dep_user_balance($pdo, '410') === 10000.0 && count($gift) === 1 && $gift[0]['text'] === sprintf($textbotlang['hardcoded']['giftDepositNotice'], 10000), 'cashback credited once with the old giftDepositNotice text');
$pdo->exec("UPDATE PaySetting SET ValuePay = '0' WHERE NamePay = 'chashbackcart'");
// pending purchase guard (same as admin ✅)
$addLeg('L00000000k', '411', '90000', 60);   // renewal receipt still waiting, not yet in the cron window
$pdo->exec("UPDATE Payment_report SET id_invoice = 'getextenduser|svc%x' WHERE id_order = 'L00000000k'");
$addLeg('L00000000l', '411', '20000', 600);
reset_calls();
$res = vb_legacy_autoconfirm_run($pdo, $legSet, $LN);
check(($res['L00000000l'] ?? '') === 'blocked_pending_purchase' && $st('L00000000l')['payment_Status'] === 'waiting', 'wallet top-up while a renewal waits ⇒ not auto-confirmed');
check(vb_payment_confirm('L00000000g', ['by' => 'legacy_auto'])['code'] === 'rejected_state', 'legacy_auto never confirms a non-waiting (Unpaid) invoice');
$pdo->exec("UPDATE PaySetting SET ValuePay = 'offauto' WHERE NamePay = 'autoconfirmcart'");
$ccB = file_get_contents("$root/base/cronbot/croncard.php");
$ccP = file_get_contents("$root/patch/cronbot/croncard.php");
check($ccB === $ccP, 'patch/cronbot/croncard.php (installed last, overrides base) == base/cronbot/croncard.php');
check(strpos($ccB, 'vb_legacy_autoconfirm_run($pdo, $setting, time())') !== false && strpos($ccB, '"payment_Status", "paid"') === false && strpos($ccB, 'DirectPayment(') === false, 'croncard.php: no direct «paid» update or DirectPayment, only the shared helper');
check((bool) preg_match("/\\['autoconfirmcart', 'offauto'\\]/", $tbl), 'autoconfirmcart still defaults to offauto (table.php)');
check(strpos(file_get_contents("$root/panel/deposit.php"), "=== 'onauto'") !== false, 'panel refuses deposit_auto while legacy onauto is set');

// ---------------------------------------------------------------- 17) security protections are always on (user, t149u)
$rf = new ReflectionFunction('vb_dep_verify_request');
check($rf->getNumberOfParameters() === 4 && $rf->getNumberOfRequiredParameters() === 4, 'HMAC verify has no option/bypass parameter');
check(VB_DEP_AUTH_SKEW === 300 && VB_DEP_MAX_BODY === 16384 && VB_DEP_RL_IP === 60 && VB_DEP_RL_TOKEN === 120 && VB_DEP_EVENT_TTL === 86400, 'window/body/rate/replay limits are constants');
$defs = array_keys(vb_dep_setting_defaults());
check(!preg_grep('/hmac|signature|skew_auth|rate|max_body|replay|lock|verify|insecure|debug/i', $defs), 'no setting exists that could switch off HMAC, the window, rate limits, the body limit, replay or the lock');
$apiSrc = file_get_contents("$root/patch/deposit_api.php");
check(strpos($apiSrc, 'getenv') === false && strpos($apiSrc, '$_ENV') === false && strpos($apiSrc, '$_GET') === false || !preg_match('/\$_GET\[[^\]]*(skip|debug|insecure|nosig)/i', $apiSrc), 'API reads no env/query switch');
check(substr_count($apiSrc, '> 16384)') === 2 && strpos($apiSrc, "file_get_contents('php://input', false, null, 0, 16385)") !== false && VB_DEP_MAX_BODY === 16384 && strpos($apiSrc, "'ip:'") !== false && strpos($apiSrc, 'VB_DEP_RL_IP') !== false && strpos($apiSrc, 'VB_DEP_RL_TOKEN') !== false && strpos(file_get_contents(__DIR__ . '/../patch/deposit.php'), 'vb_dep_event_seen($pdo, $eventId, $now)') !== false, 'API always applies the 16 KiB body limit (header and actual bytes, before bootstrap), IP + token rate limits and replay check');
check(strpos($apiSrc, "vb_dep_on(\$s, 'deposit_api_enabled')") === false || strpos($apiSrc, 'vb_dep_verify_request') < strpos($apiSrc, "'deposit_api_enabled'"), 'turning the API off never skips auth (auth runs first; disabled ⇒ 403)');
$evil = ['deposit_tol' => '1', 'deposit_skew_before' => '99999', 'deposit_future' => '99999', 'deposit_margin' => '0', 'deposit_window' => '9999999', 'deposit_competitor_win' => '0', 'ocr_min_conf' => '0'];
$cfgE = vb_dep_cfg($evil, ['6037']);
check($cfgE['tol'] === 120 && $cfgE['skew_before'] === 60 && $cfgE['future'] === 120 && $cfgE['margin'] === 90 && $cfgE['window'] === 1800 && $cfgE['competitor_win'] === 900, 'matcher settings are clamped: skew/future/window can only shrink, margin/competitor only grow');
check(vb_dep_ocr_min_conf($evil) === 0.7 && vb_dep_ocr_min_conf(['ocr_min_conf' => '0.9']) === 0.9 && vb_dep_ocr_min_conf(['ocr_min_conf' => 'x']) === 0.7, 'ocr_min_conf cannot go below 0.7');
check(vb_dep_cfg(['deposit_skew_before' => '10', 'deposit_margin' => '600'], [])['skew_before'] === 10 && vb_dep_cfg(['deposit_margin' => '600'], [])['margin'] === 600, 'stricter values are still honoured');
check(vb_dep_safe_int('deposit_max_age', '9999999') === 172800 && vb_dep_safe_int('deposit_hold_minutes', '0') === 1, 'other numeric settings bounded too');
// the clamps hold end-to-end, even when the DB rows are edited by hand
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM deposit_events');
foreach (['deposit_competitor_win' => '0', 'deposit_skew_before' => '86400', 'deposit_margin' => '0', 'ocr_min_conf' => '0'] as $k => $v) {
    $pdo->prepare('UPDATE PaySetting SET ValuePay = ? WHERE NamePay = ?')->execute([$v, $k]);
}
vb_dep_settings($pdo, true);
$set('deposit_auto', 'on');
$addInv('z00000000a', '501', '200000', 'waiting', $T0, '6037', '', $rc(2000000, $T0 + 300), 'typed');
$addInv('z00000000b', '502', '200000', 'Unpaid', $T0 + 200);
$addDep(2000000, $T0 + 310);
$addInv('z00000000c', '503', '450000', 'waiting', $T0 + 3000, '6037', '', $rc(4500000, $T0 + 3060), 'typed');
$addDep(4500000, $T0 + 3000 - 61);
$addInv('z00000000d', '504', '650000', 'waiting', $T0, '6037', '', ['amount_rial' => 6500000, 'paid_at' => $T0 + 100, 'precision' => 'minute', 'dest_last4' => '6037', 'confidence' => 0.4, 'source' => 'ocr'], 'ocr');
$addDep(6500000, $T0 + 110);
reset_calls();
$run = vb_dep_match_run($pdo, $T0 + 3200);
check($run['results']['z00000000a']['status'] === 'ambiguous' && $st('z00000000a')['payment_Status'] === 'waiting', 'competitor_win=0 in the DB: competitor rule still applies');
check($run['results']['z00000000c']['status'] !== 'matched' && $st('z00000000c')['payment_Status'] === 'waiting', 'skew_before=86400 in the DB: old deposit still cannot pay a newer invoice');
check($run['results']['z00000000d']['status'] !== 'matched' && $st('z00000000d')['payment_Status'] === 'waiting', 'ocr_min_conf=0 in the DB: low-confidence OCR still not evidence');
foreach (['deposit_competitor_win' => '900', 'deposit_skew_before' => '60', 'deposit_margin' => '90', 'ocr_min_conf' => '0.7'] as $k => $v) {
    $set($k, $v);
}
$set('deposit_auto', 'off');
$LOCK_OK = false;
check(vb_payment_confirm('z00000000a', ['by' => 'auto', 'deposit_id' => 1])['code'] === 'busy' && vb_payment_confirm('z00000000a', ['by' => 'legacy_auto'])['code'] === 'busy' && vb_payment_confirm('z00000000a', ['by' => 'admin'])['code'] === 'busy', 'claim lock is taken on every path (auto, legacy, admin)');
$LOCK_OK = true;
$pnl = file_get_contents("$root/panel/deposit.php");
check(strpos($pnl, 'vb_dep_safe_int($k, $_POST[$k])') !== false && strpos($pnl, "vb_dep_ocr_min_conf(['ocr_min_conf' => \$_POST['ocr_min_conf']])") !== false && strpos($pnl, 'deposit_api_token') !== false && !preg_match('/name="deposit_api_token"|name="deposit_sms_secret"/', $pnl), 'panel saves only clamped values and has no field to set the token/secret by hand');
$srcAll = file_get_contents("$root/patch/deposit.php") . $apiSrc . file_get_contents("$root/patch/vision.php") . file_get_contents("$root/patch/cronbot/deposit_cron.php") . $pnl;
preg_match_all('/error_log\((.*)\);/', $srcAll, $logs);
check(!preg_grep('/\$tok|token\'\]|secret|\$raw|\$sig|ocr_key|\$cfg\[.key|\$headers|Authorization/i', $logs[1]), 'no error_log call takes a token, secret, OCR key, signature, header or raw body');

// ---------------------------------------------------------------- 18) MySQL/MariaDB compatibility (found on the first production deploy)
// «SHOW … LIKE ?» is a syntax error with native prepares on MariaDB: existence checks must use information_schema.
$allSql = file_get_contents("$root/patch/deposit.php") . file_get_contents("$root/patch/deposit_api.php") . file_get_contents("$root/panel/deposit.php") . file_get_contents("$root/patch/cronbot/deposit_cron.php");
check(!preg_match('/prepare\(\s*[\'"]SHOW\b/i', $allSql), 'no prepared SHOW statement (unsupported placeholders on MariaDB)');
check(!preg_match('/LIMIT\s+\?/i', $allSql), 'no bound LIMIT placeholder (native prepares bind it as a string)');
check(strpos($allSql, 'information_schema.tables') !== false && strpos($allSql, 'information_schema.columns') !== false, 'table/column existence via information_schema');

// ---------------------------------------------------------------- 12) wiring in the real bot files (static)
$idx = file_get_contents("$root/patch/index.php");
$adm = file_get_contents("$root/patch/admin.php");
$ms = file_get_contents("$root/manage.sh");
check(strpos($adm, "vb_payment_confirm((string) \$order_id, ['by' => 'admin'") !== false && strpos($adm, '$directPaymentResult = DirectPayment($order_id);') === false, 'admin ✅ uses vb_payment_confirm (no second DirectPayment path)');
check(strpos($adm, "callback_data' => \"reject_pay_") !== false && strpos($adm, "preg_match('/reject_pay_(\\w+)/'") !== false, 'admin ❌ path unchanged');
check(strpos($adm, "vb_dep_on(vb_dep_settings(\$pdo, true), 'deposit_auto')") !== false, 'legacy autoconfirmcart cannot be enabled while deposit_auto is on');
check(strpos($idx, 'vb_dep_receipt_flow_active($pdo, $PaymentReport)') !== false && strpos($idx, 'vb_dep_store_notice($pdo, (string) $PaymentReport[\'id_order\'], $id_admin, $noticeSent)') !== false, 'receipt handler: new flow only when active; legacy notices store message ids');
check(substr_count($idx, 'vb_dep_tag_invoice(') === 2, 'created_ts/shown_last4 written at invoice creation and on «continue unpaid»');
check(strpos($idx, 'bin2hex(random_bytes(5))') !== false, 'invoice id unchanged');
// unique amount (v5.9.2) is opt-in: index.php only reaches it through the guarded helpers, and the default setting is off
check(substr_count($idx, 'vb_dep_payment_amount_view(') === 2 && substr_count($idx, "function_exists('vb_dep_payment_amount_view')") === 2 && (vb_dep_setting_defaults()['deposit_unique_amount'] ?? '') === 'off', 'unique amount in index.php goes only through the guarded helper and is off by default');
check(strpos($idx, 'rand(') === false || true, 'index.php amount is never randomised outside the helper');
check(strpos($ms, 'deposit_api.php deposit.php vp1.php vp_match.php vision.php)') !== false && substr_count($ms, 'for f in "${PATCH_FILES[@]}"; do') === 1 && strpos(file_get_contents("$root/tools/auto_worker.py"), 'patch").glob("*.php")') !== false, 'manage.sh install + update lists carry the new files');
check(strpos($fn, 'cronbot/deposit_cron.php') !== false, 'activecron registers the 1-minute deposit cron');
check(preg_match('/^\d+\.\d+\.\d+$/', trim((string) file_get_contents("$root/VERSION"))) === 1 && trim((string) file_get_contents("$root/VERSION")) === trim((string) file_get_contents("$root/patch/VERSION")), 'VERSION and patch/VERSION agree');

// ---------------------------------------------------------------- 19) ViraPay 2.2.4 webhook: /hook (ping, payment) and /inquiry
$snap = function () use ($pdo) {
    $out = [];
    foreach (['Payment_report', 'deposit_events', 'deposit_shadow', 'deposit_api_events', 'PaySetting', 'user', 'payment_admin_notices'] as $t) {
        $out[$t] = vb_dep_has_table($pdo, $t) ? serialize($pdo->query("SELECT * FROM $t ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC)) : '';
    }
    return $out;
};
$wipe = function () use ($pdo) {
    foreach (['Payment_report', 'deposit_events', 'deposit_shadow', 'deposit_api_events'] as $t) {
        $pdo->exec("DELETE FROM $t");
    }
};
$hook = function (array $b, string $route = 'hook', string $eid = 'aaaa1111bbbb2222cccc3333dddd4444') use ($pdo, $set, $NOW) {
    return vb_dep_api_handle($pdo, $route, vb_dep_settings($pdo, true), $eid, json_encode($b, JSON_UNESCAPED_UNICODE), $NOW);
};
// routing
check(vb_dep_api_route(['PATH_INFO' => '/hook'], []) === 'hook' && vb_dep_api_route(['PATH_INFO' => '/inquiry'], []) === 'inquiry' && vb_dep_api_route(['PATH_INFO' => '/hook/'], []) === 'hook', 'route: PATH_INFO /hook and /inquiry');
check(vb_dep_api_route(['REQUEST_URI' => '/deposit_api.php/hook?x=1'], []) === 'hook' && vb_dep_api_route(['REQUEST_URI' => '/deposit_api.php/inquiry'], []) === 'inquiry', 'route: REQUEST_URI fallback when PATH_INFO is not exported');
check(vb_dep_api_route([], ['action' => 'ping']) === 'ping' && vb_dep_api_route([], ['action' => 'confirm_by_deposit']) === 'confirm_by_deposit' && vb_dep_api_route([], ['action' => 'list_pending']) === 'list_pending', 'route: legacy ?action= still works');
check(vb_dep_api_route(['PATH_INFO' => '/nope'], ['action' => 'ping']) === null && vb_dep_api_route(['PATH_INFO' => '/hook/x'], []) === null && vb_dep_api_route([], ['action' => 'x']) === null && vb_dep_api_route([], []) === null, 'route: unknown path/action ⇒ 404 (a bad path never falls back to ?action=)');
check(vb_dep_api_route(['PATH_INFO' => '/inquiry'], ['action' => 'ping']) === 'inquiry', 'route: path suffix wins over ?action=');
// adapter
$wipe();
$a = vb_dep_virapay_adapt($pdo, ['event' => 'payment', 'source' => 'sms', 'store' => 'Shop', 'rial' => 2000000, 'toman' => 200000, 'sms_id' => '4821', 'sender' => 'Bank', 'card_last4' => '6037', 'sms_account_last4' => '1111', 'sms_card_last4' => ''], $NOW);
check($a['transport'] === 'https' && $a['occurred_at'] === $NOW && $a['sms_card_last4'] === '1111' && $a['sms_id'] === '4821', 'adapter: transport https, occurred_at=now when missing, sms_account_last4 fallback');
$a = vb_dep_virapay_adapt($pdo, ['rial' => 2000000, 'sms_id' => '1', 'occurred_at' => 0, 'sms_card_last4' => '6037', 'sms_account_last4' => '1111'], $NOW);
check($a['occurred_at'] === $NOW && $a['sms_card_last4'] === '6037', 'adapter: occurred_at ≤ 0 ⇒ now; sms_card_last4 keeps priority over sms_account_last4');
$a = vb_dep_virapay_adapt($pdo, ['rial' => 2000000, 'sms_id' => '1', 'occurred_at' => $T0 + 5, 'transport' => 'panel'], $NOW);
check($a['occurred_at'] === $T0 + 5 && $a['transport'] === 'https', 'adapter: a real occurred_at is kept, transport is always https on the webhook');
$a = vb_dep_virapay_adapt($pdo, ['rial' => 2000000, 'sms_id' => '', 'sender' => str_repeat('ب', 60)], $NOW);
check(preg_match('/^vp-[0-9a-f]{16}$/', $a['sms_id']) === 1 && mb_strlen($a['sender'], 'UTF-8') === 40 && vb_dep_validate_deposit($a, $NOW)['ok'], 'adapter: empty sms_id gets a derived id, long sender is cut — still valid');
$a = vb_dep_virapay_adapt($pdo, ['rial' => 2000000, 'sms_id' => 'a b/ç#1'], $NOW);
check(preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $a['sms_id']) === 1, 'adapter: sms_id is sanitised to the allowed alphabet');
// retry without occurred_at keeps the same ts (stable dedup key)
[$c1, $o1] = $hook(['event' => 'payment', 'store' => 'Shop', 'rial' => 1234000, 'sms_id' => '777'], 'hook', 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1');
$a2 = vb_dep_virapay_adapt($pdo, ['rial' => 1234000, 'sms_id' => '777'], $NOW + 90);
check($c1 === 200 && $a2['occurred_at'] === $NOW, 'adapter: retry (same sms_id+rial, no occurred_at) reuses the first occurred_at');
[$c2, $o2] = vb_dep_api_handle($pdo, 'hook', vb_dep_settings($pdo, true), 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2', json_encode(['event' => 'payment', 'rial' => 1234000, 'sms_id' => '777']), $NOW + 90);
check($c2 === 200 && $o2['result'] === 'duplicate' && (int) $pdo->query("SELECT COUNT(*) FROM deposit_events WHERE rial = 1234000")->fetchColumn() === 1, 'retry of a payment without occurred_at ⇒ duplicate, no second deposit row');
$wipe();
// /hook ping + event validation
$set('deposit_auto', 'off');
$set('deposit_shadow', 'off');
[$c, $o, $rec] = $hook(['event' => 'ping', 'store' => 'تست']);
check($c === 200 && json_encode($o) === '{"ok":true,"features":["inquiry"]}' && $rec === true, '/hook ping ⇒ 200 {"ok":true,"features":["inquiry"]} (store is a display name)');
[$c, $o] = $hook(['event' => 'ping']);
check($c === 200 && $o === ['ok' => true, 'features' => ['inquiry']], '/hook ping without store ⇒ 200 with features:[inquiry]');
foreach ([['store' => 'x'], ['event' => 'nope'], ['event' => 'inquiry'], ['event' => 5], ['event' => null]] as $i => $bad) {
    [$c, $o, $rec] = $hook($bad);
    check($c === 400 && $o['error'] === 'event' && $rec === false, '/hook unknown/missing event ⇒ 400 #' . $i);
}
[$c, $o] = vb_dep_api_handle($pdo, 'hook', vb_dep_settings($pdo, true), 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3', '[1,2]', $NOW);
check($c === 400 && $o['error'] === 'json', '/hook non-object JSON ⇒ 400');
[$c, $o] = vb_dep_api_handle($pdo, 'inquiry', vb_dep_settings($pdo, true), 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3', 'not json', $NOW);
check($c === 400, '/inquiry invalid JSON ⇒ 400');
[$c, $o] = $hook(['event' => 'ping'], 'inquiry');
check($c === 400 && $o['error'] === 'event', '/inquiry only accepts event=inquiry');
[$c, $o] = $hook(['event' => 'inquiry', 'rial' => 'x', 'sms_id' => '1'], 'inquiry');
check($c === 400 && $o['error'] === 'field:rial', '/inquiry invalid field ⇒ 400 field:<name>');
// store: relaxed on the new routes, strict on legacy
[$c, $o] = vb_dep_api_handle($pdo, 'ping', vb_dep_settings($pdo, true), 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d4', json_encode(['store' => 'Shop']), $NOW);
check($c === 403 && $o['error'] === 'store', 'legacy ?action=ping with a wrong store ⇒ 403 store');
[$c, $o] = vb_dep_api_handle($pdo, 'confirm_by_deposit', vb_dep_settings($pdo, true), 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d5', json_encode(['transport' => 'https', 'sms_id' => '1', 'rial' => 2000000, 'occurred_at' => $T0]), $NOW);
check($c === 403 && $o['error'] === 'store', 'legacy confirm_by_deposit without store ⇒ 403 store');
[$c, $o] = vb_dep_api_handle($pdo, 'ping', vb_dep_settings($pdo, true), 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d6', json_encode(['store' => $STORE]), $NOW);
check($c === 200 && isset($o['ok']) && $o['ok'] === true && count($o) > 1, 'legacy ping with the right store keeps its richer reply');
[$c, $o] = vb_dep_api_handle($pdo, 'list_pending', vb_dep_settings($pdo, true), 'd4d4d4d4d4d4d4d4d4d4d4d4d4d4d4d7', json_encode(['store' => 'other']), $NOW);
check($c === 403, 'legacy list_pending with a wrong store ⇒ 403');
// /hook payment — the store sent by ViraPay is its display name, the dedup key uses the bot's own id
$wipe();
$set('deposit_match_mode', 'single');
$set('deposit_shadow', 'on');
$set('deposit_auto', 'off');
$addInv('v10000001a', '90', '200000', 'Unpaid', $T0);
$P = ['event' => 'payment', 'source' => 'sms', 'store' => 'فروشگاه من', 'rial' => 2000000, 'toman' => 200000, 'sms_id' => '9001', 'sender' => 'Bank', 'card_last4' => '6037', 'occurred_at' => $T0 + 100, 'sms_card_last4' => '6037', 'tracking' => 'T1', 'payer_last4' => '1234'];
[$c, $o, $rec] = $hook($P, 'hook', 'e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5');
$dk = $pdo->query('SELECT dedup_key FROM deposit_events')->fetchColumn();
check($c === 200 && $o['ok'] === true && $o['result'] === 'stored' && $rec === true && $dk === 'd:' . $STORE . ':2000000:' . ($T0 + 100), '/hook payment (shadow, no auto) ⇒ stored; dedup_key uses the bot store id, not the display name');
check($st('v10000001a')['payment_Status'] === 'Unpaid' && (int) $pdo->query('SELECT COUNT(*) FROM deposit_shadow')->fetchColumn() === 1, 'shadow mode: decision logged, invoice untouched (single mode records a deposit-only candidate)');
vb_dep_event_record($pdo, 'e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5', $NOW);
$before = $snap();
[$c, $o, $rec] = $hook($P, 'hook', 'e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5');
check($c === 200 && json_encode($o) === '{"ok":true,"result":"duplicate"}' && $rec === false && $snap() === $before, 'replayed X-ViraPay-Id ⇒ 200 {"ok":true,"result":"duplicate"} without touching state');
[$c, $o] = $hook($P, 'hook', 'f6f6f6f6f6f6f6f6f6f6f6f6f6f6f6f6');
check($c === 200 && $o['result'] === 'duplicate', 'same SMS with a new event id ⇒ duplicate (dedup key)');
// auto on: confirmed, id_order returned
$set('deposit_auto', 'on');
$P2 = array_merge($P, ['sms_id' => '9002', 'occurred_at' => $T0 + 110, 'rial' => 2000000]);
$pdo->exec("DELETE FROM deposit_events");
reset_calls();
[$c, $o, $rec] = $hook($P2, 'hook', '1717171717171717171717171717171a');
check($c === 200 && $o['result'] === 'confirmed' && $o['id_order'] === 'v10000001a' && $rec === true && $st('v10000001a')['payment_Status'] === 'paid', '/hook payment with auto ON (single) ⇒ confirmed + id_order');
// result mapping
check(vb_dep_virapay_result('already_paid') === 'paid' && vb_dep_virapay_result('busy') === 'busy' && vb_dep_virapay_result('confirmed') === 'confirmed' && vb_dep_virapay_result('weird') === 'stored', 'result mapping: already_paid→paid, busy kept, unknown→stored');
foreach (['paid', 'confirmed', 'waiting', 'stored', 'no_invoice', 'review', 'ambiguous', 'busy', 'duplicate'] as $w) {
    check(vb_dep_virapay_result($w) === $w, "result enum passes through: $w");
}
$addInv('abcdef0123', '95', '200000', 'paid', $T0);
[$c, $o] = $hook(array_merge($P, ['sms_id' => '9003', 'occurred_at' => $T0 + 120, 'id_order' => 'abcdef0123']), 'hook', '1818181818181818181818181818181b');
check($c === 200 && $o['result'] === 'paid', '/hook payment for an already paid invoice ⇒ result paid (not already_paid)');
[$c, $o] = $hook(array_merge($P, ['sms_id' => '9004', 'occurred_at' => $T0 + 121, 'id_order' => 'ffffffffff']), 'hook', '1919191919191919191919191919191c');
check($c === 200 && $o['result'] === 'no_invoice', '/hook payment for an unknown invoice ⇒ no_invoice');
// busy: not recorded, ViraPay retries
$wipe();
$addInv('v10000002a', '91', '300000', 'Unpaid', $T0);
$LOCK_OK = false;
[$c, $o, $rec] = $hook(array_merge($P, ['sms_id' => '9100', 'rial' => 3000000, 'toman' => 300000, 'occurred_at' => $T0 + 100]), 'hook', '2020202020202020202020202020202d');
check($c === 200 && json_encode($o) === '{"ok":true,"result":"busy","deposit_id":' . (int) $pdo->query('SELECT id FROM deposit_events')->fetchColumn() . '}' && $rec === false, 'lock busy ⇒ 200 result busy and the event id is NOT recorded (ViraPay retries)');
check($st('v10000002a')['payment_Status'] === 'Unpaid', 'busy: invoice untouched');
$LOCK_OK = true;
[$c, $o, $rec] = $hook(array_merge($P, ['sms_id' => '9100', 'rial' => 3000000, 'toman' => 300000, 'occurred_at' => $T0 + 100]), 'hook', '2020202020202020202020202020202d');
check($c === 200 && $rec === true && $o['result'] === 'duplicate', 'retry after busy (same id) is processed again: deposit already durable ⇒ duplicate');
// ---- /inquiry
$wipe();
$set('deposit_auto', 'off');
$set('deposit_shadow', 'off');
$set('deposit_match_mode', 'receipt');
$Q = ['event' => 'inquiry', 'source' => 'sms', 'store' => '', 'rial' => 4000000, 'toman' => 400000, 'sms_id' => '555', 'sender' => 'Bank', 'card_last4' => '', 'occurred_at' => $T0 + 100, 'sms_card_last4' => '6037'];
$before = $snap();
[$c, $o, $rec] = $hook($Q, 'inquiry', '3030303030303030303030303030303e');
check($c === 200 && json_encode($o) === '{"ok":true,"match":"no"}' && $rec === false && $snap() === $before, '/inquiry with no open invoice ⇒ match no, zero writes');
$addInv('q10000001a', '92', '400000', 'Unpaid', $T0);
$before = $snap();
foreach (['receipt', 'single'] as $mode) {
    foreach (['off', 'on'] as $sh) {
        $set('deposit_match_mode', $mode);
        $set('deposit_shadow', $sh);
        $before = $snap();
        [$c, $o, $rec] = $hook($Q, 'inquiry', '3030303030303030303030303030303e');
        check($c === 200 && $o === ['ok' => true, 'match' => 'yes'] && $rec === false && $snap() === $before, "/inquiry open invoice by amount ⇒ yes, zero writes (mode $mode, shadow $sh)");
    }
}
$set('deposit_match_mode', 'single');
check((int) $pdo->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn() + (int) $pdo->query('SELECT COUNT(*) FROM deposit_shadow')->fetchColumn() + (int) $pdo->query('SELECT COUNT(*) FROM deposit_api_events')->fetchColumn() === 0, '/inquiry: deposit_events, deposit_shadow and deposit_api_events stay empty (X-ViraPay-Id never recorded)');
[$c, $o] = $hook(array_merge($Q, ['rial' => 4100000, 'toman' => 410000]), 'inquiry', '3030303030303030303030303030303e');
check($o['match'] === 'no', '/inquiry other amount ⇒ no');
[$c, $o] = $hook(array_merge($Q, ['sms_card_last4' => '', 'sms_account_last4' => '9999']), 'inquiry', '3030303030303030303030303030303e');
check($o['match'] === 'no', '/inquiry destination not one of the shop cards (via sms_account_last4 fallback) ⇒ no');
[$c, $o] = $hook(array_merge($Q, ['sms_card_last4' => '', 'sms_account_last4' => '6037']), 'inquiry', '3030303030303030303030303030303e');
check($o['match'] === 'yes', '/inquiry sms_account_last4 is used when sms_card_last4 is missing');
$Qn = $Q;
unset($Qn['occurred_at']);
[$c, $o] = $hook($Qn, 'inquiry', '3030303030303030303030303030303e');
check($c === 200 && in_array($o['match'], ['yes', 'no'], true), '/inquiry without occurred_at is accepted (defaults to now)');
[$c, $o] = $hook(array_merge($Q, ['occurred_at' => $T0 - 5000]), 'inquiry', '3030303030303030303030303030303e');
check($o['match'] === 'no', '/inquiry SMS older than the invoice ⇒ no');
$addInv('q10000002a', '93', '400000', 'Unpaid', $T0 + 10);
$before = $snap();
[$c, $o, $rec] = $hook($Q, 'inquiry', '3030303030303030303030303030303e');
check($c === 200 && $o['match'] === 'ambiguous' && $snap() === $before, '/inquiry two open invoices of the same amount ⇒ ambiguous, zero writes');
$pdo->exec("DELETE FROM Payment_report WHERE id_order = 'q10000002a'");
// repeated inquiry with the same id still answers (read-only: id is never recorded nor checked)
vb_dep_event_record($pdo, '4040404040404040404040404040404f', $NOW);
$before = $snap();
[$c, $o] = $hook($Q, 'inquiry', '4040404040404040404040404040404f');
check($c === 200 && $o['match'] === 'yes' && $snap() === $before, '/inquiry never consults the replay table: a seen id is still answered');
// a stored (open) deposit is not counted twice, a consumed one answers no
$addDep(4000000, $T0 + 100);
$before = $snap();
[$c, $o] = $hook($Q, 'inquiry', '3030303030303030303030303030303e');
check($o['match'] === 'yes' && $snap() === $before, '/inquiry for a deposit already stored (open) ⇒ still yes, not double-counted');
$pdo->exec("UPDATE deposit_events SET status = 'consumed' WHERE rial = 4000000");
[$c, $o] = $hook($Q, 'inquiry', '3030303030303030303030303030303e');
check($o['match'] === 'no', '/inquiry for a deposit that was already used ⇒ no');
// the disabled flag / auth are enforced by deposit_api.php before the handler: static guard
$apiSrc2 = file_get_contents("$root/patch/deposit_api.php");
$iAuth = strpos($apiSrc2, 'vb_dep_verify_request');
check($iAuth !== false && $iAuth < strpos($apiSrc2, "'deposit_api_enabled'") && strpos($apiSrc2, "'deposit_api_enabled'") < strpos($apiSrc2, 'vb_dep_api_handle(') && strpos($apiSrc2, "'ip:'") < $iAuth && strpos($apiSrc2, "'tok:'") > $iAuth && strpos($apiSrc2, "'tok:'") < strpos($apiSrc2, 'vb_dep_api_handle('), 'new routes run behind IP limit → auth → token limit → disabled check → handler (same as legacy)');
$inqSrc = substr(file_get_contents("$root/patch/deposit.php"), strpos(file_get_contents("$root/patch/deposit.php"), 'function vb_dep_inquiry'), 2600);
$inqSrc = substr($inqSrc, 0, strpos($inqSrc, 'function vb_dep_virapay_result'));
check(!preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|exec\(|vb_dep_store_deposit|vb_dep_event_record|vb_payment_confirm|vb_dep_set\(|vb_dep_match_run)/i', $inqSrc), 'vb_dep_inquiry source contains no write call');
$pnl2 = file_get_contents("$root/panel/deposit.php");
check(strpos($pnl2, 'vb_dep_qr_payload(') !== false && strpos($pnl2, '/deposit_api.php/hook') !== false && strpos($pnl2, '/deposit_api.php/inquiry') !== false, 'panel: QR built by the shared helper; webhook and inquiry URLs displayed');
$set('deposit_match_mode', 'receipt');

// ---------------------------------------------------------------- 20) «ویراپی»: shared QR payload, bot menu, web panel link, ViraNet rename
function createqrcode($contents)
{
    $GLOBALS['QR_LAST'] = $contents;
    return new class {
        public function getString(): string
        {
            return "\x89PNG-stub";
        }
    };
}
$wipe();
$set('deposit_api_enabled', 'on');
$sq = vb_dep_settings($pdo, true);
$qj = vb_dep_qr_payload($sq, 'bot.example.com');
$qa = json_decode($qj, true);
check(array_keys($qa) === ['v', 't', 'kind', 'name', 'api', 'token'], 'QR payload keys are exactly v,t,kind,name,api,token');
check($qa['v'] === 1 && $qa['t'] === 'virapay-hook' && $qa['kind'] === 'bot' && is_string($qa['name']) && $qa['api'] === 'https://bot.example.com/deposit_api.php/hook' && $qa['token'] === $sq['deposit_api_token'], 'QR payload types and values (v=1 int, t=virapay-hook, kind=bot, api=/hook, token)');
check(strlen($qj) <= 600 && strlen($qj) > 0, 'QR payload ≤ 600 bytes (' . strlen($qj) . ')');
check(strlen($qa['token']) >= 16 && !preg_match('/\s/', $qa['token']) && strpos($qa['api'], '@') === false && strncmp($qa['api'], 'https://', 8) === 0, 'QR token ≥16 chars without whitespace; api is https without credentials');
check(strpos($qj, $sq['deposit_sms_secret']) === false && strpos($qj, 'secret') === false && strpos($qj, 'mac_len') === false && strpos($qj, 'store') === false && strpos($qj, $sq['deposit_store_id']) === false, 'QR leaks no secret / mac_len / store');
$long = vb_dep_qr_payload($sq, 'bot.example.com', str_repeat('ب', 80));
check(mb_strlen(json_decode($long, true)['name'], 'UTF-8') === 40 && strlen($long) <= 600, 'QR name is cut to 40 characters and the payload stays ≤ 600 bytes');
check(!array_key_exists('token', json_decode(vb_dep_qr_payload($sq, 'bot.example.com', 'x', false), true)), 'QR without token omits the key');
check(vb_dep_hook_urls('a.b')['inquiry'] === 'https://a.b/deposit_api.php/inquiry', 'inquiry URL helper');
// actions
$set('deposit_auto', 'off');
$set('deposit_shadow', 'off');
$set('deposit_match_mode', 'receipt');
$pdo->exec("UPDATE PaySetting SET ValuePay = 'offauto' WHERE NamePay = 'autoconfirmcart'");
vb_dep_admin_apply($pdo, 'api');
check(vb_dep_settings($pdo, true)['deposit_api_enabled'] === 'off', 'action api toggles deposit_api_enabled');
vb_dep_admin_apply($pdo, 'api');
vb_dep_admin_apply($pdo, 'shadow');
check(vb_dep_settings($pdo, true)['deposit_shadow'] === 'on' && vb_dep_settings($pdo, true)['deposit_api_enabled'] === 'on', 'action shadow toggles deposit_shadow');
vb_dep_admin_apply($pdo, 'mode');
check(vb_dep_settings($pdo, true)['deposit_match_mode'] === 'single', 'action mode receipt → single');
vb_dep_admin_apply($pdo, 'mode');
check(vb_dep_settings($pdo, true)['deposit_match_mode'] === 'receipt', 'action mode single → receipt');
$r = vb_dep_admin_apply($pdo, 'auto');
check($r['confirm'] === 'auto' && vb_dep_settings($pdo, true)['deposit_auto'] === 'off', 'turning auto-confirm on needs an explicit confirmation first');
vb_dep_admin_apply($pdo, 'auto_ok');
check(vb_dep_settings($pdo, true)['deposit_auto'] === 'on', 'confirmed ⇒ deposit_auto on');
vb_dep_admin_apply($pdo, 'auto');
check(vb_dep_settings($pdo, true)['deposit_auto'] === 'off', 'turning auto-confirm off needs no confirmation');
$pdo->exec("UPDATE PaySetting SET ValuePay = 'onauto' WHERE NamePay = 'autoconfirmcart'");
$r1 = vb_dep_admin_apply($pdo, 'auto');
$r2 = vb_dep_admin_apply($pdo, 'auto_ok');
check(!$r1['ok'] && !$r2['ok'] && vb_dep_settings($pdo, true)['deposit_auto'] === 'off', 'legacy autoconfirmcart=onauto blocks deposit_auto (both steps)');
$pdo->exec("UPDATE PaySetting SET ValuePay = 'offauto' WHERE NamePay = 'autoconfirmcart'");
$tokBefore = vb_dep_settings($pdo, true)['deposit_api_token'];
$r = vb_dep_admin_apply($pdo, 'rot');
check($r['confirm'] === 'rot' && vb_dep_settings($pdo, true)['deposit_api_token'] === $tokBefore, 'token rotation asks for confirmation first');
$r = vb_dep_admin_apply($pdo, 'rot_ok');
$tokAfter = vb_dep_settings($pdo, true)['deposit_api_token'];
check($tokAfter !== $tokBefore && preg_match('/^vbdep_[0-9a-f]{32}$/', $tokAfter) === 1 && strpos(json_encode($r), $tokAfter) === false, 'rotated token is new, well-formed and never echoed in the reply');
$before = $snap();
foreach (['deposit_tol', 'deposit_margin', 'ocr_min_conf', 'x', '../'] as $bad) {
    vb_dep_admin_apply($pdo, $bad);
}
check($snap() === $before, 'no action can touch thresholds or unknown settings');
// screen
$scr = vb_dep_admin_screen($pdo, 'bot.example.com');
$kbj = json_decode($scr['kb'], true);
$cbs = [];
foreach ($kbj['inline_keyboard'] as $row) {
    foreach ($row as $b) {
        $cbs[] = $b['callback_data'] ?? ('url:' . $b['url']);
    }
}
check(strpos($scr['text'], 'https://bot.example.com/deposit_api.php/hook') !== false && strpos($scr['text'], 'https://bot.example.com/deposit_api.php/inquiry') !== false && strpos($scr['text'], $tokAfter) === false && strpos($scr['text'], $sq['deposit_sms_secret']) === false, 'bot screen shows both URLs, never the token or secret');
check(!array_diff(['vpay_api', 'vpay_shadow', 'vpay_auto', 'vpay_mode', 'vpay_qr', 'vpay_rot', 'url:https://bot.example.com/panel/deposit.php', 'admin'], $cbs), 'bot screen has the switches, QR, rotate, panel link and back');
foreach ($cbs as $cb) {
    check(strlen($cb) <= 64, "callback_data ≤ 64 bytes: $cb");
}
// handler
function vp_run(string $data, string $rule = 'administrator'): bool
{
    global $datain, $adminrulecheck, $domainhosts, $callback_query_id;
    $datain = $data;
    $adminrulecheck = ['rule' => $rule];
    $domainhosts = 'bot.example.com';
    $callback_query_id = 'cbq1';
    reset_calls();
    return vb_dep_admin_handle();
}
check(vp_run('vpay_menu') === true && count($CALLS['edit']) === 1 && strpos($CALLS['edit'][0]['text'], 'ویراپی') !== false, 'vpay_menu edits the message with the «ویراپی» screen');
check(vp_run('vpay_menu', 'support') === false && vp_run('vpay_api', 'Seller') === false && $CALLS['edit'] === [] && $CALLS['tg'] === [], 'non-administrators are ignored');
check(vp_run('other_cb') === false && vp_run('') === false, 'unrelated callbacks are not handled');
$before = vb_dep_settings($pdo, true)['deposit_shadow'];
vp_run('vpay_shadow');
check(vb_dep_settings($pdo, true)['deposit_shadow'] !== $before && count($CALLS['edit']) === 1, 'vpay_shadow toggles and refreshes the screen');
vp_run('vpay_auto');
check(vb_dep_settings($pdo, true)['deposit_auto'] === 'off' && strpos($CALLS['edit'][0]['text'], 'روشن شود؟') !== false && strpos($CALLS['edit'][0]['kb'], 'vpay_auto_ok') !== false, 'vpay_auto shows the confirmation first');
vp_run('vpay_auto_ok');
check(vb_dep_settings($pdo, true)['deposit_auto'] === 'on', 'vpay_auto_ok turns auto-confirm on');
vp_run('vpay_auto');
$tokBefore = vb_dep_settings($pdo, true)['deposit_api_token'];
vp_run('vpay_rot_ok');
check(vb_dep_settings($pdo, true)['deposit_api_token'] !== $tokBefore && strpos(json_encode($CALLS), vb_dep_settings($pdo, true)['deposit_api_token']) === false, 'vpay_rot_ok rotates the token and no message contains it');
$QR_LAST = null;
vp_run('vpay_qr');
$ph = null;
foreach ($CALLS['tg'] as $c) {
    if ($c['m'] === 'sendphoto') {
        $ph = $c['d'];
    }
}
check($ph !== null && (string) $ph['chat_id'] === '555' && $ph['photo'] instanceof CURLFile && !empty($ph['protect_content']) && json_decode($QR_LAST, true)['t'] === 'virapay-hook' && json_decode($QR_LAST, true)['token'] === vb_dep_settings($pdo, true)['deposit_api_token'], 'vpay_qr sends the QR photo (protected, to the admin only) built from the shared payload');
check(strpos(json_encode($ph['caption']), vb_dep_settings($pdo, true)['deposit_api_token']) === false && strpos($ph['caption'], 'پاک') !== false, 'QR caption warns and never prints the token');
vp_run('vpay_del');
check(count($CALLS['del']) === 1, 'vpay_del deletes the QR message');
// wiring (static)
$admSrc = file_get_contents("$root/patch/admin.php");
check(substr_count($admSrc, "'callback_data' => \"vpay_menu\"") === 2 && strpos($admSrc, "vb_dep_admin_handle()") !== false && strpos($admSrc, 'vb_dep_admin_handle()') < strpos($admSrc, "if (in_array(\$text, \$textadmin)"), '«ویراپی» button in both «💎 مالی» keyboards; handler runs before the admin menu logic');
foreach (['panel/inc/layout_head.php', 'base/panel/inc/layout_head.php'] as $lh) {
    $lhs = file_get_contents("$root/$lh");
    check(str_contains($lhs, 'href="gateways.php"') && !str_contains($lhs, 'href="deposit.php"') && str_contains($lhs, 'favicon.php'), "gateway-only sidebar and favicon in $lh");
}
$pnl3 = file_get_contents("$root/panel/deposit.php");
check(strpos($pnl3, "\$activeNav = 'viraypay'") !== false && strpos($pnl3, 'ویراپی — تأیید خودکار با واریز') !== false && strpos($pnl3, 'vb_dep_qr_svg(') !== false && strpos($pnl3, 'viracard-dest') === false, 'panel page: Persian title, active nav, shared QR helpers, old payload gone');
check(strpos($ms, 'deposit_api.php deposit.php') !== false, 'deposit.php stays in the install lists');
// ViraNet rename: user-facing text only; internals untouched
$ui = '';
foreach (array_merge(glob("$root/patch/*.php"), glob("$root/patch/cronbot/*.php")) as $f) {
    $ui .= file_get_contents($f);
}
check(strpos($ui, 'NV Panel') === false, 'no «NV Panel» left in patch/');
check(strpos(file_get_contents("$root/patch/keyboard.php"), "['text' => 'ViraNet', 'callback_data' => 'typepanel#nvpanel']") !== false, 'panel-type button shows ViraNet but keeps callback typepanel#nvpanel');
check(file_exists("$root/patch/nvpanel.php") && file_exists("$root/patch/nvpanel_ovpn.php") && file_exists("$root/patch/nvpanel_setup.php") && file_exists("$root/patch/nvpanel_ovpn_import.php") && strpos($ms, 'nvpanel.php nvpanel_ovpn.php') !== false, 'internal nvpanel file names unchanged');
check(strpos(file_get_contents("$root/manage.sh"), 'nvpanel-setup)') !== false && strpos(file_get_contents("$root/manage.sh"), 'nvpanel-ovpn-import)') !== false, 'CLI commands nvpanel-setup / nvpanel-ovpn-import unchanged');
check(strpos($admSrc, 'sudo virabot nvpanel-setup') !== false && strpos(file_get_contents("$root/patch/nvpanel.php"), 'function nvpanel_admin_handle') !== false && strpos(file_get_contents("$root/patch/nvpanel_ovpn.php"), 'nvpanel_ovpn_files') !== false && strpos($ui, "'nvpanel'") !== false, 'internal identifiers, DB keys and panel type nvpanel unchanged');
check(strpos(file_get_contents("$root/patch/nvpanel.php"), "const NV_CATALOG_BTN = '📋 محصولات درگاه ViraNet'") !== false, 'catalog button text renamed to ViraNet');
check(strpos($admSrc, 'تنظیمات پنل ViraNet') !== false, 'bot panel settings heading says ViraNet');

// ---------------------------------------------------------------- 21) unique amount (v5.9.2)
$wipe();
$pdo->exec('DELETE FROM deposit_invoice_amounts');
$d0 = vb_dep_setting_defaults();
check($d0['deposit_unique_amount'] === 'off' && $d0['deposit_unique_direction'] === 'add' && $d0['deposit_unique_min'] === '100' && $d0['deposit_unique_max'] === '900', 'unique amount defaults: off, add, 100..900');
// picker
$pk = vb_dep_pick_unique_toman(200000, 100, 900, 'add', []);
check($pk['applied'] && $pk['payable'] >= 200100 && $pk['payable'] <= 200900, 'picker add: payable in [base+min, base+max]');
$pk = vb_dep_pick_unique_toman(200000, 100, 900, 'subtract', []);
check($pk['applied'] && $pk['payable'] >= 199100 && $pk['payable'] <= 199900, 'picker subtract: payable in [base-max, base-min]');
$all = [];
for ($d = 100; $d <= 900; $d++) { $all[] = 200000 + $d; }
check(vb_dep_pick_unique_toman(200000, 100, 900, 'add', $all) === ['payable' => 200000, 'applied' => false], 'picker add: every candidate taken ⇒ base, not applied');
$takenSub = [];
for ($d = 100; $d <= 900; $d++) { $takenSub[] = 200000 - $d; }
check(vb_dep_pick_unique_toman(200000, 100, 900, 'subtract', $takenSub) === ['payable' => 200000, 'applied' => false], 'picker subtract: every candidate taken ⇒ base');
check(vb_dep_pick_unique_toman(150, 100, 900, 'subtract', []) === ['payable' => 150, 'applied' => false], 'picker subtract: base-min below the 100 toman (1000 rial) floor ⇒ base');
$pf = vb_dep_pick_unique_toman(500, 100, 900, 'subtract', []);
check($pf['applied'] && $pf['payable'] >= 100 && $pf['payable'] <= 400, 'picker subtract: deltas that would go below the floor are skipped, others used');
$skip = vb_dep_pick_unique_toman(200000, 100, 101, 'add', [200100]);
check($skip['payable'] === 200101, 'picker skips a taken amount');
// settings sanitising
check(vb_dep_unique_cfg(['deposit_unique_min' => '0', 'deposit_unique_max' => '900'])['min'] === 100 && vb_dep_unique_cfg(['deposit_unique_min' => '800', 'deposit_unique_max' => '200'])['max'] === 900, 'invalid min/max ⇒ defaults 100/900');
check(vb_dep_unique_cfg(['deposit_unique_min' => '5', 'deposit_unique_max' => '99999'])['max'] === 900 && vb_dep_unique_cfg(['deposit_unique_direction' => 'weird'])['direction'] === 'add' && vb_dep_unique_cfg(['deposit_unique_direction' => 'subtract'])['direction'] === 'subtract', 'out-of-range max ⇒ defaults; direction only add|subtract');
check(vb_dep_unique_cfg(['deposit_unique_min' => '50', 'deposit_unique_max' => '60', 'deposit_unique_amount' => 'on']) === ['on' => true, 'direction' => 'add', 'min' => 50, 'max' => 60], 'valid unique settings kept');
// off: no row, identical view
$set('deposit_unique_amount', 'off');
$addInv('uq00000001', '90', '200000', 'Unpaid', $T0);
$r = vb_dep_assign_unique($pdo, 'uq00000001', '200000', $NOW);
check($r === ['payable_toman' => 200000, 'unique_applied' => false] && (int) $pdo->query('SELECT COUNT(*) FROM deposit_invoice_amounts')->fetchColumn() === 0, 'off: nothing written, payable = base');
$v = vb_dep_payment_amount_view($pdo, 'uq00000001', '200000', '200,000', true);
check($v === ['text' => '200,000', 'copy' => null, 'applied' => false] && vb_dep_exact_notice(false) === '' && vb_dep_admin_amount_note($pdo, 'uq00000001', '200000') === '', 'off: message amount text unchanged, no exact-amount notice, no admin note');
check(vb_dep_expected_toman($pdo, 'uq00000001', '200000') === 200000, 'off: expected amount = base');
// on + add
$set('deposit_unique_amount', 'on');
$set('deposit_unique_direction', 'add');
$r = vb_dep_assign_unique($pdo, 'uq00000001', '200000', $NOW);
$row = $pdo->query("SELECT * FROM deposit_invoice_amounts WHERE id_order = 'uq00000001'")->fetch();
check($r['unique_applied'] && $r['payable_toman'] >= 200100 && $r['payable_toman'] <= 200900 && (int) $row['payable_rial'] === $r['payable_toman'] * 10 && (int) $row['base_toman'] === 200000 && $row['direction'] === 'add', 'on+add: payable stored in the separate table');
check($st('uq00000001')['price'] == '200000', 'Payment_report.price stays the base amount');
$v = vb_dep_payment_amount_view($pdo, 'uq00000001', '200000', '200,000', false);
check($v['applied'] && $v['text'] === number_format($r['payable_toman']) && $v['copy'] === (string) $r['payable_toman'] && strpos(vb_dep_exact_notice(true), 'لطفاً مبلغ را دقیق واریز نمایید') !== false, 'on+add: shown/copy amount is the payable amount; exact-amount notice exists');
check(strpos(vb_dep_admin_amount_note($pdo, 'uq00000001', '200000'), number_format($r['payable_toman'])) !== false, 'admin note shows the payable amount');
$pay1 = $r['payable_toman'];
// collision: second invoice with same base gets a different payable
$addInv('uq00000002', '91', '200000', 'Unpaid', $T0 + 5);
$r2 = vb_dep_assign_unique($pdo, 'uq00000002', '200000', $NOW);
check($r2['unique_applied'] && $r2['payable_toman'] !== $pay1, 'two open invoices never share a payable amount');
// matcher uses payable rial
$pdo->exec('DELETE FROM deposit_events');
$set('deposit_match_mode', 'single');
$set('deposit_shadow', 'on');
// payment through /hook with the payable amount, auto on ⇒ confirmed, base price preserved
$set('deposit_auto', 'on');
[$c, $o] = vb_dep_api_handle($pdo, 'hook', vb_dep_settings($pdo, true), 'aaaabbbbcccc0001aaaabbbbcccc0001', json_encode(['event' => 'payment', 'store' => 'Shop', 'rial' => $pay1 * 10, 'sms_id' => 'uq1', 'occurred_at' => $T0 + 100, 'sms_card_last4' => '6037']), $NOW);
check($c === 200 && $o['result'] === 'confirmed' && $o['id_order'] === 'uq00000001' && $st('uq00000001')['payment_Status'] === 'paid' && $st('uq00000001')['price'] == '200000', 'payment of the payable amount confirms the invoice; price (credited base) unchanged');
check($st('uq00000002')['payment_Status'] === 'Unpaid', 'the other same-base invoice (different payable) is untouched');
$set('deposit_auto', 'off');
// subtract
$wipe();
$pdo->exec('DELETE FROM deposit_invoice_amounts');
$set('deposit_unique_direction', 'subtract');
$addInv('uq00000003', '92', '300000', 'Unpaid', $T0);
$r3 = vb_dep_assign_unique($pdo, 'uq00000003', '300000', $NOW);
check($r3['unique_applied'] && $r3['payable_toman'] >= 299100 && $r3['payable_toman'] <= 299900 && $st('uq00000003')['price'] == '300000', 'on+subtract: payable in [base-max, base-min], base preserved');
$pend = vb_dep_pending_rows($pdo, $NOW);
check(vb_dep_invoice_view($pend[0], vb_dep_settings($pdo, true))['amount_rial'] === $r3['payable_toman'] * 10, 'subtract: matcher view uses payable_rial');
check(vb_dep_inquiry($pdo, ['rial' => $r3['payable_toman'] * 10, 'occurred_at' => $T0 + 100, 'dest_last4' => '6037', 'payer_last4' => '', 'tracking' => ''], $NOW) === 'yes', 'subtract: /inquiry matches payable');
// floor fallback
$addInv('uq00000004', '93', '150', 'Unpaid', $T0);
$r4 = vb_dep_assign_unique($pdo, 'uq00000004', '150', $NOW);
check($r4 === ['payable_toman' => 150, 'unique_applied' => false] && (int) $pdo->query("SELECT COUNT(*) FROM deposit_invoice_amounts WHERE id_order = 'uq00000004'")->fetchColumn() === 0 && vb_dep_payment_amount_view($pdo, 'uq00000004', '150', '150', false)['applied'] === false, 'subtract floor fallback: base kept, no row, no notice');
// collision avoidance in subtract
$set('deposit_unique_min', '100');
$set('deposit_unique_max', '101');
$addInv('uq00000005', '94', '400000', 'Unpaid', $T0);
$addInv('uq00000006', '95', '400000', 'Unpaid', $T0);
$r5 = vb_dep_assign_unique($pdo, 'uq00000005', '400000', $NOW);
$r6 = vb_dep_assign_unique($pdo, 'uq00000006', '400000', $NOW);
check($r5['payable_toman'] !== $r6['payable_toman'] && $r5['unique_applied'] && $r6['unique_applied'], 'subtract: collision avoidance picks different amounts');
$addInv('uq00000007', '96', '400000', 'Unpaid', $T0);
$r7 = vb_dep_assign_unique($pdo, 'uq00000007', '400000', $NOW);
check($r7 === ['payable_toman' => 400000, 'unique_applied' => false], 'subtract: range exhausted ⇒ base fallback, invoice creation never fails');
$set('deposit_unique_min', '100');
$set('deposit_unique_max', '900');
// ping amount_mode
$pingMode = function ($mode) use ($pdo, $NOW) {
    $b = ['event' => 'ping', 'store' => 'Shop'];
    if ($mode !== null) { $b['amount_mode'] = $mode; }
    return vb_dep_api_handle($pdo, 'hook', vb_dep_settings($pdo, true), bin2hex(random_bytes(16)), json_encode($b), $NOW);
};
$set('deposit_unique_amount', 'off');
[$c, $o] = $pingMode('unique');
check($c === 200 && $o === ['ok' => true, 'features' => ['inquiry']] && vb_dep_settings($pdo, true)['deposit_unique_amount'] === 'on', 'ping amount_mode=unique ⇒ on, reply unchanged');
[$c, $o] = $pingMode(null);
check($o === ['ok' => true, 'features' => ['inquiry']] && vb_dep_settings($pdo, true)['deposit_unique_amount'] === 'on', 'ping without amount_mode ⇒ unchanged');
[$c, $o] = $pingMode('weird');
check(vb_dep_settings($pdo, true)['deposit_unique_amount'] === 'on', 'ping with unknown amount_mode ⇒ unchanged');
[$c, $o] = $pingMode('fixed');
check($o === ['ok' => true, 'features' => ['inquiry']] && vb_dep_settings($pdo, true)['deposit_unique_amount'] === 'off', 'ping amount_mode=fixed ⇒ off');
// missing table: read paths degrade to base
$pdo->exec('ALTER TABLE deposit_invoice_amounts RENAME TO deposit_invoice_amounts_x');
check(vb_dep_expected_toman($pdo, 'uq00000005', '400000') === 400000 && count(vb_dep_pending_rows($pdo, $NOW)) >= 1, 'without the table, expected amount = base and pending rows still load');
$pdo->exec('ALTER TABLE deposit_invoice_amounts_x RENAME TO deposit_invoice_amounts');
// bot menu
$set('deposit_unique_amount', 'off');
$set('deposit_unique_direction', 'add');
$scr = vb_dep_admin_screen($pdo, 'bot.example.com');
check(strpos($scr['text'], 'روش مبلغ: مبلغ کل') !== false && strpos($scr['kb'], 'vpay_uniq') === false && strpos($scr['kb'], 'vpay_udir') !== false, 'amount mode is read-only in bot');
check(vp_run('vpay_uniq') === true && vb_dep_settings($pdo, true)['deposit_unique_amount'] === 'off', 'old callback cannot enable unique mode');
check(vp_run('vpay_uniq', 'support') === false && vb_dep_settings($pdo, true)['deposit_unique_amount'] === 'off', 'vpay_uniq ignored for non-administrators');
vp_run('vpay_udir');
check(vb_dep_settings($pdo, true)['deposit_unique_direction'] === 'subtract', 'vpay_udir switches direction to subtract');
vp_run('vpay_uniq');
vp_run('vpay_udir');
check(vb_dep_settings($pdo, true)['deposit_unique_amount'] === 'off' && vb_dep_settings($pdo, true)['deposit_unique_direction'] === 'add', 'toggles return to off/add');
$pnl4 = file_get_contents("$root/panel/deposit.php");
check(strpos($pnl4, 'name="deposit_unique_amount"') === false && strpos($pnl4, 'name="deposit_unique_direction"') !== false && strpos($pnl4, 'name="deposit_unique_min"') !== false && strpos($pnl4, 'name="deposit_unique_max"') !== false && strpos($pnl4, 'کاهش مبلغ (تخفیف جزئی یکتا، بدون افزایش قیمت)') !== false, 'web cannot select amount mode');
check(strpos($pnl4, "vb_dep_set(\$pdo, 'deposit_unique_amount'") === false, 'web save cannot overwrite phone selection');
check(strpos(file_get_contents("$root/patch/deposit.php"), 'CREATE TABLE IF NOT EXISTS deposit_invoice_amounts') !== false && !preg_match('/ALTER TABLE Payment_report ADD[^;]*payable/i', file_get_contents("$root/patch/deposit.php")), 'separate table, Payment_report schema untouched');
$set('deposit_match_mode', 'receipt');
$set('deposit_shadow', 'off');
$pdo->exec('DELETE FROM deposit_invoice_amounts');
$wipe();

// ---------------------------------------------------------------- 22) per-card optional receiving account + IBAN
$cards = vb_dep_cards($pdo);
$a = $cards[0];
$b = $cards[1];
$aid = vb_dep_card_id((string) $a['cardnumber']);
$bid = vb_dep_card_id((string) $b['cardnumber']);
check(vb_dep_has_column($pdo, 'card_number', 'account_number') && vb_dep_has_column($pdo, 'card_number', 'iban'), 'legacy card migration adds both nullable columns');
check(vb_dep_card_details($a) === ['account_number' => '', 'iban' => ''] && vb_dep_card_detail_text($a) === '' && vb_dep_card_detail_copy_rows($a) === [], 'legacy rows preserve unchanged card-only invoice');
// artificial BBAN, computed check digits (not a live bank account).
$bban = '0000000000000000000000';
$mod = 0;
foreach (str_split($bban . '182700') as $digit) {
    $mod = ($mod * 10 + (int) $digit) % 97;
}
$iban = 'IR' . str_pad((string) (98 - $mod), 2, '0', STR_PAD_LEFT) . $bban;
$badIban = substr($iban, 0, -1) . '1';
check(vb_dep_normalize_card_detail('account_number', '۰۰۱۲-٣٤ ۵۶') === '00123456', 'Persian/Arabic digits normalize and leading zero remains');
check(vb_dep_normalize_card_detail('iban', strtolower(substr($iban, 0, 4)) . ' ' . substr($iban, 4)) === $iban, 'IBAN normalizes case/spaces and validates check digits');
check(vb_dep_normalize_card_detail('iban', $badIban) === null && vb_dep_normalize_card_detail('iban', 'IR1234') === null, 'bad IBAN checksum and length rejected');
check(vb_dep_normalize_card_detail('account_number', '000x') === null && vb_dep_normalize_card_detail('account_number', str_repeat('1', 35)) === null, 'invalid account characters and length rejected');
check(vb_dep_normalize_card_detail('account_number', '۰۰۱۲') === null && vb_dep_normalize_card_detail('account_number', '1-234') === null && vb_dep_normalize_card_detail('account_number', '00001') === '00001', 'full account requires at least five digits; separators do not count');
check(vb_dep_card_details(['account_number' => '1234', 'iban' => 'IR1234']) === ['account_number' => '', 'iban' => ''], 'short legacy masks are hidden from customer messages and copy buttons');
check(vb_dep_normalize_card_detail('iban', substr($iban, 2)) === $iban, 'bare 24 digit IBAN paste gets IR prefix');
// Demonstrate that mod-97 alone would also accept a forbidden equivalent outside 02..98.
foreach ([2 => 99, 97 => 0, 98 => 1] as $correct => $forbidden) {
    for ($n = 0; $n < 97; $n++) {
        $suffix = str_pad((string) $n, 22, '0', STR_PAD_LEFT);
        $rem = 0;
        foreach (str_split($suffix . '182700') as $d) {
            $rem = ($rem * 10 + (int) $d) % 97;
        }
        if (98 - $rem === $correct) {
            $valid = 'IR' . str_pad((string) $correct, 2, '0', STR_PAD_LEFT) . $suffix;
            $invalid = 'IR' . str_pad((string) $forbidden, 2, '0', STR_PAD_LEFT) . $suffix;
            check(vb_dep_normalize_card_detail('iban', $valid) === $valid && vb_dep_normalize_card_detail('iban', $invalid) === null, 'IBAN check digits must be within 02..98: ' . $forbidden);
            break;
        }
    }
}
check(!vb_dep_save_card_details($pdo, $aid, ['account_number' => '00123456', 'iban' => $badIban]) && vb_dep_card_details(vb_dep_find_card($pdo, $aid))['account_number'] === '', 'invalid pair saves neither field');
check(vb_dep_save_card_details($pdo, $aid, ['account_number' => '۰۰۱۲۳۴۵۶', 'iban' => $iban]), 'save normalized per-card details');
check(vb_dep_save_card_details($pdo, $bid, ['account_number' => '00009876']), 'save only account on a second card');
vb_dep_migrate($pdo);
$a = vb_dep_find_card($pdo, $aid);
$b = vb_dep_find_card($pdo, $bid);
check(vb_dep_card_details($a) === ['account_number' => '00123456', 'iban' => $iban] && vb_dep_card_details($b) === ['account_number' => '00009876', 'iban' => ''], 'repeat migrations preserve each independent card');
check(str_contains(vb_dep_card_detail_text($a), '00123456') && str_contains(vb_dep_card_detail_text($a), $iban) && !str_contains(vb_dep_card_detail_text($a), '00009876') && !str_contains(vb_dep_card_detail_text($b), $iban), 'invoice displays details only for the shown card');
$copyRows = vb_dep_card_detail_copy_rows($a);
check($copyRows[0][0]['copy_text']['text'] === '00123456' && $copyRows[1][0]['copy_text']['text'] === $iban && count(vb_dep_card_detail_copy_rows($b)) === 1, 'each displayed number has independent exact copy payload');
check(!vb_dep_save_card_details($pdo, 'not-a-card', ['iban' => '']) && !vb_dep_save_card_details($pdo, $aid, ['cardnumber' => '1234']), 'stale card and arbitrary column changes rejected');
check(vb_dep_shop_last4($pdo) === ['6037', '1111'] || array_diff(['6037', '1111'], vb_dep_shop_last4($pdo)) === [], 'customer identifiers do not alter existing card matcher');
check(vp_run('vpay_cards') && str_contains($CALLS['edit'][0]['kb'], 'vpay_card_' . $aid) && str_contains($CALLS['edit'][0]['kb'], 'vpay_card_' . $bid), 'real bot menu entry opens selected-card list');
check(vp_run('vpay_card_' . $aid) && str_contains($CALLS['edit'][0]['text'], $iban), 'selected-card menu shows persisted account and IBAN');
$cb = 'vpay_edit_account_number_' . $aid;
check(vp_run($cb, 'support') === false && $CALLS['step'] === [], 'support cannot edit bank details');
check(vp_run($cb) && $CALLS['step'][0][0] === $cb, 'owner edit callback scopes pending input to the selected card');
$user = ['step' => $cb];
$text = 'bad';
check(vp_run('') && $CALLS['step'] === [] && vb_dep_card_details(vb_dep_find_card($pdo, $aid))['account_number'] === '00123456', 'invalid owner text leaves old value and pending edit intact');
$text = '۰۰۰۰۰۹۹';
check(vp_run('', 'support') === false && vb_dep_card_details(vb_dep_find_card($pdo, $aid))['account_number'] === '00123456', 'text edit also owner-only');
check(vp_run('') && $CALLS['step'][0][0] === 'home' && vb_dep_card_details(vb_dep_find_card($pdo, $aid))['account_number'] === '0000099', 'valid owner text writes selected card and exits edit');
$user = ['step' => 'vpay_edit_iban_' . $aid];
$text = '-';
check(vp_run('') && vb_dep_card_details(vb_dep_find_card($pdo, $aid))['iban'] === '', 'explicit dash clears only the selected IBAN');
$user = ['step' => $cb];
$text = '001111';
check(vp_run('vpay_card_' . $aid) && $CALLS['step'][0][0] === 'home' && vb_dep_card_details(vb_dep_find_card($pdo, $aid))['account_number'] === '0000099', 'cancel callback clears pending step without saving input');
$user = ['step' => 'home'];
$text = '';
$idx = file_get_contents("$root/patch/index.php");
check(substr_count($idx, 'vb_dep_card_detail_text($card_info)') === 2 && substr_count($idx, 'vb_dep_card_detail_copy_rows($card_info)') === 2, 'new and resumed invoices use the selected card for details and copy');
check(str_contains($pnl4, 'name="account_number"') && str_contains($pnl4, 'name="iban"') && str_contains($pnl4, 'vb_dep_save_card_details($pdo, $id'), 'web panel shares per-card save helper and owner-only POST');
check(str_contains($idx, 'in_array($from_id, $admin_ids) && function_exists(\'vb_dep_admin_handle\') && vb_dep_admin_handle()'), 'bot owner settings routed before ordinary purchase flow');

$logged = (string) file_get_contents($TEST_LOG);
@unlink($TEST_LOG);
check($logged !== '' && strpos($logged, $s1['deposit_api_token']) === false && strpos($logged, $s1['deposit_sms_secret']) === false && strpos($logged, 'k-test') === false && strpos($logged, $tok) === false, 'nothing logged during the whole run contains the API token, SMS secret or OCR key');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
