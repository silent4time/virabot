<?php
require __DIR__.'/inc/operations.php';
$base=require __DIR__.'/../lang/fa.php';
$items=array_column($base['bottext']['items'],'label','key');
$raw=db_fetch($pdo,'SELECT text_edit FROM setting LIMIT 1')['text_edit']??'';
$map=json_decode($raw,true);
if($raw!=='' && !is_array($map)) {
    http_response_code(409);
    exit('ساختار متن‌های فعلی معتبر نیست. پیش از ویرایش نسخهٔ پشتیبان را بررسی کنید.');
}
$map=$map??[];
if($_SERVER['REQUEST_METHOD']==='POST'){
    $key=vp_input('key');
    if(!isset($items[$key]))vp_done('متن ناشناخته است.','error');
    [$group,$item]=explode('.',$key,2);
    $value=vp_input('body');
    if(vp_input('action')==='reset')unset($map['fa'][$group][$item]);
    else{
        $slots=static function($str){preg_match_all('/\{[\w.]+\}|%(?:\d+\$)?[sdf]/',$str,$m);sort($m[0]);return $m[0];};
        if(!$value||mb_strlen($value)>4000||$slots($value)!==$slots($base[$group][$item]??''))vp_done('متن و متغیرهای نسخهٔ اصلی را بررسی کنید.','error');
        $map['fa'][$group][$item]=$value;
    }
    $st=db_query($pdo,"UPDATE setting SET text_edit=? WHERE COALESCE(text_edit,'')=?",[json_encode($map,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$raw]);
    if(!$st->rowCount())vp_done('تغییری ثبت نشد. مقدار فعلی را بررسی کنید.','warning');
    vp_audit('message.edit',$key);
    vp_done('متن فارسی ذخیره شد.');
}
vp_head('متن‌های ربات','messages','متغیرهای داخل آکولاد و جای‌نگهدارها را حفظ کنید. متن‌ها در تلگرام و بله مشترک هستند.');
?>
<a href="keyboard.php">ویرایش چیدمان کیبورد</a>
<?php foreach($items as $key=>$label): [$group,$item]=explode('.',$key,2); ?>
<details class="card"><summary><?= ve($label) ?><?= isset($map['fa'][$group][$item])?' · سفارشی':'' ?></summary>
<form method="post"><?php vp_csrf(); ?><input type="hidden" name="key" value="<?= ve($key) ?>">
<label style="width:100%">متن فعلی<textarea name="body" maxlength="4000" rows="5"><?= ve($map['fa'][$group][$item]??$base[$group][$item]??'') ?></textarea></label>
<button class="btn btn-primary" name="action" value="save">ذخیره</button>
<button class="btn btn-ghost" name="action" value="reset" onclick="return confirm('متن اصلی بازیابی شود؟')">بازیابی پیش‌فرض</button></form></details>
<?php endforeach;vp_end();
