<?php
/**
 * VP1 reference implementation (PHP >= 7.4, no WordPress, no extensions beyond hash/pcre).
 * Canonical copy: SPEC.md appendix A. Do not "improve" it per repo; change SPEC first.
 */

const VP1_B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
const VP1_LABEL = 'viracard-sms-v1';

/** RFC 4648 base32, upper-case, no padding. */
function vp1_b32($bin)
{
    $bits = '';
    $len = strlen($bin);
    for ($i = 0; $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($bin[$i])), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0');
        }
        $out .= VP1_B32[bindec($chunk)];
    }
    return $out;
}

/** New sms_secret: 32 random bytes -> 52 base32 chars. */
function vp1_new_secret()
{
    return vp1_b32(random_bytes(32));
}

/** Key = HMAC-SHA256(key = ASCII bytes of sms_secret exactly as stored, msg = "viracard-sms-v1"). */
function vp1_key($sms_secret)
{
    return hash_hmac('sha256', VP1_LABEL, (string) $sms_secret, true);
}

/** Canonical MAC input. $last4 is '' when the SMS carries '-'. */
function vp1_canonical($store, $rial, $ts, $bank, $last4, $nonce)
{
    return 'VP1|' . $store . '|' . $rial . '|' . $ts . '|' . $bank . '|' . $last4 . '|' . $nonce;
}

function vp1_mac($sms_secret, $store, $rial, $ts, $bank, $last4, $nonce, $len = 8)
{
    $raw = hash_hmac('sha256', vp1_canonical($store, $rial, $ts, $bank, $last4, $nonce), vp1_key($sms_secret), true);
    return substr(vp1_b32($raw), 0, (int) $len);
}

function vp1_normalize($text)
{
    $text = strtr((string) $text, array(
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ));
    $text = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text);
    return strtoupper(trim(preg_replace('/\s+/', ' ', $text)));
}

/** @return array|null parsed fields; strict full-match, no leading zeros, nonce exactly 4 chars. */
function vp1_parse($sms)
{
    $sms = vp1_normalize($sms);
    $re = '/^VP1 ([A-Z0-9]{2,8}) ([1-9][0-9]{3,12}) ([1-9][0-9]{9}) ([A-Z0-9]{2,6}) ([0-9]{4}|-) ([A-Z2-7]{4}) ([A-Z2-7]{8,12})$/';
    if (!preg_match($re, $sms, $m)) {
        return null;
    }
    return array(
        'store' => $m[1],
        'rial' => (int) $m[2],
        'ts' => (int) $m[3],
        'bank' => $m[4],
        'last4' => $m[5] === '-' ? '' : $m[5],
        'nonce' => $m[6],
        'mac' => $m[7],
    );
}

/** Build the on-air text (phone side). */
function vp1_build($sms_secret, $store, $rial, $ts, $bank, $last4, $nonce, $len = 8)
{
    $mac = vp1_mac($sms_secret, $store, $rial, $ts, $bank, $last4, $nonce, $len);
    return 'VP1 ' . $store . ' ' . $rial . ' ' . $ts . ' ' . $bank . ' ' . ($last4 === '' ? '-' : $last4) . ' ' . $nonce . ' ' . $mac;
}

/**
 * Receiver side. $secrets = list of acceptable sms_secret strings (current first, then previous if still in grace).
 * Does NOT do dedup (caller: store dedup key for 14 days).
 * @return array{ok:bool,error:string,msg:?array,dedup_key:string}
 */
function vp1_verify($sms, array $secrets, $expect_store, $mac_len, $now, $max_age = 86400, $skew = 300)
{
    $bad = function ($err, $msg = null) {
        return array('ok' => false, 'error' => $err, 'msg' => $msg, 'dedup_key' => '');
    };
    $p = vp1_parse($sms);
    if ($p === null) {
        return $bad('format');
    }
    if ($p['store'] !== strtoupper((string) $expect_store)) {
        return $bad('store', $p);
    }
    if (strlen($p['mac']) !== (int) $mac_len) {          // never accept a shorter MAC than provisioned
        return $bad('mac_len', $p);
    }
    $good = false;
    foreach ($secrets as $secret) {
        $mac = vp1_mac($secret, $p['store'], $p['rial'], $p['ts'], $p['bank'], $p['last4'], $p['nonce'], (int) $mac_len);
        if (hash_equals($mac, $p['mac'])) {
            $good = true;
        }
    }
    if (!$good) {
        return $bad('mac', $p);
    }
    if ($p['ts'] > (int) $now + (int) $skew) {
        return $bad('future', $p);
    }
    if ((int) $now - $p['ts'] > (int) $max_age) {
        return $bad('stale', $p);
    }
    return array('ok' => true, 'error' => '', 'msg' => $p, 'dedup_key' => vp1_dedup_key($p['store'], $p['rial'], $p['ts']));
}

/** Transport-independent deposit identity (same value for the HTTPS push and the VP1 SMS of one bank SMS). */
function vp1_dedup_key($store, $rial, $ts)
{
    return 'd:' . $store . ':' . (int) $rial . ':' . (int) $ts;
}
