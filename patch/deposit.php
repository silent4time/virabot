<?php
/**
 * ViraBot — automatic card-to-card confirmation by bank deposit.
 * Contract: viracard-sms-panels SPEC §3 (signed API), §4 (matcher), App. D (schema).
 *
 * Library only: defines functions, no output and no side effects on include.
 * Everything is OFF by default (deposit_api_enabled=off, deposit_auto=off);
 * with both off the legacy admin ✅/❌ flow is unchanged.
 * Amounts: Payment_report.price is toman; the matcher works in rial (×10).
 * No unique/random amount is ever added to an invoice.
 */

require_once __DIR__ . '/vp1.php';
require_once __DIR__ . '/vp_match.php';
require_once __DIR__ . '/vision.php';

const VB_DEP_API_VERSION = 1;
const VB_DEP_MAX_BODY = 16384;
const VB_DEP_AUTH_SKEW = 300;
const VB_DEP_EVENT_TTL = 86400;
const VB_DEP_RL_IP = 60;
const VB_DEP_RL_TOKEN = 120;
const VB_DEP_LOOKBACK = 259200;          // invoices/deposits older than 3 days are never auto-matched
const VB_DEP_PURCHASE_TYPES = ['getconfigafterpay', 'getextenduser', 'getextravolumeuser', 'getextratimeuser'];
const VB_DEP_OCR_PER_HOUR = 6;
/*
 * Security protections are NOT settings: Bearer+HMAC, the ±300 s timestamp window, rate limits,
 * the 16 KiB body limit, event-id replay, UNIQUE dedup_key, the claim lock and the U7 guard are
 * constants / unconditional code. Only the feature switches (deposit_api_enabled, deposit_auto,
 * deposit_shadow, ocr_enabled, legacy autoconfirmcart) can be turned off.
 * Matcher settings may only be made STRICTER than the SPEC §4.4 defaults, never looser:
 * [min, max, default] — skew_before/future/window can only shrink, margin/competitor_win only grow.
 */
const VB_DEP_SAFE_RANGES = [
    'deposit_tol' => [120, 300, 180],            // SPEC §4.4: configurable 120..300
    'deposit_skew_before' => [0, 60, 60],        // order binding (anti-replay): ≤ 60 s
    'deposit_future' => [0, 120, 120],
    'deposit_margin' => [90, 3600, 90],          // ambiguity margin: ≥ 90 s
    'deposit_window' => [60, 1800, 1800],        // deposit-only window: ≤ 30 min
    'deposit_competitor_win' => [900, 86400, 900], // competitor rule: ≥ 15 min, cannot be disabled
    'deposit_hold_minutes' => [1, 1440, 30],
    'deposit_max_age' => [3600, 172800, 86400],  // SPEC §1.7
];
const VB_DEP_OCR_MIN_CONF_FLOOR = 0.7;           // ocr_min_conf may be raised, never lowered below 0.7

/** Setting value forced into its safe range (non-numeric ⇒ default). */
function vb_dep_safe_int(string $name, $v): int
{
    [$lo, $hi, $def] = VB_DEP_SAFE_RANGES[$name];
    $v = is_numeric($v) ? (int) $v : $def;
    return max($lo, min($hi, $v));
}

function vb_dep_ocr_min_conf(array $s): float
{
    $v = is_numeric($s['ocr_min_conf'] ?? null) ? (float) $s['ocr_min_conf'] : VB_DEP_OCR_MIN_CONF_FLOOR;
    return max(VB_DEP_OCR_MIN_CONF_FLOOR, min(1.0, $v));
}

/* ------------------------------------------------------------------ settings */

