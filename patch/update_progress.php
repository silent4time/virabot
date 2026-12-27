<?php
/** Files and UI for actual update milestones; no elapsed-time percentages. */
declare(strict_types=1);

function vb_update_progress_steps(): array {
    return [
        'download' => 'دریافت و کنترل صحت بسته',
        'staging' => 'آماده‌سازی و آزمون فایل‌ها',
        'backup' => 'پشتیبان‌گیری از برنامه و دیتابیس',
        'install' => 'جایگزینی فایل‌های برنامه',
        'migration' => 'مهاجرت و آزمون دیتابیس',
        'webhook' => 'بررسی اتصال وب‌هوک و ثبت نسخه',
    ];
}

function vb_update_progress_text(array $status): string {
    $v = preg_match('/^\d+\.\d+\.\d+$/D', (string) ($status['version'] ?? '')) ? $status['version'] : '';
    $state = $status['state'] ?? '';
    $detail = $status['detail'] ?? '';
    $steps = vb_update_progress_steps();
    $total = count($steps);
    $index = array_search($detail, array_keys($steps), true);
    $done = $state === 'applied' ? $total : ($state === 'running' && $index !== false ? $index : 0);
    $header = '⬆️ به‌روزرسانی ویرابات' . ($v !== '' ? ' به نسخهٔ ' . $v : '');
    $bar = str_repeat('🟩', $done) . str_repeat('⬜', $total - $done) . "  {$done}/{$total} مرحله کامل";
    if ($state === 'queued') {
        return "$header\n⏳ درخواست در صف قرار گرفت؛ منتظر آغاز کارگر.\n$bar";
    }
    if ($state === 'running') {
        if ($index === false) {
            return "$header\n⚙️ نصب در حال انجام است. کارگر نسخهٔ قبلی جزئیات مراحل را گزارش نمی‌کند.";
        }
        return "$header\n⚙️ " . $steps[$detail] . "…\n$bar";
    }
    if ($state === 'applied') {
        return "$header\n✅ نصب با موفقیت تکمیل شد.\n$bar";
    }
    if ($state === 'failed') {
        $reason = [
            'download' => 'دریافت بستهٔ رسمی', 'version' => 'نسخهٔ درخواستی دیگر انتشار پایدار جدید نیست',
            'staging' => 'آماده‌سازی', 'lint' => 'آزمون فایل‌ها', 'backup' => 'پشتیبان‌گیری',
            'migration' => 'مهاجرت دیتابیس', 'webhook' => 'بررسی وب‌هوک', 'rollback' => 'بازگشت به نسخهٔ قبل',
            'interrupted' => 'قطع شدن کارگر', 'expired' => 'انقضای درخواست',
        ][$detail] ?? 'بررسی یا نصب بسته';
        return "$header\n❌ نصب ناموفق بود: $reason."
            . (!empty($status['rolled_back']) ? "\nفایل‌های برنامه از بکاپ برگشتند. پایگاه داده خودکار برنگشته است." : "\nموفقیت ثبت نشده؛ وضعیت و بکاپ خصوصی را بررسی کنید.");
    }
    return '';
}

function vb_update_progress_context(array $callback, string $owner, string $platform, int $offset): ?array {
    if (!in_array($platform, ['telegram', 'bale'], true)) return null;
    $chat = $callback['message']['chat'] ?? [];
    $raw = (string) ($callback['from']['id'] ?? '');
    $message = (string) ($callback['message']['message_id'] ?? '');
    if (($chat['type'] ?? '') !== 'private' || (string) ($chat['id'] ?? '') !== $raw
        || !preg_match('/^[1-9][0-9]{0,12}$/D', $raw)
        || !preg_match('/^[1-9][0-9]{0,12}$/D', $message)) return null;
    $internal = $platform === 'bale' ? (string) ((int) $raw + $offset) : $raw;
    if ($internal !== $owner || ($platform === 'telegram' && (int) $raw >= $offset)) return null;
    return ['admin_id' => $owner, 'platform' => $platform, 'message_id' => $message];
}

function vb_update_progress_recipient(PDO $pdo, array $context, int $offset, bool $telegram, bool $bale): ?string {
    $id = $context['admin_id'] ?? null;
    $platform = $context['platform'] ?? null;
    $message = $context['message_id'] ?? null;
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,13}$/D', $id)
        || !is_string($message) || !preg_match('/^[1-9][0-9]{0,12}$/D', $message)) return null;
    if ($platform === 'telegram' && $telegram && (int) $id < $offset) $raw = $id;
    elseif ($platform === 'bale' && $bale && (int) $id > $offset) $raw = (string) ((int) $id - $offset);
    else return null;
    $stmt = $pdo->prepare("SELECT 1 FROM admin WHERE id_admin = :id AND rule = 'administrator' LIMIT 1");
    $stmt->execute(['id' => $id]);
    return $stmt->fetchColumn() ? $raw : null;
}

// Fixed HTTPS endpoints; no sendMessage fallback, token or raw response logging.
// One bounded edit per genuine phase; delivery failure does not affect installation.
function vb_update_progress_dispatch(PDO $pdo, array $context, array $status, array $cfg, callable $edit): bool {
    $recipient = vb_update_progress_recipient($pdo, $context, $cfg['offset'], $cfg['telegram'], $cfg['bale']);
    $text = vb_update_progress_text($status);
    if ($recipient === null || $text === '') return false;
    $platform = $context['platform'];
    $token = $cfg[$platform . '_token'] ?? '';
    if (!is_string($token) || !preg_match('/^[A-Za-z0-9_:-]{8,128}$/D', $token)) return false;
    return $edit($platform, $token, [
        'chat_id' => $recipient, 'message_id' => $context['message_id'], 'text' => $text,
        'reply_markup' => json_encode(['inline_keyboard' => [[['text'=>'🔄 تازه‌سازی وضعیت','callback_data'=>'vbup_status']]]], JSON_UNESCAPED_UNICODE),
    ]);
}
