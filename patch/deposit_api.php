<?php
/**
 * ViraBot deposit API (SPEC §3) — POST /deposit_api.php/hook (ViraPay 2.2.4: ping, payment), /deposit_api.php/inquiry
 * (read-only), and the legacy POST /deposit_api.php?action=ping|confirm_by_deposit|list_pending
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
// route: PATH_INFO /hook | /inquiry (ViraPay 2.2.4) or the legacy ?action=ping|confirm_by_deposit|list_pending
// (vb_dep_api_route lives in deposit.php, loaded in the bootstrap below; the route is re-checked there before any work)
$pathInfo = (string) ($_SERVER['PATH_INFO'] ?? '');
$qAction = (string) ($_GET['action'] ?? '');
if ($pathInfo === '' && !in_array($qAction, ['ping', 'confirm_by_deposit', 'list_pending'], true) && strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), 'deposit_api.php/') === false) {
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
$route = vb_dep_api_route($_SERVER, $_GET);   // exact route (404 for anything unknown, before rate limits and auth)
if ($route === null) {
    vb_dep_api_out(404, ['ok' => false, 'error' => 'action']);
}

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
try {
    // replay check (an event id seen in the last 24 h ⇒ 200 duplicate; AFTER the signature, never for /inquiry), JSON, route-specific `store` rules and dispatch live in vb_dep_api_handle.
    // The event id is recorded only AFTER the deposit row is durable, so a retry of a failed or `busy` request
    // (same id) is processed instead of being acknowledged as duplicate.
    [$code, $out, $record] = vb_dep_api_handle($pdo, $route, $s, (string) $auth['id'], $raw, $now);
    if ($code === 200 && $record) {
        vb_dep_event_record($pdo, $auth['id'], $now);
    } elseif ($code !== 200) {
        vb_dep_api_log($route . ' ' . $code . ' ' . ($out['error'] ?? ''));
    }
    vb_dep_api_out($code, $out);
} catch (PDOException $e) {
    vb_dep_api_log('db: ' . $e->getCode());
    vb_dep_api_out(503, ['ok' => false, 'error' => 'unavailable']);
} catch (Throwable $e) {
    vb_dep_api_log('server: ' . get_class($e) . ' ' . $e->getMessage());
    vb_dep_api_out(500, ['ok' => false, 'error' => 'server']);
}
