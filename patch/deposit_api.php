<?php
/**
 * ViraBot deposit API (SPEC §3) — POST /deposit_api.php?action=ping|confirm_by_deposit|list_pending
 * Auth: Bearer <deposit_api_token> + X-ViraPay-Timestamp/Id/Signature (HMAC over ts.id.raw-body).
 * Off by default (deposit_api_enabled=off ⇒ 403 disabled after authentication).
 * Any 2xx tells ViraPay "persisted" — so every failure path before persistence MUST be non-2xx.
 */
ini_set('display_errors', '0');
http_response_code(503);                 // if config.php dies on a DB error, the client must NOT see 2xx
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
ob_start();

function vb_dep_api_out(int $code, array $data, array $extraHeaders = []): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    foreach ($extraHeaders as $h) {
        header($h);
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function vb_dep_api_log(string $msg): void
{
    error_log('[deposit_api] ' . $msg);  // reasons only; never tokens, bodies or signatures
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    vb_dep_api_out(405, ['ok' => false, 'error' => 'method'], ['Allow: POST']);
}
$len = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len > 16384) {
    vb_dep_api_out(413, ['ok' => false, 'error' => 'too_large']);
}
$raw = file_get_contents('php://input', false, null, 0, 16385);
if ($raw === false) {
    $raw = '';
}
if (strlen($raw) > 16384) {
    vb_dep_api_out(413, ['ok' => false, 'error' => 'too_large']);
}
$action = (string) ($_GET['action'] ?? '');
if (!in_array($action, ['ping', 'confirm_by_deposit', 'list_pending'], true)) {
    vb_dep_api_out(404, ['ok' => false, 'error' => 'action']);
}

// ---- bootstrap: same globals as cronbot/croncard.php (DirectPayment needs them, function.php:1023)
date_default_timezone_set('Asia/Tehran');
try {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/botapi.php';
    require_once __DIR__ . '/panels.php';
    require_once __DIR__ . '/function.php';
    require_once __DIR__ . '/keyboard.php';
    require __DIR__ . '/vendor/autoload.php';
    require_once __DIR__ . '/jdf.php';
    require_once __DIR__ . '/deposit.php';
    $ManagePanel = new ManagePanel();
    $setting = select("setting", "*");
    $textbotlang = languagechange();
} catch (Throwable $e) {
    vb_dep_api_log('bootstrap: ' . get_class($e));
    vb_dep_api_out(503, ['ok' => false, 'error' => 'unavailable']);
}
if (empty($pdo) || !($pdo instanceof PDO) || !vb_dep_has_table($pdo, 'deposit_events')) {
    vb_dep_api_out(503, ['ok' => false, 'error' => 'unavailable']);
}
$now = time();
$s = vb_dep_settings($pdo, true);

// ---- rate limit per IP (before auth) ----
try {
    if (!vb_dep_rate_hit($pdo, 'ip:' . (string) ($_SERVER['REMOTE_ADDR'] ?? '-'), VB_DEP_RL_IP, $now)) {
        vb_dep_api_out(429, ['ok' => false, 'error' => 'limited'], ['Retry-After: ' . (60 - $now % 60)]);
    }
} catch (Throwable $e) {
    vb_dep_api_out(503, ['ok' => false, 'error' => 'unavailable']);
}

// ---- auth (uniform 401; precise reason to the log only) ----
$headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
foreach ($_SERVER as $k => $v) {
    if (strncmp($k, 'HTTP_', 5) === 0) {
        $name = str_replace('_', '-', substr($k, 5));
        if (vb_dep_header($headers, $name) === '') {
            $headers[$name] = $v;
        }
    }
}
if (vb_dep_header($headers, 'Authorization') === '' && !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $headers['Authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}
$auth = vb_dep_verify_request($headers, $raw, (string) $s['deposit_api_token'], $now);
if (!$auth['ok']) {
    vb_dep_api_log('unauthorized: ' . $auth['reason']);
    vb_dep_api_out(401, ['ok' => false, 'error' => 'unauthorized'], ['WWW-Authenticate: Bearer']);
}
try {
    if (!vb_dep_rate_hit($pdo, 'tok:' . substr(hash('sha256', (string) $s['deposit_api_token']), 0, 16), VB_DEP_RL_TOKEN, $now)) {
        vb_dep_api_out(429, ['ok' => false, 'error' => 'limited'], ['Retry-After: ' . (60 - $now % 60)]);
    }
} catch (Throwable $e) {
    vb_dep_api_out(503, ['ok' => false, 'error' => 'unavailable']);
}
if (!vb_dep_on($s, 'deposit_api_enabled')) {
    vb_dep_api_out(403, ['ok' => false, 'error' => 'disabled']);
}
// replay: an event id seen in the last 24 h is answered 200 duplicate without touching state.
// (checked AFTER the signature so an unsigned request can never probe or poison ids)
if (vb_dep_event_seen($pdo, $auth['id'], $now)) {
    vb_dep_api_out(200, ['ok' => true, 'result' => 'duplicate', 'server_time' => $now]);
}

$body = json_decode($raw, true);
if (!is_array($body) || ($body !== [] && array_keys($body) === range(0, count($body) - 1))) {
    vb_dep_api_out(400, ['ok' => false, 'error' => 'json']);
}
$store = $body['store'] ?? null;
if (!is_string($store) || !hash_equals((string) $s['deposit_store_id'], $store)) {
    vb_dep_api_out(403, ['ok' => false, 'error' => 'store']);
}

try {
    if ($action === 'ping') {
        $ver = is_readable(__DIR__ . '/VERSION') ? trim((string) file_get_contents(__DIR__ . '/VERSION')) : '';
        $out = vb_dep_ping($pdo, $ver, $now);
        vb_dep_event_record($pdo, $auth['id'], $now);
        vb_dep_api_out(200, $out);
    }
    if ($action === 'list_pending') {
        $since = isset($body['since']) && is_int($body['since']) ? $body['since'] : 0;
        $r = vb_dep_list_pending($pdo, $since, $now);
        vb_dep_event_record($pdo, $auth['id'], $now);
        vb_dep_api_out(200, ['ok' => true, 'now' => $now, 'invoices' => $r['invoices'], 'truncated' => $r['truncated']]);
    }
    // confirm_by_deposit: the event id is recorded only AFTER the deposit row is durable,
    // so a retry of a failed request (same id) is processed instead of being acknowledged as duplicate.
    [$code, $out] = vb_dep_handle_confirm($pdo, $body, $now);
    if ($code === 200) {
        vb_dep_event_record($pdo, $auth['id'], $now);
    } else {
        vb_dep_api_log('confirm_by_deposit ' . $code . ' ' . ($out['error'] ?? ''));
    }
    vb_dep_api_out($code, $out);
} catch (PDOException $e) {
    vb_dep_api_log('db: ' . $e->getCode());
    vb_dep_api_out(503, ['ok' => false, 'error' => 'unavailable']);
} catch (Throwable $e) {
    vb_dep_api_log('server: ' . get_class($e) . ' ' . $e->getMessage());
    vb_dep_api_out(500, ['ok' => false, 'error' => 'server']);
}
