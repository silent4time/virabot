<?php
require_once __DIR__ . '/inc/config.php';
require_auth();
require_once __DIR__ . '/../deposit.php';
if (is_file(__DIR__.'/../jdf.php')) require_once __DIR__.'/../jdf.php';
$operator = db_fetch($pdo, 'SELECT id_admin,rule FROM admin WHERE username = ?', [$_SESSION['admin_user']]);
$canEdit = ($operator['rule'] ?? '') === 'administrator';
$methods = [
    'Cartstatus' => ['کارت‌به‌کارت', 'oncard', 'offcard'],
    'balepaystatus' => ['پرداخت بله', 'onbalepay', 'offbalepay'],
    'zarinpalstatus' => ['زرین‌پال', 'onzarinpal', 'offzarinpal'],
    'statusaqayepardakht' => ['آقای پرداخت', 'onaqayepardakht', 'offaqayepardakht'],
    'digistatus' => ['ارز دیجیتال آفلاین', 'ondigi', 'offdigi'],
    'statusstar' => ['ستارهٔ تلگرام', '1', '0'],
    'nowpaymentstatus'=>['Plisio','onnowpayment','offnowpayment'],
    'statusnowpayment'=>['NOWPayments','1','0'],
    'statusSwapWallet'=>['SwapWallet','onSwapinoBot','offSwapinoBot'],
    'statustarnado'=>['ترنادو','onternado','offternado'],
    'statusiranpay3'=>['ایران پی','oniranpay3','offiranpay3'],
];
$accounts = ['balepaystatus'=>'merchant_balepay','zarinpalstatus'=>'merchant_zarinpal',
    'statusaqayepardakht'=>'merchant_id_aqayepardakht','nowpaymentstatus'=>'apinowpayment','statusnowpayment'=>'marchent_tronseller'];
$hosts = ['zarinpalstatus'=>'payment.zarinpal.com','statusaqayepardakht'=>'panel.aqayepardakht.ir',
    'nowpaymentstatus'=>'api.plisio.net','statusnowpayment'=>'api.nowpayments.io','statusstar'=>'api.telegram.org','balepaystatus'=>'tapi.bale.ai'];
