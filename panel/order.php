<?php
require __DIR__.'/inc/operations.php';
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');

function order_fields(array $fields):void {
    echo '<dl class="order-fields">';
    foreach($fields as $key=>$value){
        echo '<div><dt>'.ve($key).'</dt><dd><bdi>'.ve(in_array($value,[null,'','none','null'],true)?'ثبت نشده':$value).'</bdi></dd></div>';
    }
    echo '</dl>';
}
function order_time($ts){return $ts?safe_date($ts,'Y/m/d H:i:s'):null;}
function order_amount($amount){return is_numeric($amount)?number_format((float)$amount).' تومان':null;}
function order_tail($number){return preg_match('/^[0-9]{4}$/D',(string)$number)?'•••• '.$number:null;}
function order_missing(){
    http_response_code(404);
    vp_head('جزئیات سفارش','invoice');
    echo '<section class="card">شناسه پیدا نشد یا یکتا نیست. <a href="invoice.php">فهرست سفارش‌ها</a></section>';
    vp_end();exit;
}
$invoice=null;
$payments=[];
$ambiguous=false;
if(isset($_GET['invoice']) && is_string($_GET['invoice']) && $_GET['invoice']!==''){
    $invoice=db_fetch($pdo,'SELECT * FROM invoice WHERE id_invoice=?',[$_GET['invoice']]);
    if(!$invoice)order_missing();
    $uid=$invoice['id_user'];
    $name=$invoice['username'];
    $unique=$name!=='' && $name!==null && (int)db_count($pdo,'SELECT COUNT(*) FROM invoice WHERE id_user=? AND username=?',[$uid,$name])===1;
    $ambiguous=!$unique;
    $sql='SELECT p.* FROM Payment_report p WHERE p.id_user=? AND (EXISTS
        (SELECT 1 FROM vb_order_attempts a WHERE a.payment_id=p.id AND a.invoice_id=? AND a.user_id=p.id_user)';
    $args=[$uid,$invoice['id_invoice']];
    if($unique){
        $sql.=' OR (p.id_invoice=? AND NOT EXISTS (SELECT 1 FROM vb_order_attempts a WHERE a.payment_id=p.id))';
        $args[]='getconfigafterpay|'.$name;
    }
    $payments=db_fetchAll($pdo,$sql.') ORDER BY p.id DESC',$args);
}else{
    if(isset($_GET['payment']) && is_string($_GET['payment']) && ctype_digit($_GET['payment'])){
        $payments=db_fetchAll($pdo,'SELECT * FROM Payment_report WHERE id=?',[(int)$_GET['payment']]);
    }elseif(isset($_GET['order']) && is_string($_GET['order']) && $_GET['order']!==''){
        $payments=db_fetchAll($pdo,'SELECT * FROM Payment_report WHERE id_order=? LIMIT 2',[$_GET['order']]);
    }
    if(count($payments)!==1)order_missing();
    $p=$payments[0];
    $uid=$p['id_user'];
    $attempt=db_fetch($pdo,'SELECT invoice_id FROM vb_order_attempts WHERE payment_id=? AND user_id=? ORDER BY id DESC LIMIT 1',[$p['id'],$uid]);
    [$action,$details]=array_pad(explode('|',(string)$p['id_invoice'],2),2,'');
    if($attempt){
        $invoice=db_fetch($pdo,'SELECT * FROM invoice WHERE id_invoice=? AND id_user=?',[$attempt['invoice_id'],$uid]);
    }elseif(in_array($action,['getconfigafterpay','getextenduser','getextravolumeuser','getextratimeuser'],true) && $details!==''){
        $name=$action==='getconfigafterpay'?$details:explode('%',$details,2)[0];
        $matches=db_fetchAll($pdo,'SELECT * FROM invoice WHERE id_user=? AND username=? LIMIT 2',[$uid,$name]);
        if(count($matches)===1)$invoice=$matches[0];
        $ambiguous=count($matches)>1;
    }
}
$customer=db_fetch($pdo,'SELECT username,namecustom,number FROM user WHERE id=?',[$uid]);
$title=$invoice?'سفارش '.$invoice['id_invoice']:'تراکنش '.$payments[0]['id_order'];
vp_head('جزئیات سفارش','invoice');
?>
<style>
.order-fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,190px),1fr));gap:16px;margin:16px 0 0}
.order-fields dt{opacity:.75;font-size:.82rem}.order-fields dd{margin:5px 0 0;font-weight:600;overflow-wrap:anywhere}
.ops .order-detail h3{margin:0}.order-detail time{font-size:.84rem;opacity:.8}
</style>
<div class="bar"><h2><?=ve($title)?></h2><a href="invoice.php">سفارش‌ها</a><a href="payment.php">تراکنش‌ها</a></div>
<?php if($ambiguous): ?><p>ارتباط یکتای سرویس و پرداخت مشخص نیست. فقط داده‌های دارای ارتباط مستقیم نمایش داده می‌شوند.</p><?php endif ?>
<?php if($invoice):
$i=$invoice;
$history=db_fetchAll($pdo,'SELECT * FROM vb_order_attempts WHERE invoice_id=? AND user_id=? ORDER BY id DESC',[$i['id_invoice'],$uid]);
$state=strtolower((string)($i['Status']??$i['status']??''));
$states=['active'=>'فعال','unpaid'=>'پرداخت‌نشده','end_of_time'=>'پایان زمان','end_of_volume'=>'پایان حجم','sendedwarn'=>'هشدار ارسال شد','unsuccessful'=>'ناموفق'];
$results=['created'=>'ساخته شد','failed'=>'ساخته نشد','pending'=>'در انتظار پاسخ نهایی پنل'];
$result=$results[$history[0]['result']??'']??(in_array($state,['active','end_of_time','end_of_volume','sendedwarn'],true)?'ساخته شده طبق وضعیت سرویس':'ساخت تأیید نشده');
?>
<section class="card order-detail"><h3>سرویس · <?=ve($result)?></h3>
<?php order_fields(['شماره سفارش'=>$i['id_invoice'],'پلن'=>$i['name_product'],'پنل'=>$i['Service_location'],'نام کاربری سرویس'=>$i['username'],
    'مبلغ سفارش'=>order_amount($i['price_product']),'وضعیت فعلی'=>$states[$state]??$state,'تاریخ سفارش'=>order_time($i['time_sell']),
    'حجم (گیگابایت)'=>$i['Volume'],'مدت (روز)'=>$i['Service_time']]);
