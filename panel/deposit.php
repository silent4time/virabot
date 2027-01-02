<?php
/**
 * تأیید خودکار کارت‌به‌کارت با واریز — تنظیمات، QR اتصال ویراپی، آخرین واریزها و حالت سایه.
 * فقط مدیر اصلی (administrator) می‌تواند تغییر دهد. کلیدها هرگز در فرم برگردانده نمی‌شوند.
 */
require_once __DIR__ . '/inc/config.php';
require_auth();
global $pdo, $domainhosts;
if (!function_exists('vb_dep_settings')) {
    require_once __DIR__ . '/../deposit.php';
}
$adminRow = db_fetch($pdo, "SELECT id_admin, rule FROM admin WHERE username = ?", [$_SESSION['admin_user']]);
$isOwner = $adminRow && (string) ($adminRow['rule'] ?? '') === 'administrator';
if (!vb_dep_has_table($pdo, 'deposit_events') || !vb_dep_has_column($pdo, 'card_number', 'account_number') || !vb_dep_has_column($pdo, 'card_number', 'iban')) {
    vb_dep_migrate($pdo);
}
$h = function ($v) {
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
};
$qrSvg = null;
$qrJson = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_token();
    csrf_check_post();
    $act = (string) ($_POST['action'] ?? '');
    if (!$isOwner) {
        flash('error', 'فقط مدیر اصلی می‌تواند این بخش را تغییر دهد.');
        header('Location: deposit.php');
        exit;
    }
    $s = vb_dep_settings($pdo, true);
    if ($act === 'stop_legacy') {
        vb_dep_set($pdo, 'autoconfirmcart', 'offauto');
        flash('success','تأیید بدون بررسی خاموش شد. تأیید ویراپی را جداگانه تنظیم کنید.');
    } elseif ($act === 'save') {
        $onoff = function ($k) {
            return !empty($_POST[$k]) ? 'on' : 'off';
        };
        $auto = $onoff('deposit_auto');
        $legacy = db_fetch($pdo, "SELECT ValuePay FROM PaySetting WHERE NamePay = 'autoconfirmcart'");
        if ($auto === 'on' && ($legacy['ValuePay'] ?? '') === 'onauto') {
            flash('error', 'ابتدا تأیید خودکار بدون بررسی را از بالای همین صفحه خاموش کنید.');
            header('Location: deposit.php');
            exit;
        }
        vb_dep_set($pdo, 'deposit_api_enabled', $onoff('deposit_api_enabled'));
        vb_dep_set($pdo, 'deposit_auto', $auto);
        vb_dep_set($pdo, 'deposit_shadow', $onoff('deposit_shadow'));
        vb_dep_set($pdo, 'ocr_enabled', $onoff('ocr_enabled'));
        vb_dep_set($pdo, 'deposit_match_mode', ($_POST['deposit_match_mode'] ?? '') === 'single' ? 'single' : 'receipt');
        // amount_mode belongs to the authenticated ViraPay ping, never to a web form.
        vb_dep_set($pdo, 'deposit_unique_direction', ($_POST['deposit_unique_direction'] ?? '') === 'subtract' ? 'subtract' : 'add');
        $uMin = trim((string) ($_POST['deposit_unique_min'] ?? ''));
        $uMax = trim((string) ($_POST['deposit_unique_max'] ?? ''));
        $uOk = preg_match('/^\d{1,6}$/', $uMin) && preg_match('/^\d{1,6}$/', $uMax) && (int) $uMin >= 1 && (int) $uMax <= 50000 && (int) $uMin <= (int) $uMax;
        if ($uOk) {
            vb_dep_set($pdo, 'deposit_unique_min', (string) (int) $uMin);
            vb_dep_set($pdo, 'deposit_unique_max', (string) (int) $uMax);
        } else {
            vb_dep_set($pdo, 'deposit_unique_min', '100');
            vb_dep_set($pdo, 'deposit_unique_max', '900');
            flash('error', 'کمترین/بیشترین دنبالهٔ مبلغ یکتا نامعتبر بود (باید عدد بین ۱ تا ۵۰۰۰۰ تومان و کمترین ≤ بیشترین باشد)؛ مقدار پیش‌فرض ۱۰۰ و ۹۰۰ ذخیره شد.');
        }
        // safe ranges only (VB_DEP_SAFE_RANGES): a setting can make matching stricter, never looser
        foreach (array_keys(VB_DEP_SAFE_RANGES) as $k) {
            if (isset($_POST[$k]) && preg_match('/^\d{1,6}$/', (string) $_POST[$k])) {
                vb_dep_set($pdo, $k, (string) vb_dep_safe_int($k, $_POST[$k]));
            }
        }
        if (isset($_POST['ocr_min_conf']) && is_numeric($_POST['ocr_min_conf'])) {
            vb_dep_set($pdo, 'ocr_min_conf', (string) vb_dep_ocr_min_conf(['ocr_min_conf' => $_POST['ocr_min_conf']]));
        }
        $ep = trim((string) ($_POST['ocr_endpoint'] ?? ''));
        $epBad = false;
        if ($ep === '' || vision_endpoint_ok($ep)) {
            vb_dep_set($pdo, 'ocr_endpoint', $ep);
        } else {
            $epBad = true;
        }
        vb_dep_set($pdo, 'ocr_model', substr(trim((string) ($_POST['ocr_model'] ?? '')), 0, 100));
        $key = trim((string) ($_POST['ocr_key'] ?? ''));
        if ($key !== '') {                         // empty = keep the stored key; it is never echoed back
            vb_dep_set($pdo, 'ocr_key', $key);
        }
        if ($epBad) {
            flash('error', 'تنظیمات ذخیره شد ولی نشانی OCR پذیرفته نشد: باید https و بدون نام کاربری/رمز باشد.');
        } else {
            flash('success', 'تنظیمات ذخیره شد.');
        }
    } elseif ($act === 'save_card_details') {
        $id = $_POST['card_id'] ?? null;
        $account = $_POST['account_number'] ?? null;
        $iban = $_POST['iban'] ?? null;
        if (is_string($id) && vb_dep_save_card_details($pdo, $id, ['account_number' => $account, 'iban' => $iban])) {
            flash('success', 'شماره حساب و شبای همین کارت ذخیره شد.');
        } else {
            flash('error', 'کارت یا شماره حساب/شبا نامعتبر است. شماره حساب باید کامل و شامل ۵ تا ۳۴ رقم باشد (فاصله و خط تیره مجاز است)؛ شبا ۲۴ رقم با رقم کنترل معتبر است (با IR یا بدون آن).');
        }
    } elseif ($act === 'rotate_token' && !empty($_POST['confirm'])) {
        vb_dep_set($pdo, 'deposit_api_token', vb_dep_new_token());
        flash('success', 'توکن API عوض شد؛ QR جدید را در ویراپی اسکن کنید.');
    } elseif ($act === 'rotate_secret' && !empty($_POST['confirm'])) {
        vb_dep_set($pdo, 'deposit_sms_secret_prev', (string) $s['deposit_sms_secret']);
        vb_dep_set($pdo, 'deposit_sms_secret_prev_until', (string) (time() + 86400));
        vb_dep_set($pdo, 'deposit_sms_secret', vp1_new_secret());
        flash('success', 'کلید پیامک عوض شد؛ کلید قبلی تا ۲۴ ساعت معتبر می‌ماند.');
    } elseif ($act === 'show_qr') {
        // one shared builder (patch/deposit.php) for the panel and the bot's «ویراپی» menu
        $qrJson = vb_dep_qr_payload($s, (string) $domainhosts, (string) ($_POST['qr_name'] ?? 'ویرابات'), !empty($_POST['include_token']));
        $qrSvg = vb_dep_qr_svg($qrJson);
    }
    if ($qrJson === null) {
        header('Location: deposit.php');
        exit;
    }
}

