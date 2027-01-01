<?php
/** Root-installed helper, run only as existing unprivileged application user. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() === 0 || count($argv) !== 2) exit(1);
require __DIR__ . '/update_progress.php';
$root = realpath($argv[1]);
if ($root === false || is_link($root . '/config.php') || !is_file($root . '/config.php')) exit(1);
$input = json_decode((string) stream_get_contents(STDIN, 4096), true);
if (!is_array($input) || !is_array($input['context'] ?? null) || !is_array($input['status'] ?? null)) exit(1);
try {
    ob_start();
    require $root . '/config.php';
    ob_end_clean();
    if (!isset($pdo) || !($pdo instanceof PDO)) exit(1);
    if (!empty($ENABLE_TELEGRAM)) {
        $override=$pdo->query("SELECT ValuePay FROM PaySetting WHERE NamePay='telegram_bot_token' LIMIT 1")->fetchColumn();
        if(is_string($override) && $override!=='')$TELEGRAM_APIKEY=$override;
    }
    $token = (string) ($BALE_APIKEY ?? '');
    if (!empty($ENABLE_BALE)) {
        $stmt = $pdo->query("SELECT ValuePay FROM PaySetting WHERE NamePay = 'bale_bot_token' LIMIT 1");
        $override = $stmt->fetchColumn();
        if (is_string($override) && $override !== '') $token = $override;
    }
    $cfg = ['offset' => defined('BALE_ID_OFFSET') ? BALE_ID_OFFSET : 9000000000000,
        'telegram' => !empty($ENABLE_TELEGRAM), 'bale' => !empty($ENABLE_BALE),
        'telegram_token' => (string) ($TELEGRAM_APIKEY ?? $APIKEY ?? ''), 'bale_token' => $token];
    $ok = vb_update_progress_dispatch($pdo, $input['context'], $input['status'], $cfg,
        static function ($platform, $botToken, $data): bool {
            $base = $platform === 'bale' ? 'https://tapi.bale.ai/bot' : 'https://api.telegram.org/bot';
            $ch = curl_init($base . $botToken . '/editMessageText');
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($data), CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 6, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
            $response = curl_exec($ch);
            $result = is_string($response) ? json_decode($response, true) : null;
            return is_array($result) && !empty($result['ok']);
        });
    exit($ok ? 0 : 1);
} catch (Throwable) { exit(1); }
