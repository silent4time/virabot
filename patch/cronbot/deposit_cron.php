<?php
/**
 * Deposit auto-confirm cron (every minute): OCR queue, matcher retry (busy), receipt holds, pruning.
 * Does nothing unless deposit_api_enabled, deposit_auto or deposit_shadow is on.
 */
ini_set('error_log', 'error_log');
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Tehran');
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../botapi.php';
require_once __DIR__ . '/../panels.php';
require_once __DIR__ . '/../function.php';
require_once __DIR__ . '/../keyboard.php';
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../jdf.php';
require_once __DIR__ . '/../deposit.php';
$ManagePanel = new ManagePanel();
$setting = select("setting", "*");
if (($setting['Bot_Status'] ?? '') === "botstatusoff") {
    return;
}
$textbotlang = languagechange();
if (!vb_dep_has_table($pdo, 'deposit_events')) {
    return;
}
$now = time();
try {
    vb_dep_cron_heartbeat($pdo, $now);
} catch (Throwable $e) {
    error_log('deposit_cron heartbeat: ' . $e->getMessage());
}
$s = vb_dep_settings($pdo, true);
$auto = vb_dep_on($s, 'deposit_auto');
$shadow = !$auto && vb_dep_on($s, 'deposit_shadow');
try {
    vb_dep_prune($pdo, $now);
} catch (Throwable $e) {
    error_log('deposit_cron prune: ' . $e->getMessage());
}
if (!$auto && !$shadow) {
    return;
}
// 1) OCR queue: at most 5 per run and ≤ VB_DEP_CRON_BUDGET s, skipped while a previous run still holds the cron lock
if (vb_dep_on($s, 'ocr_enabled') && trim((string) $s['ocr_endpoint']) !== '') {
    if (vb_dep_cron_lock($pdo)) {
        $cfg = ['endpoint' => (string) $s['ocr_endpoint'], 'key' => (string) $s['ocr_key'], 'model' => (string) $s['ocr_model']];
        vb_dep_cron_ocr($pdo, function (array $row, int $t) use ($pdo, $cfg, $shadow) {
            vb_dep_process_ocr($pdo, $row, $t, 'vb_dep_fetch_bot_file', function ($bytes, $mime) use ($cfg) {
                return vision_extract_receipt($bytes, $mime, $cfg);
            }, $shadow);
        });
    } else {
        error_log('deposit_cron: previous run still busy, OCR skipped this minute');
    }
}
// 2) matcher (also retries «busy» pairs and deposits that arrived before the receipt)
try {
    vb_dep_match_run($pdo, time(), ['apply' => $auto, 'shadow' => $shadow]);
} catch (Throwable $e) {
    error_log('deposit_cron match: ' . get_class($e) . ' ' . $e->getMessage());
}
// 3) holds: a receipt waiting longer than deposit_hold_minutes goes to a human
if ($auto) {
    try {
        vb_dep_expire_holds($pdo, time());
    } catch (Throwable $e) {
        error_log('deposit_cron holds: ' . $e->getMessage());
    }
}
