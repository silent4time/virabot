<?php
require __DIR__.'/inc/operations.php';

if($_SERVER['REQUEST_METHOD']==='POST'){
    $cmd=vp_input('cmd');
    $id=(int)vp_input('id');
    try {
        $pdo->beginTransaction();
        $rows=db_fetchAll($pdo,'SELECT id,remark FROM category ORDER BY id'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''));
        $names=array_column($rows,'remark','id');
        $old=$names[$id]??null;
        if($cmd!=='create' && $old===null)throw new InvalidArgumentException('دسته پیدا نشد.');
        if($cmd==='create' || $cmd==='save'){
            $name=vp_input('remark');
            $pos=vp_input('position');
            $enabled=isset($_POST['enabled'])?1:0;
            if(!preg_match('/^\d{1,6}$/D',$pos))throw new InvalidArgumentException('ترتیب باید بین صفر و ۹۹۹۹۹۹ باشد.');
            if($cmd==='create'||$name!==$old){
                if(!preg_match('/^[\pL\pN\x{200C} ()._-]{1,80}$/uD',$name)||in_array($name,['سایر','__other__','0'],true))
                    throw new InvalidArgumentException('نام معتبر با حداکثر ۸۰ حرف انتخاب کنید. نام سایر رزرو شده است.');
                if(db_count($pdo,'SELECT COUNT(*) FROM category WHERE LOWER(remark)=LOWER(?) AND id<>?',[$name,$cmd==='create'?0:$id]))throw new InvalidArgumentException('این نام قبلاً ثبت شده است.');
            }
            if($cmd==='create'){
                db_query($pdo,'INSERT INTO category(remark,vb_position,vb_enabled) VALUES(?,?,?)',[$name,$pos,$enabled]);
                $id=$pdo->lastInsertId();
            }else{
                db_query($pdo,'UPDATE category SET remark=?,vb_position=?,vb_enabled=? WHERE id=?',[$name,$pos,$enabled,$id]);
                if($old!==$name){
                    db_query($pdo,'UPDATE product SET category=? WHERE category=?',[$name,$old]);
                    db_query($pdo,'UPDATE marzban_panel SET default_category=? WHERE default_category=?',[$name,$old]);
                }
            }
        }elseif($cmd==='move'){
            $dest=(int)vp_input('destination');
            if(!isset($names[$dest])||$dest===$id)throw new InvalidArgumentException('دستهٔ مقصد را انتخاب کنید.');
            db_query($pdo,'UPDATE product SET category=? WHERE category=?',[$names[$dest],$old]);
        }elseif($cmd==='delete'){
            if(db_count($pdo,'SELECT COUNT(*) FROM product WHERE category=?',[$old]))throw new InvalidArgumentException('ابتدا محصولات این دسته را منتقل کنید.');
            db_query($pdo,'UPDATE marzban_panel SET default_category=NULL WHERE default_category=?',[$old]);
            db_query($pdo,'DELETE FROM category WHERE id=?',[$id]);
        }else throw new InvalidArgumentException('عملیات نامعتبر است.');
        vp_audit('category.'.$cmd,(string)$id);
        $pdo->commit();
        vp_done('تغییرات دسته‌بندی ذخیره شد.');
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        vp_done($e instanceof InvalidArgumentException?$e->getMessage():'ذخیره انجام نشد.','error');
    }
}
$rows=db_fetchAll($pdo,'SELECT c.*, (SELECT COUNT(*) FROM product p WHERE p.category=c.remark) AS total FROM category c ORDER BY vb_position,remark');
vp_head('مدیریت دسته‌بندی‌ها','categories','عدد کوچک‌تر بالاتر نمایش داده می‌شود. دستهٔ غیرفعال در فهرست خرید ربات نمایش داده نمی‌شود.');
foreach(array_merge([['id'=>0,'remark'=>'','vb_enabled'=>1,'vb_position'=>0,'total'=>0]],$rows) as $row):
$id=(int)$row['id']; ?>
<section <?php if($id): ?> data-list-item data-sort-labels="دسته|تعداد محصولات|ترتیب|وضعیت" data-k0="<?= htmlspecialchars((string)($row['remark']??''),ENT_QUOTES) ?>" data-k1="<?= htmlspecialchars((string)($row['total']??''),ENT_QUOTES) ?>" data-k2="<?= htmlspecialchars((string)($row['vb_position']??''),ENT_QUOTES) ?>" data-k3="<?= htmlspecialchars((string)($row['vb_enabled']??''),ENT_QUOTES) ?>" <?php endif; ?> class="card">
<h3><?= $id?ve($row['remark']):'افزودن دسته' ?></h3>
<?php if($id): ?><a href="product.php?category=<?= $id ?>"><?= (int)$row['total'] ?> محصول</a><?php endif; ?>
<form method="post"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= $id ?>">
<label>نام دسته<input name="remark" required value="<?= ve($row['remark']) ?>"></label>
<label>ترتیب<input name="position" type="number" min="0" max="999999" required value="<?= (int)$row['vb_position'] ?>"></label>
<label>فعال<input type="checkbox" name="enabled" <?= $row['vb_enabled']?'checked':'' ?>></label>
<button class="btn btn-primary" name="cmd" value="<?= $id?'save':'create' ?>"><?= $id?'ذخیره':'افزودن' ?></button>
<?php if($id&&!$row['total']): ?><button class="btn btn-ghost" name="cmd" value="delete" formnovalidate onclick="return confirm('دسته حذف و از پیش‌فرض پنل‌ها پاک شود؟')">حذف</button><?php endif; ?>
</form>
<?php if($row['total']&&count($rows)>1): ?>
<form method="post" onsubmit="return confirm('همهٔ محصولات این دسته منتقل شوند؟')"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= $id ?>">
<label>مقصد<select name="destination" required><option value="">انتخاب دسته</option>
<?php foreach($rows as $other)if($other['id']!=$id): ?><option value="<?= (int)$other['id'] ?>"><?= ve($other['remark']) ?></option><?php endif; ?>
</select></label><button class="btn btn-ghost" name="cmd" value="move">انتقال همهٔ محصولات</button></form>
<?php endif; ?></section>
<?php endforeach; vp_end();
