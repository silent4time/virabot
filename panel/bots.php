<?php
require __DIR__.'/inc/operations.php';
header('Cache-Control: no-store');
if(!isSameAdminIdentity($adminnumber,$actor['id_admin'])){
    http_response_code(403);exit('این بخش مخصوص مالک ربات است.');
}
$platforms=['telegram'=>['تلگرام','https://api.telegram.org/bot',!empty($ENABLE_TELEGRAM),$TELEGRAM_APIKEY??$APIKEY??''],
    'bale'=>['بله','https://tapi.bale.ai/bot',!empty($ENABLE_BALE),$BALE_APIKEY??'']];
function v6_bot_request($origin,$key,$method,array $args=[]){
    if(!preg_match('/^[A-Za-z0-9:_-]{12,250}$/D',$key)||!function_exists('curl_init'))return null;
    try{
        $ch=curl_init($origin.$key.'/'.$method);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($args),
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>12,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
        $reply=json_decode((string)curl_exec($ch),true);
        curl_close($ch);
        return !empty($reply['ok'])?$reply['result']:null;
    }catch(Throwable $e){return null;}
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    $which=vp_input('platform');$cmd=vp_input('cmd');
    if(empty($platforms[$which][2]) || !in_array($cmd,['check','hook','rotate'],true))vp_done('درخواست معتبر نیست.','error');
    [$title,$origin,$on,$current]=$platforms[$which];
    $override=db_fetch($pdo,'SELECT ValuePay FROM PaySetting WHERE NamePay=?',[$which.'_bot_token'])['ValuePay']??'';
    if($override!=='')$current=$override;
    $key=$cmd==='rotate'?vp_input('key'):$current;
    if($cmd!=='check'){
        $hash=db_fetch($pdo,'SELECT password FROM admin WHERE id_admin=?',[$actor['id_admin']])['password'];
        if(!check_login_rate('bot:'.$actor['id_admin']) || !password_verify((string)($_POST['password']??''),$hash))
            vp_done('رمز مالک معتبر نیست.','error');
    }
    $me=v6_bot_request($origin,$key,'getMe');
    if(empty($me['id'])){
        vp_audit('bot.'.$which.'.failed','getMe');
        vp_done('هویت ربات تأیید نشد. توکن و ارتباط سرور را بررسی کنید.','error');
    }
    if($cmd==='check'){
        $hook=v6_bot_request($origin,$key,'getWebhookInfo');
        $state=!is_array($hook)?'استعلام وب‌هوک در دسترس نیست':(empty($hook['url'])?'وب‌هوک ثبت نشده':(parse_url($hook['url'],PHP_URL_HOST)===parse_url('https://'.$domainhosts,PHP_URL_HOST)?'وب‌هوک روی همین دامنه':'دامنهٔ وب‌هوک متفاوت است'));
        vp_audit('bot.'.$which.'.checked','getMe');
        vp_done($title.' · '.preg_replace('/[^a-z0-9_]/i','',$me['username']??'').' · '.$state);
    }
    if($cmd==='rotate'){
        $priorId=preg_match('/^([0-9]+):/',$current,$m)?$m[1]:(string)(v6_bot_request($origin,$current,'getMe')['id']??'');
        if($priorId==='' || (string)$me['id']!==$priorId)
        vp_done('کلید متعلق به ربات فعلی نیست.','error');
    }
    $secret=$WEBHOOK_SECRET_TOKEN??'';
    if(empty($domainhosts)||strlen($secret)<16)vp_done('دامنه یا کلید وب‌هوک روی سرور آماده نیست.','error');
    $url='https://'.rtrim($domainhosts,'/').'/index.php'.($which==='bale'?'?platform=bale&secret='.rawurlencode($secret):'');
    if(v6_bot_request($origin,$key,'setWebhook',['url'=>$url,'secret_token'=>$secret])!==true){
        vp_audit('bot.'.$which.'.failed','setWebhook');vp_done('ثبت وب‌هوک تأیید نشد.','error');
    }
    if($cmd==='rotate')vb_dep_set($pdo,$which.'_bot_token',$key);
    vp_audit('bot.'.$which.'.'.$cmd,'webhook');
    vp_done('وب‌هوک '.$title.' ثبت شد.');
}
vp_head('اتصال ربات‌ها','bots','تغییر توکن برای همان ربات است. فعال‌سازی اولیهٔ هر پیام‌رسان روی سرور انجام می‌شود.');
?>
<div class="grid">
<?php foreach($platforms as $which=>[$title,$origin,$on]): ?>
<section class="card"><h3><?= $title ?> · <?= $on?'فعال':'غیرفعال' ?></h3>
<?php if($on): ?>
<form method="post"><?php vp_csrf() ?><input type="hidden" name="platform" value="<?= $which ?>">
<button class="btn btn-ghost" data-inline-check name="cmd" value="check">بررسی هویت و وب‌هوک</button></form>
<form method="post" onsubmit="return confirm('وب‌هوک روی دامنهٔ همین نصب ثبت شود؟')"><?php vp_csrf() ?>
<input type="hidden" name="platform" value="<?= $which ?>">
<label>رمز ورود مالک<input type="password" required name="password" autocomplete="current-password"></label>
<button name="cmd" value="hook" class="btn btn-ghost">ثبت دوبارهٔ وب‌هوک</button>
<label>توکن جایگزین<input name="key" type="password" dir="ltr" autocomplete="new-password"></label>
<button class="btn btn-primary" name="cmd" value="rotate">تأیید و تعویض توکن</button>
</form><?php endif ?></section><?php endforeach ?></div>
<?php vp_end(); ?>
