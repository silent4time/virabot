<?php
// Legacy invoices can contain Gregorian or Jalali wall dates. Aggregate each
// source day before converting it, since calendar months have different edges.
function vp_payment_days(PDO $pdo): Generator {
    $stmt=$pdo->query("SELECT SUBSTR(time,1,10) AS raw_day, Payment_Method,
        COUNT(*) AS total,SUM(payment_Status='paid') AS paid,
        SUM(payment_Status='waiting') AS waiting,SUM(payment_Status='reject') AS rejected,
        SUM(CASE WHEN payment_Status='paid' THEN price ELSE 0 END) AS amount,
        MAX(CASE WHEN payment_Status='paid' THEN time END) AS last_ok,
        MAX(CASE WHEN payment_Status='reject' THEN time END) AS last_reject
        FROM Payment_report GROUP BY SUBSTR(time,1,10),Payment_Method");
    while($row=$stmt->fetch(PDO::FETCH_ASSOC)){
        $row['day']=safe_date($row['raw_day']);
        yield $row;
    }
}
function vp_payment_calendar(iterable $days,bool $monthly,string $filter):array {
    $buckets=$income=[];
    foreach($days as $row){
        $day=$row['day'];
        $month=substr($day,0,7);
        if($day!=='—' && $row['paid'])$income[$month]=($income[$month]??0)+$row['amount'];
        $method=(string)$row['Payment_Method'];
        if($filter!=='' && $filter!==$method)continue;
        $key=$monthly?$month:$day;
        $buckets[$key][$method]??=['bucket'=>$key,'Payment_Method'=>$method];
        foreach(['total','paid','waiting','rejected','amount'] as $field)
            $buckets[$key][$method][$field]=($buckets[$key][$method][$field]??0)+$row[$field];
    }
    krsort($income);krsort($buckets);
    $rows=$months=[];
    foreach($buckets as $group){
        ksort($group);
        foreach($group as $row)$rows[]=$row;
    }
    foreach(array_slice($income,0,12,true) as $period=>$total)$months[]=compact('period','total');
    return [$rows,$months];
}
