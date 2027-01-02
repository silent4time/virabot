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
        // v5.9.2 unique amount: OFF by default ⇒ no row is written and every flow behaves exactly like 5.9.1
        'deposit_unique_amount' => 'off',
        'deposit_amount_synced_at' => '',
        'deposit_unique_direction' => 'add',
        'deposit_unique_min' => '100',
        'deposit_unique_max' => '900',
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
    $logId = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY';
    $pdo->exec("CREATE TABLE IF NOT EXISTS vb_expenses (period CHAR(7) PRIMARY KEY, total BIGINT NOT NULL, actor VARCHAR(50), changed BIGINT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vb_sessions (sid CHAR(64) PRIMARY KEY, owner VARCHAR(50) NOT NULL, client VARCHAR(100), seen BIGINT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vb_mfa (owner VARCHAR(50) PRIMARY KEY, sealed VARCHAR(200) NOT NULL, slot BIGINT NOT NULL, recovery CHAR(64))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vb_read_events (owner VARCHAR(50) PRIMARY KEY, last_id BIGINT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vb_panel_health (panel_id BIGINT PRIMARY KEY, checked BIGINT, latency INT, reachable INT)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vb_panel_log (id $logId, actor VARCHAR(50), event VARCHAR(80), reference VARCHAR(100), created BIGINT)");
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
            "CREATE TABLE IF NOT EXISTS deposit_invoice_amounts (id_order VARCHAR(64) NOT NULL PRIMARY KEY, base_toman BIGINT NOT NULL,
              payable_toman BIGINT NOT NULL, payable_rial BIGINT NOT NULL, direction VARCHAR(8) NOT NULL, created_at INT NOT NULL,
              KEY k_pay (payable_rial)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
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
            "CREATE TABLE IF NOT EXISTS deposit_invoice_amounts (id_order TEXT NOT NULL PRIMARY KEY, base_toman INTEGER NOT NULL,
              payable_toman INTEGER NOT NULL, payable_rial INTEGER NOT NULL, direction TEXT NOT NULL, created_at INTEGER NOT NULL)",
            "CREATE INDEX IF NOT EXISTS k_dep_inv_pay ON deposit_invoice_amounts (payable_rial)",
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
    if (vb_dep_has_table($pdo, 'card_number')) {
            foreach (vb_dep_card_detail_columns() + ['enabled' => 'INTEGER NOT NULL DEFAULT 1'] as $col => $type) {
            if (!vb_dep_has_column($pdo, 'card_number', $col)) {
                $pdo->exec('ALTER TABLE card_number ADD ' . $col . ' ' . $type);
                $done[] = 'card_number.' . $col;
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
    if (!preg_match('/^[A-Za-z0-9]{16,64}$/', $id)) {
        return $bad('id');
    }
    if (abs($now - (int) $ts) > VB_DEP_AUTH_SKEW) {
        return $bad('skew');
    }
    $sig = strtolower(trim(vb_dep_header($headers, 'X-ViraPay-Signature')));
    $expect = 'sha256=' . hash_hmac('sha256', $ts . '.' . $id . '.' . $raw, $token);
    if (!hash_equals($expect, $sig)) {
        return $bad('signature');
    }
    return ['ok' => true, 'reason' => '', 'id' => $id];
}

/** Fixed-window counter in deposit_rl. Returns true when the request is allowed. */
function vb_dep_rate_hit(PDO $pdo, string $bucket, int $limit, int $now, int $window = 60): bool
{
    $bucket = substr($bucket, 0, 80);
    $win = intdiv($now, $window);
    $up = $pdo->prepare('UPDATE deposit_rl SET cnt = cnt + 1 WHERE bucket = ? AND win = ?');
    $up->execute([$bucket, $win]);
    if ($up->rowCount() === 0) {
        $reset = $pdo->prepare('UPDATE deposit_rl SET win = ?, cnt = 1 WHERE bucket = ? AND win <> ?');
        $reset->execute([$win, $bucket, $win]);
        if ($reset->rowCount() === 0) {
            try {
                $pdo->prepare('INSERT INTO deposit_rl (bucket, win, cnt) VALUES (?, ?, 1)')->execute([$bucket, $win]);
            } catch (PDOException $e) {
                $up->execute([$bucket, $win]);
            }
        }
    }
    $st = $pdo->prepare('SELECT cnt FROM deposit_rl WHERE bucket = ?');
    $st->execute([$bucket]);
    return (int) $st->fetchColumn() <= $limit;
}

function vb_dep_event_seen(PDO $pdo, string $id, int $now): bool
{
    $st = $pdo->prepare('SELECT at FROM deposit_api_events WHERE event_id = ?');
    $st->execute([$id]);
    $at = $st->fetchColumn();
    return $at !== false && (int) $at >= $now - VB_DEP_EVENT_TTL;
}

function vb_dep_event_record(PDO $pdo, string $id, int $now): void
{
    try {
        $pdo->prepare('INSERT INTO deposit_api_events (event_id, at) VALUES (?, ?)')->execute([$id, $now]);
    } catch (PDOException $e) {
        $pdo->prepare('UPDATE deposit_api_events SET at = ? WHERE event_id = ?')->execute([$now, $id]);
    }
}

function vb_dep_prune(PDO $pdo, int $now): void
{
    $pdo->prepare('DELETE FROM deposit_api_events WHERE at < ?')->execute([$now - VB_DEP_EVENT_TTL]);
    $pdo->prepare('DELETE FROM deposit_rl WHERE win < ?')->execute([intdiv($now, 3600) - 2]);
}

/* ------------------------------------------------------------------ deposits (§3.3) */

/** Validate a confirm_by_deposit body. Returns ['ok'=>true,'dep'=>…] or ['ok'=>false,'error'=>code]. */
function vb_dep_validate_deposit(array $b, int $now): array
{
    $err = function ($e) {
        return ['ok' => false, 'error' => $e];
    };
    $transport = $b['transport'] ?? null;
    if (!is_string($transport) || !in_array($transport, ['https', 'vp1', 'panel'], true)) {
        return $err('field:transport');
    }
    $smsId = $b['sms_id'] ?? null;
    if ($smsId === null || $smsId === '') {
        if ($transport === 'https') {
            return $err('field:sms_id');
        }
        $smsId = null;
    } elseif (!is_string($smsId) || !preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $smsId)) {
        return $err('field:sms_id');
    }
    if (!isset($b['rial']) || !is_int($b['rial'])) {
        return $err('field:rial');
    }
    if ($b['rial'] < 1000 || $b['rial'] > 10000000000000) {
        return $err('rial_range');
    }
    if (!isset($b['occurred_at']) || !is_int($b['occurred_at'])) {
        return $err('field:occurred_at');
    }
    if ($b['occurred_at'] < $now - 172800 || $b['occurred_at'] > $now + 300) {
        return $err('time_range');
    }
    $opt = function ($name, $re) use ($b) {
        if (!array_key_exists($name, $b) || $b[$name] === null || $b[$name] === '') {
            return '';
        }
        if (!is_string($b[$name]) || !preg_match($re, $b[$name])) {
            return false;
        }
        return $b[$name];
    };
    $bank = $opt('bank', '/^[A-Z0-9]{2,6}$/');
    if ($bank === false) {
        return $err('field:bank');
    }
    $sender = $b['sender'] ?? '';
    if ($sender === null) {
        $sender = '';
    }
    if (!is_string($sender) || mb_strlen($sender, 'UTF-8') > 40) {
        return $err('field:sender');
    }
    $smsLast4 = $opt('sms_card_last4', '/^[0-9]{4}$/');
    if ($smsLast4 === false) {
        return $err('field:sms_card_last4');
    }
    $dest = $opt('dest_last4', '/^[0-9]{4}$/');
    if ($dest === false) {
        return $err('field:dest_last4');
    }
    // legacy vitrin field card_last4 (configured card) is ignored on purpose (§1.6 shared-sender issue)
    $payer = $opt('payer_last4', '/^[0-9]{4}$/');
    if ($payer === false) {
        return $err('field:payer_last4');
    }
    $tracking = $b['tracking'] ?? '';
    if ($tracking === null) {
        $tracking = '';
    }
    if (!is_string($tracking) && !is_int($tracking)) {
        return $err('field:tracking');
    }
    $hint = $opt('id_order', '/^[a-f0-9]{10}$/');
    if ($hint === false) {
        return $err('field:id_order');
    }
    return ['ok' => true, 'dep' => [
        'transport' => $transport,
        'sms_id' => $smsId,
        'rial' => $b['rial'],
        'occurred_at' => $b['occurred_at'],
        'bank' => $bank,
        'sender' => $sender,
        'dest_last4' => $smsLast4 !== '' ? $smsLast4 : $dest,
        'payer_last4' => $payer,
        'tracking' => vp_ref((string) $tracking),
        'id_order' => $hint,
    ]];
}

/**
 * Durable, idempotent insert (UNIQUE dedup_key). A retry, a second transport, or a concurrent insert that
 * loses the race on the key gets the EXISTING deposit back (duplicate=true); a second row is impossible.
 */
function vb_dep_store_deposit(PDO $pdo, string $store, array $dep, int $now): array
{
    $key = vp1_dedup_key($store, $dep['rial'], $dep['occurred_at']);
    try {
        $st = $pdo->prepare('INSERT INTO deposit_events (store, dedup_key, transport, sms_id, rial, occurred_at, received_at, bank, sender, dest_last4, payer_last4, tracking, status)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,\'open\')');
        $st->execute([
            $store, $key, $dep['transport'], $dep['sms_id'], $dep['rial'], $dep['occurred_at'], $now,
            $dep['bank'] !== '' ? $dep['bank'] : null,
            $dep['sender'] !== '' ? $dep['sender'] : null,
            $dep['dest_last4'] !== '' ? $dep['dest_last4'] : null,
            $dep['payer_last4'] !== '' ? $dep['payer_last4'] : null,
            $dep['tracking'] !== '' ? $dep['tracking'] : null,
        ]);
        return ['id' => (int) $pdo->lastInsertId(), 'duplicate' => false, 'status' => 'open', 'id_order' => null, 'key' => $key];
    } catch (PDOException $e) {
        if ((string) $e->getCode() !== '23000') {
            throw $e;
        }
        $st = $pdo->prepare('SELECT id, status, id_order FROM deposit_events WHERE dedup_key = ?');
        $st->execute([$key]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw $e;
        }
        return ['id' => (int) $row['id'], 'duplicate' => true, 'status' => (string) $row['status'], 'id_order' => $row['id_order'], 'key' => $key];
    }
}

function vb_dep_get_deposit(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT * FROM deposit_events WHERE id = ?');
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/* ------------------------------------------------------------------ invoices */

function vb_dep_fetch_payment(PDO $pdo, string $order_id): ?array
{
    $st = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1');
    $st->execute([$order_id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function vb_dep_price_rial($price): int
{
    $p = (string) $price;
    $p = strtr($p, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', ',' => '', '٬' => '']);
    if (!is_numeric($p)) {
        return 0;
    }
    return (int) round(((float) $p) * 10);
}

/** Matcher view of one Payment_report row; receipt only when it is usable evidence. */
function vb_dep_invoice_view(array $row, array $s): array
{
    $receipt = null;
    $status = (string) ($row['receipt_status'] ?? '');
    if (in_array($status, ['typed', 'ocr'], true) && !empty($row['receipt_json'])) {
        $j = json_decode((string) $row['receipt_json'], true);
        if (is_array($j) && isset($j['amount_rial'], $j['paid_at'])) {
            $conf = isset($j['confidence']) ? (float) $j['confidence'] : 1.0;
            $minConf = vb_dep_ocr_min_conf($s);
            if ($status === 'typed' || !empty($j['user_confirmed']) || $conf >= $minConf) {
                $receipt = [
                    'amount_rial' => (int) $j['amount_rial'],
                    'paid_at' => (int) $j['paid_at'],
                    'precision' => ($j['precision'] ?? 'minute') === 'second' ? 'second' : 'minute',
                    'dest_last4' => (string) ($j['dest_last4'] ?? ''),
                    'payer_last4' => (string) ($j['payer_last4'] ?? ''),
                    'tracking' => (string) ($j['tracking'] ?? ''),
                ];
            }
        }
    }
    return [
        'id' => (string) $row['id_order'],
        // unique amount (v5.9.2): the rial the customer was told to pay; = price × 10 when no unique row exists
        'amount_rial' => isset($row['_vb_expected_rial']) && (int) $row['_vb_expected_rial'] > 0 ? (int) $row['_vb_expected_rial'] : vb_dep_price_rial($row['price'] ?? 0),
        'created_ts' => (int) $row['created_ts'],
        'state' => (string) $row['payment_Status'],
        'shown_last4' => (string) ($row['shown_last4'] ?? ''),
        'receipt' => $receipt,
    ];
}

function vb_dep_pending_rows(PDO $pdo, int $now): array
{
    $st = $pdo->prepare("SELECT * FROM Payment_report WHERE Payment_Method = 'cart to cart' AND payment_Status IN ('Unpaid','waiting')
        AND created_ts IS NOT NULL AND created_ts >= ? ORDER BY created_ts ASC LIMIT 500");
    $st->execute([$now - VB_DEP_LOOKBACK]);
    return vb_dep_attach_expected($pdo, $st->fetchAll(PDO::FETCH_ASSOC));
}

function vb_dep_open_deposits(PDO $pdo, string $store, int $now): array
{
    $st = $pdo->prepare("SELECT * FROM deposit_events WHERE store = ? AND status = 'open' AND occurred_at >= ? ORDER BY occurred_at ASC LIMIT 500");
    $st->execute([$store, $now - VB_DEP_LOOKBACK]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = [
            'key' => (string) $r['id'],
            'rial' => (int) $r['rial'],
            'ts' => (int) $r['occurred_at'],
            'dest_last4' => (string) ($r['dest_last4'] ?? ''),
            'payer_last4' => (string) ($r['payer_last4'] ?? ''),
            'tracking' => (string) ($r['tracking'] ?? ''),
            'consumed' => false,
        ];
    }
    return $out;
}

/** admin.php:3305 guard, verbatim condition. */
function vb_dep_blocked_by_pending_purchase(PDO $pdo, array $row): bool
{
    $type = explode('|', (string) ($row['id_invoice'] ?? ''))[0];
    if (in_array($type, VB_DEP_PURCHASE_TYPES, true)) {
        return false;
    }
    $sql = "SELECT id_order FROM Payment_report WHERE id_user = ? AND payment_Status != 'paid' AND payment_Status != 'Unpaid' AND payment_Status != 'expire' AND payment_Status != 'reject'
        AND (id_invoice LIKE '%getconfigafterpay%' OR id_invoice LIKE '%getextenduser%' OR id_invoice LIKE '%getextravolumeuser%' OR id_invoice LIKE '%getextratimeuser%')";
    $st = $pdo->prepare($sql);
    $st->execute([(string) $row['id_user']]);
    return (bool) $st->fetchColumn();
}

function vb_dep_user_balance(PDO $pdo, $userId): ?string
{
    try {
        $st = $pdo->prepare('SELECT Balance FROM user WHERE id = ?');
        $st->execute([(string) $userId]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    } catch (Throwable $e) {
        return null;
    }
}

/** The service_other row DirectPayment's renew branch will claim (same query, function.php:1330). */
function vb_dep_extend_row(PDO $pdo, array $row): ?array
{
    $parts = explode('|', (string) ($row['id_invoice'] ?? ''));
    if ($parts[0] !== 'getextenduser' || !isset($parts[1])) {
        return null;
    }
    $p = explode('%', $parts[1]);
    try {
        $st = $pdo->prepare("SELECT id, status FROM service_other WHERE username = ? AND value LIKE ? AND id_user = ? AND type = 'extend_user' AND status = 'unpaid' ORDER BY id DESC LIMIT 1");
        $st->execute([$p[0], '%' . ($p[1] ?? '') . '%', (string) $row['id_user']]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function vb_dep_row_status(PDO $pdo, string $table, int $id): ?string
{
    try {
        $st = $pdo->prepare('SELECT status FROM ' . preg_replace('/[^A-Za-z0-9_]/', '', $table) . ' WHERE id = ?');
        $st->execute([$id]);
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    } catch (Throwable $e) {
        return null;
    }
}

/* ------------------------------------------------------------------ texts */

function vb_dep_t(string $key, ...$args): string
{
    global $textbotlang;
    $def = [
        'deposit_report_auto' => "✅ تأیید خودکار با واریز | کد <code>%s</code> | %s تومان | واریز #%d | منبع %s",
        'deposit_notice_closed' => "✅ خودکار تأیید شد\nکد پرداخت: <code>%s</code>",
        'deposit_review_head' => "⚠️ نیاز به بررسی دستی: %s (%s)",
        'deposit_review_body' => "🧾 کد پرداخت: <code>%s</code>\n👤 کاربر: <code>%s</code> %s\n💰 مبلغ فاکتور: %s تومان\n📌 نوع: %s",
        'deposit_review_receipt' => "📄 رسید: مبلغ %s ریال | زمان %s | کارت مقصد %s | پیگیری %s | اطمینان %s",
        'deposit_review_cand' => "🏦 واریز #%d | %s | %s ریال",
        'deposit_user_review' => "📨 رسید شما برای بررسی به پشتیبانی فرستاده شد و به‌زودی بررسی می‌شود. لطفاً دوباره واریز نکنید.",
        'deposit_user_hold' => "✅ رسید ثبت شد؛ منتظر ورود تراکنش… به محض رسیدن واریز، سفارش شما خودکار تکمیل می‌شود. لطفاً دوباره واریز نکنید.",
        'deposit_user_reading' => "✅ رسید دریافت شد و در حال خواندن است. نتیجه همین‌جا اعلام می‌شود.",
        'deposit_ask_typed' => "🧾 برای تأیید خودکار، اطلاعات رسید را هر کدام در یک خط بفرستید:\n۱) مبلغ واریزی (تومان)\n۲) ساعت پرداخت، مثل ۱۴:۳۲ (اگر امروز نبود: ۱۴۰۵/۰۹/۱۴ ۱۴:۳۲)\n۳) ۴ رقم آخر کارت مقصد\n۴) شماره پیگیری (اختیاری)",
        'deposit_typed_bad' => "❗ اطلاعات خوانا نبود. لطفاً دوباره و هر مورد در یک خط بفرستید.",
        'deposit_user_rejected' => "❗ رسید با فاکتور جور نیست: %s\nاگر اشتباه شده، رسید درست را یک بار دیگر بفرستید.",
        'deposit_btn_resend' => "📤 ارسال دوباره رسید",
        'deposit_ocr_confirm' => "🧾 از رسید شما این اطلاعات خوانده شد:\nمبلغ: %s ریال\nزمان: %s\nکارت مقصد: %s\nپیگیری: %s\nدرست است؟",
        'deposit_btn_ok' => "✅ درست است",
        'deposit_btn_fix' => "✏️ اصلاح",
        'deposit_fulfil_failed_admin' => "⚠️ تحویل سفارش <code>%s</code> ناموفق بود. %s",
        'deposit_fulfil_reverted' => "فاکتور به حالت «در انتظار» برگشت و می‌توانید دوباره بررسی کنید.",
        'deposit_fulfil_kept' => "مبلغ یا سفارش در حال پردازش است؛ وضعیت پرداخت عوض نشد. دستی بررسی کنید.",
        'deposit_toggle_conflict' => "⛔️ تأیید خودکار با واریز روشن است؛ اول آن را در پنل وب خاموش کنید. این دو با هم روشن نمی‌شوند.",
    ];
    $s = $textbotlang['deposit'][$key] ?? ($def[$key] ?? $key);
    return $args ? vsprintf($s, $args) : $s;
}

function vb_dep_reason_fa(string $code): string
{
    global $textbotlang;
    $map = [
        'amount_mismatch' => 'مبلغ رسید با مبلغ فاکتور یکی نیست',
        'before_invoice' => 'زمان رسید قبل از ساخت فاکتور است',
        'future' => 'زمان رسید در آینده است',
        'card_not_ours' => 'کارت مقصد رسید جزو کارت‌های فروشگاه نیست',
        'card_not_shown' => 'واریز به کارتی غیر از کارت نمایش‌داده‌شده در فاکتور است',
        'tie_deposits' => 'چند واریز هم‌مبلغ با فاصلهٔ برابر',
        'deposit_closer_to_other_invoice' => 'واریز به فاکتور دیگری نزدیک‌تر است',
        'tie_invoices' => 'چند فاکتور هم‌مبلغ با فاصلهٔ برابر',
        'margin' => 'فاصلهٔ زمانی برای تشخیص قطعی کافی نیست',
        'competitor_without_receipt' => 'فاکتور هم‌مبلغ دیگری بدون رسید وجود دارد',
        'no_deposit' => 'واریزی در مهلت انتظار نرسید',
        'fulfil_failed' => 'تحویل سفارش بعد از تأیید ناموفق بود',
        'blocked_pending_purchase' => 'کاربر خرید یا تمدید دیگری در انتظار دارد',
        'ocr_failed' => 'رسید خوانده نشد',
        'typed_unreadable' => 'اطلاعات تایپ‌شدهٔ رسید خوانا نبود',
        'image_reused' => 'این تصویر رسید قبلاً برای فاکتور دیگری استفاده شده',
        'not_receipt' => 'تصویر ارسالی رسید بانکی نیست',
    ];
    return $textbotlang['deposit']['reasons'][$code] ?? ($map[$code] ?? $code);
}

/* ------------------------------------------------------------------ admin notices (§3.6) */

function vb_dep_platform_of($chatId): string
{
    if (function_exists('isBaleInternalId') && defined('BALE_ID_OFFSET') && isBaleInternalId($chatId)) {
        return 'bale';
    }
    return 'telegram';
}

/** Remember the message id of a notice that carries ✅/❌ so it can be closed later. */
function vb_dep_store_notice(PDO $pdo, string $order_id, $chatId, $sendResult): void
{
    $mid = is_array($sendResult) ? (int) ($sendResult['result']['message_id'] ?? 0) : 0;
    if ($mid <= 0 || $order_id === '') {
        return;
    }
    try {
        $pdo->prepare('DELETE FROM payment_admin_notices WHERE id_order = ? AND chat_id = ?')->execute([$order_id, (string) $chatId]);
        $pdo->prepare('INSERT INTO payment_admin_notices (id_order, chat_id, message_id, platform) VALUES (?,?,?,?)')
            ->execute([$order_id, (string) $chatId, $mid, vb_dep_platform_of($chatId)]);
    } catch (Throwable $e) {
        error_log('vb_dep_store_notice: ' . $e->getMessage());
    }
}

/** Auto-confirmed after a notice was sent: edit every stored notice and drop its buttons. */
function vb_receipt_result($chat, $mid, string $order, array $rows, ?string $status): bool
{
    $keep = [];
    foreach ($rows as $row) {
        $buttons = array_values(array_filter($row, static fn($button) =>
            !in_array($button['callback_data'] ?? '', ["Confirm_pay_$order", "reject_pay_$order"], true)));
        if ($buttons) $keep[] = $buttons;
    }
    $target = ['chat_id'=>$chat, 'message_id'=>(int)$mid];
    $reply = telegram('editMessageReplyMarkup', $target + [
        'reply_markup'=>json_encode(['inline_keyboard'=>$keep], JSON_UNESCAPED_UNICODE)
    ]);
    if (preg_match('/message (is not modified|to edit not found)/i', (string)($reply['description'] ?? ''))) return true;
    if ($status !== null) {
        telegram('sendMessage', ['chat_id'=>$chat, 'reply_to_message_id'=>(int)$mid,
            'text'=>$status.' · '.$order, 'allow_sending_without_reply'=>true]);
    }
    return !empty($reply['ok']);
}

function vb_dep_close_notices(PDO $pdo, string $order_id, ?string $decision = null): int
{
    $n = 0;
    try {
        $st = $pdo->prepare('SELECT chat_id, message_id FROM payment_admin_notices WHERE id_order = ?');
        $st->execute([$order_id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (function_exists('telegram')) {
                try {
                    $label = $decision ?? vb_dep_t('deposit_notice_closed', htmlspecialchars($order_id));
                    if (!vb_receipt_result($r['chat_id'], $r['message_id'], $order_id, [], $label)) continue;
                } catch (Throwable $e) {
                    continue;
                }
                $pdo->prepare('DELETE FROM payment_admin_notices WHERE id_order = ? AND chat_id = ? AND message_id = ?')
                    ->execute([$order_id,$r['chat_id'],$r['message_id']]);
                $n++;
            }
        }
    } catch (Throwable $e) {
        error_log('vb_dep_close_notices: ' . $e->getMessage());
    }
    return $n;
}

function vb_dep_review_keyboard(array $row): string
{
    global $textbotlang;
    $oid = (string) $row['id_order'];
    return json_encode(['inline_keyboard' => [
        [
            ['text' => $textbotlang['users']['Balance']['confirmPaying'] ?? '✅', 'callback_data' => "Confirm_pay_{$oid}"],
            ['text' => $textbotlang['users']['Balance']['rejectPay'] ?? '❌', 'callback_data' => "reject_pay_{$oid}"],
        ],
        [
            ['text' => $textbotlang['users']['Balance']['addBalanceUser'] ?? '➕', 'callback_data' => "addbalamceuser_{$oid}"],
            ['text' => $textbotlang['users']['Balance']['blockedfake'] ?? '⛔️', 'callback_data' => "blockuserfake_{$row['id_user']}"],
        ],
    ]], JSON_UNESCAPED_UNICODE);
}

/**
 * Pull a human in: the notice with the existing buttons + a first line with the reason.
 * Idempotent per (invoice, reason): the same reason is never raised twice.
 */
function vb_dep_raise_review(PDO $pdo, string $order_id, string $code, array $extra = []): bool
{
    $row = vb_dep_fetch_payment($pdo, $order_id);
    if (!$row) {
        return false;
    }
    $prev = (string) ($row['review_reason'] ?? '');
    if ($prev === $code || ($prev !== '' && strpos($prev, 'retry1:') !== 0 && empty($extra['force']))) {
        return false;                              // one notice per invoice; a human already owns it
    }
    $pdo->prepare('UPDATE Payment_report SET review_reason = ? WHERE id_order = ?')->execute([substr($code, 0, 40), $order_id]);
    $lines = [vb_dep_t('deposit_review_head', vb_dep_reason_fa($code), $code)];
    $username = '';
    try {
        $st = $pdo->prepare('SELECT username FROM user WHERE id = ?');
        $st->execute([(string) $row['id_user']]);
        $u = (string) $st->fetchColumn();
        $username = $u !== '' ? '@' . htmlspecialchars($u) : '';
    } catch (Throwable $e) {
    }
    $lines[] = vb_dep_t('deposit_review_body', htmlspecialchars((string) $row['id_order']), htmlspecialchars((string) $row['id_user']), $username, number_format((float) $row['price']), htmlspecialchars(explode('|', (string) $row['id_invoice'])[0] ?: 'wallet'));
    $lines[count($lines) - 1] .= vb_dep_admin_amount_note($pdo, (string) $row['id_order'], $row['price']);
    $j = !empty($row['receipt_json']) ? json_decode((string) $row['receipt_json'], true) : null;
    if (is_array($j) && isset($j['amount_rial'])) {
        $lines[] = vb_dep_t('deposit_review_receipt', number_format((int) $j['amount_rial']), isset($j['paid_at']) ? vb_dep_fmt_time((int) $j['paid_at']) : '-', ($j['dest_last4'] ?? '') ?: '-', htmlspecialchars((string) (($j['tracking'] ?? '') ?: '-')), isset($j['confidence']) ? (string) round((float) $j['confidence'], 2) : '-');
    }
    foreach (array_slice($extra['candidates'] ?? [], 0, 3) as $c) {
        $lines[] = vb_dep_t('deposit_review_cand', (int) $c['id'], vb_dep_fmt_time((int) $c['occurred_at']), number_format((int) $c['rial']));
    }
    $text = implode("\n", $lines);
    $kb = vb_dep_review_keyboard($row);
    try {
        $admins = $pdo->query('SELECT id_admin, rule FROM admin')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $admins = [];
    }
    foreach ($admins as $a) {
        if (($a['rule'] ?? '') === 'support') {
            continue;
        }
        if (!empty($row['receipt_file_id']) && function_exists('telegram')) {
            telegram('sendphoto', ['chat_id' => $a['id_admin'], 'photo' => $row['receipt_file_id'], 'parse_mode' => 'HTML']);
        }
        if (function_exists('sendmessage')) {
            vb_dep_store_notice($pdo, $order_id, $a['id_admin'], sendmessage($a['id_admin'], $text, $kb, 'HTML'));
        }
    }
    if (empty($extra['silent_user']) && function_exists('sendmessage')) {
        sendmessage($row['id_user'], vb_dep_t('deposit_user_review'), null, 'HTML');
    }
    return true;
}

function vb_dep_fmt_time(int $ts): string
{
    if(!function_exists('vb_jalali_display') && is_file(__DIR__.'/jdf.php'))require_once __DIR__.'/jdf.php';
    return function_exists('vb_jalali_display')?vb_jalali_display($ts,'Y/m/d H:i:s','Asia/Tehran'):'—';
}

/* ------------------------------------------------------------------ confirm (§3.5) */

/**
 * One code path for admin ✅, the API / deposit cron (by=auto) and the legacy autoconfirmcart cron
 * (by=legacy_auto: no deposit, «waiting» cart-to-cart / arze-digital-offline receipts only).
 * Claim first (layer 3), consume the deposit in the same transaction (layer 2), then DirectPayment once.
 * @return array{ok:bool,code:string,direct:mixed}
 *   code: confirmed|busy|already_paid|rejected_state|blocked_pending_purchase|not_found|fulfil_failed|deposit_taken|bad_request
 */
function vb_payment_confirm(string $order_id, array $ctx): array
{
    global $pdo, $textbotlang, $setting;
    $by = in_array($ctx['by'] ?? 'admin', ['auto', 'legacy_auto'], true) ? (string) $ctx['by'] : 'admin';
    $legacy = $by === 'legacy_auto';
    $noChat = $by !== 'admin' || !empty($ctx['web']);
    $depositId = (int) ($ctx['deposit_id'] ?? 0);
    $res = function ($code, $direct = null, $extra = []) {
        return array_merge(['ok' => $code === 'confirmed', 'code' => $code, 'direct' => $direct], $extra);
    };
    if ($by === 'auto' && $depositId <= 0) {
        return $res('bad_request');
    }
    if (!virabot_payment_lock($order_id)) {
        return $res('busy');
    }
    $row = vb_dep_fetch_payment($pdo, $order_id);
    if (!$row) {
        return $res('not_found');
    }
    $st = (string) $row['payment_Status'];
    if ($st === 'paid') {
        return $res('already_paid');
    }
    if ($st === 'reject' || ($by === 'auto' && !in_array($st, ['Unpaid', 'waiting'], true))) {
        return $res('rejected_state');
    }
    if ($by === 'auto' && (string) $row['Payment_Method'] !== 'cart to cart') {
        return $res('rejected_state');
    }
    if (($legacy || !empty($ctx['web'])) && ($st !== 'waiting' || !in_array((string) $row['Payment_Method'], ['cart to cart', 'arze digital offline'], true))) {
        return $res('rejected_state');
    }
    if (vb_dep_blocked_by_pending_purchase($pdo, $row)) {
        if ($by === 'auto') {
            vb_dep_raise_review($pdo, $order_id, 'blocked_pending_purchase');
        }
        return $res('blocked_pending_purchase');
    }
    $balBefore = vb_dep_user_balance($pdo, $row['id_user']);
    $extendRow = vb_dep_extend_row($pdo, $row);

    // ---- claim (+ consume) in one transaction
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    try {
        $allowed = $by === 'auto'
            ? "payment_Status IN ('Unpaid','waiting')"
            : (($legacy || !empty($ctx['web'])) ? "payment_Status = 'waiting'"
                : "(payment_Status IS NULL OR payment_Status NOT IN ('paid','reject'))"); // admin: same set as admin.php:3316
        $claim = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid', confirmed_by = ?, deposit_id = ? WHERE id_order = ? AND $allowed");
        $claim->execute([$by, $by === 'auto' ? $depositId : null, $order_id]);
        if ($claim->rowCount() !== 1) {
            if ($own) {
                $pdo->rollBack();
            }
            return $res('already_paid');
        }
        if ($legacy && isset($ctx['note'])) {
            $pdo->prepare('UPDATE Payment_report SET dec_not_confirmed = ? WHERE id_order = ?')->execute([(string) $ctx['note'], $order_id]);
        }
        if ($by === 'auto') {
            $use = $pdo->prepare("UPDATE deposit_events SET status = 'consumed', consumed_by = 'auto', id_order = ? WHERE id = ? AND status = 'open'");
            $use->execute([$order_id, $depositId]);
            if ($use->rowCount() !== 1) {
                if ($own) {
                    $pdo->rollBack();
                }
                return $res('deposit_taken');
            }
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if (function_exists('clearSelectCache')) {
        clearSelectCache('Payment_report');
        clearSelectCache('user');
    }

    // ---- fulfil (U7: no Telegram/Bale message context for by=auto)
    $saved = [$GLOBALS['from_id'] ?? null, $GLOBALS['message_id'] ?? null, $GLOBALS['Confirm_pay'] ?? null];
    if ($noChat) {
        $GLOBALS['from_id'] = 0;
        $GLOBALS['message_id'] = 0;
        $GLOBALS['Confirm_pay'] = null;
    }
    $image = $ctx['image'] ?? (is_file(__DIR__ . '/images.jpg') ? __DIR__ . '/images.jpg' : 'images.jpg');
    try {
        $direct = DirectPayment($order_id, $image);
    } finally {
        if ($noChat) {
            [$GLOBALS['from_id'], $GLOBALS['message_id'], $GLOBALS['Confirm_pay']] = $saved;
        }
    }

    if ($direct === false) {
        // Compensate only when nothing irreversible happened inside DirectPayment:
        // its renew branch returns false also AFTER refunding the price to the wallet
        // (function.php:1390-1406) or while nvpanel is still deciding (1384-1386).
        if (function_exists('clearSelectCache')) {
            clearSelectCache('user');
        }
        $balAfter = vb_dep_user_balance($pdo, $row['id_user']);
        $soStatus = $extendRow ? vb_dep_row_status($pdo, 'service_other', (int) $extendRow['id']) : null;
        $moved = $balAfter !== $balBefore || in_array($soStatus, ['processing', 'paid'], true);
        $compensated = false;
        if (!$moved) {
            $back = in_array($st, ['Unpaid', 'waiting'], true) ? $st : 'waiting';
            $own = !$pdo->inTransaction();
            if ($own) {
                $pdo->beginTransaction();
            }
            $pdo->prepare("UPDATE Payment_report SET payment_Status = ?, confirmed_by = NULL, deposit_id = NULL WHERE id_order = ? AND payment_Status = 'paid'")
                ->execute([$back, $order_id]);
            if ($by === 'auto') {
                $pdo->prepare("UPDATE deposit_events SET status = 'open', consumed_by = NULL, id_order = NULL WHERE id = ? AND id_order = ?")
                    ->execute([$depositId, $order_id]);
            }
            if ($own) {
                $pdo->commit();
            }
            $compensated = true;
        }
        if ($noChat) {
            // a compensated invoice is never retried automatically (vb_dep_match_run and the legacy cron skip review_reason=fulfil_failed)
            vb_dep_raise_review($pdo, $order_id, 'fulfil_failed', ['force' => true]);
        } else {
            $pdo->prepare("UPDATE Payment_report SET review_reason = 'fulfil_failed' WHERE id_order = ?")->execute([$order_id]);
        }
        return $res('fulfil_failed', $direct, ['compensated' => $compensated]);
    }

    // ---- post-steps (admin.php:3328-3351)
    $cashback = '0';
    try {
        $q = $pdo->prepare("SELECT ValuePay FROM PaySetting WHERE NamePay = 'chashbackcart'");
        $q->execute();
        $cashback = (string) $q->fetchColumn();
    } catch (Throwable $e) {
    }
    if ($cashback !== '0' && $cashback !== '' && is_numeric($cashback)) {
        $gift = ((float) $row['price'] * (float) $cashback) / 100;
        $bal = (int) vb_dep_user_balance($pdo, $row['id_user']);
        $pdo->prepare('UPDATE user SET Balance = ? WHERE id = ?')->execute([$bal + $gift, (string) $row['id_user']]);
        if (function_exists('sendmessage')) {
            $tpl = $legacy ? ($textbotlang['hardcoded']['giftDepositNotice'] ?? '🎁 %s')
                : ($textbotlang['Admin']['adminphp']['msg_user_amount_sub'] ?? '🎁 %s');
            sendmessage($row['id_user'], sprintf($tpl, $gift), null, 'HTML');
        }
    }
    $channel = is_array($setting ?? null) ? (string) ($setting['Channel_Report'] ?? '') : '';
    if ($channel !== '' && function_exists('telegram')) {
        $thread = 0;
        try {
            $q = $pdo->prepare("SELECT idreport FROM topicid WHERE report = 'paymentreport'");
            $q->execute();
            $thread = (int) $q->fetchColumn();
        } catch (Throwable $e) {
        }
        if ($by === 'auto') {
            $dep = vb_dep_get_deposit($pdo, $depositId);
            $text = vb_dep_t('deposit_report_auto', htmlspecialchars($order_id), number_format((float) $row['price']), $depositId, $dep['transport'] ?? '-');
        } elseif ($legacy) {
            $tpl = $textbotlang['hardcoded']['newPaymentAutoConfirm'] ?? '%s %s %s';    // croncard.php:57 text
            $text = sprintf($tpl, $row['id_user'], $row['price'], $row['Payment_Method']);
        } else {
            $uname = '';
            try {
                $q = $pdo->prepare('SELECT username FROM user WHERE id = ?');
                $q->execute([(string) $row['id_user']]);
                $uname = (string) $q->fetchColumn();
            } catch (Throwable $e) {
            }
            $tpl = $textbotlang['Admin']['adminphp']['msg_user_admin_payment'] ?? '%s %s %s %s %s %s';
            $text = sprintf($tpl, $row['Payment_Method'], $ctx['admin_id'] ?? '', number_format((float) $row['price']), $row['id_user'], $uname, $order_id);
        }
        $payload = ['chat_id' => $channel, 'text' => $text, 'parse_mode' => 'HTML'];
        if ($thread > 0) {
            $payload['message_thread_id'] = $thread;
        }
        telegram('sendmessage', $payload);
    }
    try {
        $pdo->prepare("UPDATE user SET Processing_value_one = 'none', Processing_value_tow = 'none', Processing_value_four = 'none' WHERE id = ?")
            ->execute([(string) $row['id_user']]);
    } catch (Throwable $e) {
    }
    if ($by === 'auto') {
        vb_dep_close_notices($pdo, $order_id);
    } else {
        if (!$legacy && !empty($ctx['web'])) {
            vb_dep_close_notices($pdo, $order_id, '✅ تأیید مدیر از پنل');
        }
        if ($legacy) {
            vb_dep_close_notices($pdo, $order_id);
        }
        vb_dep_consume_for_admin($pdo, $row, (int) ($ctx['now'] ?? time()), $legacy ? 'legacy' : 'admin');
    }
    if (function_exists('clearSelectCache')) {
        clearSelectCache('Payment_report');
        clearSelectCache('user');
    }
    return $res('confirmed', $direct);
}

/**
 * Legacy «تأیید خودکار بدون بررسی» (PaySetting autoconfirmcart = onauto, default offauto), run by
 * cronbot/croncard.php every minute. Same selection as the old croncard.php:19-35 (waiting receipts,
 * bottype NULL, at_updated older than setting.timeauto_not_verify minutes and younger than 1 h, users in
 * Exception_auto_cart skipped) but each order goes through vb_payment_confirm(by=legacy_auto): claim
 * with a conditional UPDATE (affected rows checked) BEFORE DirectPayment, never «paid» first.
 * Never runs while the new deposit auto-confirm is on (mutual exclusion, also enforced in admin.php
 * and panel/deposit.php). Orders whose fulfilment failed (review_reason=fulfil_failed) are left to an admin.
 * @return array<string,string> id_order => result code (skipped ones: skip_*)
 */
function vb_legacy_autoconfirm_run(PDO $pdo, array $setting, int $now, ?callable $confirm = null): array
{
    global $textbotlang;
    $get = function (string $name) use ($pdo) {
        $q = $pdo->prepare('SELECT ValuePay FROM PaySetting WHERE NamePay = ?');
        $q->execute([$name]);
        $v = $q->fetchColumn();
        return $v === false ? null : (string) $v;
    };
    if ($get('autoconfirmcart') !== 'onauto') {
        return [];
    }
    if (vb_dep_has_table($pdo, 'PaySetting') && vb_dep_on(vb_dep_settings($pdo, true), 'deposit_auto')) {
        error_log('croncard: autoconfirmcart ignored because deposit_auto is on');
        return [];
    }
    $confirm = $confirm ?? 'vb_payment_confirm';
    $exceptions = json_decode((string) $get('Exception_auto_cart'), true);
    $exceptions = is_array($exceptions) ? array_map('strval', $exceptions) : [];
    $wait = (int) ($setting['timeauto_not_verify'] ?? 0) * 60;
    $st = $pdo->prepare("SELECT * FROM Payment_report WHERE payment_Status = 'waiting' AND (Payment_Method = 'cart to cart' OR Payment_Method = 'arze digital offline') AND bottype IS NULL");
    $st->execute();
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $oid = (string) $row['id_order'];
        if ($row['at_updated'] === null || $row['at_updated'] === '') {
            continue;
        }
        $age = $now - (int) strtotime((string) $row['at_updated']);
        if ($age >= 3600 || $age <= $wait) {
            continue;
        }
        if (in_array((string) $row['id_user'], $exceptions, true)) {
            $out[$oid] = 'skip_exception';
            continue;
        }
        if (($row['review_reason'] ?? '') === 'fulfil_failed') {
            $out[$oid] = 'skip_fulfil_failed';
            continue;
        }
        $r = $confirm($oid, ['by' => 'legacy_auto', 'now' => $now, 'note' => $textbotlang['hardcoded']['autoConfirmedByBot'] ?? 'auto']);
        $out[$oid] = (string) ($r['code'] ?? 'error');
    }
    return $out;
}

/**
 * §3.6: admin pressed ✅ — if EXACTLY one open deposit of the same rial lies in the invoice
 * window it is marked consumed_by='admin' so it can never confirm another invoice. >1 ⇒ none.
 */
function vb_dep_consume_for_admin(PDO $pdo, array $row, int $now, string $by = 'admin'): ?int
{
    if (empty($row['created_ts']) || (string) $row['Payment_Method'] !== 'cart to cart' || !vb_dep_has_table($pdo, 'deposit_events')) {
        return null;
    }
    $s = vb_dep_settings($pdo);
    $cfg = vb_dep_cfg($s, []);
    try {
        $st = $pdo->prepare("SELECT id FROM deposit_events WHERE store = ? AND status = 'open' AND rial = ? AND occurred_at >= ? AND occurred_at <= ?");
        $expRial = vb_dep_expected_toman($pdo, (string) $row['id_order'], $row['price']) * 10;
        $st->execute([(string) $s['deposit_store_id'], $expRial, (int) $row['created_ts'] - $cfg['skew_before'], $now + $cfg['future']]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) !== 1) {
            return null;
        }
        $up = $pdo->prepare("UPDATE deposit_events SET status = 'consumed', consumed_by = ?, id_order = ? WHERE id = ? AND status = 'open'");
        $up->execute([$by, (string) $row['id_order'], (int) $ids[0]]);
        if ($up->rowCount() === 1) {
            $pdo->prepare('UPDATE Payment_report SET deposit_id = ? WHERE id_order = ?')->execute([(int) $ids[0], (string) $row['id_order']]);
            return (int) $ids[0];
        }
    } catch (Throwable $e) {
        error_log('vb_dep_consume_for_admin: ' . $e->getMessage());
    }
    return null;
}

/* ------------------------------------------------------------------ matcher run (§4.1) */

/*
 * Deposit cron cadence (A2: OCR stays in cron, interval ≤ 1 min). activecron() registers
 * VB_DEP_CRON_LINE (every minute = crontab's finest step). Each run keeps its OCR work under
 * VB_DEP_CRON_BUDGET seconds (a new OCR starts only in the first 15 s; one OCR worst case ≈ 41 s =
 * 2 × 20 s timeout + download ⇒ the run ends inside its minute), and a run that finds the previous one still busy
 * skips OCR (the matcher has its own lock). deposit_cron_last is the heartbeat the panel checks.
 */
const VB_DEP_CRON_SCHEDULE = '*/1 * * * *';
const VB_DEP_CRON_BUDGET = 15;
const VB_DEP_CRON_STALE = 150;

function vb_dep_cron_line(string $domain): string
{
    return VB_DEP_CRON_SCHEDULE . ' curl https://' . $domain . '/cronbot/deposit_cron.php';
}

function vb_dep_cron_heartbeat(PDO $pdo, int $now): void
{
    vb_dep_set($pdo, 'deposit_cron_last', (string) $now);
}

/** true when the cron ran within VB_DEP_CRON_STALE seconds. */
function vb_dep_cron_healthy(array $s, int $now): bool
{
    $last = (int) ($s['deposit_cron_last'] ?? 0);
    return $last > 0 && $now - $last <= VB_DEP_CRON_STALE;
}

/** Non-blocking per-database lock so two overlapping cron runs never OCR the same receipt. */
function vb_dep_cron_lock(PDO $pdo): bool
{
    if (!vb_dep_is_mysql($pdo)) {
        return true;
    }
    try {
        $st = $pdo->query("SELECT GET_LOCK(CONCAT('vbdep_', MD5(CONCAT(IFNULL(DATABASE(), ''), ':virabot_deposit_cron'))), 0)");
        return (string) $st->fetchColumn() === '1';
    } catch (Throwable $e) {
        error_log('vb_dep_cron_lock: ' . $e->getMessage());
        return false;
    }
}

/** OCR queue for one cron run: oldest first, stops at $limit rows or when $budget seconds are used. */
function vb_dep_cron_ocr(PDO $pdo, callable $process, int $limit = 5, int $budget = VB_DEP_CRON_BUDGET, ?callable $clock = null): int
{
    $clock = $clock ?? 'time';
    $start = $clock();
    $st = $pdo->prepare("SELECT * FROM Payment_report WHERE receipt_status = 'pending' AND payment_Status = 'waiting' AND receipt_file_id IS NOT NULL ORDER BY receipt_ts ASC LIMIT " . (int) $limit);
    $st->execute();
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($clock() - $start >= $budget) {
            break;
        }
        try {
            $process($row, $clock());
        } catch (Throwable $e) {
            error_log('deposit_cron ocr: ' . get_class($e));
        }
        $n++;
    }
    return $n;
}

function vb_dep_global_lock(PDO $pdo, bool $release = false): bool
{
    if (!vb_dep_is_mysql($pdo)) {
        return true;
    }
    try {
        if ($release) {
            $pdo->query("SELECT RELEASE_LOCK(CONCAT('vbdep_', MD5(CONCAT(IFNULL(DATABASE(), ''), ':virabot_deposit_match'))))");
            return true;
        }
        $st = $pdo->query("SELECT GET_LOCK(CONCAT('vbdep_', MD5(CONCAT(IFNULL(DATABASE(), ''), ':virabot_deposit_match'))), 10)");
        return (string) $st->fetchColumn() === '1';
    } catch (Throwable $e) {
        error_log('vb_dep_global_lock: ' . $e->getMessage());
        return false;
    }
}

/**
 * Run the matcher over all pending invoices and open deposits.
 * $opts: apply (bool, default = deposit_auto), shadow (bool), confirm (callable), notify (bool)
 * @return array{ok:bool,error?:string,results:array}
 */
function vb_dep_match_run(PDO $pdo, int $now, array $opts = []): array
{
    $s = vb_dep_settings($pdo);
    $apply = $opts['apply'] ?? vb_dep_on($s, 'deposit_auto');
    $shadow = $opts['shadow'] ?? (!$apply && vb_dep_on($s, 'deposit_shadow'));
    if (!$apply && !$shadow) {
        return ['ok' => true, 'results' => []];
    }
    $confirm = $opts['confirm'] ?? 'vb_payment_confirm';
    $mode = ($s['deposit_match_mode'] ?? 'receipt') === 'single' ? 'single' : 'receipt';
    if (!vb_dep_global_lock($pdo)) {
        return ['ok' => false, 'error' => 'busy', 'results' => []];
    }
    $out = [];
    try {
        $cfg = vb_dep_cfg($s, vb_dep_shop_last4($pdo));
        $rows = [];
        $invoices = [];
        foreach (vb_dep_pending_rows($pdo, $now) as $r) {
            $rows[(string) $r['id_order']] = $r;
            $invoices[] = vb_dep_invoice_view($r, $s);
        }
        $deposits = vb_dep_open_deposits($pdo, (string) $s['deposit_store_id'], $now);
        if (!$invoices) {
            return ['ok' => true, 'results' => []];
        }
        $res = vp_match_rounds($invoices, $deposits, $cfg, $now);
        $views = [];
        foreach ($invoices as $v) {
            $views[$v['id']] = $v;
        }
        foreach ($res as $id => $r) {
            $id = (string) $id;
            $v = $views[$id];
            $row = $rows[$id];
            $hasReceipt = $v['receipt'] !== null;
            $status = $r['status'];
            if ($status === 'matched' && $mode === 'receipt' && !$hasReceipt) {
                $status = 'none';                 // receipt mode: deposit alone never confirms
                $r['reason'] = 'no_receipt';
            }
            $entry = ['status' => $status, 'reason' => $r['reason'], 'deposit' => $r['deposit']];
            if ($shadow) {
                if ($status !== 'none') {
                    vb_dep_shadow_record($pdo, $id, $status === 'matched' ? (int) $r['deposit'] : null, $status, (string) $r['reason'], $now);
                }
                $out[$id] = $entry;
                continue;
            }
            if ($status === 'matched' && (string) ($row['review_reason'] ?? '') === 'fulfil_failed') {
                $entry['confirm'] = 'skipped_fulfil_failed';   // a failed fulfilment is never retried automatically
            } elseif ($status === 'matched') {
                $c = call_user_func($confirm, $id, ['by' => 'auto', 'deposit_id' => (int) $r['deposit']]);
                $entry['confirm'] = $c['code'] ?? 'error';
            } elseif ($status === 'rejected' && $hasReceipt && $row['payment_Status'] === 'waiting') {
                vb_dep_handle_rejected($pdo, $row, (string) $r['reason']);
            } elseif ($status === 'ambiguous' && $row['payment_Status'] === 'waiting' && ($hasReceipt || $mode === 'single')) {
                $cands = [];
                foreach (array_slice(vp_candidates($v, $deposits, $cfg, $now), 0, 3) as $c) {
                    $d = vb_dep_get_deposit($pdo, (int) $c['key']);
                    if ($d) {
                        $cands[] = $d;
                    }
                }
                vb_dep_raise_review($pdo, $id, (string) $r['reason'], ['candidates' => $cands]);
            }
            $out[$id] = $entry;
        }
    } finally {
        vb_dep_global_lock($pdo, true);
    }
    return ['ok' => true, 'results' => $out];
}

function vb_dep_shadow_record(PDO $pdo, string $order_id, ?int $depositId, string $outcome, string $reason, int $now): void
{
    try {
        $pdo->prepare('DELETE FROM deposit_shadow WHERE id_order = ?')->execute([$order_id]);
        $pdo->prepare('INSERT INTO deposit_shadow (id_order, deposit_id, outcome, reason, at) VALUES (?,?,?,?,?)')
            ->execute([$order_id, $depositId, $outcome, substr($reason, 0, 40), $now]);
    } catch (Throwable $e) {
        error_log('vb_dep_shadow_record: ' . $e->getMessage());
    }
}

/** Rule 1: tell the customer once and allow one corrected receipt; second failure ⇒ admin review. */
function vb_dep_handle_rejected(PDO $pdo, array $row, string $code): void
{
    $oid = (string) $row['id_order'];
    $prev = (string) ($row['review_reason'] ?? '');
    $pdo->prepare("UPDATE Payment_report SET receipt_status = 'rejected' WHERE id_order = ?")->execute([$oid]);
    if (strpos($prev, 'retry1:') === 0) {
        vb_dep_raise_review($pdo, $oid, $code);
        return;
    }
    $pdo->prepare('UPDATE Payment_report SET review_reason = ? WHERE id_order = ?')->execute([substr('retry1:' . $code, 0, 40), $oid]);
    if (function_exists('sendmessage')) {
        $kb = json_encode(['inline_keyboard' => [[['text' => vb_dep_t('deposit_btn_resend'), 'callback_data' => 'vbdep_resend-' . $oid]]]], JSON_UNESCAPED_UNICODE);
        sendmessage($row['id_user'], vb_dep_t('deposit_user_rejected', vb_dep_reason_fa($code)), $kb, 'HTML');
    }
}

/** Rule 6: receipts that waited longer than deposit_hold_minutes go to a human (reason no_deposit). */
function vb_dep_expire_holds(PDO $pdo, int $now): int
{
    $s = vb_dep_settings($pdo);
    if (!vb_dep_on($s, 'deposit_auto')) {
        return 0;
    }
    $hold = vb_dep_safe_int('deposit_hold_minutes', $s['deposit_hold_minutes'] ?? null) * 60;
    $st = $pdo->prepare("SELECT id_order, review_reason FROM Payment_report WHERE Payment_Method = 'cart to cart' AND payment_Status = 'waiting'
        AND receipt_status IN ('typed','ocr') AND receipt_ts IS NOT NULL AND receipt_ts <= ? LIMIT 50");
    $st->execute([$now - $hold]);
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $prev = (string) ($r['review_reason'] ?? '');
        if ($prev !== '' && strpos($prev, 'retry1:') !== 0) {
            continue;                              // a human is already involved
        }
        if (vb_dep_raise_review($pdo, (string) $r['id_order'], 'no_deposit')) {
            $n++;
        }
    }
    return $n;
}

/* ------------------------------------------------------------------ receipts (§4.5) */

/** Is the new receipt flow in charge of this invoice? (legacy rows without created_ts never are) */
function vb_dep_receipt_flow_active(PDO $pdo, array $row): bool
{
    $s = vb_dep_settings($pdo);
    return vb_dep_on($s, 'deposit_auto') && (string) ($row['Payment_Method'] ?? '') === 'cart to cart' && !empty($row['created_ts']);
}

/** Write created_ts / shown_last4 right after the INSERT at index.php (separate UPDATE so a missing column never breaks a sale). */
function vb_dep_tag_invoice(PDO $pdo, string $order_id, ?int $createdTs, string $cardNumber): void
{
    try {
        $last4 = vp_last4($cardNumber);
        if ($createdTs !== null) {
            $pdo->prepare('UPDATE Payment_report SET created_ts = ?, shown_last4 = ? WHERE id_order = ?')->execute([$createdTs, $last4 !== '' ? $last4 : null, $order_id]);
        } else {
            $pdo->prepare('UPDATE Payment_report SET shown_last4 = ? WHERE id_order = ?')->execute([$last4 !== '' ? $last4 : null, $order_id]);
        }
    } catch (Throwable $e) {
        error_log('vb_dep_tag_invoice: ' . $e->getMessage());
    }
}

/** Photo received for an invoice handled by the new flow. Returns 'ocr' or 'typed' (what happens next). */
function vb_dep_on_receipt_photo(PDO $pdo, array $row, $fromId, string $photoId, int $now, string $atUpdated): string
{
    $s = vb_dep_settings($pdo);
    $ocr = vb_dep_on($s, 'ocr_enabled') && trim((string) $s['ocr_endpoint']) !== '';
    $pdo->prepare("UPDATE Payment_report SET payment_Status = 'waiting', at_updated = ?, receipt_file_id = ?, receipt_ts = ?, receipt_status = ?, receipt_json = NULL, receipt_conf = NULL, receipt_sha256 = NULL WHERE id_order = ?")
        ->execute([$atUpdated, $photoId, $now, $ocr ? 'pending' : 'none', (string) $row['id_order']]);
    if ($ocr) {
        sendmessage($fromId, vb_dep_t('deposit_user_reading'), null, 'HTML');
        return 'ocr';
    }
    vb_dep_ask_typed($fromId, (string) $row['id_order']);
    return 'typed';
}

function vb_dep_ask_typed($userId, string $order_id): void
{
    if (function_exists('step')) {
        step('deposit_typed', $userId);
    }
    if (function_exists('update')) {
        update('user', 'Processing_value', $order_id, 'id', $userId);
    }
    sendmessage($userId, vb_dep_t('deposit_ask_typed'), null, 'HTML');
}

function vb_dep_digits(string $s): string
{
    return strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
}

/**
 * Receipt amount unit rule (SPEC A2), shared by OCR and typed input. The SMS deposit is always rial and
 * authoritative; this only decides how to read the CUSTOMER's number.
 *  - unit printed/typed ⇒ use it (unit_source=printed);
 *  - unit absent ⇒ accept when the number equals the invoice in rial (unit_source=matched, unit=rial)
 *    or in toman (×10 = invoice; unit=toman). 10× apart, so the two can never both match;
 *  - absent and neither matches ⇒ read as toman (unit_source=assumed) so the precheck reports amount_mismatch.
 * @return array{amount_rial:int,unit:string,unit_source:string}
 */
function vb_dep_amount_rule(int $raw, ?string $unit, int $invoiceRial): array
{
    if ($unit === 'rial' || $unit === 'toman') {
        return ['amount_rial' => $unit === 'toman' ? $raw * 10 : $raw, 'unit' => $unit, 'unit_source' => 'printed'];
    }
    if ($raw === $invoiceRial) {
        return ['amount_rial' => $raw, 'unit' => 'rial', 'unit_source' => 'matched'];
    }
    if ($raw * 10 === $invoiceRial) {
        return ['amount_rial' => $raw * 10, 'unit' => 'toman', 'unit_source' => 'matched'];
    }
    return ['amount_rial' => $raw * 10, 'unit' => 'toman', 'unit_source' => 'assumed'];
}

/** Apply vb_dep_amount_rule to an OCR receipt whose unit was not printed (logged by vb_dep_save_receipt). */
function vb_dep_resolve_receipt_unit(array $r, int $invoiceRial, string $order_id): array
{
    if (($r['unit_source'] ?? '') !== 'unknown') {
        return $r;
    }
    return array_merge($r, vb_dep_amount_rule((int) ($r['amount_raw'] ?? $r['amount_rial']), null, $invoiceRial));
}

/**
 * Typed fallback: line1 amount, line2 [date] time, line3 destination last4, line4 tracking (optional).
 * Amount is accepted when it equals the invoice in toman or in rial (the two can never collide).
 * Without a date the Tehran date of "now" is used; if that lands > $future in the future, yesterday.
 * @return array{ok:bool,error?:string,receipt?:array}
 */
function vb_dep_parse_typed(string $text, $priceToman, int $now, int $future = 120): array
{
    $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', vb_dep_digits($text))), 'strlen'));
    if (count($lines) < 3) {
        return ['ok' => false, 'error' => 'lines'];
    }
    $amt = preg_replace('/[\s,٬.]/u', '', preg_replace('/(تومان|ریال|rial|toman)/iu', '', $lines[0]));
    if (!preg_match('/^[0-9]{3,13}$/', $amt)) {
        return ['ok' => false, 'error' => 'amount'];
    }
    $unitWord = null;
    if (preg_match('/(تومان|تومن|toman)/iu', $lines[0])) {
        $unitWord = 'toman';
    } elseif (preg_match('/(ریال|rial)/iu', $lines[0])) {
        $unitWord = 'rial';
    }
    $amtRule = vb_dep_amount_rule((int) $amt, $unitWord, vb_dep_price_rial($priceToman));
    if (!preg_match('~(\d{1,2}:\d{2}(?::\d{2})?)~', $lines[1], $tm)) {
        return ['ok' => false, 'error' => 'time'];
    }
    if (preg_match('~(\d{4}[/-]\d{1,2}[/-]\d{1,2})~', $lines[1], $dm)) {
        $p = vp_receipt_paid_at($dm[1], $tm[1]);
    } else {
        $d = new DateTime('@' . $now);
        $d->setTimezone(new DateTimeZone('Asia/Tehran'));
        $p = vp_receipt_paid_at($d->format('Y/m/d'), $tm[1]);
        if ($p !== null && $p['paid_at'] > $now + $future) {
            $d->modify('-1 day');
            $p = vp_receipt_paid_at($d->format('Y/m/d'), $tm[1]);
        }
    }
    if ($p === null) {
        return ['ok' => false, 'error' => 'time'];
    }
    $digits = preg_replace('/\D+/', '', $lines[2]);
    if (strlen($digits) !== 4 && strlen($digits) !== 16) {
        return ['ok' => false, 'error' => 'last4'];
    }
    $tracking = isset($lines[3]) ? vp_ref($lines[3]) : '';
    return ['ok' => true, 'receipt' => [
        'amount_rial' => $amtRule['amount_rial'],
        'unit' => $amtRule['unit'],
        'unit_source' => $amtRule['unit_source'],
        'paid_at' => $p['paid_at'],
        'precision' => $p['precision'],
        'dest_last4' => vp_last4($digits),
        'payer_last4' => '',
        'tracking' => $tracking,
        'source' => 'typed',
        'confidence' => 1.0,
    ]];
}

/** Persist a receipt (typed or OCR). Only amount/time/last4/tracking/confidence are stored (§4.6). */
function vb_dep_save_receipt(PDO $pdo, string $order_id, array $r, string $status, ?string $sha = null): void
{
    if (in_array($r['unit_source'] ?? '', ['matched', 'assumed'], true)) {
        error_log('vb_dep unit ' . $order_id . ': ' . ($r['source'] ?? '?') . ' amount read as ' . $r['unit'] . ' (' . $r['unit_source'] . ')');
    }
    $keep = array_intersect_key($r, array_flip(['amount_rial', 'unit', 'unit_source', 'paid_at', 'precision', 'dest_last4', 'payer_last4', 'tracking', 'source', 'confidence', 'user_confirmed']));
    $pdo->prepare('UPDATE Payment_report SET receipt_json = ?, receipt_status = ?, receipt_conf = ?' . ($sha !== null ? ', receipt_sha256 = ?' : '') . ' WHERE id_order = ?')
        ->execute(array_merge([json_encode($keep, JSON_UNESCAPED_UNICODE), $status, isset($r['confidence']) ? round((float) $r['confidence'], 3) : null], $sha !== null ? [$sha] : [], [$order_id]));
}

/** Same image already linked to another invoice? (checked in code; no UNIQUE index, App. D.2) */
function vb_dep_image_reused(PDO $pdo, string $sha, string $order_id): bool
{
    $st = $pdo->prepare('SELECT id_order FROM Payment_report WHERE receipt_sha256 = ? AND id_order <> ? LIMIT 1');
    $st->execute([$sha, $order_id]);
    return (bool) $st->fetchColumn();
}

/* ------------------------------------------------------------------ API helpers */

function vb_dep_list_pending(PDO $pdo, int $since, int $now): array
{
    $st = $pdo->prepare("SELECT id_order, price, created_ts, payment_Status, shown_last4, receipt_file_id FROM Payment_report
        WHERE Payment_Method = 'cart to cart' AND payment_Status IN ('Unpaid','waiting') AND created_ts IS NOT NULL AND created_ts >= ?
        ORDER BY created_ts DESC LIMIT 101");
    $st->execute([max($since, $now - VB_DEP_LOOKBACK)]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $truncated = count($rows) > 100;
    $out = [];
    foreach (array_slice($rows, 0, 100) as $r) {
        $rial = vb_dep_price_rial($r['price']);
        $out[] = [
            'id_order' => (string) $r['id_order'],
            'amount_toman' => intdiv($rial, 10),
            'amount_rial' => $rial,
            'created_ts' => (int) $r['created_ts'],
            'state' => (string) $r['payment_Status'],
            'shown_last4' => (string) ($r['shown_last4'] ?? ''),
            'has_receipt' => !empty($r['receipt_file_id']),
        ];
    }
    return ['invoices' => $out, 'truncated' => $truncated];
}

/**
 * confirm_by_deposit core (after auth). Returns [httpCode, body].
 * Stores the deposit durably first; matching runs afterwards under the global lock.
 */
function vb_dep_handle_confirm(PDO $pdo, array $body, int $now, array $opts = []): array
{
    $s = vb_dep_settings($pdo);
    $v = vb_dep_validate_deposit($body, $now);
    if (!$v['ok']) {
        return [400, ['ok' => false, 'error' => $v['error']]];
    }
    $dep = $v['dep'];
    $store = (string) $s['deposit_store_id'];
    $stored = vb_dep_store_deposit($pdo, $store, $dep, $now);
    $base = ['ok' => true, 'action' => 'confirm_by_deposit', 'deposit_id' => $stored['id'], 'id_order' => $stored['id_order'], 'server_time' => $now];
    if ($stored['duplicate']) {
        return [200, $base + ['result' => 'duplicate']];
    }
    if ($dep['id_order'] !== '') {
        $hint = vb_dep_fetch_payment($pdo, $dep['id_order']);
        if (!$hint) {
            return [200, array_merge($base, ['result' => 'no_invoice'])];
        }
        if ((string) $hint['payment_Status'] === 'paid') {
            return [200, array_merge($base, ['result' => 'already_paid'])];
        }
    }
    $result = 'stored';
    if (vb_dep_on($s, 'deposit_auto') || vb_dep_on($s, 'deposit_shadow')) {
        try {
            $run = vb_dep_match_run($pdo, $now, $opts);
        } catch (Throwable $e) {
            // the deposit is already durable; the 1-minute cron retries the match
            error_log('vb_dep_handle_confirm match: ' . get_class($e) . ' ' . $e->getMessage());
            $run = ['ok' => false, 'results' => []];
        }
        $d = vb_dep_get_deposit($pdo, $stored['id']);
        if ($d && $d['status'] === 'consumed' && ($d['consumed_by'] ?? '') === 'auto') {
            $result = 'confirmed';
            $base['id_order'] = $d['id_order'];
        } elseif (!empty($opts['report_busy']) && vb_dep_run_busy($run, $stored['id'])) {
            // the deposit is durable; the client may retry, and the 1-minute cron finishes the match anyway
            $result = 'busy';
        } else {
            foreach ($run['results'] as $r) {
                if (($r['status'] ?? '') === 'ambiguous' && vb_dep_on($s, 'deposit_auto')) {
                    // ambiguous only when this deposit was one of the contested candidates
                    $result = vb_dep_deposit_contested($pdo, $stored['id'], $now) ? 'ambiguous' : $result;
                    break;
                }
            }
        }
    }
    return [200, array_merge($base, ['result' => $result])];
}

/** True when the matcher could not run for this deposit because a lock was busy (global matcher lock or the invoice claim lock). */
function vb_dep_run_busy(array $run, int $depositId): bool
{
    if (($run['error'] ?? '') === 'busy') {
        return true;
    }
    foreach (($run['results'] ?? []) as $r) {
        if (($r['confirm'] ?? '') === 'busy' && isset($r['deposit']) && (int) $r['deposit'] === $depositId) {
            return true;
        }
    }
    return false;
}

/** True when the deposit is a candidate of an invoice that the matcher marked ambiguous. */
function vb_dep_deposit_contested(PDO $pdo, int $depositId, int $now): bool
{
    $s = vb_dep_settings($pdo);
    $cfg = vb_dep_cfg($s, vb_dep_shop_last4($pdo));
    $deposits = vb_dep_open_deposits($pdo, (string) $s['deposit_store_id'], $now);
    $invoices = [];
    foreach (vb_dep_pending_rows($pdo, $now) as $r) {
        $invoices[] = vb_dep_invoice_view($r, $s);
    }
    if (!$invoices) {
        return false;
    }
    $res = vp_match_all($invoices, $deposits, $cfg, $now);
    foreach ($invoices as $inv) {
        if (($res[$inv['id']]['status'] ?? '') !== 'ambiguous') {
            continue;
        }
        foreach (vp_candidates($inv, $deposits, $cfg, $now) as $c) {
            if ((int) $c['key'] === $depositId) {
                return true;
            }
        }
    }
    return false;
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

/* ------------------------------------------------------------------ ViraPay 2.2.4 webhook protocol (/hook, /inquiry) */

/**
 * Which API route a request is for: 'hook' | 'inquiry' (ViraPay 2.2.4, PATH_INFO) or one of the legacy
 * ?action= names. A path suffix wins over ?action=. Anything else ⇒ null (404).
 */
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

/**
 * ViraPay 2.2.4 body → the internal deposit shape (before vb_dep_validate_deposit):
 *  - transport defaults to 'https'; event/source/toman/card_last4/store are display-only and ignored;
 *  - occurred_at missing or ≤ 0 ⇒ $now (a retry of the same sms_id+rial within 10 min reuses the first value,
 *    so the dedup key d:<store>:<rial>:<ts> stays stable);
 *  - sms_account_last4 is the destination fallback when sms_card_last4 is missing/empty;
 *  - sms_id is sanitised (never a reason to reject a real deposit); empty ⇒ derived id;
 *  - sender is cut to 40 chars.
 */
function vb_dep_virapay_adapt(?PDO $pdo, array $b, int $now): array
{
    $b['transport'] = 'https';
    $rial = $b['rial'] ?? null;
    $smsId = $b['sms_id'] ?? '';
    $smsId = is_int($smsId) || is_float($smsId) ? (string) $smsId : (is_string($smsId) ? $smsId : '');
    $smsId = substr(preg_replace('/[^A-Za-z0-9_.:-]/', '_', $smsId), 0, 80);
    $oc = $b['occurred_at'] ?? null;
    $missing = $oc === null || $oc === '' || ((is_int($oc) || is_float($oc)) && $oc <= 0);
    if ($missing) {
        $oc = $now;
        if ($pdo !== null && is_int($rial) && $smsId !== '') {
            try {
                $st = $pdo->prepare('SELECT occurred_at FROM deposit_events WHERE rial = ? AND sms_id = ? AND received_at >= ? ORDER BY id DESC LIMIT 1');
                $st->execute([$rial, $smsId, $now - 600]);
                $prev = $st->fetchColumn();
                if ($prev !== false) {
                    $oc = (int) $prev;
                }
            } catch (Throwable $e) {
                // first delivery: keep $now
            }
        }
        $b['occurred_at'] = $oc;
    }
    if ($smsId === '' && is_int($rial)) {
        $smsId = 'vp-' . substr(sha1($rial . ':' . (is_int($oc) ? $oc : $now)), 0, 16);
    }
    $b['sms_id'] = $smsId;
    $card = $b['sms_card_last4'] ?? '';
    $acct = $b['sms_account_last4'] ?? '';
    if (($card === '' || $card === null) && is_string($acct) && $acct !== '') {
        $b['sms_card_last4'] = $acct;
    }
    $sender = $b['sender'] ?? '';
    $b['sender'] = is_string($sender) ? mb_substr($sender, 0, 40, 'UTF-8') : '';
    return $b;
}

/**
 * Strictly read-only «would this SMS deposit confirm an order here?» (ViraPay shared-card inquiry).
 * Pure in-memory match of the deposit against the open invoices and the already open deposits:
 * no INSERT/UPDATE/DELETE anywhere. Independent of deposit_auto/deposit_shadow and of the match mode:
 * a receipt is NOT required (shared-card routing only needs "is there an open order for this amount").
 * @return string 'yes' (exactly one order would take it) | 'ambiguous' | 'no'
 */
function vb_dep_inquiry(PDO $pdo, array $dep, int $now): string
{
    $s = vb_dep_settings($pdo);
    $store = (string) $s['deposit_store_id'];
    $key = vp1_dedup_key($store, $dep['rial'], $dep['occurred_at']);
    $st = $pdo->prepare('SELECT status FROM deposit_events WHERE dedup_key = ?');
    $st->execute([$key]);
    $existing = $st->fetchColumn();
    if ($existing !== false && $existing !== 'open') {
        return 'no';                                   // this very deposit was already used / ignored
    }
    $cfg = vb_dep_cfg($s, vb_dep_shop_last4($pdo));
    $deposits = vb_dep_open_deposits($pdo, $store, $now);
    $target = null;
    foreach ($deposits as $d) {
        if ((int) $d['rial'] === (int) $dep['rial'] && (int) $d['ts'] === (int) $dep['occurred_at']) {
            $target = $d['key'];                       // already stored (open): do not count it twice
        }
    }
    if ($target === null) {
        $target = 'inquiry';
        $deposits[] = [
            'key' => $target, 'rial' => (int) $dep['rial'], 'ts' => (int) $dep['occurred_at'],
            'dest_last4' => (string) $dep['dest_last4'], 'payer_last4' => (string) $dep['payer_last4'],
            'tracking' => vp_ref((string) $dep['tracking']), 'consumed' => false,
        ];
    }
    $invoices = [];
    foreach (vb_dep_pending_rows($pdo, $now) as $r) {
        $invoices[] = vb_dep_invoice_view($r, $s);
    }
    if (!$invoices) {
        return 'no';
    }
    $res = vp_match_all($invoices, $deposits, $cfg, $now);
    $yes = 0;
    $amb = 0;
    foreach ($invoices as $inv) {
        $r = $res[$inv['id']] ?? ['status' => 'none'];
        if ($r['status'] === 'matched' && (string) $r['deposit'] === (string) $target) {
            $yes++;
        } elseif ($r['status'] === 'ambiguous') {
            foreach (vp_candidates($inv, $deposits, $cfg, $now) as $c) {
                if ((string) $c['key'] === (string) $target) {
                    $amb++;
                    break;
                }
            }
        }
    }
    if ($amb > 0 || $yes > 1) {
        return 'ambiguous';
    }
    return $yes === 1 ? 'yes' : 'no';
}

/** handle_confirm result word → ViraPay 2.2.4 enum (paid|confirmed|waiting|stored|no_invoice|review|ambiguous|busy|duplicate). */
function vb_dep_virapay_result(string $r): string
{
    if ($r === 'already_paid') {
        return 'paid';
    }
    return in_array($r, ['paid', 'confirmed', 'waiting', 'stored', 'no_invoice', 'review', 'ambiguous', 'busy', 'duplicate'], true) ? $r : 'stored';
}

/**
 * Everything after authentication, rate limits and the «disabled» check (so it is testable without HTTP).
 * @return array{0:int,1:array,2:bool} [http code, JSON body, record the X-ViraPay-Id as processed]
 */
function vb_dep_api_handle(PDO $pdo, string $route, array $s, string $eventId, string $raw, int $now): array
{
    $modern = in_array($route, ['hook', 'inquiry'], true);
    // replay: payments and legacy calls only. An inquiry is read-only, so a retry must be answered again with `match`.
    if ($route !== 'inquiry' && vb_dep_event_seen($pdo, $eventId, $now)) {
        return [200, $modern ? ['ok' => true, 'result' => 'duplicate'] : ['ok' => true, 'result' => 'duplicate', 'server_time' => $now], false];
    }
    $body = json_decode($raw, true);
    if (!is_array($body) || ($body !== [] && array_keys($body) === range(0, count($body) - 1))) {
        return [400, ['ok' => false, 'error' => 'json'], false];
    }
    if (!$modern) {
        // legacy ?action= routes: `store` must be this bot's own id
        $store = $body['store'] ?? null;
        if (!is_string($store) || !hash_equals((string) $s['deposit_store_id'], $store)) {
            return [403, ['ok' => false, 'error' => 'store'], false];
        }
        if ($route === 'ping') {
            $ver = is_readable(__DIR__ . '/VERSION') ? trim((string) file_get_contents(__DIR__ . '/VERSION')) : '';
            return [200, vb_dep_ping($pdo, $ver, $now), true];
        }
        if ($route === 'list_pending') {
            $since = isset($body['since']) && is_int($body['since']) ? $body['since'] : 0;
            $r = vb_dep_list_pending($pdo, $since, $now);
            return [200, ['ok' => true, 'now' => $now, 'invoices' => $r['invoices'], 'truncated' => $r['truncated']], true];
        }
        [$code, $out] = vb_dep_handle_confirm($pdo, $body, $now);
        return [$code, $out, $code === 200];
    }
    // ViraPay 2.2.4: `store` is the shop's display name (or "" on inquiry): never a reason to refuse.
    // Internally the bot's own deposit_store_id is always used for the dedup key.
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
        // ViraPay tells the shop its amount mode: unique ⇒ on, fixed ⇒ off; absent/other ⇒ unchanged
        $am = $body['amount_mode'] ?? null;
        if ($am === 'unique' || $am === 'fixed') {
            try {
                vb_dep_set($pdo, 'deposit_unique_amount', $am === 'unique' ? 'on' : 'off');
                vb_dep_set($pdo, 'deposit_amount_synced_at', (string) time());
            } catch (Throwable $e) {
                error_log('deposit ping amount_mode: ' . get_class($e));
            }
        }
        return [200, ['ok' => true, 'features' => ['inquiry']], true];
    }
    if ($event !== 'payment') {
        return [400, ['ok' => false, 'error' => 'event'], false];
    }
    [$code, $out] = vb_dep_handle_confirm($pdo, vb_dep_virapay_adapt($pdo, $body, $now), $now, ['report_busy' => true]);
    if ($code !== 200) {
        return [$code, $out, false];
    }
    $result = vb_dep_virapay_result((string) ($out['result'] ?? 'stored'));
    $resp = ['ok' => true, 'result' => $result, 'deposit_id' => $out['deposit_id'] ?? null];
    if (!empty($out['id_order'])) {
        $resp['id_order'] = $out['id_order'];
    }
    return [200, $resp, $result !== 'busy'];     // busy: not recorded, so ViraPay's retry is processed again
}

/* ------------------------------------------------------------------ «ویراپی» admin screens (bot + web panel share these) */

/** Webhook and inquiry URLs of this bot. */
function vb_dep_hook_urls(string $domain): array
{
    $d = trim($domain);
    return ['hook' => 'https://' . $d . '/deposit_api.php/hook', 'inquiry' => 'https://' . $d . '/deposit_api.php/inquiry'];
}

/**
 * THE ONE place that builds the QR payload ViraPay scans to fill the webhook URL + token
 * (format confirmed by ViraPay 2.2.4): {"v":1,"t":"virapay-hook","kind":"bot","name":"…","api":"https://…/deposit_api.php/hook","token":"…"}
 * No secret / mac_len / store: the HTTPS webhook needs only the URL and the bearer token. ≤ 600 bytes.
 */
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

/** SVG for the web panel (null when the QR library is missing). */
function vb_dep_qr_svg(string $json): ?string
{
    try {
        $renderer = new \BaconQrCode\Renderer\ImageRenderer(new \BaconQrCode\Renderer\RendererStyle\RendererStyle(320), new \BaconQrCode\Renderer\Image\SvgImageBackEnd());
        return (new \BaconQrCode\Writer($renderer))->writeString($json);
    } catch (Throwable $e) {
        error_log('deposit qr svg: ' . get_class($e));
        return null;
    }
}

/** PNG bytes for the bot (uses the bot's own createqrcode(); null when unavailable). */
function vb_dep_qr_png(string $json): ?string
{
    if (!function_exists('createqrcode')) {
        return null;
    }
    try {
        $png = createqrcode($json)->getString();
        return is_string($png) && $png !== '' ? $png : null;
    } catch (Throwable $e) {
        error_log('deposit qr png: ' . get_class($e));
        return null;
    }
}

/** True when the legacy «تأیید خودکار بدون بررسی» is on (it must never run together with deposit auto-confirm). */
function vb_dep_legacy_auto_on(PDO $pdo): bool
{
    $st = $pdo->prepare("SELECT ValuePay FROM PaySetting WHERE NamePay = 'autoconfirmcart'");
    $st->execute();
    return $st->fetchColumn() === 'onauto';
}

/** Rotate the API token. Returns nothing: the token is never echoed (it only travels in the QR). */
function vb_dep_rotate_api_token(PDO $pdo): void
{
    vb_dep_set($pdo, 'deposit_api_token', vb_dep_new_token());
    vb_dep_settings($pdo, true);
}

/**
 * One admin action from the bot's «ویراپی» screen. Only the safe switches can change here:
 * api / shadow / auto / mode / token. No threshold, window or other security setting is reachable.
 * @return array{ok:bool,note:string,confirm:string}  confirm = 'auto' | 'rot' when the caller must ask «مطمئنید؟» first
 */
function vb_dep_admin_apply(PDO $pdo, string $act): array
{
    $s = vb_dep_settings($pdo, true);
    $flip = function (string $key) use ($pdo, $s) {
        vb_dep_set($pdo, $key, vb_dep_on($s, $key) ? 'off' : 'on');
    };
    switch ($act) {
        case 'api':
        case 'shadow':
            $flip($act === 'api' ? 'deposit_api_enabled' : 'deposit_shadow');
            return ['ok' => true, 'note' => 'ذخیره شد', 'confirm' => ''];
        case 'auto':
            if (vb_dep_on($s, 'deposit_auto')) {
                vb_dep_set($pdo, 'deposit_auto', 'off');
                return ['ok' => true, 'note' => 'تأیید خودکار خاموش شد', 'confirm' => ''];
            }
            if (vb_dep_legacy_auto_on($pdo)) {
                return ['ok' => false, 'note' => 'اول «تأیید خودکار بدون بررسی» قدیمی را خاموش کنید؛ این دو با هم روشن نمی‌شوند.', 'confirm' => ''];
            }
            return ['ok' => true, 'note' => '', 'confirm' => 'auto'];
        case 'auto_ok':
            if (vb_dep_legacy_auto_on($pdo)) {
                return ['ok' => false, 'note' => 'اول «تأیید خودکار بدون بررسی» قدیمی را خاموش کنید؛ این دو با هم روشن نمی‌شوند.', 'confirm' => ''];
            }
            vb_dep_set($pdo, 'deposit_auto', 'on');
            return ['ok' => true, 'note' => 'تأیید خودکار روشن شد', 'confirm' => ''];
        case 'mode':
            vb_dep_set($pdo, 'deposit_match_mode', ($s['deposit_match_mode'] ?? '') === 'single' ? 'receipt' : 'single');
            return ['ok' => true, 'note' => 'ذخیره شد', 'confirm' => ''];
        case 'uniq':
            // Old inline keyboards can survive upgrades.
            return ['ok' => true, 'note' => 'روش مبلغ را در ویراپی گوشی مدیر تغییر دهید.', 'confirm' => ''];
        case 'udir':
            vb_dep_set($pdo, 'deposit_unique_direction', ($s['deposit_unique_direction'] ?? 'add') === 'subtract' ? 'add' : 'subtract');
            return ['ok' => true, 'note' => 'ذخیره شد', 'confirm' => ''];
        case 'rot':
            return ['ok' => true, 'note' => '', 'confirm' => 'rot'];
        case 'rot_ok':
            vb_dep_rotate_api_token($pdo);
            return ['ok' => true, 'note' => 'توکن عوض شد. QR تازه را بگیرید و در ویراپی اسکن کنید.', 'confirm' => ''];
    }
    return ['ok' => false, 'note' => '', 'confirm' => ''];
}

/* ------------------------------------------------------------------ per-card receiving accounts */

function vb_dep_card_detail_columns(): array
{
    return ['account_number' => 'VARCHAR(34) NULL', 'iban' => 'VARCHAR(26) NULL'];
}

/** Optional strings: null means invalid; empty string means explicitly cleared. */
function vb_dep_normalize_card_detail(string $field, $value): ?string
{
    if (!is_string($value) || !isset(vb_dep_card_detail_columns()[$field])) {
        return null;
    }
    $value = trim(vb_dep_digits($value));
    if ($value === '') {
        return '';
    }
    // Accept visible separators, not arbitrary letters, markup or punctuation.
    if ($field === 'account_number') {
        $value = preg_replace('/[ -]/', '', $value);
        return preg_match('/^[0-9]{5,34}$/D', $value) ? $value : null;
    }
    $value = strtoupper(str_replace(' ', '', $value));
    if (preg_match('/^[0-9]{24}$/D', $value) === 1) {
        $value = 'IR' . $value;
    }
    if (preg_match('/^IR[0-9]{24}$/D', $value) !== 1 || (int) substr($value, 2, 2) < 2 || (int) substr($value, 2, 2) > 98) {
        return null;
    }
    // ISO 13616 checksum using small integers (never cast the full identifier).
    $digits = substr($value, 4) . '1827' . substr($value, 2, 2);
    $mod = 0;
    foreach (str_split($digits) as $digit) {
        $mod = ($mod * 10 + (int) $digit) % 97;
    }
    return $mod === 1 ? $value : null;
}

/** All consumers read fields from the exact row whose card number is displayed. */
function vb_dep_card_details(array $card): array
{
    $out = [];
    foreach (array_keys(vb_dep_card_detail_columns()) as $field) {
        $v = vb_dep_normalize_card_detail($field, $card[$field] ?? '');
        $out[$field] = $v ?? '';
    }
    return $out;
}

function vb_dep_card_detail_label(string $field): string
{
    return $field === 'account_number' ? 'شماره حساب' : 'شماره شبا';
}

function vb_dep_card_detail_text(array $card): string
{
    $text = '';
    foreach (vb_dep_card_details($card) as $field => $value) {
        if ($value !== '') {
            $text .= "\n" . vb_dep_card_detail_label($field) . ": <code>" . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . "</code>";
        }
    }
    return $text;
}

/** Telegram copy buttons follow the existing copy-card setting. Plain numbers remain in the message. */
function vb_dep_card_detail_copy_rows(array $card): array
{
    $rows = [];
    foreach (vb_dep_card_details($card) as $field => $value) {
        if ($value !== '') {
            $rows[] = [['text' => '📋 کپی ' . vb_dep_card_detail_label($field), 'copy_text' => ['text' => $value]]];
        }
    }
    return $rows;
}

function vb_dep_card_id(string $cardnumber): string
{
    return substr(hash('sha256', $cardnumber), 0, 24);
}

function vb_dep_cards(PDO $pdo): array
{
    return $pdo->query('SELECT * FROM card_number ORDER BY cardnumber')->fetchAll(PDO::FETCH_ASSOC);
}

function vb_dep_find_card(PDO $pdo, string $id): ?array
{
    $matches = array_values(array_filter(vb_dep_cards($pdo), static function (array $card) use ($id): bool {
        return hash_equals(vb_dep_card_id((string) $card['cardnumber']), $id);
    }));
    return count($matches) === 1 ? $matches[0] : null;
}

/** Validate all requested changes before a single per-card write. Never creates a card or changes matching. */
function vb_dep_save_card_details(PDO $pdo, string $id, array $changes): bool
{
    $card = vb_dep_find_card($pdo, $id);
    if ($card === null || $changes === []) {
        return false;
    }
    $set = [];
    $params = [];
    foreach ($changes as $field => $value) {
        $normalized = vb_dep_normalize_card_detail($field, $value);
        if ($normalized === null) {
            return false;
        }
        $set[] = $field . ' = ?';
        $params[] = $normalized === '' ? null : $normalized;
    }
    $params[] = (string) $card['cardnumber'];
    $st = $pdo->prepare('UPDATE card_number SET ' . implode(', ', $set) . ' WHERE cardnumber = ?');
    if (!$st->execute($params)) {
        return false;
    }
    return vb_dep_find_card($pdo, $id) !== null;
}

function vb_dep_card_detail_screen(PDO $pdo): array
{
    $rows = [];
    $text = "🏦 <b>شماره حساب و شبا</b>\n\nشماره‌های اختیاری را فقط برای کارت متناظر ثبت کنید. به مشتری همان کارت و اطلاعات حساب آن نشان داده می‌شود.\nکارت جدید را از منوی کارت‌به‌کارت ثبت کنید.";
    foreach (vb_dep_cards($pdo) as $card) {
        $number = (string) $card['cardnumber'];
        $rows[] = [['text' => '💳 ' . $number, 'callback_data' => 'vpay_card_' . vb_dep_card_id($number)]];
    }
    if ($rows === []) {
        $text .= "\n\nکارت بانکی ثبت نشده است.";
    }
    $rows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'vpay_menu']];
    return ['text' => $text, 'kb' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
}

function vb_dep_single_card_screen(array $card, string $note = ''): array
{
    $id = vb_dep_card_id((string) $card['cardnumber']);
    $text = "💳 کارت: <code>" . htmlspecialchars((string) $card['cardnumber'], ENT_QUOTES, 'UTF-8') . "</code>";
    $rows = [];
    foreach (vb_dep_card_details($card) as $field => $value) {
        $text .= "\n" . vb_dep_card_detail_label($field) . ': ' . ($value === '' ? 'ثبت نشده' : '<code>' . $value . '</code>');
        $rows[] = [['text' => '✏️ ' . vb_dep_card_detail_label($field), 'callback_data' => 'vpay_edit_' . $field . '_' . $id]];
    }
    $rows[] = [['text' => '↩️ بازگشت', 'callback_data' => 'vpay_cards']];
    if ($note !== '') {
        $text .= "\n\n" . $note;
    }
    return ['text' => $text, 'kb' => json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE)];
}

/** Text + inline keyboard of the bot's «ویراپی» screen. */
function vb_dep_amount_summary(array $settings): string
{
    $mode = vb_dep_unique_cfg($settings)['on'] ? 'کد یکتا' : 'مبلغ کل';
    $at = (int) ($settings['deposit_amount_synced_at'] ?? 0);
    $sync = $at > 0 ? 'آخرین دریافت از گوشی: ' . vb_dep_fmt_time($at)
        : 'هنوز دریافت از گوشی ثبت نشده است. حالت فعلی سرور نمایش داده می‌شود.';
    return "روش مبلغ: $mode\n$sync\nتغییر روش فقط از ویراپی گوشی مدیر انجام می‌شود.";
}

function vb_dep_admin_screen(PDO $pdo, string $domain): array
{
    $s = vb_dep_settings($pdo, true);
    $u = vb_dep_hook_urls($domain);
    $onoff = function (string $k) use ($s) {
        return vb_dep_on($s, $k) ? '✅ روشن' : '⛔️ خاموش';
    };
    $single = ($s['deposit_match_mode'] ?? '') === 'single';
    $modeText = $single ? 'فقط واریز (وقتی تنها یک نامزد باشد)' : 'رسید لازم است (پیشنهادی)';
    $uq = vb_dep_unique_cfg($s);
    $deps = vb_dep_has_table($pdo, 'deposit_events') ? (int) $pdo->query('SELECT COUNT(*) FROM deposit_events')->fetchColumn() : 0;
    $text = "🏦 <b>ویراپی — تأیید خودکار با واریز</b>\n\n"
        . 'دریافت واریز (API): ' . $onoff('deposit_api_enabled') . "\n"
        . 'حالت سایه (فقط ثبت تصمیم): ' . $onoff('deposit_shadow') . "\n"
        . 'تأیید خودکار: ' . $onoff('deposit_auto') . "\n"
        . 'روش تطبیق: ' . $modeText . "\n"
        . 'واریزهای ثبت‌شده: ' . $deps . "\n"
        . vb_dep_amount_summary($s) . "\n"
        . 'جهت مبلغ یکتا: ' . ($uq['direction'] === 'subtract' ? 'کاهش مبلغ (تخفیف یکتا)' : 'افزایش مبلغ') . "\n\n"
        . "نشانی وب‌هوک:\n<code>" . htmlspecialchars($u['hook'], ENT_QUOTES, 'UTF-8') . "</code>\n"
        . "نشانی استعلام:\n<code>" . htmlspecialchars($u['inquiry'], ENT_QUOTES, 'UTF-8') . "</code>\n\n"
        . 'برای وصل کردن ویراپی، «QR اتصال» را بگیرید و در برنامهٔ ویراپی اسکن کنید؛ نشانی و توکن خودکار پر می‌شوند. '
        . 'محافظت‌های امنیتی (امضا، بازهٔ زمانی، محدودیت نرخ، سقف حجم و جلوگیری از تکرار) همیشه روشن‌اند و از اینجا تغییر نمی‌کنند.';
    $kb = json_encode(['inline_keyboard' => [
        [['text' => '🔌 دریافت واریز: ' . $onoff('deposit_api_enabled'), 'callback_data' => 'vpay_api']],
        [['text' => '🕶 حالت سایه: ' . $onoff('deposit_shadow'), 'callback_data' => 'vpay_shadow']],
        [['text' => '🤖 تأیید خودکار: ' . $onoff('deposit_auto'), 'callback_data' => 'vpay_auto']],
        [['text' => '🔀 روش: ' . ($single ? 'فقط واریز' : 'رسید لازم'), 'callback_data' => 'vpay_mode']],
        [['text' => '↕️ جهت دنباله: ' . ($uq['direction'] === 'subtract' ? 'کاهش' : 'افزایش'), 'callback_data' => 'vpay_udir']],
        [['text' => '🏦 شماره حساب و شبا (هر کارت)', 'callback_data' => 'vpay_cards']],
        [['text' => '📷 QR اتصال به ویراپی', 'callback_data' => 'vpay_qr'], ['text' => '🔄 بازتولید توکن', 'callback_data' => 'vpay_rot']],
        [['text' => '🖥 صفحهٔ ویراپی در پیشخوان وب', 'url' => 'https://' . trim($domain) . '/panel/deposit.php']],
        [['text' => '🏠 بازگشت', 'callback_data' => 'admin']],
    ]], JSON_UNESCAPED_UNICODE);
    return ['text' => $text, 'kb' => $kb];
}

function vb_dep_confirm_kb(string $yes, string $yesText): string
{
    return json_encode(['inline_keyboard' => [
        [['text' => $yesText, 'callback_data' => $yes]],
        [['text' => '↩️ انصراف', 'callback_data' => 'vpay_menu']],
    ]], JSON_UNESCAPED_UNICODE);
}

/**
 * Bot entry point (hooked at the top of admin.php, like nvpanel_admin_handle): the «ویراپی» button inside
 * «💎 مالی» and its callbacks. Administrators only. Returns true when the update was handled.
 */
function vb_dep_admin_handle(): bool
{
    global $datain, $from_id, $message_id, $pdo, $domainhosts, $adminrulecheck, $callback_query_id, $user, $text, $textbotlang;
    $d = (string) ($datain ?? '');
    $editing = preg_match('/^vpay_edit_(account_number|iban)_([a-f0-9]{24})$/D', (string) ($user['step'] ?? ''), $edit) === 1;
    if (strncmp($d, 'vpay_', 5) !== 0 && !$editing) {
        return false;
    }
    if (($adminrulecheck['rule'] ?? '') !== 'administrator' || !isset($pdo) || !($pdo instanceof PDO) || !function_exists('sendmessage')) {
        return false;
    }
    $domain = (string) ($domainhosts ?? '');
    $answer = function (string $t = '') use ($callback_query_id) {
        if (!empty($callback_query_id) && function_exists('telegram')) {
            $x = ['callback_query_id' => $callback_query_id];
            if ($t !== '') {
                $x['text'] = $t;
            }
            telegram('answerCallbackQuery', $x);
        }
    };
    $show = function (string $note = '') use ($pdo, $domain, $from_id, $message_id, $answer) {
        $scr = vb_dep_admin_screen($pdo, $domain);
        $answer($note);
        if (!empty($message_id) && function_exists('Editmessagetext')) {
            Editmessagetext($from_id, $message_id, $scr['text'], $scr['kb'], 'HTML');
        } else {
            sendmessage($from_id, $scr['text'], $scr['kb'], 'HTML');
        }
    };
    if (!vb_dep_has_table($pdo, 'deposit_events') || !vb_dep_has_column($pdo, 'card_number', 'account_number') || !vb_dep_has_column($pdo, 'card_number', 'iban')) {
        vb_dep_migrate($pdo);
    }
    // Text input is scoped to the exact selected card + field in this administrator's step.
    // Other callbacks, /start and back buttons cancel the pending edit instead of modifying anything.
    if ($editing) {
        if ($d !== '' || (is_string($text) && (
            strncmp($text, '/', 1) === 0
            || $text === ($textbotlang['users']['backbtn'] ?? null)
            || $text === ($textbotlang['Admin']['backAdminBtn'] ?? null)
            || $text === '◀️ بازگشت به منوی مدیریت'
        ))) {
            step('home', $from_id);
            if (strncmp($d, 'vpay_', 5) !== 0) {
                return false;
            }
        } elseif (!is_string($text) || trim($text) === '') {
            sendmessage($from_id, 'لطفاً شماره را به صورت متن بفرستید یا دکمهٔ انصراف را بزنید.', null, 'HTML');
            return true;
        } else {
            $value = trim($text) === '-' ? '' : $text;
            $card = vb_dep_find_card($pdo, $edit[2]);
            if ($card === null) {
                step('home', $from_id);
                sendmessage($from_id, 'کارت دیگر ثبت نشده است.', null, 'HTML');
                return true;
            }
            if (!vb_dep_save_card_details($pdo, $edit[2], [$edit[1] => $value])) {
                sendmessage($from_id, 'شماره نامعتبر است؛ شماره حساب باید کامل و شامل ۵ تا ۳۴ رقم باشد (فاصله و خط تیره مجاز است)؛ شبا ۲۴ رقم با رقم کنترل معتبر است (با IR یا بدون آن). برای پاک‌کردن، فقط - را بفرستید.', null, 'HTML');
                return true;
            }
            step('home', $from_id);
            $saved = vb_dep_find_card($pdo, $edit[2]);
            if ($saved !== null) {
                $scr = vb_dep_single_card_screen($saved, '✅ ذخیره شد.');
                sendmessage($from_id, $scr['text'], $scr['kb'], 'HTML');
            }
            return true;
        }
    }
    $render = function (array $scr) use ($answer, $from_id, $message_id) {
        $answer();
        if (!empty($message_id) && function_exists('Editmessagetext')) {
            Editmessagetext($from_id, $message_id, $scr['text'], $scr['kb'], 'HTML');
        } else {
            sendmessage($from_id, $scr['text'], $scr['kb'], 'HTML');
        }
    };
    if ($d === 'vpay_cards') {
        $render(vb_dep_card_detail_screen($pdo));
        return true;
    }
    if (preg_match('/^vpay_card_([a-f0-9]{24})$/D', $d, $m)) {
        $card = vb_dep_find_card($pdo, $m[1]);
        $render($card !== null ? vb_dep_single_card_screen($card) : vb_dep_card_detail_screen($pdo));
        return true;
    }
    if (preg_match('/^vpay_edit_(account_number|iban)_([a-f0-9]{24})$/D', $d, $m)) {
        $card = vb_dep_find_card($pdo, $m[2]);
        if ($card === null) {
            $render(vb_dep_card_detail_screen($pdo));
            return true;
        }
        step($d, $from_id);
        $label = vb_dep_card_detail_label($m[1]);
        $render([
            'text' => "✏️ " . $label . " کارت <code>" . htmlspecialchars((string) $card['cardnumber'], ENT_QUOTES, 'UTF-8') . "</code> را بفرستید.\nبرای پاک‌کردن مقدار قبلی فقط - بفرستید.",
            'kb' => json_encode(['inline_keyboard' => [[['text' => '↩️ انصراف', 'callback_data' => 'vpay_card_' . $m[2]]]]], JSON_UNESCAPED_UNICODE),
        ]);
        return true;
    }
    switch ($d) {
        case 'vpay_menu':
            $show();
            return true;
        case 'vpay_api':
        case 'vpay_shadow':
        case 'vpay_auto':
        case 'vpay_mode':
        case 'vpay_auto_ok':
        case 'vpay_uniq':
        case 'vpay_udir':
        case 'vpay_rot_ok':
        case 'vpay_rot':
            $r = vb_dep_admin_apply($pdo, substr($d, 5));
            if ($r['confirm'] === 'auto') {
                $answer();
                Editmessagetext($from_id, $message_id, "⚠️ تأیید خودکار فاکتور را بدون دخالت ادمین «پرداخت‌شده» می‌کند. فقط بعد از دورهٔ سایه و بررسی تصمیم‌ها روشن کنید.\n\nروشن شود؟", vb_dep_confirm_kb('vpay_auto_ok', '✅ بله، روشن کن'), 'HTML');
            } elseif ($r['confirm'] === 'rot') {
                $answer();
                Editmessagetext($from_id, $message_id, "🔄 با عوض‌شدن توکن، ویراپی تا اسکن دوبارهٔ QR تازه واریزی نمی‌فرستد.\n\nتوکن عوض شود؟", vb_dep_confirm_kb('vpay_rot_ok', '✅ بله، عوض کن'), 'HTML');
            } else {
                $show($r['note']);
            }
            return true;
        case 'vpay_qr':
            $s = vb_dep_settings($pdo, true);
            $png = vb_dep_qr_png(vb_dep_qr_payload($s, $domain));
            if ($png === null) {
                $answer('ساخت QR ممکن نشد');
                return true;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'vpqr_');
            file_put_contents($tmp, $png);
            $answer();
            telegram('sendphoto', [
                'chat_id' => $from_id,
                'photo' => new CURLFile($tmp, 'image/png', 'virapay.png'),
                'caption' => "📷 QR اتصال به ویراپی\n\n⚠️ این QR توکن محرمانه دارد: فقط خودتان اسکن کنید، برای کسی نفرستید و بعد از اسکن همین پیام را پاک کنید.",
                'protect_content' => true,
                'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🗑 پاک‌کردن پیام', 'callback_data' => 'vpay_del']]]], JSON_UNESCAPED_UNICODE),
            ]);
            @unlink($tmp);
            return true;
        case 'vpay_del':
            $answer();
            if (!empty($message_id) && function_exists('deletemessage')) {
                deletemessage($from_id, $message_id);
            }
            return true;
    }
    return false;
}

/* ------------------------------------------------------------------ unique amount (v5.9.2, OFF by default) */

const VB_DEP_UNIQUE_FLOOR_TOMAN = 100;      // 1000 rial: a subtracted amount never goes below this
const VB_DEP_UNIQUE_MIN_LIMIT = 1;
const VB_DEP_UNIQUE_MAX_LIMIT = 50000;

/** Sanitised unique-amount settings: direction add|subtract, min/max in 1..50000 toman with min <= max (else defaults). */
function vb_dep_unique_cfg(array $s): array
{
    $dir = ($s['deposit_unique_direction'] ?? 'add') === 'subtract' ? 'subtract' : 'add';
    $min = $s['deposit_unique_min'] ?? '';
    $max = $s['deposit_unique_max'] ?? '';
    $ok = preg_match('/^\d{1,6}$/', (string) $min) && preg_match('/^\d{1,6}$/', (string) $max)
        && (int) $min >= VB_DEP_UNIQUE_MIN_LIMIT && (int) $max <= VB_DEP_UNIQUE_MAX_LIMIT && (int) $min <= (int) $max;
    if (!$ok) {
        $min = 100;
        $max = 900;
    }
    return ['on' => ($s['deposit_unique_amount'] ?? 'off') === 'on', 'direction' => $dir, 'min' => (int) $min, 'max' => (int) $max];
}

/**
 * Pure picker. Returns ['payable' => int toman, 'applied' => bool].
 * add: base + delta, delta in [min,max]; subtract: base - delta with payable >= 100 toman.
 * Collisions with $taken are skipped; when nothing is free (or the floor forbids every delta) ⇒ base, applied=false.
 */
function vb_dep_pick_unique_toman(int $base, int $min, int $max, string $direction, array $taken): array
{
    $fallback = ['payable' => $base, 'applied' => false];
    if ($base <= 0 || $min < 1 || $max < $min) {
        return $fallback;
    }
    $takenSet = [];
    foreach ($taken as $t) {
        $takenSet[(int) $t] = true;
    }
    $cands = [];
    for ($d = $min; $d <= $max; $d++) {
        $p = $direction === 'subtract' ? $base - $d : $base + $d;
        if ($direction === 'subtract' && $p < VB_DEP_UNIQUE_FLOOR_TOMAN) {
            continue;
        }
        if ($p === $base || isset($takenSet[$p])) {
            continue;
        }
        $cands[] = $p;
    }
    if (!$cands) {
        return $fallback;
    }
    try {
        $i = random_int(0, count($cands) - 1);
    } catch (Throwable $e) {
        $i = mt_rand(0, count($cands) - 1);
    }
    return ['payable' => $cands[$i], 'applied' => true];
}

/** Expected payable amount (toman) of an invoice: the unique row when one exists, else the base price. Read-only, never throws. */
function vb_dep_expected_toman(PDO $pdo, string $orderId, $basePrice): int
{
    $base = (int) round(((float) str_replace([',', '٬'], '', (string) $basePrice)));
    try {
        if (!vb_dep_has_table($pdo, 'deposit_invoice_amounts')) {
            return $base;
        }
        $st = $pdo->prepare('SELECT payable_toman FROM deposit_invoice_amounts WHERE id_order = ?');
        $st->execute([$orderId]);
        $v = $st->fetchColumn();
        return $v !== false && (int) $v > 0 ? (int) $v : $base;
    } catch (Throwable $e) {
        return $base;
    }
}

/** Attach `_vb_expected_rial` to pending rows (one SELECT for all). No-op when the table is absent. Read-only. */
function vb_dep_attach_expected(PDO $pdo, array $rows): array
{
    try {
        if (!$rows || !vb_dep_has_table($pdo, 'deposit_invoice_amounts')) {
            return $rows;
        }
        $ids = [];
        foreach ($rows as $r) {
            $ids[] = (string) $r['id_order'];
        }
        $map = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $st = $pdo->prepare('SELECT id_order, payable_rial FROM deposit_invoice_amounts WHERE id_order IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
                $map[(string) $x['id_order']] = (int) $x['payable_rial'];
            }
        }
        foreach ($rows as $k => $r) {
            if (isset($map[(string) $r['id_order']])) {
                $rows[$k]['_vb_expected_rial'] = $map[(string) $r['id_order']];
            }
        }
    } catch (Throwable $e) {
        error_log('vb_dep_attach_expected: ' . get_class($e));
    }
    return $rows;
}

/** Amounts (toman) currently claimed by open card-to-card invoices: their payable amounts and their base prices. */
function vb_dep_unique_taken(PDO $pdo, string $exceptOrder, int $now): array
{
    $taken = [];
    $open = [];
    $st = $pdo->prepare("SELECT id_order, price FROM Payment_report WHERE Payment_Method = 'cart to cart' AND payment_Status IN ('Unpaid','waiting')
        AND created_ts IS NOT NULL AND created_ts >= ? LIMIT 2000");
    $st->execute([$now - 86400]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ((string) $r['id_order'] === $exceptOrder) {
            continue;
        }
        $open[(string) $r['id_order']] = true;
        $taken[] = intdiv(vb_dep_price_rial($r['price']), 10);
    }
    if (vb_dep_has_table($pdo, 'deposit_invoice_amounts')) {
        foreach ($pdo->query('SELECT id_order, payable_toman, created_at FROM deposit_invoice_amounts')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ((string) $r['id_order'] !== $exceptOrder && (isset($open[(string) $r['id_order']]) || (int) $r['created_at'] >= $now - 86400)) {
                $taken[] = (int) $r['payable_toman'];
            }
        }
    }
    return $taken;
}

/**
 * Called right after a card-to-card invoice row is inserted. When unique amount is OFF nothing is written
 * and the base amount is returned (behaviour identical to 5.9.1). Never throws.
 * @return array{payable_toman:int,unique_applied:bool}
 */
function vb_dep_assign_unique(PDO $pdo, string $orderId, $basePrice, int $now): array
{
    $base = (int) round((float) str_replace([',', '٬'], '', (string) $basePrice));
    $none = ['payable_toman' => $base, 'unique_applied' => false];
    try {
        $cfg = vb_dep_unique_cfg(vb_dep_settings($pdo, true));
        if (!$cfg['on'] || $base <= 0) {
            return $none;
        }
        if (!vb_dep_has_table($pdo, 'deposit_invoice_amounts')) {
            vb_dep_migrate($pdo);
            if (!vb_dep_has_table($pdo, 'deposit_invoice_amounts')) {
                return $none;
            }
        }
        $pick = vb_dep_pick_unique_toman($base, $cfg['min'], $cfg['max'], $cfg['direction'], vb_dep_unique_taken($pdo, $orderId, $now));
        if (!$pick['applied']) {
            return $none;
        }
        $pdo->prepare('DELETE FROM deposit_invoice_amounts WHERE id_order = ?')->execute([$orderId]);
        $pdo->prepare('INSERT INTO deposit_invoice_amounts (id_order, base_toman, payable_toman, payable_rial, direction, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$orderId, $base, $pick['payable'], $pick['payable'] * 10, $cfg['direction'], $now]);
        return ['payable_toman' => $pick['payable'], 'unique_applied' => true];
    } catch (Throwable $e) {
        error_log('vb_dep_assign_unique: ' . get_class($e));
        return $none;
    }
}

/** What to show for an existing invoice (continue unpaid / receipt notices). */
function vb_dep_invoice_payable(PDO $pdo, string $orderId, $basePrice): array
{
    $base = (int) round((float) str_replace([',', '٬'], '', (string) $basePrice));
    $p = vb_dep_expected_toman($pdo, $orderId, $basePrice);
    return ['payable_toman' => $p, 'unique_applied' => $p !== $base && $p > 0];
}

/** Extra line for the admin receipt notice; '' unless a unique amount was applied (text and buttons unchanged otherwise). */
function vb_dep_admin_amount_note(PDO $pdo, string $orderId, $basePrice): string
{
    try {
        $r = vb_dep_invoice_payable($pdo, $orderId, $basePrice);
        if (!$r['unique_applied']) {
            return '';
        }
        return "\n💠 مبلغ یکتا (باید واریز شده باشد): " . number_format($r['payable_toman']) . " تومان — مبلغ اصلی فاکتور: " . number_format((int) round((float) $basePrice)) . " تومان";
    } catch (Throwable $e) {
        return '';
    }
}

/** The «pay exactly» sentence, only when a unique amount was applied. */
function vb_dep_exact_notice(bool $applied): string
{
    return $applied ? "\n\n⚠️ لطفاً مبلغ را دقیق واریز نمایید." : '';
}

/**
 * Amount text for the payment message. Off / not applied ⇒ the old formatted base amount unchanged.
 * Applied ⇒ «payable» and, for the copy button, the payable number.
 */
function vb_dep_payment_amount_view(PDO $pdo, string $orderId, $basePrice, string $oldFormatted, bool $assign): array
{
    $r = $assign ? vb_dep_assign_unique($pdo, $orderId, $basePrice, time()) : vb_dep_invoice_payable($pdo, $orderId, $basePrice);
    if (!$r['unique_applied']) {
        return ['text' => $oldFormatted, 'copy' => null, 'applied' => false];
    }
    return ['text' => number_format($r['payable_toman']), 'copy' => (string) $r['payable_toman'], 'applied' => true];
}

/* ------------------------------------------------------------------ OCR step (cron) */

/**
 * Process one receipt waiting for OCR (receipt_status='pending').
 * $fetch(fileId, userId) → bytes|null ; $ocr(bytes, mime) → model array|['error'=>…]
 * In shadow mode nothing is sent to the customer or the admins.
 * @return string new receipt_status
 */
function vb_dep_process_ocr(PDO $pdo, array $row, int $now, callable $fetch, callable $ocr, bool $shadow = false): string
{
    $oid = (string) $row['id_order'];
    $s = vb_dep_settings($pdo);
    $fail = function (string $why) use ($pdo, $oid, $row, $shadow) {
        $pdo->prepare("UPDATE Payment_report SET receipt_status = 'ocr_failed' WHERE id_order = ?")->execute([$oid]);
        error_log('vb_dep_process_ocr ' . $oid . ': ' . $why);
        if (!$shadow) {
            vb_dep_ask_typed($row['id_user'], $oid);   // typed fallback, asked once
        }
        return 'ocr_failed';
    };
    if (!vb_dep_rate_hit($pdo, 'ocr:' . (string) $row['id_user'], VB_DEP_OCR_PER_HOUR, $now, 3600)) {
        return $fail('rate');
    }
    $bytes = $fetch((string) $row['receipt_file_id'], $row['id_user']);
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > VB_VISION_MAX_BYTES) {
        return $fail('download');
    }
    $mime = vision_sniff_mime($bytes);
    if ($mime === null) {
        return $fail('mime');
    }
    $sha = hash('sha256', $bytes);
    if (vb_dep_image_reused($pdo, $sha, $oid)) {
        $pdo->prepare("UPDATE Payment_report SET receipt_status = 'image_reused', receipt_sha256 = ? WHERE id_order = ?")->execute([$sha, $oid]);
        if (!$shadow) {
            vb_dep_raise_review($pdo, $oid, 'image_reused');
        }
        return 'image_reused';
    }
    $pdo->prepare('UPDATE Payment_report SET receipt_sha256 = ? WHERE id_order = ?')->execute([$sha, $oid]);
    $o = $ocr($bytes, $mime);
    if (!is_array($o) || isset($o['error'])) {
        return $fail('ocr:' . (is_array($o) ? (string) $o['error'] : 'none'));
    }
    $r = vision_normalize($o);
    if (isset($r['error'])) {
        return $fail('normalize:' . $r['error']);
    }
    $r = vb_dep_resolve_receipt_unit($r, vb_dep_expected_toman($pdo, (string) $oid, $row['price'] ?? 0) * 10, $oid);
    $min = vb_dep_ocr_min_conf($s);
    if ($r['confidence'] < $min) {
        vb_dep_save_receipt($pdo, $oid, $r, 'ocr_confirm', $sha);
        if (!$shadow && function_exists('sendmessage')) {
            $kb = json_encode(['inline_keyboard' => [[
                ['text' => vb_dep_t('deposit_btn_ok'), 'callback_data' => 'vbdep_ok-' . $oid],
                ['text' => vb_dep_t('deposit_btn_fix'), 'callback_data' => 'vbdep_fix-' . $oid],
            ]]], JSON_UNESCAPED_UNICODE);
            sendmessage($row['id_user'], vb_dep_t('deposit_ocr_confirm', number_format($r['amount_rial']), vb_dep_fmt_time($r['paid_at']), $r['dest_last4'] ?: '-', $r['tracking'] ?: '-'), $kb, 'HTML');
        }
        return 'ocr_confirm';
    }
    vb_dep_save_receipt($pdo, $oid, $r, 'ocr', $sha);
    if (!$shadow && function_exists('sendmessage')) {
        sendmessage($row['id_user'], vb_dep_t('deposit_user_hold'), null, 'HTML');
    }
    return 'ocr';
}

/** Customer pressed «درست است» on low-confidence OCR values: they become usable evidence. */
function vb_dep_ocr_user_confirm(PDO $pdo, string $order_id, $userId): bool
{
    $row = vb_dep_fetch_payment($pdo, $order_id);
    if (!$row || (string) $row['id_user'] !== (string) $userId || $row['receipt_status'] !== 'ocr_confirm' || $row['payment_Status'] !== 'waiting') {
        return false;
    }
    $j = json_decode((string) $row['receipt_json'], true);
    if (!is_array($j)) {
        return false;
    }
    $j['user_confirmed'] = true;
    vb_dep_save_receipt($pdo, $order_id, $j, 'ocr');
    return true;
}

/** Download a Telegram/Bale photo by file_id (≤ 4 MB). The download URL contains the bot token: never logged. */
function vb_dep_fetch_bot_file(string $fileId, $userId): ?string
{
    if ($fileId === '' || !function_exists('telegram') || !function_exists('resolveFileDownloadUrl')) {
        return null;
    }
    $bale = vb_dep_platform_of($userId) === 'bale';
    $r = telegram('getFile', ['file_id' => $fileId], null, $bale ? 'bale' : null);
    $path = is_array($r) ? ($r['result']['file_path'] ?? null) : null;
    if (!is_string($path) || $path === '') {
        return null;
    }
    $prev = $GLOBALS['CURRENT_PLATFORM'] ?? null;
    $GLOBALS['CURRENT_PLATFORM'] = $bale ? 'bale' : 'telegram';
    $url = resolveFileDownloadUrl($path);
    $GLOBALS['CURRENT_PLATFORM'] = $prev;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_MAXFILESIZE => VB_VISION_MAX_BYTES,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    $bytes = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return (is_string($bytes) && $code === 200 && strlen($bytes) <= VB_VISION_MAX_BYTES) ? $bytes : null;
}
