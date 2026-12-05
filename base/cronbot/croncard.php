<?php
/**
 * Legacy «تأیید خودکار بدون بررسی» (PaySetting autoconfirmcart = onauto; default offauto).
 * Selection and texts are unchanged; each order now goes through vb_payment_confirm(by=legacy_auto)
 * (patch/deposit.php): claim with a conditional UPDATE + affected-rows check BEFORE DirectPayment
 * (the old loop set «paid» first and never checked), safe compensation, cashback and report line.
 * Never runs while the new deposit auto-confirm (deposit_auto) is on.
 */
ini_set('error_log', 'error_log');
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
if ($setting['Bot_Status'] == "botstatusoff")
    return;
$autoconfirm = select("PaySetting", "ValuePay", "NamePay", "autoconfirmcart", "select")['ValuePay'];
if ($autoconfirm != "onauto")
    return;
$textbotlang = languagechange();
$results = vb_legacy_autoconfirm_run($pdo, $setting, time());
foreach ($results as $orderId => $code) {
    if ($code !== 'confirmed' && strpos($code, 'skip_') !== 0) {
        error_log('croncard ' . $orderId . ': ' . $code);
    }
}
