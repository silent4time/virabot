<?php
require __DIR__.'/inc/operations.php';
require_once __DIR__.'/../botapi.php';
$roles=['support'=>'پشتیبان','Seller'=>'فروشنده','administrator'=>'مدیر اصلی'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    $cmd=vp_input('cmd');$id=vp_input('id');$role=vp_input('role');
    $invalid='ورودی نامعتبر است یا مورد انتخاب‌شده وجود ندارد.';
    try{
        $pdo->beginTransaction();
        switch($cmd){
            case 'invite':
                $login=vp_input('login');
                $password=vp_input('password');
                if(!isSameAdminIdentity($adminnumber,$actor['id_admin']) || !isset($roles[$role])
                   || !preg_match('/^[1-9][0-9]{3,18}$/D',$id) || !preg_match('/^[A-Za-z0-9_.-]{4,64}$/D',$login)
                   || strlen($password)<12 || strlen($password)>72
                   || !db_count($pdo,'SELECT COUNT(*) FROM user WHERE id=?',[$id])
                   || db_count($pdo,'SELECT COUNT(*) FROM admin WHERE id_admin=? OR username=?',[$id,$login]))throw new InvalidArgumentException();
                db_query($pdo,'INSERT INTO admin(id_admin,username,password,rule) VALUES (?,?,?,?)',[$id,$login,password_hash($password,PASSWORD_DEFAULT),$role]);
                break;
            case 'remove':
                if(!isSameAdminIdentity($adminnumber,$actor['id_admin']) || isSameAdminIdentity($adminnumber,$id)
                    || !preg_match('/^[1-9][0-9]{3,18}$/D',$id))throw new InvalidArgumentException();
                db_query($pdo,'DELETE FROM vb_sessions WHERE owner=?',[$id]);
                db_query($pdo,'DELETE FROM vb_mfa WHERE owner=?',[$id]);
                db_query($pdo,'DELETE FROM admin WHERE id_admin=? AND id_admin<>?',[$id,$actor['id_admin']]);
                break;
            case 'admin':
                if(!isSameAdminIdentity($adminnumber,$actor['id_admin']) || isSameAdminIdentity($adminnumber,$id))throw new InvalidArgumentException();
                if(!isset($roles[$role]) || $id===(string)$actor['id_admin'] || !db_count($pdo,'SELECT COUNT(*) FROM admin WHERE id_admin=? AND id_admin<>?',[$id,$actor['id_admin']]))throw new InvalidArgumentException();
                db_query($pdo,'UPDATE admin SET rule=? WHERE id_admin=?',[$role,$id]);
                break;
            case 'agent':
                if(!in_array($role,['n','n2','f'],true)||!db_count($pdo,'SELECT COUNT(*) FROM user WHERE id=?',[$id]))throw new InvalidArgumentException();
                db_query($pdo,'UPDATE user SET agent=? WHERE id=?',[$role,$id]);
                if($role==='n2' && vp_input('credit')!==''){
                    if(!preg_match('/^\d{1,12}$/D',vp_input('credit')))throw new InvalidArgumentException();
                    db_query($pdo,'UPDATE user SET maxbuyagent=? WHERE id=?',[vp_input('credit'),$id]);
                }
                break;
            case 'category':
                if(!preg_match('/^[\pL\pN ._-]{1,80}$/uD',$id) || !virabot_ensure_category($id)) throw new InvalidArgumentException();
                break;
            case 'discount':
                $pct=filter_var(vp_input('pct'),FILTER_VALIDATE_INT);
                $limit=filter_var(vp_input('limit'),FILTER_VALIDATE_INT);
                $days=filter_var(vp_input('days'),FILTER_VALIDATE_INT);
                if(!preg_match('/^[a-zA-Z0-9_-]{3,40}$/D',$id)||$pct<1||$pct>100||$limit<1||$limit>1000000||$days<1||$days>3650||db_count($pdo,'SELECT COUNT(*) FROM DiscountSell WHERE codeDiscount=?',[$id]))throw new InvalidArgumentException();
                db_query($pdo,"INSERT INTO DiscountSell (codeDiscount,usedDiscount,price,limitDiscount,agent,usefirst,useuser,code_panel,code_product,time,type) VALUES (?,0,?,?,'allusers',0,1,'/all','all',?,'all')",[$id,$pct,$limit,time()+86400*$days]);
                break;
            case 'expire':
                db_query($pdo,'UPDATE DiscountSell SET time=? WHERE codeDiscount=?',[time()-1,$id]);
                break;
            default: throw new InvalidArgumentException();
        }
        vp_audit('manage.'.$cmd,$id);
        $pdo->commit();
        vp_done('تغییر ثبت شد.');
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        vp_done($e instanceof InvalidArgumentException?$invalid:'ذخیره انجام نشد.','error');
    }
}
vp_head('مدیران و فروش','team','نقش‌ها از جدول مشترک ربات خوانده می‌شوند. تغییر نقش مدیر اصلی، دسترسی به تنظیمات مالی را هم تغییر می‌دهد.');
?>
<div class="card"><h3>دسترسی مدیران</h3>
<?php $isPrimary=isSameAdminIdentity($adminnumber,$actor['id_admin']); if($isPrimary): ?>
<details><summary>افزودن مدیر</summary>
<form method="post" onsubmit="return confirm('دسترسی مدیریت به این کاربر داده شود؟')"><?php vp_csrf(); ?>
<label>شناسهٔ کاربر موجود<input name="id" required inputmode="numeric"></label>
<label>نام ورود لاتین<input name="login" required minlength="4" maxlength="64" autocomplete="off"></label>
<label>رمز جدید (حداقل ۱۲ نویسه)<input name="password" type="password" required minlength="12" autocomplete="new-password"></label>
<label>سطح دسترسی<select name="role"><?php foreach($roles as $k=>$v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
<button name="cmd" value="invite" class="btn btn-primary">افزودن</button></form></details>
<?php else: ?>مدیریت دسترسی‌ها فقط برای مالک ربات فعال است.<?php endif; ?>
<?php foreach(db_fetchAll($pdo,'SELECT id_admin,username,rule FROM admin') as $a): ?>
<form method="post" onsubmit="return confirm('سطح دسترسی این مدیر تغییر کند؟')"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= ve($a['id_admin']) ?>">
<label><?= ve($a['username'].' · '.$a['id_admin']) ?>
<select name="role"><?php foreach($roles as $k=>$v): ?><option value="<?= $k ?>" <?= $k===$a['rule']?'selected':'' ?>><?= $v ?></option><?php endforeach; ?></select></label>
<?php if($isPrimary && !isSameAdminIdentity($adminnumber,$a['id_admin'])): ?><button class="btn btn-ghost" name="cmd" value="admin">ثبت نقش</button>
<button class="btn btn-ghost" name="cmd" value="remove" onclick="return confirm('حساب مدیریت حذف شود؟ حساب کاربری باقی می‌ماند.')">حذف مدیر</button><?php endif; ?></form>
<?php endforeach; ?></div>
<div class="card"><h3>نمایندگان</h3>
<form method="post" onsubmit="return confirm('گروه قیمت این کاربر تغییر کند؟')"><?php vp_csrf(); ?>
<label>شناسه کاربر<input name="id" required dir="ltr"></label><label>گروه قیمت<select name="role"><option value="n">نماینده</option><option value="n2">نماینده پیشرفته</option><option value="f">کاربر عادی</option></select></label>
<label>سقف اعتبار نماینده پیشرفته (تومان)<input name="credit" type="number" min="0" placeholder="خالی = بدون تغییر"></label>
<button class="btn btn-primary" name="cmd" value="agent">ثبت گروه</button>
<a href="network.php">تعرفه و محدودیت هر پنل</a><a href="product.php">محصولات و قیمت گروه‌ها</a><a href="users.php?status=block">کاربران مسدود</a></form>
<div class="ops-table" tabindex="0" role="region" aria-label="جدول با پیمایش افقی"><table><tr><th>شناسه</th><th>نام</th><th>گروه</th></tr>
<?php foreach(db_fetchAll($pdo,"SELECT id,username,agent FROM user WHERE agent IN ('n','n2') ORDER BY id LIMIT 100") as $u): ?>
<tr><td><?= ve($u['id']) ?></td><td><?= ve($u['username']) ?></td><td><?= ve(user_role_label($u['agent'])) ?></td></tr><?php endforeach; ?></table></div></div>
<div class="card"><h3>دسته‌بندی محصولات</h3><div class="bar">
<?php foreach(db_fetchAll($pdo,'SELECT remark FROM category ORDER BY remark') as $c): ?><span><?= ve($c['remark']) ?></span><?php endforeach; ?></div>
<form method="post"><?php vp_csrf(); ?><label>دستهٔ جدید<input name="id" required></label><button class="btn btn-primary" name="cmd" value="category">افزودن</button></form></div>
<div class="card"><h3>تخفیف خرید و تمدید</h3>همهٔ محصولات و کاربران، یک بار برای هر نفر
<form method="post"><?php vp_csrf(); ?><label>کد<input name="id" dir="ltr" required pattern="[A-Za-z0-9_\-]{3,40}"></label>
<?php foreach(['pct'=>['درصد',100],'limit'=>['سقف استفاده',1000000],'days'=>['اعتبار روز',3650]] as $k=>[$label,$max]): ?>
<label><?= $label ?><input type="number" required name="<?= $k ?>" min="1" max="<?= $max ?>"></label><?php endforeach; ?>
<button name="cmd" value="discount" class="btn btn-primary">ایجاد</button></form>
<?php foreach(db_fetchAll($pdo,'SELECT codeDiscount,price,limitDiscount,usedDiscount,time FROM DiscountSell ORDER BY id DESC LIMIT 100') as $d): ?>
<form method="post" onsubmit="return confirm('این کد منقضی شود؟')"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= ve($d['codeDiscount']) ?>">
<?= ve($d['codeDiscount'].' · '.$d['price'].'٪ · '.$d['usedDiscount'].' از '.$d['limitDiscount']) ?>
<?php if($d['time'] && (int)$d['time']<=time()): ?>منقضی<?php else: ?><button name="cmd" value="expire" class="btn btn-ghost">پایان اعتبار</button><?php endif; ?></form>
<?php endforeach; ?></div><?php vp_end();