foreach($history as $attempt): ?>
<p><time><?=ve(order_time($attempt['created']))?></time> · <?=ve($results[$attempt['result']]??'نامشخص')?> <?=ve($attempt['reason'])?></p>
<?php endforeach; if(!$history && $result==='ساخت تأیید نشده'): ?><p>نتیجه یا علت خطای ساخت برای این سفارش ثبت نشده است.</p><?php endif ?>
</section>
<?php endif ?>
<section class="card order-detail"><h3>خریدار در ربات</h3>
<?php order_fields(['شناسه کاربر'=>$uid,'نام کاربری'=>$customer['username']??null,'نام ثبت‌شده'=>$customer['namecustom']??null,'شماره تماس'=>$customer['number']??null]); ?>
<p><a href="user.php?id=<?=rawurlencode((string)$uid)?>">مشاهدهٔ حساب خریدار</a></p></section>
<?php if(!$payments): ?><section class="card">تراکنش مستقیمی برای این سفارش پیدا نشد. پرداخت از کیف پول ممکن است واریز بانکی مجزا نداشته باشد.</section><?php endif ?>
<?php foreach($payments as $p):
$id=$p['id_order'];
$uniqueOrder=$id!==null && $id!=='' && (int)db_count($pdo,'SELECT COUNT(*) FROM Payment_report WHERE id_order=?',[$id])===1;
$deposits=$uniqueOrder?db_fetchAll($pdo,"SELECT * FROM deposit_events WHERE id_order=? AND status='consumed' ORDER BY id DESC",[$id]):[];
$receipt=json_decode((string)($p['receipt_json']??''),true);
$status=strtolower((string)$p['payment_Status']);
$labels=['paid'=>'تأیید شده','waiting'=>'منتظر بررسی','reject'=>'رد شده','unpaid'=>'پرداخت‌نشده'];
$method=['cart to cart'=>'کارت‌به‌کارت','arze digital offline'=>'ارز دیجیتال آفلاین'];
$purpose=['getconfigafterpay'=>'خرید سرویس','getextenduser'=>'تمدید','getextravolumeuser'=>'افزایش حجم','getextratimeuser'=>'افزایش زمان'];
$expected=$uniqueOrder?db_fetch($pdo,'SELECT payable_toman FROM deposit_invoice_amounts WHERE id_order=?',[$id]):null;
$fields=['شماره تراکنش'=>$id,'وضعیت پرداخت'=>$labels[$status]??$status,'نوع درخواست'=>$purpose[explode('|',(string)$p['id_invoice'])[0]]??'سایر',
    'مبلغ ثبت‌شده'=>order_amount($p['price']),'روش پرداخت'=>$method[$p['Payment_Method']]??$p['Payment_Method'],
    'تاریخ ثبت'=>order_time(($p['created_ts']??null)?:$p['time']),'تأیید توسط'=>$p['confirmed_by']??null,
    'کارت نمایش‌داده‌شده'=>order_tail($p['shown_last4']??null)];
