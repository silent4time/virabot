<?php
$days=[];
$today=new DateTimeImmutable('today',new DateTimeZone(getBotTimezone()));
for($i=6;$i>=0;$i--){
    $key=bot_date('Y/m/d',$today->modify("-$i days")->getTimestamp());
    $days[$key]=['n'=>0,'total'=>0];
}
foreach(db_fetchAll($pdo,"SELECT SUBSTR(time,1,10) AS day_key,COUNT(*) AS n,SUM(price) AS total FROM Payment_report
    WHERE payment_Status='paid' AND time>=? GROUP BY SUBSTR(time,1,10)",[array_key_first($days)]) as $day){
    if(isset($days[$day['day_key']])) $days[$day['day_key']]=$day;
}
$top=max(1,max(array_column($days,'total')));
?>
<section class="card fade-up" style="margin:16px 0">
<div class="card-head"><strong>فاکتورهای پرداخت‌شده در هفت روز اخیر</strong>
<a href="reports.php"><?= number_format(array_sum(array_column($days,'total'))) ?> تومان</a></div>
<div class="card-body" style="overflow:auto">
<div style="display:grid;grid-template-columns:repeat(7,1fr);min-width:640px;gap:8px;text-align:center">
<?php foreach($days as $key=>$day): ?>
<div>
<div dir="ltr" style="font-size:12px"><?= number_format((float)$day['total']) ?></div>
<div style="height:112px;display:flex;align-items:end;justify-content:center;border-bottom:1px solid #98733366;margin:8px 0">
<div style="height:<?= round(100*$day['total']/$top,2) ?>%;width:46%;border-radius:8px 8px 0 0;background:linear-gradient(#f7cf4e,#b78020)"></div></div>
<b dir="ltr"><?= htmlspecialchars(substr($key,-5)) ?></b>
<div><?= (int)$day['n'] ?> فاکتور</div>
</div>
<?php endforeach; ?></div></div></section>
