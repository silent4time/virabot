<?php
/** Real owner update handler entry, with local fixtures and messenger stubs only. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/patch/update_channel.php';
$failed = 0; $passed = 0;
function check(bool $ok, string $name): void {
    global $failed, $passed;
    if ($ok) { $passed++; echo "ok $name\n"; }
    else { $failed++; echo "FAIL $name\n"; }
}
$root = sys_get_temp_dir() . '/vb-update-bot-' . bin2hex(random_bytes(6));
mkdir($root, 0700); define('BOT_ROOT', $root);
register_shutdown_function(static function () use ($root) { vb_update_rrmdir($root); });
file_put_contents($root . '/VERSION', "5.9.3\n");
$storage = vb_update_storage($root);
file_put_contents($storage . '/update_release_cache.json', json_encode([
    'ok' => true, 'version' => '5.9.4', 'sha256' => str_repeat('a', 64), 'cached_at' => time()
]));
$GLOBALS['vb_update_transport'] = static function () { throw new RuntimeException('network disabled in entry-point test'); };
function sendmessage($chat, $msg, $kb, $mode) { $GLOBALS['VB_MSG'] = [$chat, $msg, $kb, $mode]; }
function Editmessagetext($chat, $id, $msg, $kb, $mode) { sendmessage($chat, $msg, $kb, $mode); }
function telegram($method, $args) { $GLOBALS['VB_ACK'][] = [$method, $args]; }
function event(string $data, string $role, string $id, string $label = ''): bool {
    global $text, $datain, $from_id, $adminrulecheck, $admin_ids, $message_id, $callback_query_id;
    $text = $label; $datain = $data; $from_id = $id; $adminrulecheck = ['rule' => $role];
    $admin_ids = ['1234', '9000000004321']; $message_id = 12; $callback_query_id = 'cb-test';
    $GLOBALS['VB_MSG'] = null; $GLOBALS['VB_ACK'] = [];
    return vb_update_admin_handle();
}
check(event('vbup_ask', 'support', '1234'), 'non-owner callback consumed');
check($GLOBALS['VB_MSG'] === null && empty(glob($storage . '/update-queue/pending/*.json') ?: []), 'non-owner cannot enqueue');
foreach (['1234', '9000000004321'] as $id) {
    check(event('', 'administrator', $id, vb_update_button_label()) && (string) $GLOBALS['VB_MSG'][0] === $id, 'owner update menu via messenger ' . $id);
    $rows = json_decode($GLOBALS['VB_MSG'][2], true)['inline_keyboard'];
    $go = $rows[0][0]['callback_data'];
    check(preg_match('/^vbup_go_[a-f0-9]{16}$/D', $go) === 1, 'menu shows single-use install button');
    check(event($go, 'administrator', $id) && str_contains($GLOBALS['VB_MSG'][1], 'در صف قرار گرفت'), 'actual confirmation enqueues without root command');
    $pending = glob($storage . '/update-queue/pending/*.json') ?: [];
    check(count($pending) === 1, 'exactly one queued job');
    check(json_decode($GLOBALS['VB_MSG'][2], true)['inline_keyboard'][0][0]['callback_data'] === 'vbup_ask', 'after queue only refresh button remains');
    check(event('vbup_ask', 'administrator', $id) && str_contains($GLOBALS['VB_MSG'][1], 'صف نصب'), 'status refresh shows queued and no new install');
    check(count(json_decode($GLOBALS['VB_MSG'][2], true)['inline_keyboard']) === 1, 'queued state suppresses repeat install');
    $j = json_decode(file_get_contents($pending[0]), true);
    rename($pending[0], $storage . '/update-queue/running/' . basename($pending[0]));
    vb_update_write_status($root, 'running', '5.9.4', 'running', false);
    check(event('vbup_ask', 'administrator', $id) && str_contains($GLOBALS['VB_MSG'][1], 'در حال انجام'), 'working state visible');
    rename($storage . '/update-queue/running/' . basename($pending[0]), $storage . '/update-queue/done/' . basename($pending[0]));
    file_put_contents($root . '/VERSION', "5.9.4\n");
    vb_update_write_status($root, 'applied', '5.9.4', 'applied', false);
    check(event('vbup_ask', 'administrator', $id) && str_contains($GLOBALS['VB_MSG'][1], 'موفقیت') && str_contains($GLOBALS['VB_MSG'][1], '5.9.4'), 'completed version shown');
    file_put_contents($root . '/VERSION', "5.9.3\n");
    vb_update_write_status($root, 'failed', '5.9.4', 'failed', true);
    check(event('vbup_ask', 'administrator', $id) && str_contains($GLOBALS['VB_MSG'][1], 'از بکاپ برگشتند'), 'rollback failure shown, retry can be selected');
}
check(!str_contains(vb_update_queued_message('5.9.4', true), 'sudo') && str_contains(vb_update_queued_message('5.9.4', true), 'حدود یک دقیقه'), 'registered timer messaging never requires recurring SSH');
check(str_contains(vb_update_queued_message('5.9.4', false), 'update-bootstrap'), 'unregistered worker gives one-time bootstrap command');
echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
