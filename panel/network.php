<?php
require __DIR__.'/inc/operations.php';
require_once __DIR__.'/inc/panel_types.php';
$types=vp_types();
$rates=['priceextravolume'=>'قیمت هر گیگ اضافه','priceextratime'=>'قیمت هر روز اضافه',
    'pricecustomvolume'=>'هر گیگ سفارشی','pricecustomtime'=>'هر روز سفارشی',
    'mainvolume'=>'حداقل گیگ','maxvolume'=>'حداکثر گیگ','maintime'=>'حداقل روز','maxtime'=>'حداکثر روز'];
$groups=['f'=>'عادی','n'=>'نماینده','n2'=>'نماینده پیشرفته'];
$switches=['sublink'=>['لینک اشتراک','onsublink','offsublink'],'config'=>['ارسال کانفیگ','onconfig','offconfig'],
    'status_extend'=>['تمدید','on_extend','off_extend'],'TestAccount'=>['حساب آزمایشی','ONTestAccount','OFFTestAccount'],
    'conecton'=>['شروع از اتصال اول','onconecton','offconecton']];
$serviceFields=['inbounds'=>'اینباندها یا گروه‌ها','proxies'=>'پروتکل‌ها یا شناسهٔ سرویس‌ها'];
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $id=(int)vp_input('id');
    $old=$id?db_fetch($pdo,'SELECT * FROM marzban_panel WHERE id=?',[$id]):null;
    if ($id && !$old) vp_done('پنل پیدا نشد.','error');
    $cmd=vp_input('action');
    if($old && in_array($cmd,['rates','options','protocol'],true)){
        $changes=[];
        if($cmd==='rates'){
            $group=vp_input('group');
            if(!isset($groups[$group]))vp_done('گروه معتبر نیست.','error');
            $numbers=[];
            foreach($rates as $field=>$label){
                $value=vp_input($field);
                if($value==='')continue;
                if(!preg_match('/^[0-9]{1,12}$/D',$value))vp_done('عدد صحیح نامنفی وارد کنید.','error');
                $map=json_decode($old[$field]??'',true);
                if(!is_array($map))vp_done('ساختار تعرفهٔ قبلی معتبر نیست.','error');
                $map[$group]=$value;
                $changes[$field]=json_encode($map);
            }
            foreach(['volume','time'] as $unit){
                foreach(['main','max'] as $bound){
                    $field=$bound.$unit;
                    $numbers[$bound]=json_decode($changes[$field]??$old[$field]??'',true)[$group]??null;
                }
                if(is_numeric($numbers['max']) && $numbers['max']>0 && $numbers['main']>$numbers['max'])
                    vp_done('حداقل از حداکثر بزرگ‌تر است.','error');
            }
        }elseif($cmd==='options'){
            foreach($switches as $field=>[$label,$on,$off]){
                if($old['type']==='nvpanel' && $field!=='status_extend')continue;
                if(in_array(vp_input($field),[$on,$off],true))$changes[$field]=vp_input($field);
            }
            if(in_array(vp_input('renew_same_only'),['0','1'],true))$changes['renew_same_only']=(int)vp_input('renew_same_only');
            if(in_array(vp_input('access'),['f','n','n2','all'],true))$changes['agent']=vp_input('access');
        }else{
            foreach($serviceFields as $field=>$label){
                $raw=vp_input($field);
                if($raw==='')continue;
                $parsed=json_decode($raw);
                if(strlen($raw)>16000 || (!is_object($parsed) && !is_array($parsed)))vp_done('ساختار JSON معتبر نیست.','error');
                if($field==='inbounds' && in_array(vp_panel_kind($old),['pasarguard','nexguard'],true)){
                    if(!is_array($parsed) || !$parsed)vp_done('فهرست گروه‌ها را وارد کنید.','error');
                    foreach($parsed as $g)if(!is_int($g)||$g<1)vp_done('شناسهٔ گروه باید عدد مثبت باشد.','error');
                }
                $changes[$field]=json_encode($parsed,JSON_UNESCAPED_UNICODE);
            }
            foreach(['inboundid','inbound_deactive'] as $field){
                $value=vp_input($field);
                if($value==='')continue;
                if(mb_strlen($value)>100 || ($old['type']==='eylan' && is_numeric($value)))vp_done('اینباند معتبر نیست.','error');
                $changes[$field]=$value;
            }
        }
        if(!$changes)vp_done('مقدار جدیدی وارد نشده است.','warning');
        $pdo->beginTransaction();
        $fresh=db_fetch($pdo,'SELECT * FROM marzban_panel WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$id]);
        foreach($changes as $field=>$value)if(!$fresh || $fresh[$field]!==$old[$field]){
            $pdo->rollBack();vp_done('هم‌زمان تغییری ثبت شده است. دوباره بررسی کنید.','warning');
        }
        db_query($pdo,'UPDATE marzban_panel SET '.implode('=?,',array_keys($changes)).'=? WHERE id=?',[...array_values($changes),$id]);
        vp_audit('panel.'.$cmd,$id.($cmd==='rates'?'/'.$group:''));
        $pdo->commit();
        vp_done('تنظیمات پنل ذخیره شد.');
    }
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
        if($kind==='hiddify')$fields[]='secret_code';
        if($kind==='eylan'){
            $fields[]='inboundid';
            if($old['inbound_deactive']===$old['inboundid'])$fields[]='inbound_deactive';
        }
        if($old['url_panel']===$old['linksubx'])$fields[]='linksubx';
        $parts=[];$args=[];
        foreach($fields as $field){$parts[]=$field.'=?';$args[]=$next[$field];}
        $args[]=$id;
        db_query($pdo,'UPDATE marzban_panel SET datelogin=NULL,'.implode(',',$parts).' WHERE id=?',$args);
        vp_audit('panel.connection',$id);
        vp_done('اطلاعات اتصال جایگزین شد. آزمون اتصال را اجرا کنید.');
    }
    if($old && $cmd==='catalog' && $old['type']==='nvpanel'){
        require_once __DIR__.'/../nvpanel.php';
        $message=nvpanel_import_catalog($pdo,$old);
        vp_audit('panel.catalog',$id);
        vp_done($message,str_starts_with($message,'ویرانت ·')?'success':'warning');
    }
    if ($old && in_array($cmd,['probe','sync'],true)) {
        require_once __DIR__.'/inc/network_probe.php';
        if(in_array($old['type'],['mirza_agent','x-ui_single','alireza_single','hiddify','WGDashboard','s_ui','ibsng','mikrotik'],true)){
            if($cmd!=='probe')vp_done('همگام‌سازی کاربران این پنل پشتیبانی نمی‌شود.','error');
            try{[$ok,$message]=vp_extra_probe($old);}
            catch(Throwable $e){$ok=false;$message='اجرای آزمون ممکن نشد. افزونهٔ cURL سرور را بررسی کنید.';}
            vp_audit($ok?'panel.probe.ok':'panel.probe.failed',$id);
            vp_done($message,$ok?'success':'error');
        }
        if($old['type']==='eylan'){
            if($cmd!=='probe')vp_done('همگام‌سازی کاربران ایلان پشتیبانی نمی‌شود.','error');
            require_once __DIR__.'/../Eylan.php';
            if(parse_url($old['url_panel'],PHP_URL_SCHEME)!=='https')vp_done('نشانی پایهٔ HTTPS ایلان لازم است.','error');
            if(in_array(trim($old['password_panel']??''),['','null'],true))vp_done('کلید API ایلان ثبت نشده است.','error');
            $result=eylan_request('GET','/api/v1/users/stats',$old);
            $http=(int)($result['http_code']??0);
            $ok=$http===200 && ($result['success']??false)===true && is_numeric($result['total_users']??null);
            vp_audit($ok?'panel.probe.ok':'panel.probe.failed',$id);
            vp_done($ok?'دسترسی ایلان تأیید شد. تعداد کاربران مجاز: '.(int)$result['total_users']:match($http){
                401=>'کلید API ایلان پذیرفته نشد.',
                403=>'مجوز آمار برای این کلید کافی نیست.',
                404=>'مسیر آمار در این نسخه یا نشانی پیدا نشد.',
                default=>vp_probe_error($http,(int)($result['curl_errno']??0))
            },$ok?'success':'warning');
        }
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
            if($cmd==='probe' && !$ok && preg_match('/^http (\d+)$/D',$result['error']??'',$match))$message=vp_probe_error((int)$match[1]);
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
    $limit=isset($_POST['unlimited'])?'unlimited':vp_input('capacity');
    $keepLimit=$old && $limit==='';
    if($keepLimit) $limit=$old['limit_panel'];
    if ((!$old || $old['name_panel']!==$name) && !preg_match('/^[\pL\pN\x{200C} _().-]{1,100}$/uD',$name)) vp_done('نام پنل معتبر نیست.','error');
    if (!$keepLimit && $limit!=='unlimited' && !preg_match('/^\d{1,8}$/D',$limit)) vp_done('ظرفیت معتبر نیست.','error');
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
    if(!$old && $kind==='nvpanel'){
        require_once __DIR__.'/../nvpanel.php';
        try{$report=nvpanel_import_catalog($pdo,$values+['id'=>$id]);}
        catch(Throwable $e){$report='دریافت محصولات انجام نشد. دوباره امتحان کنید.';}
        vp_done('پنل ذخیره شد. '.$report,str_starts_with($report,'ویرانت ·')?'success':'warning');
    }
    if(!$old && $kind==='connectix'){
        try{
            require_once __DIR__.'/../Connectix.php';
            $result=connectix_sync_products($name);
            if(!empty($result['error']))throw new RuntimeException();
        }catch(Throwable $e){vp_done('پنل ثبت شد. همگام‌سازی محصولات کانکتیکس را از ربات بررسی کنید.','warning');}
    }
    flash('success','پنل ذخیره شد.');
    header('Location: network.php?edit='.(int)$id.'#panel-'.(int)$id,true,303);
    exit;
}
$panelColumns=array_merge(['id','name_panel','type','status','version_panel','limit_panel','inboundid','username_panel','url_panel','agent','renew_same_only','inbound_deactive'],array_keys($switches),array_keys($rates),array_keys($serviceFields));
$panels=db_fetchAll($pdo,'SELECT '.implode(',',$panelColumns).' FROM marzban_panel ORDER BY id DESC');
$productTotals=array_column(db_fetchAll($pdo,'SELECT Location AS panel_name,COUNT(*) AS total FROM product GROUP BY Location'),'total','panel_name');
$activeTotals=array_column(db_fetchAll($pdo,"SELECT Service_location AS panel_name,COUNT(*) AS total FROM invoice WHERE Status='active' GROUP BY Service_location"),'total','panel_name');
vp_head('پنل‌های شبکه','network','');
?>
<style>
.net-top{display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap}
.net-top h2{font-size:1.1rem;margin:0}
.ops .net-row summary{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:0}
.net-row summary strong{flex:1;min-width:140px;overflow-wrap:anywhere}
.net-row details>summary:after{content:"＋";color:#eab944;font-size:18px}
.net-row details[open]>summary:after{content:"−"}
.net-row{scroll-margin-top:96px}
.net-row>.net-summary{display:grid!important;grid-template-columns:minmax(0,1fr) auto;gap:12px 16px}
.net-summary .net-line,.net-facts{display:flex;align-items:center;gap:8px 18px;flex-wrap:wrap;min-width:0}
.net-summary .net-line strong{min-width:0;flex:1 1 16rem;white-space:normal}
.net-facts{grid-column:1/-1;color:var(--text);font-size:.84rem;line-height:1.9}
.net-facts b{font-weight:500;opacity:.8}
.net-row[open] .edit-open,.net-row:not([open]) .edit-close{display:none}
.net-summary .btn{cursor:pointer}
.ops .net-row .net-basic{border-top:1px solid var(--bd);padding-block:16px;margin:14px 0 0;gap:16px}
.net-basic .net-name{flex:1 1 22rem;min-width:0}
.net-basic .net-limit{flex:0 1 10rem}
.ops .net-row details>summary{padding-block:12px}
.net-kind{font-size:.85rem;opacity:.8}
.ops [hidden]{display:none!important}
.ops #create{scroll-margin-top:90px}
.ops #panel-new [data-field=url],.ops #panel-new [data-field=password]{flex:1 1 260px;min-width:0}
.ops #panel-new input,.ops #panel-new select,.ops .net-row input:not([type=checkbox]){width:100%;min-width:0}
@media(max-width:600px){
 .ops .net-row .net-basic .net-limit{flex:1 1 100%}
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
<label data-field="common">ظرفیت<input type="number" name="capacity" min="0" max="99999999" value="0"></label>
<label data-field="common">نامحدود<input type="checkbox" name="unlimited"></label>
<label data-field="url"><span>نشانی HTTPS</span><input dir="ltr" name="url" required></label>
<label data-field="login">نام کاربری<input dir="ltr" name="login" required></label>
<label data-field="password"><span>رمز</span><input dir="ltr" type="password" name="password" autocomplete="new-password" required></label>
<label data-field="eylan">نام اینباند ایلان<input name="inbound" dir="ltr" required placeholder="wireguard"></label>
<button data-field="common" name="action" value="save" class="btn btn-primary">ثبت در حالت غیرفعال</button>
</form>
<p hidden id="nv-help">توکن مصرف‌کنندهٔ ViraNet با استعلام موجودی بررسی می‌شود.</p><p hidden id="nx-help">اتصال آزمایشی PasarGuard با Bearer. نشانی پایهٔ HTTPS همراه پورت، بدون مسیر و کلید نماینده با پیشوند <bdi>nx_key_</bdi> را وارد کنید. پیش از فروش گروه، ساخت کاربر، اشتراک، مصرف، تمدید و افزایش حجم را آزمایش کنید.</p>
<p class="muted">پس از ثبت، اتصال و تنظیمات سرویس را بررسی و سپس فروش را فعال کنید.</p></section>
<p>در زمان‌هایی که با صفحه کار نمی‌کنید، دسترسی HTTPS مبدأهای عمومی هر ۹۰ ثانیه بررسی می‌شود. برای بررسی مجوز، آزمون اتصال را اجرا کنید.</p><div class="net-top"><h2>پنل‌های اضافه‌شده · <?= count($panels) ?></h2>
<button type="button" class="btn btn-ghost" id="probe-all" hidden>آزمون اتصال همهٔ پنل‌ها</button>
<output id="probe-progress" aria-live="polite"></output></div>
<?php if(!$panels): ?><p>هنوز پنلی اضافه نشده است.</p><?php endif; ?>
<?php foreach($panels as $p):
$kind=vp_panel_kind($p);
$panelName=$p['name_panel'];
$capacity=$p['limit_panel']==='unlimited'?'نامحدود':(is_numeric($p['limit_panel'])?number_format((int)$p['limit_panel']):'ثبت نشده');
$accessLabel=(['all'=>'همه']+$groups)[$p['agent']??'']??'تعیین نشده';
$host=parse_url((string)$p['url_panel'],PHP_URL_HOST);
?>
<details data-list-item data-sort-labels="نام پنل|نوع|وضعیت" data-k0="<?= htmlspecialchars((string)($p['name_panel']??''),ENT_QUOTES) ?>" data-k1="<?= htmlspecialchars((string)($p['type']??''),ENT_QUOTES) ?>" data-k2="<?= htmlspecialchars((string)($p['status']??''),ENT_QUOTES) ?>" class="card net-row" data-panel-kind="<?= ve($kind) ?>" data-panel-auth="<?= ve($types[$kind][1]??'') ?>" id="panel-<?= (int)$p['id'] ?>" <?= (int)($_GET['edit']??0)===(int)$p['id']?'open':'' ?>><summary class="net-summary">
<span class="net-line">
<strong><?= ve($p['name_panel']) ?></strong>
<?php if($kind!=='Manualsale'): ?><small data-check="<?= (int)$p['id'] ?>">HTTPS · در انتظار بررسی</small><small data-probe-state aria-live="polite">API · بررسی نشده</small><?php endif ?>
<span class="net-kind" dir="auto"><?= ve($types[$kind][0]??$kind) ?></span>
<span class="tag <?= $p['status']==='active'?'tag-ok':'tag-no' ?>"><?= $p['status']==='active'?'فعال':'غیرفعال' ?></span></span>
<span class="btn btn-ghost"><span class="edit-open">ویرایش</span><span class="edit-close">بستن</span></span>
<span class="net-facts">
<span><b>ظرفیت</b> <?= ve($capacity) ?></span>
<span><b>سرویس فعال</b> <?= number_format((int)($activeTotals[$panelName]??0)) ?></span>
<span title="محصولات مختص این پنل، بدون محصولات مشترک"><b>محصول اختصاصی</b> <?= number_format((int)($productTotals[$panelName]??0)) ?></span>
<span><b>دسترسی</b> <?= ve($accessLabel) ?></span>
<?php if($host): ?><span><b>میزبان</b> <bdi dir="ltr"><?= ve($host) ?></bdi></span><?php endif ?>
</span></summary>
<form class="net-basic" method="post"><?php vp_csrf(); ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<label class="net-name">ویرایش نام پنل<input dir="auto" name="name" required value="<?= ve($p['name_panel']) ?>"></label>
<label class="net-limit">ظرفیت<input name="capacity" type="number" min="0" max="99999999" placeholder="بدون تغییر" value="<?= is_numeric($p['limit_panel'])?ve($p['limit_panel']):'' ?>"></label>
<label>نامحدود<input type="checkbox" name="unlimited" <?= $p['limit_panel']==='unlimited'?'checked':'' ?>></label>
<?php if($kind==='nexguard' && $p['status']!=='active'): ?><p>پیش از فروش، گروه، ساخت کاربر، اشتراک، مصرف، تمدید و افزایش حجم را آزمایش کنید.</p><?php endif; ?>
<label>فعال<input name="active" type="checkbox" <?= ($p['status']??'')==='active'?'checked':'' ?>></label>
<button class="btn btn-primary" name="action" value="save">ذخیره تغییرات</button></form>
<details><summary>دسترسی و تنظیمات فروش</summary>
<form method="post"><?php vp_csrf(); ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<label>گروه مجاز<select name="access"><option value="">بدون تغییر</option>
<?php foreach(['all'=>'همه']+$groups as $k=>$label): ?><option value="<?= $k ?>" <?= ($p['agent']??'')===$k?'selected':'' ?>><?= $label ?></option><?php endforeach ?></select></label>
<?php if($kind==='nvpanel'): ?><span>ویرانت فقط همان سرویس را تمدید می‌کند.</span><?php else: ?>
<label>انتخاب محصول در تمدید<select name="renew_same_only"><option value="0">محصولات مجاز پنل</option><option value="1" <?= !empty($p['renew_same_only'])?'selected':'' ?>>فقط محصول فعلی</option></select></label>
<?php endif; foreach($switches as $field=>[$label,$on,$off]): if($kind==='nvpanel' && $field!=='status_extend')continue; ?>
<label><?= $label ?><select name="<?= $field ?>"><option value="">بدون تغییر</option>
<option value="<?= $on ?>" <?= ($p[$field]??'')===$on?'selected':'' ?>>فعال</option>
<option value="<?= $off ?>" <?= ($p[$field]??'')===$off?'selected':'' ?>>غیرفعال</option></select></label>
<?php endforeach ?><button class="btn btn-primary" name="action" value="options">ذخیره تنظیمات</button></form></details>
<?php if($kind!=='nvpanel'): ?>
<details><summary>تعرفه و محدودیت گروه‌ها</summary><p>مبلغ‌ها به تومان‌اند. فیلد خالی مقدار قبلی را حفظ می‌کند.</p>
<?php foreach($groups as $g=>$title): ?><h4><?= $title ?></h4>
<form method="post"><?php vp_csrf() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="group" value="<?= $g ?>">
<?php foreach($rates as $field=>$label): $previous=json_decode($p[$field]??'',true)[$g]??'—'; ?>
<label><?= $label ?> · فعلی <?= ve($previous) ?><input type="number" min="0" name="<?= $field ?>" dir="ltr"></label>
<?php endforeach ?><button class="btn btn-primary" name="action" value="rates">ثبت تعرفهٔ <?= $title ?></button></form><?php endforeach ?></details>
<?php if($kind!=='Manualsale'): ?><details><summary>گروه‌ها و تنظیمات پیشرفتهٔ سرویس</summary>
<p>مقدار فعلی کنار هر فیلد نمایش داده می‌شود. فقط مقادیر جدید را وارد کنید. برای NexGuard و PasarGuard گروه‌ها را به شکل [1,2] بنویسید.</p>
<form method="post"><?php vp_csrf() ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<?php foreach(['inboundid'=>'اینباند اصلی','inbound_deactive'=>'اینباند غیرفعال'] as $field=>$label): ?>
<label><?= $label ?> · <?= ve($p[$field]??'—') ?><input name="<?= $field ?>" maxlength="100"></label><?php endforeach ?>
<?php foreach($serviceFields as $field=>$label): ?>
<label style="width:100%"><?= $label ?> (JSON)<code dir="ltr" style="overflow-wrap:anywhere"><?= ve($p[$field]??'—') ?></code><textarea name="<?= $field ?>" dir="ltr"></textarea></label><?php endforeach ?>
<button name="action" value="protocol" class="btn btn-primary">ذخیره تنظیمات سرویس</button></form></details><?php endif; endif ?>
<?php if(isset($types[$kind]) && !in_array($types[$kind][1],['manual','pending'],true)): ?>
<details><summary><?= $types[$kind][1]==='login'?'تغییر رمز اتصال و مشخصات':($kind==='hiddify'?'تغییر نشانی و کلید مدیر':'تغییر توکن و مشخصات') ?></summary>
<p>برای تغییر رمز یا توکن ابتدا آن را در سرویس مقصد تغییر دهید، سپس اطلاعات جدید را در ویرابات ثبت کنید.</p>
<form method="post" onsubmit="return confirm('مشخصات اتصال این پنل تغییر کند؟')"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<label>نشانی پنل<input name="url" dir="ltr" required autocomplete="off" value="<?= $kind==='hiddify'?'':ve($p['url_panel']) ?>"></label>
<?php if($types[$kind][1]==='login'): ?><label>نام کاربری<input name="login" required value="<?= ve($p['username_panel']) ?>"></label><?php endif; ?>
<label>رمز یا کلید جدید<input name="password" type="password" required autocomplete="new-password"></label>
<?php if($kind==='eylan'): ?><label>اینباند<input name="inbound" value="<?= ve($p['inboundid']) ?>" required></label><?php endif; ?>
<button class="btn btn-primary" name="action" value="connection">جایگزینی اتصال</button></form></details>
<?php endif; ?>
<?php if($kind!=='Manualsale'): ?><form method="post"><?php vp_csrf(); ?><input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<button class="btn btn-ghost" data-inline-check name="action" value="probe">آزمون اتصال</button>
<?php if($kind==='nvpanel'): ?><button class="btn btn-ghost" name="action" value="catalog" onclick="return confirm('نام و مدت محصولات واردشده از ویرانت به‌روز شود؟ قیمت فروش و وضعیت فعلی حفظ می‌شود.')">دریافت محصولات ویرانت</button><?php endif ?>
<?php if(in_array($kind,['marzban','pasarguard','nexguard','rebecca','connectix','marzneshin'],true)): ?><button class="btn btn-ghost" name="action" value="sync" onclick="return confirm('همگام‌سازی می‌تواند سرویس وارد کند یا رکوردهای بدون مالک را طبق تنظیمات حذف کند. ادامه می‌دهید؟')">همگام‌سازی</button><?php endif; ?></form><?php endif; ?>
</details><?php endforeach; ?>
<script>
// Probe the HTTPS origin, never the credential or a customer endpoint.
const checks=[...document.querySelectorAll('[data-check]')];
let lastInteraction=-Infinity;
for(const event of ['pointerdown','keydown','input','wheel','touchmove']){
 document.addEventListener(event,()=>{lastInteraction=performance.now()},{passive:true});
}
function panelBusy(){
 return document.hidden||performance.now()-lastInteraction<15000||
   document.activeElement?.matches('input,textarea,select,[contenteditable=true]')||
   !!document.querySelector('[data-inline-check]:disabled');
}
async function watchPanels(){
 if(!panelBusy()){
  for(const el of checks){
   if(panelBusy())break;
   try{
    const response=await fetch('reach.php',{method:'POST',body:new URLSearchParams({id:el.dataset.check,_csrf:document.querySelector('#panel-new [name=_csrf]').value})});
    if(response.redirected)return;
    const result=await response.json();
    if(panelBusy())break;
    el.textContent=result?(Number(result.reachable)?'HTTPS · '+result.latency+' ms':'HTTPS · بدون پاسخ'):'HTTPS · بررسی دستی';
   }catch{if(!panelBusy())el.textContent='HTTPS · نامشخص'}
  }
 }
 setTimeout(watchPanels,90000);
}
if(checks.length)watchPanels();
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
document.querySelectorAll('input[name=unlimited]').forEach(box=>{
 const field=box.form.elements.capacity;
 const sync=()=>{
   field.disabled=box.disabled||box.checked;
   field.placeholder=box.checked?'نامحدود':box.form===createForm?'عدد وارد کنید':'بدون تغییر';
   if(box.checked){field.dataset.previous=field.value;field.value=''}
   else if(field.dataset.previous!==undefined){field.value=field.dataset.previous;delete field.dataset.previous}
 };
 box.addEventListener('change',sync);
 if(box.form===createForm)createForm.elements.kind.addEventListener('change',()=>{field.disabled=box.disabled||box.checked});
 sync();
});
</script>
<?php vp_end();