$s = vb_dep_settings($pdo, true);
$deps = db_fetchAll($pdo, "SELECT id, transport, rial, occurred_at, received_at, status, consumed_by, id_order FROM deposit_events ORDER BY id DESC LIMIT 30");
$shadow = db_fetchAll($pdo, "SELECT d.id_order, d.deposit_id, d.outcome, d.reason, d.at, p.payment_Status, p.confirmed_by FROM deposit_shadow d LEFT JOIN Payment_report p ON p.id_order = d.id_order ORDER BY d.at DESC LIMIT 50");
$pageTitle = 'ویراپی — تأیید خودکار با واریز';
$activeNav = 'viraypay';
include __DIR__ . '/inc/layout_head.php';
$on = function ($k) use ($s) {
    return vb_dep_on($s, $k) ? 'checked' : '';
};
$tok = (string) $s['deposit_api_token'];
?>
<style>
.vp-body {line-height:2; overflow-wrap:anywhere}
.vp-body input:not([type=checkbox]),.vp-body select {max-width:100%;padding:7px 10px;border-radius:8px;border:1px solid #857142;background:#211f1b;color:#fff}
.vp-body label {display:inline-block;margin-block:5px}
.vp-body details {padding:14px 0;border-bottom:1px solid #78673566}
.vp-body summary {cursor:pointer;color:#f4cb47;font-weight:700}
.vp-body code {user-select:all;overflow-wrap:anywhere}
.vp-body .vp-line {display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:6px 0}
</style>
<a class="btn btn-ghost" href="gateways.php">بازگشت به تنظیمات درگاه‌ها</a>
<style>
.vp-nav{display:flex;flex-wrap:wrap;gap:8px;margin-top:16px}
.vp-nav a{padding:9px 14px;border-radius:10px;border:1px solid #9e814b66;color:inherit}
.vp-nav a[aria-current]{background:#f4c639;color:#181510}
[data-vp][hidden]{display:none!important}
.vp-body svg{max-width:100%;height:auto}
</style>
<nav class="vp-nav" aria-label="بخش‌های ویراپی">
<?php foreach(['overview'=>'نمای کلی','connect'=>'اتصال و QR','confirm'=>'تأیید خودکار','accounts'=>'حساب‌ها','ocr'=>'تشخیص رسید','reports'=>'گزارش‌ها'] as $part=>$label):
if(!$isOwner&&!in_array($part,['overview','reports'],true)) continue; ?>
<a href="#<?= $part ?>"><?= $label ?></a>
<?php endforeach; ?></nav>
<div data-vp="overview connect accounts confirm ocr" class="card fade-up" style="margin-top:14px">
  <div class="card-body vp-body">
<div data-vp="overview">
    <p><?= nl2br($h(vb_dep_amount_summary($s))) ?></p>
    <p>دریافت واریز: <?= vb_dep_on($s,'deposit_api_enabled') ? 'فعال' : 'خاموش' ?> · تأیید خودکار: <?= vb_dep_on($s,'deposit_auto') ? 'فعال' : 'خاموش' ?> · حالت سایه: <?= vb_dep_on($s,'deposit_shadow') ? 'فعال' : 'خاموش' ?></p>
    <?php if (!$isOwner): ?><p>دسترسی شما فقط برای مشاهده است. تنظیمات اتصال و ویرایش برای مدیر اصلی نمایش داده می‌شوند.</p><?php endif; ?>
</div>
    <?php if ($isOwner): ?>
<div data-vp="connect">
    <?php foreach (['وب‌هوک'=>'/deposit_api.php/hook','استعلام'=>'/deposit_api.php/inquiry'] as $label=>$path): ?>
      <div class="vp-line"><?= $label ?><code dir="ltr">https://<?= $h($domainhosts) ?><?= $path ?></code>
      <button type="button" class="btn btn-ghost" onclick="navigator.clipboard.writeText(this.previousElementSibling.textContent).then(()=>this.textContent='کپی شد',()=>this.textContent='نشانی را دستی کپی کنید')">کپی</button></div>
    <?php endforeach; ?>
    <p>شناسهٔ فروشگاه: <?= $h($s['deposit_store_id'] ?: 'تنظیم نشده') ?> · توکن: <?= $tok !== '' ? 'تنظیم شده' : 'تنظیم نشده' ?></p>
</div>
    <?php endif; ?>
<div data-vp="overview">
    <?php if (!vb_dep_cron_healthy($s, time())): ?><div class="alert alert-danger">کران واریز در ۲ دقیقهٔ گذشته اجرا نشده است. این کران باید هر دقیقه اجرا شود (OCR رسید و تطبیق واریز با آن انجام می‌شود). یک بار پنل مدیریت ربات را باز کنید تا کران‌ها ثبت شوند، یا این خط را در crontab بگذارید: <code dir="ltr"><?= $h(vb_dep_cron_line((string) $domainhosts)) ?></code></div><?php endif; ?>
    <p>تا آزمون‌های خط واقعی و حالت سایه (دست‌کم ۷ روز و ۳۰ پرداخت بدون خطا) تمام نشده، «تأیید خودکار» را روشن نکنید.</p>
</div>
    <?php if ($isOwner): ?>
<div data-vp="confirm">
    <?php if ((db_fetch($pdo,"SELECT ValuePay FROM PaySetting WHERE NamePay='autoconfirmcart'")['ValuePay']??'')==='onauto'): ?>
    <form method="post" onsubmit="return confirm('تأیید خودکار قدیمی خاموش شود؟')">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <button class="btn btn-ghost" name="action" value="stop_legacy">خاموش کردن تأیید قدیمی بدون بررسی</button>
    </form>
    <?php endif; ?>
</div>
    <form data-vp="confirm ocr" method="post">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="save">
    <details open data-vp="confirm"><summary>دریافت و تأیید پرداخت</summary>
      <label><input type="checkbox" name="deposit_api_enabled" value="1" <?= $on('deposit_api_enabled') ?>> دریافت واریز از ViraPay (API)</label><br>
      <label><input type="checkbox" name="deposit_shadow" value="1" <?= $on('deposit_shadow') ?>> حالت سایه (فقط ثبت تصمیم، بدون تأیید)</label><br>
      <label><input type="checkbox" name="deposit_auto" value="1" <?= $on('deposit_auto') ?>> تأیید خودکار</label><br>
      <hr>
      <?php $uq = vb_dep_unique_cfg($s); ?>
    <p>محدوده و جهت دنباله فقط در حالت «کد یکتا» کاربرد دارند.</p>
      <label>جهت مبلغ یکتا: <select name="deposit_unique_direction">
        <option value="add" <?= $uq['direction'] !== 'subtract' ? 'selected' : '' ?>>افزایش مبلغ</option>
        <option value="subtract" <?= $uq['direction'] === 'subtract' ? 'selected' : '' ?>>کاهش مبلغ (تخفیف جزئی یکتا، بدون افزایش قیمت)</option>
      </select></label><br>
      <label>کمترین دنباله (تومان): <input type="number" name="deposit_unique_min" min="1" max="50000" value="<?= (int) $uq['min'] ?>" dir="ltr" style="width:110px"></label>
      <label>بیشترین دنباله (تومان): <input type="number" name="deposit_unique_max" min="1" max="50000" value="<?= (int) $uq['max'] ?>" dir="ltr" style="width:110px"></label><br>
      <p><small>با روشن بودن مبلغ یکتا، به مبلغ هر فاکتور کارت‌به‌کارت یک دنبالهٔ کوچک اضافه یا از آن کم می‌شود تا واریزها از هم جدا شوند. مبلغ اصلی فاکتور و مبلغی که به کیف پول یا سرویس می‌رسد تغییر نمی‌کند. جملهٔ «لطفاً مبلغ را دقیق واریز نمایید» فقط وقتی نمایش داده می‌شود که دنباله واقعاً اعمال شده باشد.</small></p>
      <label>روش: <select name="deposit_match_mode">
        <option value="receipt" <?= $s['deposit_match_mode'] !== 'single' ? 'selected' : '' ?>>رسید لازم است (پیشنهادی)</option>
        <option value="single" <?= $s['deposit_match_mode'] === 'single' ? 'selected' : '' ?>>فقط واریز، وقتی تنها یک نامزد باشد</option>
      </select></label><br>
      <?php foreach (['deposit_tol' => 'تحمل زمان (ثانیه)', 'deposit_skew_before' => 'پیش از فاکتور (ثانیه)', 'deposit_future' => 'آینده (ثانیه)', 'deposit_margin' => 'فاصلهٔ لازم (ثانیه)', 'deposit_window' => 'پنجرهٔ فقط‌واریز (ثانیه)', 'deposit_competitor_win' => 'پنجرهٔ رقیب (ثانیه)', 'deposit_hold_minutes' => 'انتظار رسید (دقیقه)', 'deposit_max_age' => 'بیشترین عمر واریز (ثانیه)'] as $k => $lbl): ?>
        <label><?= $h($lbl) ?>: <input type="number" name="<?= $h($k) ?>" min="<?= (int) VB_DEP_SAFE_RANGES[$k][0] ?>" max="<?= (int) VB_DEP_SAFE_RANGES[$k][1] ?>" value="<?= $h(vb_dep_safe_int($k, $s[$k])) ?>" dir="ltr" style="width:110px"> <small dir="ltr"><?= (int) VB_DEP_SAFE_RANGES[$k][0] ?>–<?= (int) VB_DEP_SAFE_RANGES[$k][1] ?></small></label><br>
      <?php endforeach; ?>
      <p><small>امضای HMAC، بازهٔ زمانی ±۳۰۰ ثانیه، محدودیت نرخ، سقف حجم درخواست، جلوگیری از تکرار و قفل تأیید همیشه روشن‌اند و از این صفحه یا هیچ تنظیمی خاموش نمی‌شوند. عددهای بالا فقط می‌توانند تطبیق را سخت‌گیرتر کنند.</small></p>
      <hr>
    </details><details open data-vp="ocr"><summary>خواندن رسید با هوش مصنوعی</summary>
      <label><input type="checkbox" name="ocr_enabled" value="1" <?= $on('ocr_enabled') ?>> خواندن خودکار رسید (OCR)</label><br>
      <label>نشانی chat/completions: <input type="url" name="ocr_endpoint" value="<?= $h($s['ocr_endpoint']) ?>" dir="ltr" style="width:340px"></label><br>
      <label>مدل: <input type="text" name="ocr_model" value="<?= $h($s['ocr_model']) ?>" dir="ltr"></label><br>
      <label>کلید (خالی = بدون تغییر<?= $s['ocr_key'] !== '' ? '، ذخیره شده' : '' ?>): <input type="password" name="ocr_key" value="" autocomplete="off" dir="ltr"></label><br>
      <label>کمترین اطمینان: <input type="number" step="0.05" min="0.7" max="1" name="ocr_min_conf" value="<?= $h($s['ocr_min_conf']) ?>" dir="ltr" style="width:80px"></label><br>
    </details>
      <button class="btn btn-primary" type="submit">ذخیره تنظیمات تأیید و تشخیص رسید</button>
    </form>
<div data-vp="accounts">
    <hr>
    <h3 id="accounts">حساب‌های بانکی</h3>
    <p>این شماره‌های اختیاری فقط برای همان کارت بانکی به مشتری نشان داده می‌شوند. شماره حساب کامل (۵ تا ۳۴ رقم، با فاصله یا خط تیره) و شبای ۲۴ رقمی معتبر (با IR یا بدون آن) را وارد کنید. برای پاک کردن هر مقدار، فیلد آن را خالی و ذخیره کنید. کارت جدید را از منوی کارت‌به‌کارت ربات ثبت کنید.</p>
    <?php $cards = vb_dep_cards($pdo); if (!$cards): ?><p>کارت بانکی ثبت نشده است.</p><?php endif; ?>
    <?php foreach ($cards as $card): $details = vb_dep_card_details($card); ?>
    <form method="post" style="margin-bottom:12px">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="save_card_details">
      <input type="hidden" name="card_id" value="<?= $h(vb_dep_card_id((string) $card['cardnumber'])) ?>">
      <p>شماره کارت: <code dir="ltr"><?= $h($card['cardnumber']) ?></code> — <?= $h($card['namecard']) ?></p>
      <label>شماره حساب: <input type="text" name="account_number" value="<?= $h($details['account_number']) ?>" dir="ltr" inputmode="numeric" maxlength="64" autocomplete="off"></label><br>
      <label>شماره شبا: <input type="text" name="iban" value="<?= $h($details['iban']) ?>" dir="ltr" maxlength="64" autocomplete="off" placeholder="IR…"></label><br>
      <button class="btn btn-primary" type="submit">ذخیره این کارت</button>
    </form>
    <?php endforeach; ?>
</div>
<div data-vp="connect">
    <hr><h3>اتصال گوشی و مدیریت کلیدها</h3>
    <form method="post" style="display:inline">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="show_qr">
      <label>نام: <input type="text" name="qr_name" value="ویرابات" maxlength="40"></label>
      <label><input type="checkbox" name="include_token" value="1" checked> شامل توکن API</label>
      <button class="btn btn-ghost" type="submit">نمایش QR اتصال به ویراپی</button>
    </form>
    <form method="post" style="display:inline" onsubmit="return confirm('توکن عوض شود؟ ViraPay باید دوباره اسکن کند.')">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="rotate_token"><input type="hidden" name="confirm" value="1">
      <button class="btn btn-ghost" type="submit">بازتولید توکن</button>
    </form>
    <form method="post" style="display:inline" onsubmit="return confirm('کلید پیامک عوض شود؟ کلید قبلی ۲۴ ساعت معتبر می‌ماند.')">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="action" value="rotate_secret"><input type="hidden" name="confirm" value="1">
      <button class="btn btn-ghost" type="submit">بازتولید کلید پیامک</button>
    </form>
</div>
    <?php endif; ?>
<div data-vp="connect">
    <?php if ($qrSvg !== null): ?>
      <div style="margin-top:12px;background:#fff;display:inline-block;padding:8px"><?= $qrSvg ?></div>
      <p>نشانی وب‌هوک و توکن با اسکن این QR در ویراپی پر می‌شوند.</p>
      <p>⚠️ این QR توکن محرمانه دارد: از آن عکس نگیرید و برای کسی نفرستید. با تازه کردن صفحه پنهان می‌شود.</p>
    <?php elseif ($qrJson !== null): ?>
      <p>ساخت QR ممکن نشد.</p>
    <?php endif; ?>
</div>
  </div>
</div>

<div data-vp="reports">
<div class="card fade-up d1" style="margin-top:14px">
  <div class="card-head"><div class="card-title">آخرین واریزها</div></div>
  <div class="card-body" style="overflow-x:auto"><table class="table"><thead><tr><th>#</th><th>زمان پیامک</th><th>مبلغ (ریال)</th><th>منبع</th><th>وضعیت</th><th>فاکتور</th></tr></thead><tbody>
  <?php foreach ($deps as $d): ?>
    <tr><td><?= (int) $d['id'] ?></td><td dir="ltr"><?= $h(vb_dep_fmt_time((int) $d['occurred_at'])) ?></td><td><?= number_format((int) $d['rial']) ?></td><td><?= $h($d['transport']) ?></td><td><?= $h($d['status'] . ($d['consumed_by'] ? ' / ' . $d['consumed_by'] : '')) ?></td><td dir="ltr"><?php if(!empty($d['id_order'])): ?><a href="order.php?order=<?=rawurlencode($d['id_order'])?>"><?= $h($d['id_order'] ?? '') ?></a><?php endif ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>

<div class="card fade-up d2" style="margin-top:14px">
  <div class="card-head"><div class="card-title">حالت سایه: تصمیم ربات در برابر تصمیم ادمین</div></div>
  <div class="card-body" style="overflow-x:auto"><table class="table"><thead><tr><th>فاکتور</th><th>تصمیم ربات</th><th>دلیل</th><th>واریز</th><th>وضعیت واقعی</th></tr></thead><tbody>
  <?php foreach ($shadow as $r): ?>
    <tr><td dir="ltr"><?php if(!empty($r['id_order'])): ?><a href="order.php?order=<?=rawurlencode($r['id_order'])?>"><?= $h($r['id_order']) ?></a><?php endif ?></td><td><?= $h($r['outcome']) ?></td><td><?= $h($r['reason']) ?></td><td><?= $h($r['deposit_id'] ?? '') ?></td><td><?= $h(($r['payment_Status'] ?? '') . ($r['confirmed_by'] ? ' / ' . $r['confirmed_by'] : '')) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
</div>
<script>
(()=>{
 const links=[...document.querySelectorAll('.vp-nav a')];
 function show(part){
  if(!links.some(link=>link.hash==='#'+part))part='overview';
  document.querySelectorAll('[data-vp]').forEach(el=>el.hidden=!el.dataset.vp.split(' ').includes(part));
  links.forEach(link=>link.hash==='#'+part?link.setAttribute('aria-current','page'):link.removeAttribute('aria-current'));
 }
 addEventListener('hashchange',()=>show(location.hash.slice(1)));
 document.addEventListener('invalid',e=>{
  const box=e.target.closest('details[data-vp]');
  if(box){box.open=true;show(box.dataset.vp)}
 },true);
 show(<?= $qrJson!==null?"'connect'":"location.hash.slice(1)" ?>);
})();
</script>
<?php include __DIR__ . '/inc/layout_foot.php';
