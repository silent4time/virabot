<?php
require __DIR__.'/inc/operations.php';
$pending="payment_Status='waiting' AND Payment_Method IN ('cart to cart','arze digital offline')";
if($_SERVER['REQUEST_METHOD']==='POST' && vp_input('decision')==='retry_notices'){
    $order=vp_input('order');
    $state=db_fetchAll($pdo,'SELECT payment_Status FROM Payment_report WHERE id_order=?',[$order]);
    if(count($state)!==1 || !in_array($state[0]['payment_Status'],['paid','reject'],true))
        vp_done('وضعیت نهایی مشخص نیست.','warning');
    require_once __DIR__.'/../botapi.php';
    $done=vb_dep_close_notices($pdo,$order,$state[0]['payment_Status']==='paid'?'پرداخت تأیید شد':'پرداخت رد شد');
    $left=db_count($pdo,'SELECT COUNT(*) FROM payment_admin_notices WHERE id_order=?',[$order]);
    vp_audit($left?'receipt.sync.failed':'receipt.sync',$order);
    vp_done("پیام بسته‌شده $done · باقی‌مانده $left",$left?'warning':'success');
}
if (isset($_GET['photo']) || $_SERVER['REQUEST_METHOD']==='POST') {
    $id=(int)($_GET['photo']??$_POST['id']??0);
    $row=isset($_GET['photo'])
        ? db_fetch($pdo,"SELECT * FROM Payment_report WHERE id=? AND receipt_file_id IS NOT NULL",[$id])
        : db_fetch($pdo,"SELECT * FROM Payment_report WHERE id=? AND $pending",[$id]);
    if (!$row) {
        if (isset($_GET['photo'])) {http_response_code(404);exit;}
        vp_done('این درخواست دیگر منتظر بررسی نیست.','warning');
    }
    require_once __DIR__.'/../botapi.php';
    if (isset($_GET['photo'])) {
        $data=vb_dep_fetch_bot_file((string)$row['receipt_file_id'],$row['id_user']);
        $type=$data ? (@getimagesizefromstring($data)['mime']??'') : '';
        if (!in_array($type,['image/jpeg','image/png','image/webp'],true)) {http_response_code(404);exit;}
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: '.$type);
        echo $data;
        exit;
    }
    $order=(string)$row['id_order'];
    if (!virabot_payment_lock($order)) vp_done('درخواست در حال بررسی است.','warning');
    $fresh=db_fetch($pdo,"SELECT * FROM Payment_report WHERE id=? AND $pending",[$id]);
    if (!$fresh || db_count($pdo,'SELECT COUNT(*) FROM Payment_report WHERE id_order=?',[$order])!==1 ||
        !hash_equals(hash('sha256',serialize($fresh)),vp_input('snapshot'))) vp_done('اطلاعات تغییر کرده است. رسید را دوباره بررسی کنید.','warning');
    if (vp_input('decision')==='reject') {
        $reason=vp_input('reason');
        if (!$reason || mb_strlen($reason)>400) vp_done('دلیل رد را وارد کنید.','error');
        $changed=db_query($pdo,"UPDATE Payment_report SET payment_Status='reject',dec_not_confirmed=? WHERE id=? AND $pending",[$reason,$id]);
        if (!$changed->rowCount()) vp_done('قبلاً بررسی شده است.','warning');
        vp_audit('receipt.reject',$order);
        vb_dep_close_notices($pdo,$order,'رد مدیر از پنل');
        sendmessage($fresh['id_user'],'پرداخت '.ve($order).' رد شد. '.ve($reason),null,'HTML');
        vp_done('رسید رد شد.');
    }
    if (vp_input('decision')!=='approve' || vp_input('checked')!=='yes') vp_done('بررسی واریز را تأیید کنید.','error');
    require_once __DIR__.'/../panels.php';
    require_once __DIR__.'/../vendor/autoload.php';
    require_once __DIR__.'/../jdf.php';
    $from_id=$actor['id_admin'];
    $setting=select('setting','*');
    $ManagePanel=new ManagePanel();
    require_once __DIR__.'/../keyboard.php';
    $result=vb_payment_confirm($order,['web'=>true,'by'=>'admin','admin_id'=>$actor['id_admin']]);
    vp_audit('receipt.'.$result['code'],$order);
    if (!$result['ok']) vp_done('نتیجهٔ پرداخت را پیش از اقدام دوباره بررسی کنید. کد وضعیت: '.$result['code'],'error');
    vp_done('پرداخت تأیید شد.');
}
$page=max(1,(int)($_GET['p']??1));
require_once __DIR__.'/inc/table_sort.php';
$order=vb_table_order(['id_order','CAST(price AS DECIMAL(30,4))','time','id_user'],'id ASC','id');
$rows=db_fetchAll($pdo,"SELECT * FROM Payment_report WHERE $pending ORDER BY $order LIMIT 21 OFFSET ".(20*($page-1)));
vp_head('رسیدهای منتظر بررسی','receipts','پیش از تأیید، مبلغ واریزی را در حساب بانک بررسی کنید. تأیید، شارژ یا تحویل سفارش را اجرا می‌کند.');
$unsynced=db_fetchAll($pdo,"SELECT n.id_order,COUNT(*) AS remaining FROM payment_admin_notices n JOIN Payment_report p ON p.id_order=n.id_order WHERE p.payment_Status IN ('paid','reject') GROUP BY n.id_order LIMIT 30");
if($unsynced): ?>
<section class="card"><h3>پیام‌های باز پس از بررسی رسید</h3>
<p>فقط دکمه‌های مدیریت پیام‌های باقی‌مانده بسته می‌شود. موجودی و وضعیت پرداخت تغییر نمی‌کند.</p>
<?php foreach($unsynced as $notice): ?><form method="post"><?php vp_csrf() ?>
<input type="hidden" name="order" value="<?= ve($notice['id_order']) ?>">
<a href="order.php?order=<?=rawurlencode($notice['id_order'])?>"><bdi><?= ve($notice['id_order']) ?></bdi></a> · <?= (int)$notice['remaining'] ?> پیام
<button class="btn btn-ghost" name="decision" value="retry_notices">تلاش دوباره</button></form><?php endforeach ?>
</section><?php endif;
if (!$rows) echo '<div class="card">رسید منتظر بررسی وجود ندارد.</div>';
if($rows): ?>
<form method="get"><label>مرتب‌سازی<select name="sort">
<?php foreach(['شماره سفارش','مبلغ پایه','زمان','کاربر'] as $k=>$label): ?><option value="<?= $k ?>" <?= (int)($_GET['sort']??2)===$k?'selected':'' ?>><?= $label ?></option><?php endforeach ?>
</select></label><label>جهت<select name="dir"><option value="asc">صعودی</option><option value="desc" <?= ($_GET['dir']??'')==='desc'?'selected':'' ?>>نزولی</option></select></label><button class="btn btn-ghost">نمایش</button></form>
<?php endif; foreach(array_slice($rows,0,20) as $r):
$amount=vb_dep_expected_toman($pdo,$r['id_order'],$r['price']);
?>
<details class="card"><summary><a href="order.php?payment=<?=(int)$r['id']?>"><?= ve($r['id_order']) ?></a> · <?= number_format($amount) ?> تومان · <?= safe_date($r['time'],'Y/m/d H:i:s') ?></summary>
<p>کاربر <?= ve($r['id_user']) ?> · <?= ve($r['Payment_Method']) ?> · مبلغ پایه <?= number_format((float)$r['price']) ?> تومان</p>
<?php if ($r['receipt_file_id']): ?><img loading="lazy" src="?photo=<?= (int)$r['id'] ?>" alt="دریافت تصویر ممکن نشد. پیام ربات را بررسی کنید."><?php else: ?>تصویر ذخیره نشده است. پیام ربات را بررسی کنید.<?php endif; ?>
<p><?= ve($r['dec_not_confirmed']) ?></p>
<form method="post" onsubmit="return confirm('تصمیم شما برای این رسید ثبت شود؟')"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
<input type="hidden" name="snapshot" value="<?= hash('sha256',serialize($r)) ?>">
<label>واریز را بررسی کردم<input type="checkbox" name="checked" value="yes" required></label>
<button name="decision" value="approve" class="btn btn-primary">تأیید و تحویل</button>
<label>دلیل رد<input name="reason" maxlength="400"></label>
<button formnovalidate name="decision" value="reject" class="btn btn-ghost">رد رسید</button>
</form></details>
<?php endforeach; if ($page>1): ?><a href="?p=<?= $page-1 ?><?= ve(vb_sort_suffix()) ?>">قبلی</a><?php endif; if(count($rows)>20): ?><a href="?p=<?= $page+1 ?><?= ve(vb_sort_suffix()) ?>">بعدی</a><?php endif; vp_end();
