<?php
// Smoke test of patch/deposit.php against a SCRATCH MariaDB/MySQL database (never the live one).
// Usage (root, scratch DB with empty copies of Payment_report PaySetting user admin card_number topicid service_other):
//   php tools/deposit_mysql_smoke.php /path/to/patch vbdep_smoke_<id>
declare(strict_types=1);
$dir = $argv[1]; $db = $argv[2];
if (!preg_match('/^vbdep_smoke_[a-z0-9]+$/', $db)) { die("refusing non-scratch db\n"); }
$pdo = new PDO("mysql:unix_socket=/var/run/mysqld/mysqld.sock;dbname=$db;charset=utf8mb4", 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("SET SESSION sql_mode=''"); // fixture rows only (live tables have many NOT NULL columns)
$ok = 0; $bad = 0;
function check(bool $c, string $n): void { global $ok, $bad; if ($c) { $ok++; echo "ok  $n\n"; } else { $bad++; echo "FAIL $n\n"; } }
$CALLS = [];
function virabot_payment_lock($o, $t = 10) { return true; }
function DirectPayment($o, $i = 'images.jpg') { $GLOBALS['CALLS'][] = $o; return null; }
function sendmessage($c, $t, $k, $p, $b = null) { return ['ok' => true, 'result' => ['message_id' => 1]]; }
function telegram($m, $d = [], $t = null, $f = null) { return ['ok' => true]; }
function Editmessagetext($c, $m, $t, $k, $p = 'HTML') { return ['ok' => true]; }
function step($s, $f) {}
function update($t, $f, $v, $wf = null, $wv = null) { global $pdo; $pdo->prepare("UPDATE $t SET $f = ? WHERE $wf = ?")->execute([$v, $wv]); }
function deletemessage($c, $m) {}
require_once $dir . '/deposit.php';
$textbotlang = require $dir . '/lang-fa.php';
$setting = ['Channel_Report' => ''];
$from_id = '1'; $message_id = 1; $Confirm_pay = null;

check(vb_dep_has_table($pdo, 'Payment_report') && !vb_dep_has_table($pdo, 'nope_table'), 'has_table works on MariaDB');
check(vb_dep_has_column($pdo, 'Payment_report', 'remind_sent') && !vb_dep_has_column($pdo, 'Payment_report', 'created_ts'), 'has_column works (created_ts not yet there)');
$d1 = vb_dep_migrate($pdo); $s1 = vb_dep_settings($pdo, true);
$d2 = vb_dep_migrate($pdo); $s2 = vb_dep_settings($pdo, true);
check(in_array('Payment_report.created_ts', $d1, true) && !preg_grep('/Payment_report\./', $d2), 'migration adds columns once, second run is a no-op');
check($s1['deposit_api_token'] === $s2['deposit_api_token'] && strlen($s1['deposit_sms_secret']) === 52 && $s1['deposit_auto'] === 'off' && $s1['deposit_api_enabled'] === 'off' && $s1['deposit_shadow'] === 'off', 'settings seeded once, everything off');
$u = array_filter($pdo->query('SHOW INDEX FROM deposit_events')->fetchAll(), fn($r) => !$r['Non_unique'] && $r['Column_name'] === 'dedup_key');
check(count($u) >= 1 && vb_dep_has_unique_dedup($pdo), 'UNIQUE(dedup_key) present');
$dep = ['transport' => 'https', 'sms_id' => 'a', 'rial' => 2000000, 'occurred_at' => 1796450000, 'bank' => 'MEL', 'sender' => '', 'dest_last4' => '6037', 'payer_last4' => '', 'tracking' => ''];
$a = vb_dep_store_deposit($pdo, $s1['deposit_store_id'], $dep, 1796450005);
$b = vb_dep_store_deposit($pdo, $s1['deposit_store_id'], array_merge($dep, ['sms_id' => 'b', 'transport' => 'vp1']), 1796450006);
check(!$a['duplicate'] && $b['duplicate'] && $a['id'] === $b['id'], 'duplicate insert returns existing deposit (MariaDB 23000)');
check(vb_dep_rate_hit($pdo, 'ip:t', 2, 1796450000) && vb_dep_rate_hit($pdo, 'ip:t', 2, 1796450000) && !vb_dep_rate_hit($pdo, 'ip:t', 2, 1796450000) && vb_dep_rate_hit($pdo, 'ip:t', 2, 1796450060), 'rate limiter on MariaDB');
vb_dep_event_record($pdo, 'abcdefabcdefabcd', 1796450000);
vb_dep_event_record($pdo, 'abcdefabcdefabcd', 1796450001);
check(vb_dep_event_seen($pdo, 'abcdefabcdefabcd', 1796450100), 'event id recorded twice without error, seen');
check(vb_dep_global_lock($pdo) && vb_dep_cron_lock($pdo), 'GET_LOCK works');
vb_dep_global_lock($pdo, true);
// invoice end-to-end (auto on, scratch only)
$pdo->exec("INSERT INTO user (id, username, Balance) VALUES ('77','u77','0') ON DUPLICATE KEY UPDATE Balance = Balance");
$pdo->prepare("INSERT INTO Payment_report (id_user,id_order,time,at_updated,price,Payment_Method,payment_Status,id_invoice,created_ts,shown_last4,receipt_json,receipt_status,receipt_ts) VALUES ('77','smoke00001','t','1405/09/14 10:00:00','200000','cart to cart','waiting','0|0',?,?,?,?,?)")
    ->execute([1796449900, '6037', json_encode(['amount_rial' => 2000000, 'paid_at' => 1796449990, 'precision' => 'minute', 'dest_last4' => '6037', 'payer_last4' => '', 'tracking' => '', 'source' => 'typed', 'confidence' => 1.0]), 'typed', 1796449960]);
vb_dep_set($pdo, 'deposit_auto', 'on');
$pdo->exec("INSERT INTO card_number (cardnumber, namecard) VALUES ('6037991234566037','x')");
$run = vb_dep_match_run($pdo, 1796450100);
$row = vb_dep_fetch_payment($pdo, 'smoke00001');
check(($run['results']['smoke00001']['confirm'] ?? '') === 'confirmed' && $row['payment_Status'] === 'paid' && $row['confirmed_by'] === 'auto' && count($CALLS) === 1, 'matcher + claim transaction + consume on MariaDB (DirectPayment stub once)');
$dr = vb_dep_get_deposit($pdo, $a['id']);
check($dr['status'] === 'consumed' && $dr['id_order'] === 'smoke00001', 'deposit consumed');
vb_dep_set($pdo, 'deposit_auto', 'off');
check(vb_payment_confirm('smoke00001', ['by' => 'admin'])['code'] === 'already_paid' && count($CALLS) === 1, 'second confirm already_paid');
// legacy dedup migration on an old table with duplicates
$pdo->exec('DROP TABLE deposit_events');
$pdo->exec("CREATE TABLE deposit_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, store VARCHAR(8) NOT NULL, dedup_key VARCHAR(80) NOT NULL, transport VARCHAR(8) NOT NULL, sms_id VARCHAR(80) NULL, rial BIGINT NOT NULL, occurred_at INT NOT NULL, received_at INT NOT NULL, bank VARCHAR(6) NULL, sender VARCHAR(40) NULL, dest_last4 CHAR(4) NULL, payer_last4 CHAR(4) NULL, tracking VARCHAR(40) NULL, status ENUM('open','consumed','ignored','rejected') NOT NULL DEFAULT 'open', consumed_by VARCHAR(16) NULL, id_order VARCHAR(64) NULL, KEY k (store, dedup_key)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO deposit_events (store,dedup_key,transport,rial,occurred_at,received_at,status,id_order) VALUES ('B9QX','d:B9QX:1:1','https',1,1,1,'open',NULL),('B9QX','d:B9QX:1:1','vp1',1,1,2,'consumed','x'),('B9QX','d:B9QX:2:2','https',2,2,2,'open',NULL)");
check(!vb_dep_has_unique_dedup($pdo), 'old table has no unique key');
$m = vb_dep_migrate($pdo);
$rows = $pdo->query('SELECT id,dedup_key,status FROM deposit_events ORDER BY id')->fetchAll();
check(vb_dep_has_unique_dedup($pdo) && $rows[1]['dedup_key'] === 'd:B9QX:1:1' && $rows[1]['status'] === 'consumed' && $rows[0]['status'] === 'ignored' && $rows[2]['status'] === 'open' && count($rows) === 3, 'dedup migration parks duplicates, keeps consumed, adds UNIQUE (MariaDB)');
check(!preg_grep('/uq_dep_key/', vb_dep_migrate($pdo)), 'second migrate no-op');
// OCR queue LIMIT
$pdo->exec("UPDATE Payment_report SET payment_Status='waiting', receipt_file_id='F', receipt_status='pending'");
$n = vb_dep_cron_ocr($pdo, function ($r, $t) {}, 5, 15);
check($n === 1, 'cron OCR queue query runs on MariaDB');
// API-level handler
vb_dep_set($pdo, 'deposit_auto', 'off');
[$code, $out] = vb_dep_handle_confirm($pdo, ['store' => $s1['deposit_store_id'], 'transport' => 'https', 'sms_id' => 'z', 'rial' => 3000000, 'occurred_at' => time() - 10], time());
check($code === 200 && $out['result'] === 'stored', 'handle_confirm stores on MariaDB');
$p = vb_dep_ping($pdo, '5.9.0', time());
check(($p['store'] ?? '') === $s1['deposit_store_id'], 'ping');
// ViraPay 2.2.4 routes on MariaDB: /hook payment (adapter lookup without occurred_at), busy-free retry, read-only /inquiry
$pdo->exec('DELETE FROM deposit_events');
$pdo->exec("UPDATE Payment_report SET payment_Status='Unpaid', receipt_status=NULL, receipt_file_id=NULL, receipt_json=NULL WHERE id_order='smoke00001'");
vb_dep_set($pdo, 'deposit_match_mode', 'single');
$st2 = vb_dep_settings($pdo, true);
$nowT = 1796450100;
$Pq = ['event' => 'payment', 'store' => 'x', 'rial' => 2000000, 'sms_id' => 'q1', 'sms_card_last4' => '6037'];
[$c1, $o1, $r1] = vb_dep_api_handle($pdo, 'hook', $st2, 'aaaabbbbccccdddd', json_encode($Pq), $nowT);
[$c2, $o2] = vb_dep_api_handle($pdo, 'hook', $st2, 'aaaabbbbccccdddf', json_encode($Pq), $nowT + 30);
check($c1 === 200 && $o1['result'] === 'stored' && $r1 && $c2 === 200 && $o2['result'] === 'duplicate' && (int) $pdo->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn() === 1, '/hook payment without occurred_at + retry ⇒ one row (MariaDB)');
$pdo->exec('DELETE FROM deposit_events');
$cnt = fn() => implode(',', [$pdo->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn(), $pdo->query('SELECT COUNT(*) FROM deposit_shadow')->fetchColumn(), $pdo->query('SELECT COUNT(*) FROM deposit_api_events')->fetchColumn()]);
$b4 = $cnt();
[$c3, $o3, $r3] = vb_dep_api_handle($pdo, 'inquiry', $st2, 'eeeeffff00001111', json_encode(['event' => 'inquiry', 'store' => '', 'rial' => 2000000, 'sms_id' => 'q2', 'occurred_at' => 1796450000, 'sms_card_last4' => '6037']), $nowT);
check($c3 === 200 && $o3 === ['ok' => true, 'match' => 'yes'] && $r3 === false && $cnt() === $b4, '/inquiry yes + zero writes (MariaDB)');
echo "\n$ok passed, $bad failed\n";
exit($bad ? 1 : 0);
