<?php
require __DIR__.'/inc/operations.php';
$owner=$actor['id_admin'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf_check_post();
    $last=min((int)vp_input('last'),db_count($pdo,'SELECT MAX(id) FROM vb_panel_log'));
    if($last>0){
        $sql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'ON DUPLICATE KEY UPDATE last_id=GREATEST(last_id,VALUES(last_id))':'ON CONFLICT(owner) DO UPDATE SET last_id=MAX(last_id,excluded.last_id)';
        db_query($pdo,'INSERT INTO vb_read_events(owner,last_id) VALUES (?,?) '.$sql,[$owner,$last]);
    }
    vp_done('اعلان‌های قبلی خوانده شدند.');
}
$seen=db_count($pdo,'SELECT last_id FROM vb_read_events WHERE owner=?',[$owner]);
$last=db_count($pdo,'SELECT MAX(id) FROM vb_panel_log');
$pending=db_count($pdo,"SELECT COUNT(*) FROM Payment_report WHERE payment_Status='waiting'");
$page=max(1,min(100000,(int)($_GET['p']??1)));
$filters=['all'=>'همه','unread'=>'خوانده‌نشده','error'=>'خطاها','web'=>'وب','telegram'=>'تلگرام','bale'=>'بله'];
$mode=$_GET['mode']??'all';
$clauses=[];$params=[];
if($mode==='unread'){$clauses[]='id>?';$params[]=$seen;}
if($mode==='error')$clauses[]="(event LIKE '%failed%' OR event LIKE '%error%' OR event LIKE '%limited%')";
if(in_array($mode,['telegram','bale'],true)){$clauses[]='event LIKE ?';$params[]=$mode.'.%';}
if($mode==='web')$clauses[]="event NOT LIKE 'bale.%' AND event NOT LIKE 'telegram.%'";
$q=mb_substr(trim((string)($_GET['q']??'')),0,100);
if($q!==''){$clauses[]='(actor LIKE ? OR event LIKE ? OR reference LIKE ?)';array_push($params,...array_fill(0,3,"%$q%"));}
foreach(['from'=>'>=','to'=>'<='] as $key=>$op){
    $value=$_GET[$key]??'';
    if($value!==''){
        $ts=is_string($value)?vb_jalali_timestamp($value.($key==='to'?' 23:59:59':' 00:00:00')):null;
        if($ts===null)vp_done('تاریخ شمسی معتبر به شکل ۱۴۰۵/۱۰/۱۱ وارد کنید.','error');
        $clauses[]='created'.$op.'?';
        $params[]=$ts;
    }
}
require_once __DIR__.'/inc/table_sort.php';
$tableOrder=vb_table_order(['`created`', '`actor`', '`event`', '`reference`'],'id DESC','id');
$rows=db_fetchAll($pdo,'SELECT * FROM vb_panel_log'.($clauses?' WHERE '.implode(' AND ',$clauses):'').' ORDER BY '.$tableOrder.' LIMIT 51 OFFSET '.(($page-1)*50),$params);
vp_head('مرکز اعلان‌ها و تاریخچه','events','فعالیت‌ها و خطاهای ثبت‌شده از زمان فعال شدن گزارش‌گیری');
?>
<section class="card"><div class="bar">
<a href="receipts.php">رسید منتظر بررسی · <?= $pending ?></a>
<a href="network.php">پنل‌های بدون پاسخ · <?= db_count($pdo,'SELECT COUNT(*) FROM vb_panel_health WHERE reachable=0') ?></a>
<a href="health.php">وضعیت سیستم</a>
<form method="post"><?php vp_csrf() ?><input type="hidden" name="last" value="<?= $last ?>"><button class="btn btn-ghost">علامت‌گذاری همه به‌عنوان خوانده‌شده</button></form>
</div></section>
<section class="card"><form method="get">
<label>نمایش<select name="mode"><?php foreach($filters as $key=>$title): ?><option value="<?= $key ?>" <?= $mode===$key?'selected':'' ?>><?= $title ?></option><?php endforeach ?></select></label>
<label>مدیر، رویداد یا مرجع<input name="q" value="<?= ve($q) ?>"></label>
<label>از تاریخ<input type="text" dir="ltr" placeholder="1405/10/11" maxlength="10" name="from" value="<?= ve($_GET['from']??'') ?>"></label>
<label>تا تاریخ<input type="text" dir="ltr" placeholder="1405/10/11" maxlength="10" name="to" value="<?= ve($_GET['to']??'') ?>"></label>
<button class="btn btn-primary">اعمال فیلتر</button></form>
<div class="ops-table" tabindex="0"><table data-paged><thead><tr><th>زمان تهران</th><th>مدیر</th><th>رویداد</th><th>مرجع</th></tr></thead>
<tbody><?php foreach(array_slice($rows,0,50) as $r): ?>
<tr><td><?= $r['id']>$seen?'● ':'' ?><?= vb_jalali_display($r['created'],'Y/m/d H:i','Asia/Tehran') ?></td><td><?= ve($r['actor']) ?></td><td><?= ve($r['event']) ?></td><td><?= ve($r['reference']) ?></td></tr>
<?php endforeach ?></tbody></table></div>
<?php if(!$rows): ?><p>رویدادی با این فیلتر پیدا نشد.</p><?php endif ?>
<div class="bar"><?php foreach([-1=>'قبلی',1=>'بعدی'] as $d=>$title)if(($d<0 && $page>1)||($d>0 && count($rows)>50)): ?>
<a href="?<?= ve(http_build_query(['p'=>$page+$d]+$_GET)) ?>"><?= $title ?></a><?php endif ?></div></section>
<?php vp_end(); ?>
