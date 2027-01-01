<?php
require_once __DIR__.'/inc/config.php';
require_auth();
require_once __DIR__.'/inc/icons.php';
header('Cache-Control: no-store');
$id=$_SESSION['v6_owner'];
function sec_html($v){return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$recovered=($_SESSION['recovered_until']??0)>time();
$enabled=db_count($pdo,'SELECT COUNT(*) FROM vb_mfa WHERE owner=?',[$id]);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf_check_post();
    $cmd=$_POST['cmd']??'';
    $ok=false;
    if($cmd==='others'||$cmd==='close'){
        $params=[$id,v6_token()];
        if($cmd==='close')$params[]=(string)($_POST['sid']??'');
        db_query($pdo,'DELETE FROM vb_sessions WHERE owner=? AND sid<>?'.($cmd==='close'?' AND sid=?':''),$params);
        $ok=true;
    }else{
        $pass=db_fetch($pdo,'SELECT password FROM admin WHERE id_admin=?',[$id])['password']??'';
        if(check_login_rate('security:'.$id) && password_verify((string)($_POST['password']??''),$pass)){
            $code=trim((string)($_POST['otp']??''));
            if(!$enabled && $cmd==='begin'){
                try{
                    v6_vault($id);
                    $_SESSION['setup']=['raw'=>random_bytes(20),'expires'=>time()+600];
                    $ok=true;
                }catch(Throwable $e){}
            }elseif(!$enabled && $cmd==='enable' && ($_SESSION['setup']['expires']??0)>time()){
                $raw=$_SESSION['setup']['raw'];
                $slot=v6_counter($raw,$code,time());
                if($slot>=0){
                    $recovery=bin2hex(random_bytes(12));
                    db_query($pdo,'INSERT INTO vb_mfa(owner,sealed,slot,recovery) VALUES(?,?,?,?)',[$id,v6_seal($id,$raw),$slot,hash('sha256',$recovery)]);
                    unset($_SESSION['setup']);
                    $_SESSION['backup_code']=$recovery;
                    $ok=true;
                }
            }elseif($enabled && $cmd==='disable' && ($recovered || v6_second($pdo,$id,$code))){
                unset($_SESSION['recovered_until']);
                db_query($pdo,'DELETE FROM vb_mfa WHERE owner=?',[$id]);
                $ok=true;
            }
            if($ok && $cmd!=='begin')db_query($pdo,'DELETE FROM vb_sessions WHERE owner=? AND sid<>?',[$id,v6_token()]);
        }
    }
    db_query($pdo,'INSERT INTO vb_panel_log(actor,event,reference,created) VALUES(?,?,?,?)',[$id,$ok?'security.'.$cmd:'security.failed','web',time()]);
    flash($ok?'success':'error',$ok?'درخواست انجام شد.':'رمز، کد و زمان گوشی را بررسی کنید. فعال‌سازی به افزونهٔ Sodium نیاز دارد.');
    header('Location: security.php',true,303);exit;
}
$pageTitle='امنیت حساب';$activeNav='security';
include __DIR__.'/inc/layout_head.php';
$setup=!$enabled && ($_SESSION['setup']['expires']??0)>time();
?>
<section class="card" style="margin-bottom:16px"><div class="card-body">
<h3>ورود دومرحله‌ای · <?= $enabled?'فعال':'غیرفعال' ?></h3>
<?php if(isset($_SESSION['backup_code'])): ?>
<p>کد بازیابی یک‌بارمصرف را همین حالا در جای امن ذخیره کنید. این کد فقط یک بار نمایش داده می‌شود.</p>
<code dir="ltr"><?= sec_html($_SESSION['backup_code']) ?></code>
<?php unset($_SESSION['backup_code']); endif ?>
<?php if($setup): ?><p>در برنامهٔ رمزساز، حساب زمان‌محور با کلید زیر بسازید. برای تأیید، رمز ورود و کد شش‌رقمی را وارد کنید.</p>
<code style="overflow-wrap:anywhere" dir="ltr"><?= v6_base32($_SESSION['setup']['raw']) ?></code>
<?php endif ?>
<form method="post" style="display:grid;gap:12px;max-width:440px;margin:14px 0">
<input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
<label>رمز ورود<input type="password" class="input" name="password" required autocomplete="current-password"></label>
<?php if($recovered): ?><p>کد بازیابی مصرف شد. تا پنج دقیقه پس از ورود، با رمز حساب ورود دومرحله‌ای را غیرفعال کنید و دوباره آن را راه‌اندازی کنید.</p>
<?php elseif($enabled||$setup): ?><label>کد رمزساز یا بازیابی<input class="input" name="otp" dir="ltr" autocomplete="one-time-code" required></label><?php endif ?>
<button class="btn btn-primary" name="cmd" value="<?= $enabled?'disable':($setup?'enable':'begin') ?>"><?= $enabled?'غیرفعال کردن ورود دومرحله‌ای':($setup?'تأیید و فعال‌سازی':'راه‌اندازی رمزساز') ?></button>
<a href="settings.php?tab=security">تغییر رمز ورود</a></form></div></section>
<section class="card" style="margin-bottom:16px"><div class="card-body"><h3>نشست‌های فعال · آخرین فعالیت</h3>
<?php foreach(db_fetchAll($pdo,'SELECT * FROM vb_sessions WHERE owner=? AND seen>? ORDER BY seen DESC',[$id,time()-2592000]) as $r): ?>
<form data-list-item data-sort-labels="دستگاه|آخرین فعالیت" data-k0="<?= htmlspecialchars((string)($r['client']??''),ENT_QUOTES) ?>" data-k1="<?= htmlspecialchars((string)($r['seen']??''),ENT_QUOTES) ?>" method="post" style="display:flex;gap:12px;flex-wrap:wrap;margin:12px 0">
<input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
<bdi><?= sec_html($r['client']) ?></bdi><bdi><?= safe_date($r['seen'],'Y/m/d H:i') ?></bdi>
<?php if($r['sid']===v6_token()): ?>این دستگاه<?php else: ?>
<input type="hidden" name="sid" value="<?= sec_html($r['sid']) ?>"><button class="btn btn-ghost" name="cmd" value="close">خروج</button><?php endif ?></form>
<?php endforeach ?>
<form method="post"><input type="hidden" name="_csrf" value="<?= csrf_token() ?>"><button class="btn btn-primary" name="cmd" value="others">خروج از دستگاه‌های دیگر</button></form></div></section>
<?php include __DIR__.'/inc/layout_foot.php';
