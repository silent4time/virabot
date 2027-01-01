<?php
require __DIR__.'/inc/operations.php';
if($_SERVER['REQUEST_METHOD']==='POST'){
    $cmd=vp_input('cmd');$id=vp_input('id');$role=vp_input('role');
    $invalid='ورودی نامعتبر است یا مورد انتخاب‌شده وجود ندارد.';
    try{
        $pdo->beginTransaction();
        switch($cmd){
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
vp_head('مدیریت تخفیف‌ها','discounts','ایجاد و پایان اعتبار کدهای تخفیف');
?>
<div class="card"><h3>تخفیف خرید و تمدید</h3>همهٔ محصولات و کاربران، یک بار برای هر نفر
<form method="post"><?php vp_csrf(); ?><label>کد<input name="id" dir="ltr" required pattern="[A-Za-z0-9_\-]{3,40}"></label>
<?php foreach(['pct'=>['درصد',100],'limit'=>['سقف استفاده',1000000],'days'=>['اعتبار روز',3650]] as $k=>[$label,$max]): ?>
<label><?= $label ?><input type="number" required name="<?= $k ?>" min="1" max="<?= $max ?>"></label><?php endforeach; ?>
<button name="cmd" value="discount" class="btn btn-primary">ایجاد</button></form>
<?php foreach(db_fetchAll($pdo,'SELECT codeDiscount,price,limitDiscount,usedDiscount,time FROM DiscountSell ORDER BY id DESC LIMIT 100') as $d): ?>
<form data-list-item data-sort-labels="کد|درصد|استفاده|اعتبار" data-k0="<?= htmlspecialchars((string)($d['codeDiscount']??''),ENT_QUOTES) ?>" data-k1="<?= htmlspecialchars((string)($d['price']??''),ENT_QUOTES) ?>" data-k2="<?= htmlspecialchars((string)($d['usedDiscount']??''),ENT_QUOTES) ?>" data-k3="<?= htmlspecialchars((string)($d['time']??''),ENT_QUOTES) ?>" method="post" onsubmit="return confirm('این کد منقضی شود؟')"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= ve($d['codeDiscount']) ?>">
<?= ve($d['codeDiscount'].' · '.$d['price'].'٪ · '.$d['usedDiscount'].' از '.$d['limitDiscount']) ?>
<?php if($d['time'] && (int)$d['time']<=time()): ?>منقضی<?php else: ?><button name="cmd" value="expire" class="btn btn-ghost">پایان اعتبار</button><?php endif; ?></form>
<?php endforeach; ?></div><?php vp_end();
