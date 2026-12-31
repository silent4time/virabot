<?php
// Exercise the admin handlers in isolation, without contacting either messenger.
$src = file_get_contents(__DIR__ . '/../patch/admin.php');
token_get_all($src, TOKEN_PARSE);
function checkReview($ok) {
    if (!$ok) throw new RuntimeException('Failed at line ' . debug_backtrace()[0]['line']);
}
function telegram($method, $args) {
    global $calls, $canDelete;
    $calls[] = [$method, $args];
    return ['ok' => $canDelete];
}
function select(...$args) {
    global $row;
    return $row;
}
function virabot_payment_lock($id) { return true; }
$start = strpos($src, '$closeReviewedNotice =');
eval(substr($src, $start, strpos($src, '// Virabot 5.6.0', $start) - $start));
$row = ['name_panel' => 'A&B', 'limit_panel' => 0, 'secret_code' => 'hidden',
        'pricecustomtime' => '{"n":10,"f":20}'];
checkReview(str_contains($panelPrompt('A&B', 'name_panel', 'new'), 'A&amp;B'));
checkReview(str_contains($panelPrompt('A&B', 'limit_panel', 'new'), '<code>0</code>'));
checkReview(!str_contains($panelPrompt('A&B', 'secret_code', 'new'), 'hidden'));
checkReview(str_contains($panelPrompt('A&B', 'pricecustomtime', 'new'), 'f: 20'));
$start = strpos($src, '$id_order =', strpos($src, "preg_match('/reject_pay_"));
$handler = substr($src, $start, strpos($src, 'update("Payment_report"', $start) - $start);
$datagetr = [null, 'order'];
$callback_query_id = 'callback';
$textbotlang['Admin']['Payment']['reviewedPayment'] = 'reviewed';
$api = file_get_contents(__DIR__ . '/../patch/botapi.php');
$start = strpos($api, 'function isBaleInternalId');
define('BALE_ID_OFFSET', 1000000000000);
$ENABLE_BALE = true;
eval(substr($api, $start, strpos($api, 'function downloadTelegramFile', $start) - $start));
foreach (['telegram' => 123, 'bale' => toBaleInternalId('456')] as $platform => $from_id) {
    foreach ([true, false] as $canDelete) {
        $row = ['payment_Status' => 'reject'];
        $calls = [];
        $message_id = 17;
        eval($handler);
        checkReview($calls[0][0] === 'answerCallbackQuery');
        checkReview($calls[1] === ['deleteMessage', ['chat_id' => $from_id, 'message_id' => 17]]);
        $route = resolvePlatformForRequest($calls[1][1]);
        checkReview($route['platform'] === $platform);
        checkReview((string) $route['raw_chat_id'] === ($platform === 'bale' ? '456' : '123'));
        checkReview($canDelete ? count($calls) === 2 : $calls[2][0] === 'editMessageReplyMarkup');
    }
    $textbotlang['keyboard']['alreadyReviewed'] = 'reviewed';
    $dataget = [null, 'invoice'];
    $row = ['status' => 'reject', 'username' => 'example'];
    $canDelete = true;
    foreach (['rejectremoceserviceadmin-', 'remoceserviceadmin-', 'remoceserviceadminmanual-'] as $action) {
        $calls = [];
        $start = strpos($src, '$id_invoice =', strpos($src, "preg_match('/" . $action));
        $end = strpos($src, "\n    }", strpos($src, '$closeReviewedNotice(', $start));
        eval(substr($src, $start, $end - $start) . '}');
        checkReview($calls[1] === ['deleteMessage', ['chat_id' => $from_id, 'message_id' => 17]]);
    }
}
echo "Admin review tests passed\n";
