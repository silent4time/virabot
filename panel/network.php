<?php
require __DIR__.'/inc/operations.php';
require_once __DIR__.'/inc/panel_types.php';
$types=vp_types();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $id=(int)vp_input('id');
    $old=$id?db_fetch($pdo,'SELECT * FROM marzban_panel WHERE id=?',[$id]):null;
    if ($id && !$old) vp_done('پنل پیدا نشد.','error');
    $cmd=vp_input('action');
    if($old && $cmd==='connection'){
        $kind=vp_panel_kind($old);
        if(!isset($types[$kind]) || in_array($types[$kind][1],['manual','pending'],true))vp_done('اتصال قابل تغییر نیست.','error');
        try{
            $next=vp_panel_connection($kind,[
                'url'=>vp_input('url'),'login'=>vp_input('login'),'inbound'=>vp_input('inbound'),
                'password'=>is_string($_POST['password']??null)?$_POST['password']:''
            ]);
        }catch(InvalidArgumentException $e){vp_done($e->getMessage(),'error');}
        $fields=['url_panel','username_panel','password_panel'];
        if($kind==='eylan')$fields[]='inboundid';
        if($old['url_panel']===$old['linksubx'])$fields[]='linksubx';
        $parts=[];$args=[];
        foreach($fields as $field){$parts[]=$field.'=?';$args[]=$next[$field];}
        $args[]=$id;
        db_query($pdo,'UPDATE marzban_panel SET datelogin=NULL,'.implode(',',$parts).' WHERE id=?',$args);
        vp_audit('panel.connection',$id);
        vp_done('اطلاعات اتصال جایگزین شد. آزمون اتصال را اجرا کنید.');
    }
    if ($old && in_array($cmd,['probe','sync'],true)) {
        if($old['type']==='nvpanel'){
            if($cmd!=='probe')vp_done('همگام‌سازی کاربران برای ویرانت پشتیبانی نمی‌شود.','error');
            $ok=vp_nv_authenticated($old);
            vp_audit($ok?'panel.probe.ok':'panel.probe.failed',$id);
            vp_done($ok?'توکن و اتصال ویرانت تأیید شد.':'اتصال ویرانت تأیید نشد.',$ok?'success':'error');
        }
        require_once __DIR__.'/../panels.php';
        require_once __DIR__.'/../Marzban.php';
        require_once __DIR__.'/../panel_sync.php';

        try {
            $result=$cmd==='sync'?ps_sync_panel($old):ps_crawl_panel($old);
            $count=$result['seen']??count($result['users']??[]);
            $ok=empty($result['error']) && ($result['complete']??false);
            $message=$ok?'اتصال برقرار شد. تعداد سرویس‌ها '.(int)$count:'دریافت کامل نشد. پشتیبانی نوع پنل و اتصال را بررسی کنید.';
            if($cmd==='probe' && vp_panel_kind($old)==='nexguard' && !$ok){
                $message=match($result['error']??''){
                    'http 401'=>'کلید API یا روش احراز هویت Bearer تأیید نشد.',
                    'http 403'=>'مجوز کلید، گروه و حساب نماینده را بررسی کنید.',
                    'http 0'=>'نشانی، پورت، دسترسی سرور و گواهی HTTPS را بررسی کنید.',
                    default=>'فهرست کاربران دریافت نشد. سازگاری API با PasarGuard را بررسی کنید.'
                };
            }
            if ($cmd==='sync') $message.=' وارد شده '.(int)$result['imported'].'، غایب '.(int)$result['missing'];
        } catch(Throwable $e){$message='اجرای عملیات ممکن نشد.';$ok=false;}
        vp_audit('panel.'.$cmd.($ok?'.ok':'.failed'),$id);
        vp_done($message,$ok?'success':'warning');
    }
    if ($cmd!=='save') vp_done('عملیات نامعتبر است.','error');
    $name=vp_input('name');
    $limit=vp_input('capacity');
    if ((!$old || $old['name_panel']!==$name) && !preg_match('/^[\pL\pN\x{200C} _().-]{1,100}$/uD',$name)) vp_done('نام پنل معتبر نیست.','error');
    if (!preg_match('/^\d{1,8}$/D',$limit)) vp_done('ظرفیت معتبر نیست.','error');
    if(db_count($pdo,'SELECT COUNT(*) FROM marzban_panel WHERE name_panel=? AND id<>?',[$name,$id]))vp_done('نام تکراری است.','error');
    $values=['name_panel'=>$name,'limit_panel'=>$limit,'status'=>$old && isset($_POST['active'])?'active':'disable'];
    if (!$old) {
        $kind=vp_input('kind');
        try{
            $values+=vp_panel_connection($kind,[
                'url'=>vp_input('url'),'login'=>vp_input('login'),'inbound'=>vp_input('inbound'),
                'password'=>is_string($_POST['password']??null)?$_POST['password']:''
            ]);
        }catch(InvalidArgumentException $e){vp_done($e->getMessage(),'error');}
        $values+=['code_panel'=>bin2hex(random_bytes(5)),
        'sublink'=>'onsublink','config'=>'offconfig','MethodUsername'=>$textbotlang['keyboard']['numericIdRandom'],'Methodextend'=>$textbotlang['keyboard']['resetVolumeTime'],
        'TestAccount'=>'ONTestAccount','conecton'=>'offconecton','inboundstatus'=>'offinbounddisable','agent'=>'all','namecustom'=>'none','time_usertest'=>'1','val_usertest'=>'100',
        'status_extend'=>'on_extend','subvip'=>'offsubvip','changeloc'=>'offchangeloc','on_hold_test'=>'0'];
        foreach(['priceextravolume'=>4000,'priceextratime'=>4000,'pricecustomvolume'=>4000,'pricecustomtime'=>4000,'mainvolume'=>1,'maintime'=>1,'maxvolume'=>1000,'maxtime'=>1000,'customvolume'=>0] as $key=>$v)
            $values[$key]=json_encode(array_fill_keys(['f','n','n2'],(string)$v));
        if($kind==='nvpanel')$values=array_replace($values,['TestAccount'=>'OFFTestAccount','status_extend'=>'off_extend',
            'MethodUsername'=>'numeric','Methodextend'=>'none','on_hold_test'=>'1']);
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
    if(!$old && $kind==='connectix'){
        try{
            require_once __DIR__.'/../Connectix.php';
            $result=connectix_sync_products($name);
            if(!empty($result['error']))throw new RuntimeException();
        }catch(Throwable $e){vp_done('پنل ثبت شد. همگام‌سازی محصولات کانکتیکس را از ربات بررسی کنید.','warning');}
    }
    vp_done('پنل ذخیره شد.');
}
$panels=db_fetchAll($pdo,'SELECT id,name_panel,type,status,version_panel,limit_panel,inboundid,username_panel,url_panel FROM marzban_panel ORDER BY id DESC');
vp_head('پنل‌های شبکه','network','');
?>
<style>
.net-top{display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap}
.net-top h2{font-size:1.1rem;margin:0}
.ops .net-row summary{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:0}
.net-row summary strong{flex:1;min-width:140px;overflow-wrap:anywhere}
.net-row summary:after{content:"＋";color:#eab944;font-size:18px}
.net-row[open] summary:after{content:"−"}
.net-kind{font-size:.85rem;opacity:.8}
.ops [hidden]{display:none!important}
.ops #create{scroll-margin-top:90px}
.ops #panel-new [data-field=url],.ops #panel-new [data-field=password]{flex:1 1 260px;min-width:0}
.ops #panel-new input,.ops #panel-new select,.ops .net-row input:not([type=checkbox]){width:100%;min-width:0}
@media(max-width:600px){
 .ops #panel-new label,.ops .net-row form label:not(:has(input[type=checkbox])),.ops #panel-new button{flex:1 1 100%;min-width:0}
 .ops .net-row form button{max-width:100%;white-space:normal}
 .ops #panel-new input,.ops #panel-new select,.ops .net-row input{font-size:16px}
}
</style>
<section class="card" id="create"><div class="net-top"><h2>افزودن پنل</h2></div>
<form id="panel-new" method="post" autocomplete="off"><?php vp_csrf(); ?>
<label>نوع پنل<select name="kind" required><option value="">انتخاب کنید</option>
<?php foreach($types as $key=>[$label,$mode]): ?><option data-mode="<?= $mode ?>" value="<?= $key ?>"><?= ve($label) ?></option><?php endforeach; ?>
</select></label>
<label data-field="common">نام پنل<input name="name" maxlength="100" required></label>
<label data-field="common">ظرفیت<input type="number" name="capacity" min="0" max="99999999" value="0" required></label>
<label data-field="url"><span>نشانی HTTPS</span><input dir="ltr" name="url" required></label>
<label data-field="login">نام کاربری<input dir="ltr" name="login" required></label>
<label data-field="password"><span>رمز</span><input dir="ltr" type="password" name="password" autocomplete="new-password" required></label>
<label data-field="eylan">نام اینباند ایلان<input name="inbound" dir="ltr" required placeholder="wireguard"></label>
<button data-field="common" name="action" value="save" class="btn btn-primary">ثبت در حالت غیرفعال</button>
</form>
<p hidden id="nv-help">توکن مصرف‌کنندهٔ ViraNet با استعلام موجودی بررسی می‌شود.</p><p hidden id="nx-help">اتصال آزمایشی PasarGuard با Bearer. نشانی پایهٔ HTTPS همراه پورت، بدون مسیر و کلید نماینده با پیشوند <bdi>nx_key_</bdi> را وارد کنید. پیش از فروش گروه، ساخت کاربر، اشتراک، مصرف، تمدید و افزایش حجم را آزمایش کنید.</p>
<p class="muted">پس از ثبت، اتصال و تنظیمات سرویس را بررسی و سپس فروش را فعال کنید.</p></section>
<div class="net-top"><h2>پنل‌های اضافه‌شده · <?= count($panels) ?></h2></div>
<?php if(!$panels): ?><p>هنوز پنلی اضافه نشده است.</p><?php endif; ?>
<?php foreach($panels as $p):
$kind=vp_panel_kind($p); ?>
<details class="card net-row"><summary>
<strong><?= ve($p['name_panel']) ?></strong>
<span class="net-kind" dir="auto"><?= ve($types[$kind][0]??$kind) ?></span>
<span class="tag <?= $p['status']==='active'?'tag-ok':'tag-no' ?>"><?= $p['status']==='active'?'فعال':'غیرفعال' ?></span></summary>
<form method="post"><?php vp_csrf(); ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<label>نام فعلی<input name="name" required value="<?= ve($p['name_panel']) ?>"></label>
<label>ظرفیت<input name="capacity" required type="number" min="0" value="<?= ve($p['limit_panel']) ?>"></label>
<?php if($kind==='nexguard' && $p['status']!=='active'): ?><p>پیش از فروش، گروه، ساخت کاربر، اشتراک، مصرف، تمدید و افزایش حجم را آزمایش کنید.</p><?php endif; ?>
<label>فعال<input name="active" type="checkbox" <?= ($p['status']??'')==='active'?'checked':'' ?>></label>
<button class="btn btn-primary" name="action" value="save">ذخیره</button></form>
<?php if(isset($types[$kind]) && !in_array($types[$kind][1],['manual','pending'],true)): ?>
<details><summary><?= $types[$kind][1]==='login'?'تغییر رمز اتصال و مشخصات':($kind==='hiddify'?'تغییر نشانی':'تغییر توکن و مشخصات') ?></summary>
<p>برای تغییر رمز یا توکن ابتدا آن را در سرویس مقصد تغییر دهید، سپس اطلاعات جدید را در ویرابات ثبت کنید.</p>
<form method="post" onsubmit="return confirm('مشخصات اتصال این پنل تغییر کند؟')"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<label>نشانی پنل<input name="url" dir="ltr" required autocomplete="off" value="<?= $kind==='hiddify'?'':ve($p['url_panel']) ?>"></label>
<?php if($types[$kind][1]==='login'): ?><label>نام کاربری<input name="login" required value="<?= ve($p['username_panel']) ?>"></label><?php endif; ?>
<?php if($kind!=='hiddify'): ?><label>رمز یا کلید جدید<input name="password" type="password" required autocomplete="new-password"></label><?php endif; ?>
<?php if($kind==='eylan'): ?><label>اینباند<input name="inbound" value="<?= ve($p['inboundid']) ?>" required></label><?php endif; ?>
<button class="btn btn-primary" name="action" value="connection">جایگزینی اتصال</button></form></details>
<?php endif; ?>
<?php if($kind!=='Manualsale'): ?><form method="post"><?php vp_csrf(); ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<button class="btn btn-ghost" name="action" value="probe">آزمون اتصال</button>
<?php if($kind!=='nvpanel'): ?><button class="btn btn-ghost" name="action" value="sync" onclick="return confirm('همگام‌سازی می‌تواند سرویس وارد کند یا رکوردهای بدون مالک را طبق تنظیمات حذف کند. ادامه می‌دهید؟')">همگام‌سازی</button><?php endif; ?></form><?php endif; ?>
</details><?php endforeach; ?>
<script>
const createForm=document.getElementById('panel-new');
function fieldsForPanel(){
 const choice=createForm.elements.kind.selectedOptions[0], mode=choice.dataset.mode;
 const allowed=!!mode && mode!=='pending';
 const visible={common:allowed,url:allowed&&mode!=='manual',login:mode==='login',password:['login','token'].includes(mode),eylan:choice.value==='eylan'};
 createForm.querySelectorAll('[data-field]').forEach(el=>{
   el.hidden=!visible[el.dataset.field];
   const field=el.querySelector('input')||el; field.disabled=el.hidden;
   if(el.hidden&&field.type==='password')field.value='';
 });
 const url=createForm.elements.url;
 if(choice.value==='nvpanel' && !url.value)url.value='https://nvpanel.silentping.site';
 if(choice.value!=='nvpanel' && url.value==='https://nvpanel.silentping.site')url.value='';
 document.getElementById('nv-help').hidden=choice.value!=='nvpanel';
 document.getElementById('nx-help').hidden=choice.value!=='nexguard';
 createForm.querySelector('[data-field=password] span').textContent=choice.value==='nvpanel'?'توکن مصرف‌کننده':mode==='token'?'کلید API':'رمز ورود';
 createForm.querySelector('[data-field=url] span').textContent=['ibsng','mikrotik'].includes(choice.value)?'دامنه یا IP':'نشانی HTTPS';
}
createForm.elements.kind.addEventListener('change',()=>{createForm.elements.url.value='';createForm.elements.password.value='';fieldsForPanel()});
fieldsForPanel();
</script>
<?php vp_end();
