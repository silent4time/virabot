<?php
require __DIR__.'/inc/operations.php';
require_once __DIR__.'/../botapi.php';
$bots=['telegram'=>'تلگرام','bale'=>'بله'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    $cmd=vp_input('cmd');
    if(isset($bots[$cmd])){
        if($cmd==='bale' ? empty($ENABLE_BALE) : empty($ENABLE_TELEGRAM)) vp_done($bots[$cmd].' غیرفعال است.','warning');
        $GLOBALS['CURRENT_PLATFORM']=$cmd;
        $result=telegram('getMe',[],null,$cmd==='bale'?'bale':null);
        $ok=!empty($result['ok']);
        vp_audit('bot.'.$cmd.($ok?'.ok':'.failed'),'getMe');
        vp_done($bots[$cmd].($ok?' پاسخ داد.':' پاسخ معتبر نداد.'),$ok?'success':'error');
    }
    if(in_array($cmd,['botstatuson','botstatusoff'],true)){
        db_query($pdo,'UPDATE setting SET Bot_Status=?',[$cmd]);
        vp_audit('bot.status',$cmd);vp_done('وضعیت ربات تغییر کرد.');
    }
    vp_done('عملیات ناشناخته است.','error');
}
$settings=vb_dep_settings($pdo,true);
$live=(db_fetch($pdo,'SELECT Bot_Status FROM setting LIMIT 1')['Bot_Status']??'')==='botstatuson';
$queue=db_count($pdo,"SELECT COUNT(*) FROM Payment_report WHERE payment_Status='waiting'");
$unpaid=db_count($pdo,"SELECT COUNT(*) FROM Payment_report WHERE payment_Status='Unpaid'");
$license='نامشخص';
if(is_file(__DIR__.'/../license_client.php')){
    require_once __DIR__.'/../license_client.php';
    $cache=mv_license_read_cache();
    if(is_array($cache) && isset($cache['sales_ok'])) $license=$cache['sales_ok']?'فروش مجاز':'فروش محدود';
}
vp_head('عملیات و اعلان‌ها','health','گزارش فعالیت مربوط به عملیات ثبت‌شده در بخش‌های جدید پنل است.');
?>
<div class="grid">
<section class="card"><h3>نیازمند پیگیری</h3>
<p><a href="receipts.php"><?= $queue ?> پرداخت در انتظار بررسی</a></p>
<p><a href="payment.php?status=Unpaid"><?= $unpaid ?> فاکتور پرداخت‌نشده</a></p>
<p><a href="deposit.php"><?= vb_dep_cron_healthy($settings,time())?'کران واریز فعال است':'اجرای کران واریز را بررسی کنید' ?></a></p></section>
<section class="card"><h3>سیستم</h3>
<p>ویرابات <?= ve(trim(file_get_contents(__DIR__.'/../VERSION'))) ?> · PHP <?= ve(PHP_VERSION) ?></p>
<p>لایسنس در حافظهٔ محلی · <?= $license ?></p><a href="settings.php">تنظیمات، بکاپ و به‌روزرسانی</a></section>
<section class="card"><h3>ربات‌ها · <?= $live?'روشن':'خاموش' ?></h3>
<form method="post"><?php vp_csrf();foreach($bots as $key=>$name): ?><button class="btn btn-ghost" name="cmd" value="<?= $key ?>">آزمون <?= $name ?></button><?php endforeach; ?>
<button class="btn btn-primary" name="cmd" value="<?= $live?'botstatusoff':'botstatuson' ?>" onclick="return confirm('وضعیت هر دو ربات تغییر کند؟')"><?= $live?'خاموش کردن':'روشن کردن' ?></button></form></section>
</div>
<section class="card"><h3>آخرین فعالیت‌ها و خطاها</h3>
<table><tr><th>تاریخ تهران</th><th>مدیر</th><th>رویداد</th><th>مرجع</th></tr>
<?php foreach(db_fetchAll($pdo,'SELECT * FROM vb_panel_log ORDER BY id DESC LIMIT 100') as $entry): ?>
<tr><td dir="ltr"><?= vb_dep_fmt_time((int)$entry['created']) ?></td><td><?= ve($entry['actor']) ?></td><td><?= ve($entry['event']) ?></td><td><?= ve($entry['reference']) ?></td></tr>
<?php endforeach; ?></table></section><?php vp_end();
