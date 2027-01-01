<?php
require __DIR__.'/inc/operations.php';
$exports=[
    'payments'=>['تراکنش‌ها','SELECT id_order,id_user,time,Payment_Method,price AS toman,payment_Status FROM Payment_report ORDER BY id DESC'],
    'users'=>['کاربران','SELECT id,username,agent,Balance,User_Status FROM user ORDER BY id'],
    'orders'=>['سفارش‌ها','SELECT id_invoice,id_user,time_sell,Service_location,name_product,price_product,status FROM invoice ORDER BY time_sell DESC'],
];
if(isset($_GET['export']) && isset($exports[$_GET['export']])){
    $key=$_GET['export'];
    vp_audit('export',$key);
    $st=db_query($pdo,$exports[$key][1]);
    if (class_exists('ZipArchive')) {
        require_once __DIR__.'/inc/xlsx.php';
        vp_excel($st,$key);
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$key.'.csv"');
    header('Cache-Control: no-store');
    $fp=fopen('php://output','wb');
    fwrite($fp,chr(239).chr(187).chr(191));
    $first=true;
    while ($row=$st->fetch(PDO::FETCH_ASSOC)) {
        if($first) fputcsv($fp,array_keys($row),',','"','');
        $first=false;
        fputcsv($fp,array_map(static function($v){
            $v=(string)$v;
            return preg_match('/^[\s\x00-\x20]*[=+@-]|^\d{16,}$/u',$v) ? "'".$v : $v;
        },$row),',','"','');
    }
    exit;
}
if($_SERVER['REQUEST_METHOD']==='POST' && vp_input('cmd')==='expense'){
    $month=vp_input('month');$amount=vp_input('amount');
    if(!preg_match('~^[0-9]{4}/(0[1-9]|1[0-2])$~D',$month) || !preg_match('/^[0-9]{1,15}$/D',$amount))
        vp_done('ماه یا هزینه معتبر نیست.','error');
    db_query($pdo,'REPLACE INTO vb_expenses(period,total,actor,changed) VALUES(?,?,?,?)',[$month,$amount,$actor['id_admin'],time()]);
    vp_audit('report.expense',$month);
    vp_done('مجموع هزینهٔ ماه ذخیره شد.');
}
$expenses=$pdo->query('SELECT period,total FROM vb_expenses')->fetchAll(PDO::FETCH_KEY_PAIR);
$monthly=($_GET['period']??'')==='month';
$width=$monthly?7:10;
$filter=is_string($_GET['method']??null)?$_GET['method']:'';
$methods=db_query($pdo,'SELECT DISTINCT Payment_Method FROM Payment_report ORDER BY Payment_Method')->fetchAll(PDO::FETCH_COLUMN);
$page=max(1,(int)($_GET['p']??1));
$rows=db_fetchAll($pdo,"SELECT SUBSTR(time,1,$width) AS bucket,Payment_Method,
COUNT(*) AS total,SUM(payment_Status='paid') AS paid,SUM(payment_Status='waiting') AS waiting,
SUM(payment_Status='reject') AS rejected,SUM(CASE WHEN payment_Status='paid' THEN price ELSE 0 END) AS amount
FROM Payment_report ".($filter!==''?'WHERE Payment_Method=? ':'')."GROUP BY bucket,Payment_Method ORDER BY bucket DESC,Payment_Method LIMIT 51 OFFSET ".(50*($page-1)),$filter!==''?[$filter]:[]);
vp_head('گزارش مالی','reports','بر اساس زمان ایجاد فاکتور و وضعیت فعلی آن. مبالغ پایه به تومان هستند و با گردش حساب بانکی تفاوت دارند.');
$sellers=db_fetchAll($pdo,"SELECT u.id,u.agent,COUNT(*) AS orders,SUM(p.price) AS total FROM user u JOIN Payment_report p ON u.id=p.id_user WHERE u.agent IN ('n','n2') AND p.payment_Status='paid' GROUP BY u.id,u.agent ORDER BY total DESC LIMIT 100");
$income=db_fetchAll($pdo,"SELECT SUBSTR(time,1,7) AS period,SUM(price) AS total FROM Payment_report WHERE payment_Status='paid' AND time IS NOT NULL GROUP BY SUBSTR(time,1,7) ORDER BY period DESC LIMIT 12");
?>
<?php if ($income): ?>
<section class="card"><h3>خالص دریافتی ماهانه</h3>
<p>دریافتی فاکتورهای پرداخت‌شده منهای هزینهٔ ثبت‌شدهٔ همان ماه، به تومان. هزینهٔ ثبت‌نشده صفر فرض نمی‌شود.</p>
<div class="ops-table" tabindex="0"><table><thead><tr><th>ماه</th><th>دریافتی</th><th>هزینه</th><th>خالص برآوردی</th></tr></thead><tbody>
<?php foreach($income as $item): $amount=$expenses[$item['period']]??null; ?>
<tr><td><?= ve($item['period']) ?></td><td><?= number_format($item['total']) ?></td><td><?= $amount===null?'—':number_format($amount) ?></td><td><?= $amount===null?'—':number_format($item['total']-$amount) ?></td></tr>
<?php endforeach ?></tbody></table></div>
<form method="post" onsubmit="return confirm('مجموع هزینهٔ ماه انتخابی جایگزین شود؟')"><?php vp_csrf() ?>
<label>ماه<select name="month"><?php foreach($income as $item): ?><option><?= ve($item['period']) ?></option><?php endforeach ?></select></label>
<label>مجموع هزینه (تومان)<input type="number" name="amount" min="0" required></label>
<button class="btn btn-primary" name="cmd" value="expense">ثبت هزینه</button></form></section>
<?php endif; ?>
<details class="card"><summary>پرداخت‌های نمایندگان فعلی · کل دوره</summary>
<div class="ops-table" tabindex="0" role="region" aria-label="جدول با پیمایش افقی"><table><tr><th>شناسه</th><th>گروه</th><th>تعداد پرداخت</th><th>مجموع تومان</th></tr>
<?php foreach($sellers as $seller): ?><tr><td><?= ve($seller['id']) ?></td><td><?= ve(user_role_label($seller['agent'])) ?></td><td><?= (int)$seller['orders'] ?></td><td><?= number_format($seller['total']) ?></td></tr><?php endforeach; ?></table></div>
<?php if(!$sellers)echo '<p>پرداختی ثبت نشده است.</p>'; ?></details>
<div class="card"><form method="get">
<label>بازه<select name="period"><option value="day">روزانه</option><option value="month" <?= $monthly?'selected':'' ?>>ماهانه</option></select></label>
<label>درگاه<select name="method"><option value="">همه</option><?php foreach($methods as $method): ?>
<option <?= $method===$filter?'selected':'' ?> value="<?= ve($method) ?>"><?= ve($method) ?></option><?php endforeach; ?></select></label>
<button class="btn btn-primary">نمایش</button></form>
<div class="bar">خروجی کامل <?= class_exists('ZipArchive')?'اکسل':'CSV' ?>
<?php foreach($exports as $k=>$entry): ?><a class="btn btn-ghost" href="?export=<?= $k ?>"><?= $entry[0] ?></a><?php endforeach; ?></div></div>
<div class="card"><div class="ops-table" tabindex="0" role="region" aria-label="جدول با پیمایش افقی"><table><thead><tr><th>تاریخ</th><th>روش</th><th>کل</th><th>پرداخت‌شده</th><th>منتظر</th><th>رد</th><th>مبلغ پرداخت‌شده (تومان)</th></tr></thead>
<tbody><?php foreach(array_slice($rows,0,50) as $r): ?><tr>
<td dir="ltr"><?= ve($r['bucket']) ?></td><td><?= ve($r['Payment_Method']) ?></td>
<?php foreach(['total','paid','waiting','rejected','amount'] as $key): ?><td><?= number_format((float)$r[$key]) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
<?php if(!$rows) echo '<p>تراکنشی ثبت نشده است.</p>'; ?>
<div class="bar"><?php foreach([-1=>'قبلی',1=>'بعدی'] as $i=>$label) if(($i<0 && $page>1)||($i>0 && count($rows)>50)): ?>
<a href="?<?= ve(http_build_query(['p'=>$page+$i,'period'=>$monthly?'month':'day','method'=>$filter])) ?>"><?= $label ?></a>
<?php endif; ?></div></div>
<?php vp_end();
