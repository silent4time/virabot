<?php
/**
 * Receipt/deposit matcher reference (PHP >= 7.4, pure functions, no DB, no WordPress).
 * Canonical copy: SPEC.md appendix B. virabot and ViraCard vendor this file unchanged
 * (prefix vp_ is shared; do not rename) and run tests/vp_match_vectors.json against it.
 *
 * Units: rial (integer), unix seconds (integer). Time zone conversion happens OUTSIDE (see vp_receipt_paid_at()).
 */

function vp_default_cfg()
{
    return array(
        'tol'            => 180,  // |receipt time - SMS time| tolerance, seconds (configurable 120..300)
        'skew_before'    => 60,   // receipt may be this much earlier than invoice creation
        'future'         => 120,  // receipt may be at most this far in the future
        'margin'         => 90,   // required gap to the runner-up when proximity is the only evidence
        'competitor_win' => 900,  // an equal-amount open invoice created this long before the deposit counts as a competitor
        'window'         => 1800, // deposit-only mode: deposit must be within this many seconds after invoice creation
        'shop_last4'     => array(),
    );
}

function vp_last4($v)
{
    $d = preg_replace('/\D+/', '', strtr((string) $v, array('۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9')));
    return strlen($d) >= 4 ? substr($d, -4) : '';
}

function vp_ref($v)
{
    return substr(preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $v)), 0, 40);
}

function vp_receipt_end(array $r)
{
    $start = (int) $r['paid_at'];
    return (isset($r['precision']) && $r['precision'] === 'minute') ? $start + 59 : $start;
}

/** Distance (seconds) between the receipt's printed time interval and an SMS timestamp. 0 when inside. */
function vp_time_distance(array $r, $ts)
{
    $start = (int) $r['paid_at'];
    $end = vp_receipt_end($r);
    if ($ts < $start) {
        return $start - (int) $ts;
    }
    if ($ts > $end) {
        return (int) $ts - $end;
    }
    return 0;
}

/** Receipt vs invoice only (no deposit). '' = ok, else a reason code. */
function vp_receipt_precheck(array $r, array $inv, array $cfg, $now)
{
    if ((int) $r['amount_rial'] !== (int) $inv['amount_rial']) {
        return 'amount_mismatch';
    }
    if (vp_receipt_end($r) < (int) $inv['created_ts'] - (int) $cfg['skew_before']) {
        return 'before_invoice';
    }
    if ((int) $r['paid_at'] > (int) $now + (int) $cfg['future']) {
        return 'future';
    }
    $d = vp_last4(isset($r['dest_last4']) ? $r['dest_last4'] : '');
    if ($d !== '') {
        if (!in_array($d, $cfg['shop_last4'], true)) {
            return 'card_not_ours';
        }
        $shown = vp_last4(isset($inv['shown_last4']) ? $inv['shown_last4'] : '');
        if ($shown !== '' && $shown !== $d) {
            return 'card_not_shown';
        }
    }
    return '';
}

/** Common checks between an invoice and a deposit (receipt may be null). */
function vp_dep_compatible(array $inv, array $dep, array $cfg)
{
    if (!empty($dep['consumed'])) {
        return false;
    }
    if ((int) $dep['rial'] !== (int) $inv['amount_rial']) {
        return false;
    }
    if ((int) $dep['ts'] < (int) $inv['created_ts'] - (int) $cfg['skew_before']) {
        return false;
    }
    $dd = vp_last4(isset($dep['dest_last4']) ? $dep['dest_last4'] : '');
    if ($dd !== '') {
        if (!in_array($dd, $cfg['shop_last4'], true)) {
            return false;
        }
        $shown = vp_last4(isset($inv['shown_last4']) ? $inv['shown_last4'] : '');
        if ($shown !== '' && $shown !== $dd) {
            return false;
        }
    }
    return true;
}

/**
 * Candidate deposits of one invoice. Returns list of array(key, dist, strong), best first.
 * dist: seconds; strong evidence (equal non-empty tracking) gets dist -1.
 */
