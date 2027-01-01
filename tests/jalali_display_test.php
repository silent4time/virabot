<?php
require_once __DIR__.'/../base/jdf.php';
function expectCalendar($actual,$expected){
    if($actual!==$expected)throw new RuntimeException(var_export($actual,true).' expected '.var_export($expected,true));
}
date_default_timezone_set('UTC');
$now=strtotime('2026-12-31T10:15:00Z');
foreach([$now,(string)$now,$now*1000,'2026/12/31 13:45:00','2026-12-31T10:15:00Z','1405/10/10 13:45:00','۱۴۰۵/۱۰/۱۰ ۱۳:۴۵:۰۰'] as $input){
    expectCalendar(vb_jalali_display($input),'1405/10/10 13:45:00');
}
expectCalendar(date_default_timezone_get(),'UTC');
expectCalendar(vb_jalali_display('2026-12-31T21:00:00Z','Y/m/d'),'1405/10/11');
expectCalendar(vb_jalali_display('1405/12/30'),'—');
expectCalendar(vb_jalali_display('2025-03-20','Y/m/d'),'1403/12/30');
expectCalendar(vb_jalali_display('2025-03-21','Y/m/d'),'1404/01/01');
expectCalendar(vb_jalali_display('2026-02-30'),'—');
expectCalendar(vb_jalali_display(null),'—');
expectCalendar(vb_jalali_display('<script>'),'—');
[$start,$end,$a,$b]=vb_stat_range('month_old_stat',strtotime('2025-03-23'),'Asia/Tehran');
expectCalendar($a,'1403/12/01 00:00:00');
expectCalendar($b,'1403/12/30 23:59:59');
expectCalendar($end-$start+1,30*86400);
require_once __DIR__.'/../panel/inc/payment_calendar.php';
$sample=['Payment_Method'=>'cart','total'=>1,'paid'=>1,'waiting'=>0,'rejected'=>0,'amount'=>100];
[$rows,$income]=vp_payment_calendar([
    ['day'=>vb_jalali_display('2025-03-20','Y/m/d')]+$sample,
    ['day'=>'1403/12/30']+$sample,
    ['day'=>vb_jalali_display('2025-03-21','Y/m/d')]+$sample,
],true,'');
expectCalendar($rows[0]['bucket'],'1404/01');
expectCalendar($income[1]['total'],200);
echo "Jalali date checks passed\n";
