<?php
require __DIR__.'/inc/operations.php';
header('Cache-Control: no-store');
$q=mb_substr(trim((string)($_GET['q']??'')),0,80);
vp_head('جست‌وجوی سراسری','search','شناسه، نام کاربری، شماره سفارش یا نام محصول را وارد کنید.');
?>
<form method="get" class="card"><label style="flex:1">جست‌وجو<input name="q" autofocus minlength="2" maxlength="80" required value="<?= ve($q) ?>"></label><button class="btn btn-primary">جست‌وجو</button></form>
<?php
if(mb_strlen($q)>=2){
    $like='%'.strtr($q,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
    foreach([
        ['کاربران','user',['id','username','agent'],'user'],
        ['سفارش‌ها','invoice',['id_invoice','id_user','username','name_product','status'],'invoice'],
        ['سرویس‌ها','service_other',['id','id_user','username','type','status'],'service'],
        ['تراکنش‌ها','Payment_report',['id_order','id_user','Payment_Method','payment_Status'],'payment']
    ] as [$title,$table,$fields,$route]){
        $where=implode(' OR ',array_map(fn($f)=>"$f LIKE ? ESCAPE '!'",array_slice($fields,0,-1)));
        $rows=db_fetchAll($pdo,'SELECT '.implode(',',$fields)." FROM $table WHERE $where ORDER BY ".$fields[0].' DESC LIMIT 20',array_fill(0,count($fields)-1,$like));
        echo '<section class="card"><h3>'.$title.'</h3>';
        if(!$rows)echo '<p>نتیجه‌ای پیدا نشد.</p>';
        foreach($rows as $r){
            $values=array_map(fn($k)=>$r[$k]??'', $fields);
            $url=$route==='user'?'user.php?id='.(int)$values[0]:$route.'.php?q='.rawurlencode($values[1]);
            echo '<p><a href="'.ve($url).'">'.ve(implode(' · ',$values)).'</a></p>';
        }
        echo '</section>';
    }
}
vp_end();