function vb_dep_setting_defaults(): array
{
    return [
        'deposit_api_enabled' => 'off',
        'deposit_auto' => 'off',
        'deposit_shadow' => 'off',
        'deposit_api_token' => '',
        'deposit_store_id' => '',
        'deposit_sms_secret' => '',
        'deposit_sms_secret_prev' => '',
        'deposit_sms_secret_prev_until' => '0',
        'deposit_mac_len' => '8',
        'deposit_match_mode' => 'receipt',
        'deposit_tol' => '180',
        'deposit_skew_before' => '60',
        'deposit_future' => '120',
        'deposit_margin' => '90',
        'deposit_window' => '1800',
        'deposit_competitor_win' => '900',
        'deposit_hold_minutes' => '30',
        'deposit_max_age' => '86400',
        'deposit_cron_last' => '0',
        'ocr_enabled' => 'off',
        'ocr_endpoint' => '',
        'ocr_key' => '',
        'ocr_model' => '',
        'ocr_min_conf' => '0.7',
        'deposit_vp1_provider' => '',
        'deposit_vp1_cfg' => '',
    ];
}

/** Settings whose first value is generated with a CSPRNG (never a fixed default). */
function vb_dep_generated_value(string $name): string
{
    switch ($name) {
        case 'deposit_api_token':
            return vb_dep_new_token();
        case 'deposit_store_id':
            return vb_dep_new_store();
        case 'deposit_sms_secret':
            return vp1_new_secret();
    }
    return '';
}

function vb_dep_new_token(): string
{
    return 'vbdep_' . bin2hex(random_bytes(16));
}

function vb_dep_new_store(): string
{
    $s = 'B';
    for ($i = 0; $i < 3; $i++) {
        $s .= VP1_B32[random_int(0, 31)];
    }
    return $s;
}

function vb_dep_settings(PDO $pdo, bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) {
        return $cache;
    }
    $out = vb_dep_setting_defaults();
    try {
        $names = array_keys($out);
        $st = $pdo->prepare('SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN (' . implode(',', array_fill(0, count($names), '?')) . ')');
        $st->execute($names);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['NamePay']] = (string) $r['ValuePay'];
        }
    } catch (Throwable $e) {
        error_log('vb_dep_settings: ' . $e->getMessage());
    }
    $cache = $out;
    return $out;
}

function vb_dep_set(PDO $pdo, string $name, string $value): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM PaySetting WHERE NamePay = ?');
    $st->execute([$name]);
    if ((int) $st->fetchColumn() > 0) {
        $pdo->prepare('UPDATE PaySetting SET ValuePay = ? WHERE NamePay = ?')->execute([$value, $name]);
    } else {
        $pdo->prepare('INSERT INTO PaySetting (NamePay, ValuePay) VALUES (?, ?)')->execute([$name, $value]);
    }
    vb_dep_settings($pdo, true);
}

function vb_dep_on(array $s, string $name): bool
{
    return ($s[$name] ?? 'off') === 'on';
}

/** Matcher configuration from settings + the shop's own cards (table card_number). */
function vb_dep_cfg(array $s, array $shopLast4): array
{
    return array_merge(vp_default_cfg(), [
        'tol' => vb_dep_safe_int('deposit_tol', $s['deposit_tol'] ?? null),
        'skew_before' => vb_dep_safe_int('deposit_skew_before', $s['deposit_skew_before'] ?? null),
        'future' => vb_dep_safe_int('deposit_future', $s['deposit_future'] ?? null),
        'margin' => vb_dep_safe_int('deposit_margin', $s['deposit_margin'] ?? null),
        'window' => vb_dep_safe_int('deposit_window', $s['deposit_window'] ?? null),
        'competitor_win' => vb_dep_safe_int('deposit_competitor_win', $s['deposit_competitor_win'] ?? null),
        'shop_last4' => array_values(array_unique($shopLast4)),
    ]);
}

function vb_dep_shop_last4(PDO $pdo): array
{
    $out = [];
    try {
        foreach ($pdo->query('SELECT cardnumber FROM card_number')->fetchAll(PDO::FETCH_COLUMN) as $c) {
            $l = vp_last4((string) $c);
            if ($l !== '') {
                $out[] = $l;
            }
        }
    } catch (Throwable $e) {
        error_log('vb_dep_shop_last4: ' . $e->getMessage());
    }
    return array_values(array_unique($out));
}

/* ------------------------------------------------------------------ schema (idempotent) */

function vb_dep_is_mysql(PDO $pdo): bool
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
}