function vp_candidates(array $inv, array $deposits, array $cfg, $now)
{
    $out = array();
    $r = isset($inv['receipt']) && is_array($inv['receipt']) ? $inv['receipt'] : null;
    foreach ($deposits as $dep) {
        if (!vp_dep_compatible($inv, $dep, $cfg)) {
            continue;
        }
        if ((int) $dep['ts'] > (int) $now + (int) $cfg['future']) {
            continue;
        }
        if ($r !== null) {
            $dist = vp_time_distance($r, (int) $dep['ts']);
            if ($dist > (int) $cfg['tol']) {
                continue;
            }
            $rd = vp_last4(isset($r['dest_last4']) ? $r['dest_last4'] : '');
            $dd = vp_last4(isset($dep['dest_last4']) ? $dep['dest_last4'] : '');
            if ($rd !== '' && $dd !== '' && $rd !== $dd) {
                continue;
            }
            $rp = vp_last4(isset($r['payer_last4']) ? $r['payer_last4'] : '');
            $dp = vp_last4(isset($dep['payer_last4']) ? $dep['payer_last4'] : '');
            if ($rp !== '' && $dp !== '' && $rp !== $dp) {
                continue;
            }
            $rt = vp_ref(isset($r['tracking']) ? $r['tracking'] : '');
            $dt = vp_ref(isset($dep['tracking']) ? $dep['tracking'] : '');
            $strong = ($rt !== '' && $dt !== '' && $rt === $dt);
            $out[] = array('key' => $dep['key'], 'dist' => $strong ? -1 : $dist, 'strong' => $strong);
        } else {
            // deposit-only mode: deposit must fall inside [created - skew, created + window]
            if ((int) $dep['ts'] > (int) $inv['created_ts'] + (int) $cfg['window']) {
                continue;
            }
            $out[] = array('key' => $dep['key'], 'dist' => abs((int) $dep['ts'] - (int) $inv['created_ts']), 'strong' => false);
        }
    }
    usort($out, function ($a, $b) {
        return $a['dist'] <=> $b['dist'];
    });
    return $out;
}

/**
 * Decide every pending invoice at once.
 * @param array $invoices list of array(id, amount_rial, created_ts, state 'Unpaid'|'waiting', shown_last4, receipt|null)
 * @param array $deposits list of array(key, rial, ts, dest_last4, payer_last4, tracking, consumed)
 * @return array id => array(status 'matched'|'ambiguous'|'rejected'|'none', deposit key|null, reason)
 */
function vp_match_all(array $invoices, array $deposits, array $cfg, $now)
{
    $cfg = array_merge(vp_default_cfg(), $cfg);
    $res = array();
    $cand = array();
    foreach ($invoices as $inv) {
        $id = $inv['id'];
        $r = isset($inv['receipt']) && is_array($inv['receipt']) ? $inv['receipt'] : null;
        if ($r !== null) {
            $why = vp_receipt_precheck($r, $inv, $cfg, $now);
            if ($why !== '') {
                $res[$id] = array('status' => 'rejected', 'deposit' => null, 'reason' => $why);
                continue;
            }
        }
        $cand[$id] = vp_candidates($inv, $deposits, $cfg, $now);
        $res[$id] = array('status' => 'none', 'deposit' => null, 'reason' => $r === null ? 'no_receipt' : 'no_deposit');
    }
    // inverse view: deposit key => list of array(id, dist, strong)
    $inv_by_dep = array();
    foreach ($cand as $id => $list) {
        foreach ($list as $c) {
            $inv_by_dep[$c['key']][] = array('id' => $id, 'dist' => $c['dist'], 'strong' => $c['strong']);
        }
    }
    foreach ($inv_by_dep as $k => $list) {
        usort($list, function ($a, $b) {
            return $a['dist'] <=> $b['dist'];
        });
        $inv_by_dep[$k] = $list;
    }
    $byid = array();
    foreach ($invoices as $inv) {
        $byid[$inv['id']] = $inv;
    }
    foreach ($cand as $id => $list) {
        if (!$list) {
            continue;
        }
        $best = $list[0];
        if (isset($list[1]) && $list[1]['dist'] === $best['dist']) {
            $res[$id] = array('status' => 'ambiguous', 'deposit' => null, 'reason' => 'tie_deposits');
            continue;
        }
        $gap_i = isset($list[1]) ? $list[1]['dist'] - $best['dist'] : PHP_INT_MAX;
        $back = $inv_by_dep[$best['key']];
        if ($back[0]['id'] !== $id) {
            $res[$id] = array('status' => 'ambiguous', 'deposit' => null, 'reason' => 'deposit_closer_to_other_invoice');
            continue;
        }
        if (isset($back[1]) && $back[1]['dist'] === $best['dist']) {
            $res[$id] = array('status' => 'ambiguous', 'deposit' => null, 'reason' => 'tie_invoices');
            continue;
        }
        $gap_d = isset($back[1]) ? $back[1]['dist'] - $best['dist'] : PHP_INT_MAX;
        if (!$best['strong'] && $gap_i < (int) $cfg['margin'] && $gap_d < (int) $cfg['margin']) {
            $res[$id] = array('status' => 'ambiguous', 'deposit' => null, 'reason' => 'margin');
            continue;
        }
        if (!$best['strong']) {
            // equal-amount open invoice that has no receipt yet and was created shortly before this deposit
            $dep_ts = null;
            foreach ($deposits as $dep) {
                if ($dep['key'] === $best['key']) {
                    $dep_ts = (int) $dep['ts'];
                }
            }
            $comp = false;
            foreach ($invoices as $other) {
                if ($other['id'] === $id || (int) $other['amount_rial'] !== (int) $byid[$id]['amount_rial']) {
                    continue;
                }
                if (!in_array($other['state'], array('Unpaid', 'waiting'), true)) {
                    continue;
                }
                if (isset($other['receipt']) && is_array($other['receipt'])) {
                    continue;
                }
                $c = (int) $other['created_ts'];
                if ($dep_ts !== null && $c >= $dep_ts - (int) $cfg['competitor_win'] && $c <= $dep_ts + (int) $cfg['skew_before']) {
                    $comp = true;
                }
            }
            if ($comp) {
                $res[$id] = array('status' => 'ambiguous', 'deposit' => null, 'reason' => 'competitor_without_receipt');
                continue;
            }
        }
        $res[$id] = array('status' => 'matched', 'deposit' => $best['key'], 'reason' => '');
    }
    return $res;
}

