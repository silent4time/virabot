<?php
require __DIR__.'/inc/operations.php';
require_once __DIR__.'/../botapi.php';
require_once __DIR__.'/../license_client.php';
$bots=['telegram'=>'تلگرام','bale'=>'بله'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    $cmd=vp_input('cmd');
    if ($cmd==='schedule'){
        $hours=filter_var(vp_input('interval'),FILTER_VALIDATE_INT);
        $start=filter_var(vp_input('start'),FILTER_VALIDATE_INT);
        if($hours<1||$hours>168||$start===false||$start<0||$start>23)vp_done('ساعت یا فاصلهٔ بکاپ معتبر نیست.','error');
        $pdo->beginTransaction();
        vb_dep_set($pdo,'backup_interval_hours',(string)$hours);
        vb_dep_set($pdo,'backup_start_hour',(string)$start);
        vp_audit('backup.schedule',"$start/$hours");
        $pdo->commit();
        vp_done('زمان‌بندی بکاپ ذخیره شد.');
    }
    if(in_array($cmd,['license','verify'],true)){
        if(!isSameAdminIdentity($adminnumber,$actor['id_admin']))vp_done('فقط مالک ربات مجاز است.','error');
        if($cmd==='license'){
            $key=vp_input('key');
            if(strlen($key)<6 || strlen($key)>250 || !mv_license_save_key($key))vp_done('کلید ذخیره نشد.','error');
        }
        $result=mv_license_status(true);
        vp_audit('license.'.$cmd,empty($result['sales_ok'])?'limited':'ok');
        if(empty($result['sales_ok']))vp_done('اعتبار و دامنهٔ لایسنس را بررسی کنید.','warning');
        vp_done('وضعیت مجوز فروش تأیید شد.');
    }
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
<?php $schedule=db_query($pdo,"SELECT NamePay,ValuePay FROM PaySetting WHERE NamePay IN ('backup_start_hour','backup_interval_hours')")->fetchAll(PDO::FETCH_KEY_PAIR); ?>
<section class="card"><h3>زمان‌بندی پشتیبان‌گیری</h3>
<p>اجرای خودکار به فعال بودن کران پشتیبان‌گیری روی سرور وابسته است.</p>
<form method="post"><?php vp_csrf(); ?>
<label>ساعت شروع<input required name="start" type="number" min="0" max="23" value="<?= (int)($schedule['backup_start_hour']??0) ?>"></label>
<label>فاصله به ساعت<input required name="interval" type="number" min="1" max="168" value="<?= (int)($schedule['backup_interval_hours']??5) ?>"></label>
<button class="btn btn-primary" name="cmd" value="schedule">ثبت زمان‌بندی</button></form></section>
<?php if(isSameAdminIdentity($adminnumber,$actor['id_admin'])): ?>
<section class="card"><h3>مدیریت لایسنس</h3>
<?php if(function_exists('mv_license_format_status_text') && isset($cache) && is_array($cache)): ?>
<p style="white-space:pre-line"><?= ve(html_entity_decode(strip_tags(mv_license_format_status_text(false)),ENT_QUOTES,'UTF-8')) ?></p>
<?php endif ?><form method="post"><?php vp_csrf(); ?>
<button class="btn btn-ghost" name="cmd" value="verify">استعلام مجوز فروش</button>
<label>کلید جایگزین<input type="password" name="key" autocomplete="new-password" dir="ltr"></label>
<button class="btn btn-primary" name="cmd" value="license" onclick="return confirm('کلید کنونی جایگزین شود؟')">ثبت کلید جدید</button></form></section>
<?php endif; ?>
<section class="card"><h3>آخرین فعالیت‌ها و خطاها</h3>
<label>جست‌وجو در ۱۰۰ رویداد اخیر<input type="search" oninput="for(const row of document.querySelectorAll('#events tr'))row.hidden=!row.textContent.toLowerCase().includes(this.value.toLowerCase())"></label>
<div class="ops-table" tabindex="0" role="region" aria-label="جدول با پیمایش افقی"><table><tr><th>تاریخ تهران</th><th>مدیر</th><th>رویداد</th><th>مرجع</th></tr>
<tbody id="events"><?php foreach(db_fetchAll($pdo,'SELECT * FROM vb_panel_log ORDER BY id DESC LIMIT 100') as $entry): ?>
<tr><td dir="ltr"><?= vb_dep_fmt_time((int)$entry['created']) ?></td><td><?= ve($entry['actor']) ?></td><td><?= ve($entry['event']) ?></td><td><?= ve($entry['reference']) ?></td></tr>
<?php endforeach; ?></tbody></table></div></section><?php vp_end();
