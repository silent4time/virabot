<?php
require __DIR__.'/inc/operations.php';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $id=(int)vp_input('id');
    $old=$id?db_fetch($pdo,'SELECT * FROM marzban_panel WHERE id=?',[$id]):null;
    if ($id && !$old) vp_done('پنل پیدا نشد.','error');
    $cmd=vp_input('action');
    if ($old && in_array($cmd,['probe','sync'],true)) {
        require_once __DIR__.'/../panels.php';
        require_once __DIR__.'/../Marzban.php';
        require_once __DIR__.'/../panel_sync.php';
        session_write_close();
        try {
            $result=$cmd==='sync'?ps_sync_panel($old):ps_crawl_panel($old);
            $count=$result['seen']??count($result['users']??[]);
            $ok=empty($result['error']) && ($result['complete']??false);
            $message=$ok?'اتصال برقرار شد. تعداد سرویس‌ها '.(int)$count:'دریافت کامل نشد. پشتیبانی نوع پنل و اتصال را بررسی کنید.';
            if ($cmd==='sync') $message.=' وارد شده '.(int)$result['imported'].'، غایب '.(int)$result['missing'];
        } catch(Throwable $e){$message='اجرای عملیات ممکن نشد.';$ok=false;}
        vp_audit('panel.'.$cmd.($ok?'.ok':'.failed'),$id);
        vp_done($message,$ok?'success':'warning');
    }
    if ($cmd!=='save') vp_done('عملیات نامعتبر است.','error');
    $name=vp_input('name');
    $limit=vp_input('capacity');
    if (!preg_match('/^[\pL\pN _().-]{1,100}$/uD',$name) || !preg_match('/^\d{1,8}$/D',$limit)) vp_done('نام یا ظرفیت معتبر نیست.','error');
    if(db_count($pdo,'SELECT COUNT(*) FROM marzban_panel WHERE name_panel=? AND id<>?',[$name,$id]))vp_done('نام تکراری است.','error');
    $values=['name_panel'=>$name,'limit_panel'=>$limit,'status'=>isset($_POST['active'])?'active':'disable'];
    if (!$old) {
        $url=rtrim(vp_input('url'),'/');
        if (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https' || parse_url($url,PHP_URL_USER)!==null || strpbrk($url,'?#')!==false || !vp_input('login') || !vp_input('password'))
            vp_done('نشانی HTTPS و مشخصات ورود را کامل کنید.','error');
        $values+=['type'=>'marzban','code_panel'=>bin2hex(random_bytes(5)),'username_panel'=>vp_input('login'),'password_panel'=>vp_input('password'),'url_panel'=>$url,'linksubx'=>$url,
        'sublink'=>'onsublink','config'=>'offconfig','MethodUsername'=>$textbotlang['keyboard']['numericIdRandom'],'Methodextend'=>$textbotlang['keyboard']['resetVolumeTime'],
        'TestAccount'=>'ONTestAccount','conecton'=>'offconecton','inboundid'=>'1','inbound_deactive'=>'1','inboundstatus'=>'offinbounddisable','agent'=>'all','namecustom'=>'none','time_usertest'=>'1','val_usertest'=>'100',
        'status_extend'=>'on_extend','subvip'=>'offsubvip','changeloc'=>'offchangeloc','on_hold_test'=>'0','version_panel'=>'0'];
        foreach(['priceextravolume'=>4000,'priceextratime'=>4000,'pricecustomvolume'=>4000,'pricecustomtime'=>4000,'mainvolume'=>1,'maintime'=>1,'maxvolume'=>1000,'maxtime'=>1000,'customvolume'=>0] as $key=>$v)
            $values[$key]=json_encode(array_fill_keys(['f','n','n2'],(string)$v));
    }
    try{
        $pdo->beginTransaction();
        if($old){
            db_query($pdo,'UPDATE marzban_panel SET name_panel=?,limit_panel=?,status=? WHERE id=?',[...array_values($values),$id]);
            if($old['name_panel']!==$name){
                db_query($pdo,'UPDATE invoice SET Service_location=? WHERE Service_location=?',[$name,$old['name_panel']]);
                db_query($pdo,'UPDATE product SET Location=? WHERE Location=?',[$name,$old['name_panel']]);
            }
        }else{
            db_query($pdo,'INSERT INTO marzban_panel ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')',array_values($values));
            $id=$pdo->lastInsertId();
        }
        vp_audit('panel.save',$id);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();vp_done('ثبت پنل انجام نشد.','error');}
    vp_done('پنل ذخیره شد.');
}
vp_head('پنل‌های شبکه','network','برای راه‌اندازی انواع دیگر از ربات استفاده کنید. پیش از فعال‌سازی فروش، اتصال و تنظیمات پنل را بررسی کنید.');
foreach(array_merge([[]],db_fetchAll($pdo,'SELECT id,name_panel,type,status,limit_panel FROM marzban_panel ORDER BY id DESC')) as $p): ?>
<details class="card"><summary><?= $p?ve($p['name_panel'].' · '.$p['type']).($p['status']==='active'?' · فعال':' · غیرفعال'):'افزودن پنل Marzban' ?></summary>
<form method="post"><?php vp_csrf(); ?><input type="hidden" name="id" value="<?= (int)($p['id']??0) ?>">
<label>نام پنل<input name="name" required value="<?= ve($p['name_panel']??'') ?>"></label>
<label>ظرفیت<input name="capacity" required type="number" min="0" value="<?= ve($p['limit_panel']??'') ?>"></label>
<?php if(!$p): ?>
<label>آدرس HTTPS<input name="url" type="url" required dir="ltr"></label>
<label>نام کاربری<input name="login" required></label>
<label>رمز<input name="password" type="password" autocomplete="new-password" required></label>
<?php endif; ?>
<label>فعال<input name="active" type="checkbox" <?= ($p['status']??'')==='active'?'checked':'' ?>></label>
<button class="btn btn-primary" name="action" value="save">ذخیره</button></form>
<?php if($p): ?><form method="post"><?php vp_csrf(); ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<button class="btn btn-ghost" name="action" value="probe">آزمون اتصال</button>
<button class="btn btn-ghost" name="action" value="sync" onclick="return confirm('همگام‌سازی می‌تواند سرویس وارد کند یا رکوردهای بدون مالک را طبق تنظیمات حذف کند. ادامه می‌دهید؟')">همگام‌سازی</button></form><?php endif; ?>
</details><?php endforeach;vp_end();