/**
 * Receipt printed date/time -> unix seconds. Asia/Tehran has been fixed at +03:30 since 2022 (no DST).
 * $date: 'YYYY/MM/DD' Jalali (year < 1700) or Gregorian; $time: 'HH:MM' or 'HH:MM:SS'.
 * @return array|null array(paid_at, precision)
 */
function vp_receipt_paid_at($date, $time)
{
    $d = preg_replace('/[^0-9\/\-]/', '', strtr((string) $date, array('۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9')));
    $t = preg_replace('/[^0-9:]/', '', strtr((string) $time, array('۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9')));
    if (!preg_match('~^(\d{4})[/-](\d{1,2})[/-](\d{1,2})$~', $d, $m) || !preg_match('~^(\d{1,2}):(\d{2})(?::(\d{2}))?$~', $t, $n)) {
        return null;
    }
    $y = (int) $m[1];
    $mo = (int) $m[2];
    $day = (int) $m[3];
    if ($mo < 1 || $mo > 12 || $day < 1 || $day > 31 || ($y < 1700 && $mo > 6 && $day > 30)) {
        return null;
    }
    if ($y < 1700) {
        list($y, $mo, $day) = vp_j2g($y, $mo, $day);
    }
    $h = (int) $n[1];
    $mi = (int) $n[2];
    $s = isset($n[3]) ? (int) $n[3] : 0;
    if ($mo < 1 || $mo > 12 || $day < 1 || $day > 31 || $h > 23 || $mi > 59 || $s > 59) {
        return null;
    }
    $utc = gmmktime($h, $mi, $s, $mo, $day, $y) - (3 * 3600 + 1800);
    return array('paid_at' => $utc, 'precision' => isset($n[3]) ? 'second' : 'minute');
}

/** Jalali -> Gregorian (same algorithm as virabot vb_cardpay_j2g). */
function vp_j2g($jy, $jm, $jd)
{
    $jy += 1595;
    $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4) + $jd + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
    $gy = 400 * intdiv($days, 146097);
    $days %= 146097;
    if ($days > 36524) {
        $gy += 100 * intdiv(--$days, 36524);
        $days %= 36524;
        if ($days >= 365) {
            $days++;
        }
    }
    $gy += 4 * intdiv($days, 1461);
    $days %= 1461;
    if ($days > 365) {
        $gy += intdiv($days - 1, 365);
        $days = ($days - 1) % 365;
    }
    $gd = $days + 1;
    $leap = (($gy % 4 == 0) && ($gy % 100 != 0)) || ($gy % 400 == 0);
    $months = array(0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31);
    for ($gm = 1; $gm <= 12 && $gd > $months[$gm]; $gm++) {
        $gd -= $months[$gm];
    }
    return array($gy, $gm, $gd);
}

/**
 * Apply matches and re-run until stable (a deposit consumed by a decided pair frees the others).
 * Caller persists each returned 'matched' pair atomically (invoice paid + deposit consumed) under a lock.
 * @return array id => array(status, deposit, reason, round)
 */
function vp_match_rounds(array $invoices, array $deposits, array $cfg, $now, $max_rounds = 5)
{
    $final = array();
    $left = $invoices;
    for ($round = 1; $round <= $max_rounds; $round++) {
        $res = vp_match_all($left, $deposits, $cfg, $now);
        $applied = 0;
        $next = array();
        foreach ($left as $inv) {
            $id = $inv['id'];
            $row = $res[$id];
            $row['round'] = $round;
            if ($row['status'] === 'matched') {
                $final[$id] = $row;
                foreach ($deposits as $i => $dep) {
                    if ($dep['key'] === $row['deposit']) {
                        $deposits[$i]['consumed'] = true;
                    }
                }
                $applied++;
            } else {
                $final[$id] = $row;
                $next[] = $inv;
            }
        }
        $left = $next;
        if ($applied === 0 || !$left) {
            break;
        }
    }
    return $final;
}
