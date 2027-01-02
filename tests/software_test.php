<?php
require __DIR__.'/../patch/software.php';
function softwareAssert($ok){if(!$ok)throw new RuntimeException('Software check failed at '.debug_backtrace()[0]['line']);}
function telegram($method,$data){$GLOBALS['deliveries'][]=$data;}
$pdo=new PDO('sqlite::memory:');
$pdo->exec("CREATE TABLE vb_software(id INTEGER,title TEXT,token TEXT,enabled INTEGER);
INSERT INTO vb_software VALUES(1,'Android','apk1',1),(2,'Desktop','exe2',0),(3,'Mac','pkg3',1);
CREATE TABLE vb_download_settings(id INTEGER,origin TEXT)");
$domainhosts='private.invalid';
$deliveries=[];
vb_app_send($pdo,1,'[1]');
softwareAssert(!$deliveries);
$pdo->exec("INSERT INTO vb_download_settings VALUES(1,'https://dl.example.com')");
foreach(['http://example.org','https://foo@bar.net','https://foo.com/path','https://foo.com?bar'] as $bad){
    try{vb_app_origin($bad);throw new RuntimeException('bad origin accepted');}catch(InvalidArgumentException $expected){}
}
vb_app_send($pdo,1,null);
vb_app_send($pdo,1,'[2]');
softwareAssert(!$deliveries);
foreach([123,1000000000456] as $id){
    vb_app_send($pdo,$id,'[1,2,1]');
    $message=array_pop($deliveries);
    softwareAssert($message['chat_id']===$id && substr_count($message['text'],'https://dl.example.com/panel/d.php?k=apk1')===1);
    softwareAssert(!preg_match('/private|Desktop|Mac/',$message['text']));
}
vb_app_send($pdo,1,'[1,3]');
softwareAssert(substr_count($deliveries[0]['text'],'https://')===2);
$pdo->exec("UPDATE vb_download_settings SET origin='https://dl.example.com/d'");
softwareAssert(vb_app_url(vb_app_base($pdo),'token')==='https://dl.example.com/d/token');
echo "Software tests passed\n";