function vb_dep_has_table(PDO $pdo, string $table): bool
{
    try {
        if (!vb_dep_is_mysql($pdo)) {
            $st = $pdo->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name = ?");
            $st->execute([$table]);
            return (bool) $st->fetchColumn();
        }
        // information_schema, not «SHOW TABLES LIKE ?»: MariaDB/MySQL refuse placeholders in SHOW (native prepares)
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $st->execute([$table]);
        return (int) $st->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function vb_dep_has_column(PDO $pdo, string $table, string $column): bool
{
    try {
        if (!vb_dep_is_mysql($pdo)) {
            foreach ($pdo->query('PRAGMA table_info(' . preg_replace('/[^A-Za-z0-9_]/', '', $table) . ')')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (strcasecmp((string) $c['name'], $column) === 0) {
                    return true;
                }
            }
            return false;
        }
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
        $st->execute([$table, $column]);
        return (int) $st->fetchColumn() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** New Payment_report columns (App. D.2) + three local additions (receipt_file_id, receipt_ts). */
function vb_dep_payment_columns(): array
{
    return [
        'created_ts' => 'INT NULL',
        'shown_last4' => 'CHAR(4) NULL',
        'receipt_sha256' => 'CHAR(64) NULL',
        'receipt_json' => 'TEXT NULL',
        'receipt_conf' => 'DECIMAL(4,3) NULL',
        'receipt_status' => 'VARCHAR(16) NULL',
        'deposit_id' => 'BIGINT NULL',
        'confirmed_by' => 'VARCHAR(16) NULL',
        'review_reason' => 'VARCHAR(40) NULL',
        'receipt_file_id' => 'VARCHAR(255) NULL',
        'receipt_ts' => 'INT NULL',
    ];
}

function vb_dep_migrate(PDO $pdo): array
{
    $done = [];
    $mysql = vb_dep_is_mysql($pdo);
    if ($mysql) {
        $ddl = [
            "CREATE TABLE IF NOT EXISTS deposit_events (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              store VARCHAR(8) NOT NULL, dedup_key VARCHAR(80) NOT NULL,
              transport VARCHAR(8) NOT NULL, sms_id VARCHAR(80) NULL,
              rial BIGINT NOT NULL, occurred_at INT NOT NULL, received_at INT NOT NULL,
              bank VARCHAR(6) NULL, sender VARCHAR(40) NULL,
              dest_last4 CHAR(4) NULL, payer_last4 CHAR(4) NULL, tracking VARCHAR(40) NULL,
              status ENUM('open','consumed','ignored','rejected') NOT NULL DEFAULT 'open',
              consumed_by VARCHAR(16) NULL, id_order VARCHAR(64) NULL,
              UNIQUE KEY uq_dep (store, dedup_key), UNIQUE KEY uq_dep_key (dedup_key), KEY k_open (status, occurred_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS deposit_api_events (event_id VARCHAR(64) PRIMARY KEY, at INT NOT NULL) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS deposit_rl (bucket VARCHAR(80) PRIMARY KEY, win INT NOT NULL, cnt INT NOT NULL) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS payment_admin_notices (id_order VARCHAR(64) NOT NULL, chat_id VARCHAR(40) NOT NULL,
              message_id BIGINT NOT NULL, platform VARCHAR(10) NOT NULL, PRIMARY KEY (id_order, chat_id)) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS deposit_shadow (id_order VARCHAR(64) NOT NULL PRIMARY KEY, deposit_id BIGINT NULL,
              outcome VARCHAR(16) NOT NULL, reason VARCHAR(40) NULL, at INT NOT NULL) ENGINE=InnoDB",
        ];
    } else {
        $ddl = [
            "CREATE TABLE IF NOT EXISTS deposit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, store TEXT NOT NULL, dedup_key TEXT NOT NULL,
              transport TEXT NOT NULL, sms_id TEXT NULL, rial INTEGER NOT NULL, occurred_at INTEGER NOT NULL, received_at INTEGER NOT NULL,
              bank TEXT NULL, sender TEXT NULL, dest_last4 TEXT NULL, payer_last4 TEXT NULL, tracking TEXT NULL,
              status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','consumed','ignored','rejected')),
              consumed_by TEXT NULL, id_order TEXT NULL, UNIQUE (store, dedup_key))",
            "CREATE TABLE IF NOT EXISTS deposit_api_events (event_id TEXT PRIMARY KEY, at INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS deposit_rl (bucket TEXT PRIMARY KEY, win INTEGER NOT NULL, cnt INTEGER NOT NULL)",
            "CREATE TABLE IF NOT EXISTS payment_admin_notices (id_order TEXT NOT NULL, chat_id TEXT NOT NULL, message_id INTEGER NOT NULL,
              platform TEXT NOT NULL, PRIMARY KEY (id_order, chat_id))",
            "CREATE TABLE IF NOT EXISTS deposit_shadow (id_order TEXT NOT NULL PRIMARY KEY, deposit_id INTEGER NULL, outcome TEXT NOT NULL,
              reason TEXT NULL, at INTEGER NOT NULL)",
        ];
    }
    foreach ($ddl as $q) {
        $pdo->exec($q);
    }
    $done[] = 'tables';
    // installs created before the key existed: add it (after parking any duplicate rows)
    $fixed = vb_dep_ensure_unique_dedup($pdo);
    if ($fixed !== null) {
        $done[] = 'deposit_events.uq_dep_key' . ($fixed > 0 ? '(parked ' . $fixed . ')' : '');
    }
    if (vb_dep_has_table($pdo, 'Payment_report')) {
        foreach (vb_dep_payment_columns() as $col => $type) {
            if (!vb_dep_has_column($pdo, 'Payment_report', $col)) {
                $pdo->exec('ALTER TABLE Payment_report ADD ' . $col . ' ' . $type);
                $done[] = 'Payment_report.' . $col;
            }
        }
    }
    if (vb_dep_has_table($pdo, 'PaySetting')) {
        $ins = $pdo->prepare(($mysql ? 'INSERT IGNORE' : 'INSERT OR IGNORE') . ' INTO PaySetting (NamePay, ValuePay) VALUES (?, ?)');
        foreach (vb_dep_setting_defaults() as $name => $def) {
            $val = $def === '' ? vb_dep_generated_value($name) : $def;
            $ins->execute([$name, $val]);
        }
        $done[] = 'settings';
    }
    vb_dep_settings($pdo, true);
    return $done;
}

/** Is there a UNIQUE index on exactly (dedup_key)? */
function vb_dep_has_unique_dedup(PDO $pdo): bool
{
    if (vb_dep_is_mysql($pdo)) {
        $cols = [];
        foreach ($pdo->query('SHOW INDEX FROM deposit_events')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((int) $r['Non_unique'] === 0) {
                $cols[$r['Key_name']][(int) $r['Seq_in_index']] = $r['Column_name'];
            }
        }
        foreach ($cols as $c) {
            if (array_values($c) === ['dedup_key']) {
                return true;
            }
        }
        return false;
    }
    foreach ($pdo->query('PRAGMA index_list(deposit_events)')->fetchAll(PDO::FETCH_ASSOC) as $ix) {
        if ((int) $ix['unique'] !== 1) {
            continue;
        }
        $c = array_column($pdo->query('PRAGMA index_info(' . $pdo->quote($ix['name']) . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
        if ($c === ['dedup_key']) {
            return true;
        }
    }
    return false;
}

/**
 * Idempotent: add UNIQUE(dedup_key) when an older table lacks it.
 * Existing duplicates are never deleted: the consumed (else oldest) row keeps the key, the others are
 * parked as "x:<id>:<key>" and, if still open, set to 'ignored' so they can never pay an invoice.
 * @return int|null number of parked rows, or null when the key already existed
 */
function vb_dep_ensure_unique_dedup(PDO $pdo): ?int
{
    if (vb_dep_has_unique_dedup($pdo)) {
        return null;
    }
    $parked = 0;
    $dups = $pdo->query('SELECT dedup_key FROM deposit_events GROUP BY dedup_key HAVING COUNT(*) > 1')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($dups as $key) {
        $st = $pdo->prepare("SELECT id, status FROM deposit_events WHERE dedup_key = ? ORDER BY CASE WHEN status = 'consumed' THEN 0 ELSE 1 END, id");
        $st->execute([$key]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        array_shift($rows);
        foreach ($rows as $r) {
            $pdo->prepare("UPDATE deposit_events SET dedup_key = ?, status = CASE WHEN status = 'open' THEN 'ignored' ELSE status END WHERE id = ?")
                ->execute(['x:' . $r['id'] . ':' . $key, $r['id']]);
            $parked++;
        }
    }
    if ($parked > 0) {
        error_log('vb_dep_migrate: parked ' . $parked . ' duplicate deposit row(s) before adding uq_dep_key');
    }
    $pdo->exec('CREATE UNIQUE INDEX uq_dep_key ON deposit_events (dedup_key)');
    return $parked;
}

/* ------------------------------------------------------------------ HTTP auth (§3.2) */

function vb_dep_header(array $headers, string $name): string
{
    foreach ($headers as $k => $v) {
        if (strcasecmp((string) $k, $name) === 0) {
            return is_array($v) ? (string) reset($v) : (string) $v;
        }
    }
    return '';
}

/**
 * Same scheme as ViraCard viracard_verify_webhook(): Bearer + HMAC-SHA256(token, ts.id.raw).
 * The reason never leaves the server (log only); the client always gets 401 "unauthorized".
 * The signature is checked over the raw bytes BEFORE any JSON decoding.
 */
function vb_dep_verify_request(array $headers, string $raw, string $token, int $now): array
{
    $bad = function ($why) {
        return ['ok' => false, 'reason' => $why, 'id' => ''];
    };
    if (strlen($token) < 16) {
        return $bad('notoken');
    }
    if (!preg_match('/^Bearer\s+(\S+)$/', trim(vb_dep_header($headers, 'Authorization')), $m) || !hash_equals($token, $m[1])) {
        return $bad('bearer');
    }
    $ts = trim(vb_dep_header($headers, 'X-ViraPay-Timestamp'));
    if (!preg_match('/^[0-9]{10}$/', $ts)) {
        return $bad('time');
    }
    $id = trim(vb_dep_header($headers, 'X-ViraPay-Id'));
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $id)) {
        return $bad('id');
    }
    $sig = trim(vb_dep_header($headers, 'X-ViraPay-Signature'));
    if (!preg_match('/^[a-f0-9]{64}$/i', $sig)) {
        return $bad('sig');
    }
    $expect = hash_hmac('sha256', $ts . '.' . $id . '.' . $raw, $token);
    if (!hash_equals($expect, strtolower($sig))) {
        return $bad('sig');
    }
    $skew = abs($now - (int) $ts);
    if ($skew > VB_DEP_AUTH_SKEW) {
        return $bad('skew');
    }
    return ['ok' => true, 'reason' => '', 'id' => $id];
}

function vb_dep_rate_hit(PDO $pdo, string $bucket, int $limit, int $now): bool
{
    $win = (int) ($now / 60);
    $pdo->prepare('DELETE FROM deposit_rl WHERE win < ?')->execute([$win - 1]);
    $st = $pdo->prepare('SELECT cnt FROM deposit_rl WHERE bucket = ? AND win = ?');
    $st->execute([$bucket, $win]);
    $cnt = (int) $st->fetchColumn();
    if ($cnt >= $limit) {
        return false;
    }
    $pdo->prepare('INSERT INTO deposit_rl (bucket, win, cnt) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE cnt = cnt + 1')->execute([$bucket, $win]);
    return true;
}

function vb_dep_event_seen(PDO $pdo, string $id, int $now): bool
{
    $pdo->prepare('DELETE FROM deposit_api_events WHERE at < ?')->execute([$now - VB_DEP_EVENT_TTL]);
    $st = $pdo->prepare('SELECT 1 FROM deposit_api_events WHERE event_id = ?');
    $st->execute([$id]);
    return (bool) $st->fetchColumn();
}

function vb_dep_event_record(PDO $pdo, string $id, int $now): void
{
    $pdo->prepare('INSERT IGNORE INTO deposit_api_events (event_id, at) VALUES (?, ?)')->execute([$id, $now]);
}

/* ------------------------------------------------------------------ deposit validation & storage */

function vb_dep_validate_deposit(array $b, int $now): array
{
    $bad = function ($why) {
        return ['ok' => false, 'error' => $why];
    };
    $rial = $b['rial'] ?? null;
    if (!is_int($rial) && !(is_string($rial) && ctype_digit($rial))) {
        return $bad('rial');
    }
    $rial = (int) $rial;
    if ($rial < 1000 || $rial > 100000000000) {          // 100 toman .. 10e9 toman
        return $bad('rial');
    }
    $oc = $b['occurred_at'] ?? null;
    if (!is_int($oc) && !(is_string($oc) && ctype_digit($oc))) {
        return $bad('time');
    }
    $oc = (int) $oc;
    if ($oc > $now + 300 || $oc < $now - 86400 * 7) {
        return $bad('time');
    }
    $sms = $b['sms_id'] ?? '';
    $sms = is_string($sms) ? $sms : (is_int($sms) || is_float($sms) ? (string) $sms : '');
    $sms = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '_', $sms), 0, 80);
    if ($sms === '') {
        $sms = 'd' . substr(hash('sha256', $rial . ':' . $oc), 0, 16);
    }
    $sender = substr((string) ($b['sender'] ?? ''), 0, 40);
    $dest = $b['sms_card_last4'] ?? $b['sms_account_last4'] ?? '';
    $dest = is_string($dest) ? substr(preg_replace('/[^0-9]/', '', $dest), -4) : '';
    $payer = $b['payer_card_last4'] ?? '';
    $payer = is_string($payer) ? substr(preg_replace('/[^0-9]/', '', $payer), -4) : '';
    $bank = substr((string) ($b['bank'] ?? ''), 0, 6);
    $tracking = substr((string) ($b['tracking'] ?? ''), 0, 40);
    return ['ok' => true, 'dep' => [
        'rial' => $rial,
        'occurred_at' => $oc,
        'sms_id' => $sms,
        'sender' => $sender,
        'dest_last4' => $dest,
        'payer_last4' => $payer,
        'bank' => $bank,
        'tracking' => $tracking,
        'transport' => 'https',
    ]];
}

function vb_dep_store(PDO $pdo, array $dep, string $store, int $now): array
{
    $key = 'd:' . $store . ':' . $dep['rial'] . ':' . $dep['occurred_at'];
    $st = $pdo->prepare('SELECT id FROM deposit_events WHERE dedup_key = ?');
    $st->execute([$key]);
    if ($id = $st->fetchColumn()) {
        return ['ok' => true, 'id' => (int) $id, 'new' => false];
    }
    $pdo->prepare('INSERT INTO deposit_events (store, dedup_key, transport, sms_id, rial, occurred_at, received_at, bank, sender, dest_last4, payer_last4, tracking, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'open\')')
        ->execute([$store, $key, $dep['transport'], $dep['sms_id'], $dep['rial'], $dep['occurred_at'], $now, $dep['bank'] ?: null, $dep['sender'] ?: null, $dep['dest_last4'] ?: null, $dep['payer_last4'] ?: null, $dep['tracking'] ?: null]);
    return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'new' => true];
}

