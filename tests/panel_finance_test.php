<?php
// Offline regression tests for the web management overlay.
$root=dirname(__DIR__);
require_once "$root/patch/deposit.php";
function expectPanel($ok,$what){if(!$ok)throw new RuntimeException($what);}
foreach(array_merge(glob("$root/panel/*.php"),glob("$root/panel/inc/*.php")) as $path){
    token_get_all(file_get_contents($path),TOKEN_PARSE);
}
$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE card_number(cardnumber TEXT PRIMARY KEY,namecard TEXT);
INSERT INTO card_number VALUES ('0000000000000001','test');
CREATE TABLE Payment_report(id_order TEXT,payment_Status TEXT);
CREATE TABLE PaySetting(NamePay TEXT PRIMARY KEY,ValuePay TEXT);");
vb_dep_migrate($db);
vb_dep_migrate($db);
expectPanel((int)$db->query('SELECT enabled FROM card_number')->fetchColumn()===1,'preserve existing card');
$db->exec('UPDATE card_number SET enabled=0');
vb_dep_migrate($db);
expectPanel(!$db->query('SELECT cardnumber FROM card_number WHERE enabled=1')->fetchColumn(),'disabled card stays disabled');
expectPanel(substr_count(file_get_contents("$root/patch/index.php"),'FROM card_number WHERE enabled = 1 ORDER BY RAND()')===2,'both payment flows respect disabled cards');
foreach(['panel','base/panel'] as $dir){
    $layout=file_get_contents("$root/$dir/inc/layout_head.php");
    expectPanel(!str_contains($layout,'$s = get_flash('),'layout must not destroy ViraPay data');
}
foreach(['cards','receipts','team','network','health','messages','reports'] as $file){
    expectPanel(str_contains(file_get_contents("$root/panel/$file.php"),'/inc/operations.php'),'shared access checks');
}
if(class_exists('ZipArchive')){
    require "$root/panel/inc/xlsx.php";
    ob_start();
    vp_excel($db->query("SELECT '0000000000000001' AS id, '=1+1' AS username, 300 AS toman"),'payments');
    $blob=ob_get_clean();
    $fp=tmpfile();fwrite($fp,$blob);fflush($fp);
    $zip=new ZipArchive();
    expectPanel($zip->open(stream_get_meta_data($fp)['uri'])===true,'valid workbook');
    $xml=$zip->getFromName('xl/worksheets/sheet1.xml');
    expectPanel(str_contains($xml,'<t>0000000000000001</t>') && str_contains($xml,'<t>=1+1</t>') && str_contains($xml,'<v>300</v>'),'typed worksheet');
}
echo "Finance panel checks passed\n";