if($expected)$fields['مبلغ قابل پرداخت']=order_amount($expected['payable_toman']);
if($status==='reject')$fields['توضیح رد']=$p['dec_not_confirmed']??null;
if(!empty($p['review_reason']))$fields['علت بررسی']=$p['review_reason']==='fulfil_failed'?'اجرای درخواست سرویس ناموفق بود':$p['review_reason'];
?>
<section class="card order-detail"><h3>پرداخت · <?=ve($id)?></h3>
<?php order_fields($fields);
if(!empty($p['receipt_file_id'])): ?><p><a target="_blank" rel="noopener" href="receipts.php?photo=<?=(int)$p['id']?>">مشاهدهٔ تصویر رسید</a></p><?php endif ?>
<?php foreach($deposits as $d): ?>
<h4>واریز بانکی متصل به تراکنش</h4>
<?php order_fields(['بانک گزارش‌شده'=>$d['bank'],'مبلغ واریز'=>number_format($d['rial']).' ریال','زمان واریز'=>order_time($d['occurred_at']),
    'مبدأ'=>order_tail($d['payer_last4']),'مقصد'=>order_tail($d['dest_last4']),'شماره پیگیری'=>$d['tracking'],'فرستندهٔ پیام بانکی'=>$d['sender']]);
endforeach;
if(!$deposits): ?><p>واریز بانکی قطعی به این تراکنش متصل نشده است.</p><?php endif ?>
<?php if(is_array($receipt) && $receipt): ?><h4>اطلاعات خوانده‌شده از رسید، نیازمند بررسی</h4>
<?php order_fields(['کارت مبدأ'=>order_tail($receipt['payer_last4']??null),'کارت مقصد'=>order_tail($receipt['dest_last4']??null),'پیگیری'=>$receipt['tracking']??null,
    'مبلغ روی رسید'=>is_numeric($receipt['amount_rial']??null)?number_format($receipt['amount_rial']).' ریال':null]);endif ?>
<p class="muted">نام صاحب حساب مبدأ در داده‌های بانکی ثبت نمی‌شود. خریدار ربات ممکن است شخص دیگری باشد.</p></section>
<?php endforeach;vp_end(); ?>