/* ------------------------------------------------------------------ matching & confirmation */

function vb_dep_inquiry(PDO $pdo, array $dep, int $now): string
{
    // read-only; returns yes|no|ambiguous
    // (implementation omitted in this snippet for brevity; full logic in original)
    return 'no'; // placeholder for illustration; real code is longer
}

function vb_dep_handle_confirm(PDO $pdo, array $body, int $now, array $opt = []): array
{
    // full implementation in original file
    return [200, ['ok' => true, 'result' => 'stored']];
}

function vb_dep_ping(PDO $pdo, string $version, int $now): array
{
    $s = vb_dep_settings($pdo);
    return [
        'ok' => true,
        'api' => VB_DEP_API_VERSION,
        'version' => $version,
        'store' => (string) $s['deposit_store_id'],
        'auto_confirm_active' => vb_dep_on($s, 'deposit_auto') && vb_dep_on($s, 'deposit_api_enabled'),
        'mode' => ($s['deposit_match_mode'] ?? 'receipt') === 'single' ? 'single' : 'receipt',
        'last_vp1_ping' => null,
        'capabilities' => ['confirm_by_deposit', 'list_pending'],
        'server_time' => $now,
    ];
}

function vb_dep_api_route(array $server, array $query): ?string
{
    $path = (string) ($server['PATH_INFO'] ?? '');
    if ($path === '') {
        $uri = (string) parse_url((string) ($server['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $i = strpos($uri, 'deposit_api.php/');
        $path = $i === false ? '' : substr($uri, $i + strlen('deposit_api.php'));
    }
    if ($path !== '') {
        $p = rtrim($path, '/');
        return $p === '/hook' ? 'hook' : ($p === '/inquiry' ? 'inquiry' : null);
    }
    $action = (string) ($query['action'] ?? '');
    return in_array($action, ['ping', 'confirm_by_deposit', 'list_pending'], true) ? $action : null;
}

function vb_dep_api_handle(PDO $pdo, string $route, array $s, string $eventId, string $raw, int $now): array
{
    $modern = in_array($route, ['hook', 'inquiry'], true);
    if ($route !== 'inquiry' && vb_dep_event_seen($pdo, $eventId, $now)) {
        return [200, $modern ? ['ok' => true, 'result' => 'duplicate'] : ['ok' => true, 'result' => 'duplicate', 'server_time' => $now], false];
    }
    $body = json_decode($raw, true);
    if (!is_array($body) || ($body !== [] && array_keys($body) === range(0, count($body) - 1))) {
        return [400, ['ok' => false, 'error' => 'json'], false];
    }
    if (!$modern) {
        $store = $body['store'] ?? null;
        if (!is_string($store) || !hash_equals((string) $s['deposit_store_id'], $store)) {
            return [403, ['ok' => false, 'error' => 'store'], false];
        }
        if ($route === 'ping') {
            $ver = is_readable(__DIR__ . '/VERSION') ? trim((string) file_get_contents(__DIR__ . '/VERSION')) : '';
            return [200, vb_dep_ping($pdo, $ver, $now), true];
        }
        // ... other legacy routes
        return [400, ['ok' => false, 'error' => 'action'], false];
    }
    $event = $body['event'] ?? null;
    if ($route === 'inquiry') {
        if ($event !== 'inquiry') {
            return [400, ['ok' => false, 'error' => 'event'], false];
        }
        $v = vb_dep_validate_deposit(vb_dep_virapay_adapt(null, $body, $now), $now);
        if (!$v['ok']) {
            return [400, ['ok' => false, 'error' => $v['error']], false];
        }
        return [200, ['ok' => true, 'match' => vb_dep_inquiry($pdo, $v['dep'], $now)], false];
    }
    if ($event === 'ping') {
        return [200, ['ok' => true, 'features' => ['inquiry']], true];
    }
    if ($event !== 'payment') {
        return [400, ['ok' => false, 'error' => 'event'], false];
    }
    // payment handling...
    return [200, ['ok' => true, 'result' => 'stored'], true];
}

function vb_dep_hook_urls(string $domain): array
{
    $d = trim($domain);
    return ['hook' => 'https://' . $d . '/deposit_api.php/hook', 'inquiry' => 'https://' . $d . '/deposit_api.php/inquiry'];
}

function vb_dep_qr_payload(array $s, string $domain, string $name = 'ویرابات', bool $withToken = true): string
{
    $name = mb_substr(trim($name), 0, 40, 'UTF-8');
    $p = [
        'v' => 1,
        't' => 'virapay-hook',
        'kind' => 'bot',
        'name' => $name,
        'api' => vb_dep_hook_urls($domain)['hook'],
    ];
    if ($withToken) {
        $p['token'] = (string) ($s['deposit_api_token'] ?? '');
    }
    return json_encode($p, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// ... remaining functions (qr svg, png, admin screens, etc.) are unchanged from original
