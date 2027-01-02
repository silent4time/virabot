<?php
$root=dirname(__DIR__);
function order_test($condition){if(!$condition)throw new RuntimeException('Failed at '.debug_backtrace()[0]['line']);}
foreach(['panel/inc/layout_head.php','base/panel/inc/layout_head.php','base/panel/product.php'] as $path){
    order_test(str_contains(file_get_contents("$root/$path"),'software'));
}
$source=file_get_contents("$root/patch/function.php");
$start=strpos($source,'function vb_order_attempt(');
eval(substr($source,$start,strpos($source,'function vb_dp_edit_notice(')-$start));
$pdo=new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE vb_order_attempts(invoice_id TEXT,user_id TEXT,payment_id INT,result TEXT,reason TEXT,created INT)');
foreach([
    [['username'=>'demo'],'created'],
    [['_nvpanel_hold'=>true],'pending'],
    [['msg'=>'SSL failure token_private'],'failed'],
    [['msg'=>'timeout token_private'],'failed']
] as [$data,$expected]){
    vb_order_attempt($pdo,'demo',1,$data,15);
    $last=$pdo->query('SELECT * FROM vb_order_attempts ORDER BY rowid DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    order_test($last['result']===$expected && (int)$last['payment_id']===15);
    order_test(!str_contains($last['reason'],'token_private'));
    if($expected==='failed')order_test($last['reason']!=='');
}
echo "Order attempts passed";
