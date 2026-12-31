<?php
require_once __DIR__ . '/inc/config.php';
require_auth();
require_once __DIR__ . '/../deposit.php';
$operator = db_fetch($pdo, 'SELECT rule FROM admin WHERE username = ?', [$_SESSION['admin_user']]);
$canEdit = ($operator['rule'] ?? '') === 'administrator';
$methods = [
    'Cartstatus' => ['کارت‌به‌کارت', 'oncard', 'offcard'],
    'balepaystatus' => ['پرداخت بله', 'onbalepay', 'offbalepay'],
    'zarinpalstatus' => ['زرین‌پال', 'onzarinpal', 'offzarinpal'],
    'statusaqayepardakht' => ['آقای پرداخت', 'onaqayepardakht', 'offaqayepardakht'],
    'digistatus' => ['ارز دیجیتال آفلاین', 'ondigi', 'offdigi'],
    'statusstar' => ['ستارهٔ تلگرام', '1', '0'],
];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_token();
    csrf_check_post();
    $id = $_POST['gateway'] ?? '';
    if (!$canEdit || !is_string($id) || !isset($methods[$id]) || ($id === 'balepaystatus' && empty($ENABLE_BALE))) {
        http_response_code(403);
        exit('اجازهٔ تغییر این درگاه را ندارید.');
    }
    [$name, $on, $off] = $methods[$id];
    $target = $_POST['target'] ?? null;
    if (!in_array($target, [$on, $off], true)) {
        http_response_code(400);
        exit('وضعیت درگاه معتبر نیست.');
    }
    // Match the previous value too, so a stale tab cannot reverse a newer change.
    $stmt = $pdo->prepare('UPDATE PaySetting SET ValuePay = ? WHERE NamePay = ? AND ValuePay = ?');
    $stmt->execute([$target, $id, $target === $on ? $off : $on]);
    if ($stmt->rowCount()) {
        flash('success', $name . ($target === $on ? ' فعال شد.' : ' غیرفعال شد.'));
    } else {
        flash('warning', 'وضعیت تغییر کرده است. مقدار فعلی را بررسی کنید.');
    }
    header('Location: gateways.php');
    exit;
}
$query = $pdo->prepare('SELECT NamePay, ValuePay FROM PaySetting WHERE NamePay IN (' . implode(',', array_fill(0, count($methods), '?')) . ')');
$query->execute(array_keys($methods));
$states = $query->fetchAll(PDO::FETCH_KEY_PAIR);
$vp = vb_dep_settings($pdo, true);
$pageTitle = 'تنظیمات درگاه‌ها';
$pageLede = 'وضعیت نمایش روش‌های پرداخت در ربات‌ها. فعال بودن یک روش، اتصال موفق به درگاه را تضمین نمی‌کند.';
$activeNav = 'gateways';
include __DIR__ . '/inc/layout_head.php';
?>
<style>
.gw-list{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,310px),1fr));gap:16px}
.gw-list .card{margin:0}
.gw-list .card-body{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between}
.gw-list .gw-on{color:#72d9aa}
.gw-list .gw-vp{grid-column:1/-1}
.gw-vp p{line-height:2}
</style>
<?php if (!$canEdit): ?><p>فقط مدیر اصلی می‌تواند روش‌های پرداخت را ویرایش کند.</p><?php endif; ?>
<div class="gw-list">
  <section class="card gw-vp">
    <div class="card-head"><strong>ویراپی · تأیید واریز کارت‌به‌کارت</strong></div>
    <div class="card-body">
      <div>دریافت واریز <?= vb_dep_on($vp,'deposit_api_enabled') ? 'فعال' : 'خاموش' ?>
        <p><?= nl2br(htmlspecialchars(vb_dep_amount_summary($vp), ENT_QUOTES, 'UTF-8')) ?></p>
      </div>
      <a class="btn btn-primary" href="deposit.php">مشاهده و تنظیم ویراپی</a>
    </div>
  </section>
  <?php foreach ($methods as $id => [$name,$on,$off]):
      $state = (string) ($states[$id] ?? '');
      $ready = in_array($state, [$on,$off], true);
      $enabled = $state === $on;
      $blocked = $id === 'balepaystatus' && empty($ENABLE_BALE);
  ?>
    <section class="card">
      <div class="card-head"><strong><?= $name ?></strong></div>
      <div class="card-body">
        <span class="<?= $enabled && !$blocked ? 'gw-on' : '' ?>"><?= $blocked ? 'ربات بله غیرفعال است' : (!$ready ? 'نیاز به راه‌اندازی در ربات' : ($enabled ? 'فعال' : 'غیرفعال')) ?></span>
        <?php if ($canEdit && $ready && !$blocked): ?>
          <form method="post" onsubmit="return confirm('<?= $name ?> در ربات <?= $enabled ? 'غیرفعال' : 'فعال' ?> شود؟')">
            <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
            <input type="hidden" name="gateway" value="<?= $id ?>">
            <button type="submit" class="btn btn-ghost" name="target" value="<?= $enabled ? $off : $on ?>"><?= $enabled ? 'غیرفعال کردن' : 'فعال کردن' ?></button>
          </form>
        <?php endif; ?>
        <?php if ($id === 'Cartstatus' && $canEdit): ?><a href="deposit.php#accounts">شماره حساب و شبا</a><?php endif; ?>
      </div>
    </section>
  <?php endforeach; ?>
</div>
<?php include __DIR__ . '/inc/layout_foot.php';