$methodNames = ['cart to cart','balepay','zarinpal','aqayepardakht','arze digital offline','Star Telegram','plisio','nowpayment','Currency Rial 1','Currency Rial 2','Currency Rial 3'];
$methodMap = array_combine(array_keys($methods),$methodNames);
$limits=array_combine(array_keys($methods),['cart','balepay','zarinpal','aqayepardakht','digitaltron','star','plisio','nowpayment','iranpay1','iranpay2','iranpay']);
$accounts['statustarnado']='apiternado';
$accounts['statusiranpay3']='apiiranpay';
$bonus=array_combine(array_keys($methods),['cart','balepay','zarinpal','aqaypardokht',null,'star','plisio',null,'iranpay1','iranpay2','iranpay3']);
$rangeKeys=['walletaddress','cashbacknowpayment'];
foreach(array_filter($bonus) as $suffix)$rangeKeys[]='chashback'.$suffix;
foreach($limits as $suffix){
    $rangeKeys[]='minbalance'.$suffix;
    $rangeKeys[]='maxbalance'.$suffix;
}
$rangeQuery=$pdo->prepare('SELECT NamePay,ValuePay FROM PaySetting WHERE NamePay IN ('.implode(',',array_fill(0,count($rangeKeys),'?')).')');
$rangeQuery->execute($rangeKeys);
$ranges=$rangeQuery->fetchAll(PDO::FETCH_KEY_PAIR);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_token();
    csrf_check_post();
    $id = $_POST['gateway'] ?? '';
    if (!$canEdit || !is_string($id) || !isset($methods[$id]) || ($id === 'balepaystatus' && empty($ENABLE_BALE))) {
        http_response_code(403);
        exit('اجازهٔ تغییر این درگاه را ندارید.');
    }
    [$name, $on, $off] = $methods[$id];
    $recordGateway = static function(string $event) use ($pdo,$operator,$id) {
        db_query($pdo,'INSERT INTO vb_panel_log(actor,event,reference,created) VALUES (?,?,?,?)',
            [$operator['id_admin'],'gateway.'.$event,$id,time()]);
    };
    if(isset($_POST['bonus']) || isset($_POST['wallet'])){
        if(isset($_POST['bonus']) && (!empty($bonus[$id]) || $id==='statusnowpayment')){
            $key=$id==='statusnowpayment'?'cashbacknowpayment':'chashback'.$bonus[$id];$val=trim((string)$_POST['bonus']);
            $valid=preg_match('/^(100|[1-9]?[0-9])$/D',$val);
        }elseif(isset($_POST['wallet']) && in_array($id,['digistatus','statusSwapWallet','statustarnado','statusiranpay3'],true)){
            $key='walletaddress';$val=trim((string)$_POST['wallet']);
            $valid=preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/D',$val);
        }else{$valid=false;}
        if(!$valid)flash('error','نشانی یا درصد معتبر نیست.');
        else{
            $pdo->beginTransaction();vb_dep_set($pdo,$key,$val);$recordGateway($key);$pdo->commit();
            flash('success','تنظیمات ذخیره شد.');
        }
        header('Location: gateways.php');exit;
    }
    if (isset($_POST['range'])) {
        $low=trim((string)($_POST['min']??''));
        $high=trim((string)($_POST['max']??''));
        if (!preg_match('/^\d{1,12}$/D',$low) || !preg_match('/^\d{1,12}$/D',$high) || (int)$low>(int)$high) {
            flash('error','حداقل و حداکثر پرداخت را بررسی کنید.');
        } else {
            $pdo->beginTransaction();
            vb_dep_set($pdo,'minbalance'.$limits[$id],$low);
            vb_dep_set($pdo,'maxbalance'.$limits[$id],$high);
            $recordGateway('range');
            $pdo->commit();
            flash('success','محدودهٔ پرداخت '.$name.' ذخیره شد.');
        }
        header('Location: gateways.php');exit;
    }
    if (isset($_POST['probe'],$hosts[$id])) {
        $ch=curl_init('https://'.$hosts[$id].'/');
        curl_setopt_array($ch,[CURLOPT_NOBODY=>true,CURLOPT_TIMEOUT=>8,CURLOPT_RETURNTRANSFER=>true]);
        $ok=curl_exec($ch)!==false && curl_getinfo($ch,CURLINFO_HTTP_CODE)>0;
        curl_close($ch);
        $recordGateway($ok?'ok':'failed');
        $resultMessage=$name.($ok?' پاسخ HTTPS داد. اعتبار کلید بررسی نشده است.':' پاسخ نداد. اتصال سرور را بررسی کنید.');
        if(($_SERVER['HTTP_X_VB_CHECK']??'')==='1'){
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok'=>$ok,'message'=>$resultMessage],JSON_UNESCAPED_UNICODE);
            exit;
        }
        flash($ok?'success':'error',$resultMessage);
        header('Location: gateways.php'); exit;
    }
    if (isset($_POST['credential'],$accounts[$id])) {
        $secret=trim((string)$_POST['credential']);
        if (!preg_match('/^[a-zA-Z0-9._:=+\/-]{5,250}$/D',$secret)) {
            flash('error','قالب کلید پذیرنده معتبر نیست.');
        } else {
            vb_dep_set($pdo,$accounts[$id],$secret);
            $recordGateway('credential');
            flash('success','اطلاعات پذیرنده ذخیره شد.');
        }
        header('Location: gateways.php'); exit;
    }
    $target = $_POST['target'] ?? null;
    if (!in_array($target, [$on, $off], true)) {
        http_response_code(400);
        exit('وضعیت درگاه معتبر نیست.');
    }
    // Match the previous value too, so a stale tab cannot reverse a newer change.
    $stmt = $pdo->prepare('UPDATE PaySetting SET ValuePay = ? WHERE NamePay = ? AND ValuePay = ?');
    $stmt->execute([$target, $id, $target === $on ? $off : $on]);
    if ($stmt->rowCount()) {
        $recordGateway($target===$on?'enabled':'disabled');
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
require_once __DIR__.'/inc/payment_calendar.php';
$today=safe_date(time());
$stats=[];
foreach(vp_payment_days($pdo) as $stat){
    $key=$stat['Payment_Method'];
    $stats[$key]??=['paid'=>0,'amount'=>0];
    if($stat['day']===$today){
        $stats[$key]['paid']+=$stat['paid'];
        $stats[$key]['amount']+=$stat['amount'];
    }
    foreach(['last_ok','last_reject'] as $field){
        if(empty($stat[$field]))continue;
        $date=safe_date($stat[$field],'Y/m/d H:i:s');
        if($date!=='—' && $date>($stats[$key][$field]??''))$stats[$key][$field]=$date;
    }
}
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
.gw-list .card{display:flex;flex-direction:column;min-width:0}
.gw-list .card-body{flex:1;align-content:space-between;overflow-wrap:anywhere}
.gw-vp p{line-height:2}
</style>
<?php if (!$canEdit): ?><p>فقط مدیر اصلی می‌تواند روش‌های پرداخت را ویرایش کند.</p><?php endif; ?>
<div class="gw-list">
  <section class="card gw-vp">
    <div class="card-head"><strong>ویراپی · تأیید واریز کارت‌به‌کارت</strong></div>
    <div class="card-body">
      <div>دریافت واریز <?= vb_dep_on($vp,'deposit_api_enabled') ? 'فعال' : 'خاموش' ?>
        <p><?= vb_dep_unique_cfg($vp)['on'] ? "کد یکتا" : "مبلغ کل" ?> · تنظیم از گوشی مدیر<br>آخرین همگام‌سازی <?= empty($vp["deposit_amount_synced_at"]) ? "ثبت نشده" : vb_dep_fmt_time((int)$vp["deposit_amount_synced_at"]) ?></p>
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
    <section data-list-item data-sort-labels="درگاه|وضعیت" data-k0="<?= htmlspecialchars((string)($name),ENT_QUOTES) ?>" data-k1="<?= htmlspecialchars((string)((int)$enabled),ENT_QUOTES) ?>" class="card">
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
        <?php $info=$stats[$methodMap[$id]]??[]; ?>
        <div style="width:100%;line-height:2">فاکتور پرداخت‌شدهٔ امروز <?= (int)($info['paid']??0) ?> · <?= number_format((float)($info['amount']??0)) ?> تومان<br>
        آخرین فاکتور موفق <?= safe_date($info['last_ok']??null,'Y/m/d H:i:s') ?><br>آخرین فاکتور ردشده <?= safe_date($info['last_reject']??null,'Y/m/d H:i:s') ?></div>
        <?php if ($id === 'Cartstatus' && $canEdit): ?><a href="cards.php">مدیریت کارت‌ها</a><?php endif; ?>
        <?php if ($canEdit && !$blocked && isset($hosts[$id])): ?>
        <form method="post"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="gateway" value="<?= $id ?>">
          <button class="btn btn-ghost" data-inline-check name="probe">آزمون دسترسی به سرور</button>
        </form>
        <?php endif; ?>
        <?php if ($canEdit && !$blocked): ?>
        <?php if(!empty($bonus[$id]) || $id==='statusnowpayment'): ?><details style="width:100%"><summary>درصد بازگشت وجه</summary>
        <form method="post"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="gateway" value="<?= $id ?>">
        <label>درصد<input type="number" min="0" max="100" required name="bonus" value="<?= htmlspecialchars($ranges[$id==='statusnowpayment'?'cashbacknowpayment':'chashback'.$bonus[$id]]??'0') ?>"></label>
        <button class="btn btn-ghost">ثبت درصد</button></form></details><?php endif ?>
        <?php if(in_array($id,['digistatus','statusSwapWallet','statustarnado','statusiranpay3'],true)): ?>
        <details style="width:100%"><summary>کیف پول مشترک ترون</summary><p dir="ltr" style="overflow-wrap:anywhere"><?= htmlspecialchars($ranges['walletaddress']??'—') ?></p>
        <form method="post" onsubmit="return confirm('نشانی دریافت برای همهٔ روش‌های وابسته تغییر کند؟')"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="gateway" value="<?= $id ?>">
        <label>نشانی جدید TRX<input name="wallet" dir="ltr" required maxlength="34"></label><button class="btn btn-ghost">تغییر کیف پول مشترک</button></form></details><?php endif ?>
        <details style="width:100%"><summary>محدودهٔ پرداخت</summary>
        <form method="post" style="display:grid;gap:8px">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="gateway" value="<?= $id ?>">
          <?php foreach(['min'=>'حداقل','max'=>'حداکثر'] as $key=>$label): ?>
          <label><?= $label ?> (تومان)<input class="input" type="number" required min="0" dir="ltr" name="<?= $key ?>" value="<?= htmlspecialchars($ranges[$key.'balance'.$limits[$id]]??'') ?>"></label>
          <?php endforeach; ?><button name="range" class="btn btn-ghost">ثبت محدوده</button>
        </form></details>
        <?php if (isset($accounts[$id])): ?>
        <details><summary>تغییر کلید پذیرنده</summary><form method="post" onsubmit="return confirm('کلید جدید جایگزین شود؟')">
          <input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><input type="hidden" name="gateway" value="<?= $id ?>">
          <input type="password" autocomplete="new-password" name="credential" placeholder="کلید جدید" dir="ltr" required maxlength="250">
          <button class="btn btn-primary">ذخیره</button>
        </form></details>
        <?php endif; endif; ?>
      </div>
    </section>
  <?php endforeach; ?>
</div>
<?php include __DIR__ . '/inc/layout_foot.php';
