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
$dep = file_get_contents(__DIR__.'/../patch/deposit.php');
$begin = strpos($dep, 'function vb_receipt_result(');
eval(substr($dep,$begin,strpos($dep,'function vb_dep_close_notices(')-$begin));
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
    $message_id = 17;
    $canDelete = true;
    $other = ['text'=>'manage','callback_data'=>'manageuser_123'];
    $next = ['text'=>'yes','callback_data'=>'Confirm_pay_other'];
    $update['callback_query']['message']=['chat'=>['id'=>456,'type'=>'private'],'reply_markup'=>['inline_keyboard'=>[
        [['callback_data'=>'Confirm_pay_order'],['callback_data'=>'reject_pay_order']],[$other,$next]
    ]]];
    foreach (['reject','paid'] as $state) {
        $row = ['payment_Status' => $state];
        $calls = [];
        eval($handler);
        checkReview($calls[0][0] === 'answerCallbackQuery');
        checkReview(str_contains($calls[0][1]['text'],$state==='paid'?'تأیید':'رد'));
        checkReview($calls[1][0]==='editMessageReplyMarkup' && count($calls)===2);
        checkReview(json_decode($calls[1][1]['reply_markup'],true)['inline_keyboard']===[[$other,$next]]);
        $route = resolvePlatformForRequest($calls[1][1]);
        checkReview($route['platform'] === $platform);
        checkReview((string) $route['raw_chat_id'] === ($platform === 'bale' ? '456' : '123'));
    }
    $start = strpos($src, "    if (\$confirmCode === 'already_paid'");
    $confirm = substr($src,$start,strpos($src,"    if (\$confirmCode === 'fulfil_failed'",$start)-$start);
    $order_id='order';
    $Payment_report=['id_invoice'=>'getconfigafterpay|demo'];
    foreach (['already_paid','rejected_state','confirmed'] as $confirmCode) {
        foreach ([true,false] as $fulfilled) {
            $calls=[];
            eval($confirm);
            if ($confirmCode==='confirmed') {
                checkReview(array_column($calls,0)===['editMessageReplyMarkup','sendMessage']);
                checkReview($calls[1][1]['reply_to_message_id']===17);
                checkReview(str_contains($calls[1][1]['text'],'ساخته شد')===$fulfilled);
            } else {
                checkReview(array_column($calls,0)===['answerCallbackQuery','editMessageReplyMarkup']);
                checkReview(str_contains($calls[0][1]['text'],$confirmCode==='already_paid'?'تأیید':'رد'));
            }
        }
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
        checkReview($calls[1][0]==='editMessageReplyMarkup');
    }
}
echo "Admin review tests passed\n";
