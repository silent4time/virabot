<?php
$period=(int)($_GET['days']??7);
if(!in_array($period,[7,14,30],true))$period=7;
$series=[];
$clock=new DateTimeImmutable('today',new DateTimeZone(getBotTimezone()));
for($i=2*$period-1;$i>=0;$i--){
    $date=bot_date('Y/m/d',$clock->modify("-$i days")->getTimestamp());
    $series[$date]=['n'=>0,'total'=>0];
}
foreach(db_fetchAll($pdo,"SELECT SUBSTR(time,1,10) AS d,COUNT(*) AS n,SUM(price) AS total FROM Payment_report WHERE payment_Status='paid' AND (time BETWEEN ? AND ? OR time BETWEEN ? AND ?) GROUP BY SUBSTR(time,1,10)",[array_key_first($series),array_key_last($series).' 23:59:59',$clock->modify('-'.(2*$period-1).' days')->format('Y/m/d'),$clock->format('Y/m/d').' 23:59:59']) as $day){
    $key=safe_date($day['d']);
    if(isset($series[$key])){
        foreach(['total','n'] as $col)$series[$key][$col]+=$day[$col];
    }
}
$start=$clock->modify('-'.(2*$period-1).' days')->getTimestamp();
$middle=$clock->modify('-'.($period-1).' days')->getTimestamp();
$growth=db_fetch($pdo,'SELECT SUM(CASE WHEN register>=? THEN 1 ELSE 0 END) AS recent_count,SUM(CASE WHEN register<? THEN 1 ELSE 0 END) AS prev_count FROM user WHERE register>=?',[$middle,$middle,$start]);
$previous=array_slice($series,0,$period,true);
$recent=array_slice($series,$period,null,true);
?>
<style>
.trends{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(310px,100%),1fr));gap:14px;margin-block:14px}
.trends article{padding:16px;min-width:0;margin:0}
.vbars{display:flex;gap:4px;height:130px;align-items:stretch;direction:ltr;margin:12px 0}
.vbars button{border:0;flex:1;min-width:0;cursor:pointer;border-radius:5px;background:linear-gradient(to top,var(--ink) var(--fill),#85858512 var(--fill));padding:0}
.vbars button:hover,.vbars button:focus-visible{outline:2px solid var(--ink)}
.v6bar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:10px 0}.v6bar input{flex:1;min-width:140px}
@media(max-width:540px){.v6bar .input{flex-basis:100%}.v6bar span{flex-basis:100%}}</style>
<?php if($navOwner): ?><form action="search.php" class="v6bar"><input class="input" name="q" minlength="2" required placeholder="نام کاربر، شناسه، سفارش یا سرویس…" aria-label="جست‌وجوی سراسری"><button class="btn btn-primary">جست‌وجو</button><a href="events.php" class="btn btn-ghost">مرکز اعلان‌ها</a></form><?php endif ?>
<nav class="v6bar" aria-label="دوره گزارش"><?php foreach([7,14,30] as $n): ?><a class="btn <?= $period===$n?'btn-primary':'btn-ghost' ?>" href="?days=<?= $n ?>"><?= $n ?> روز</a><?php endforeach ?><span>کاربران جدید <?= number_format((int)$growth['recent_count']) ?> · دورهٔ قبل <?= number_format((int)$growth['prev_count']) ?></span></nav>
<div class="trends">
<?php foreach(['total'=>'دریافتی (تومان)','n'=>'تعداد فاکتورهای پرداخت‌شده'] as $metric=>$title):
$sum=array_sum(array_column($recent,$metric));$before=array_sum(array_column($previous,$metric));
$peak=max(1,max(array_column($recent,$metric))); ?>
<article class="card" style="--ink:<?= $metric==='total'?'#e7b635':'#39ae96' ?>">
<h3><?= $title ?></h3><strong style="font-size:1.45rem"><?= number_format($sum) ?></strong>
<p>دورهٔ قبل <?= number_format($before) ?> · <?= $before?sprintf('%+.1f%%',100*($sum-$before)/$before):'بدون مبنای مقایسه' ?></p>
<div class="vbars"><?php foreach($recent as $date=>$v): ?>
<button type="button" style="--fill:<?= round(100*$v[$metric]/$peak,2) ?>%" aria-label="<?= htmlspecialchars($date.' · '.number_format($v[$metric])) ?>"></button>
<?php endforeach ?></div><div dir="ltr" style="display:flex;justify-content:space-between;font-size:.8rem"><span><?= htmlspecialchars(array_key_first($recent)) ?></span><span><?= htmlspecialchars(array_key_last($recent)) ?></span></div>
<output aria-live="polite"><?= $sum?'برای دیدن رقم روز، ستون را انتخاب کنید.':'در این دوره پرداختی ثبت نشده است.' ?></output>
</article><?php endforeach ?></div>
<script>
document.querySelectorAll('.vbars button').forEach(btn=>{
 const show=()=>btn.closest('article').querySelector('output').textContent=btn.getAttribute('aria-label');
 ['click','focus','mouseenter'].forEach(e=>btn.addEventListener(e,show));
});
</script>
