<?php
require __DIR__.'/../panel/inc/security.php';
function check6($ok,$why){if(!$ok)throw new RuntimeException($why);}
function db_query($pdo,$sql,$args=[]){$s=$pdo->prepare($sql);$s->execute($args);return $s;}
function db_fetch($pdo,$sql,$args=[]){return db_query($pdo,$sql,$args)->fetch();}
function db_count($pdo,$sql,$args=[]){return (int)db_query($pdo,$sql,$args)->fetchColumn();}
$raw='12345678901234567890';
check6(v6_base32($raw)==='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ','base32');
check6(v6_otp($raw,1)==='287082' && v6_counter($raw,'287082',59)===1,'RFC 6238');
check6(v6_counter($raw,'287082',180)===-1,'expired');
$pdo=new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE vb_sessions(sid TEXT PRIMARY KEY,owner TEXT,client TEXT,seen INTEGER);
    CREATE TABLE vb_mfa(owner TEXT PRIMARY KEY,sealed TEXT,slot INTEGER,recovery TEXT)');
$_SESSION=[];
check6(!v6_session_ok($pdo,7),'untracked');
v6_session_open($pdo,7);
check6(v6_session_ok($pdo,7) && !v6_session_ok($pdo,8),'session owner');
$pdo->exec('DELETE FROM vb_sessions');
check6(!v6_session_ok($pdo,7),'revoked');
$passworddb=bin2hex(random_bytes(24));
if(function_exists('sodium_crypto_secretbox')){
    $key=v6_seal(7,$raw);
    $recovery=bin2hex(random_bytes(12));
    db_query($pdo,'INSERT INTO vb_mfa VALUES(?,?,?,?)',[7,$key,0,hash('sha256',$recovery)]);
    $code=v6_otp($raw,intdiv(time(),30));
    check6(!v6_second($pdo,7,''),'required');
    check6(v6_second($pdo,7,$code) && !v6_second($pdo,7,$code),'replay');
    check6(v6_second($pdo,7,$recovery) && !v6_second($pdo,7,$recovery),'recovery');
}
require_once __DIR__.'/../patch/deposit.php';
function telegram($method,$args){
    $chat=$args['chat_id'];
    if(($GLOBALS['unavailable']??'')===(string)$chat)return ['ok'=>false];
    if($method==='editMessageReplyMarkup'){
        $GLOBALS['edits'][$chat]=[$args['message_id'],'',json_decode($args['reply_markup'],true)];
    }elseif($method==='sendMessage'){
        check6($args['reply_to_message_id']===$GLOBALS['edits'][$chat][0],'reply to original');
        $GLOBALS['edits'][$chat][1]=$args['text'];
    }else throw new RuntimeException($method);
    return ['ok'=>true];
}
$pdo->exec('CREATE TABLE payment_admin_notices(id_order TEXT,chat_id TEXT,message_id INTEGER,platform TEXT)');
foreach(['confirmed','reject'] as $decision){
    $edits=[];
    foreach(['123456','9000000123456'] as $chat){
        vb_dep_store_notice($pdo,'order6',$chat,['result'=>['message_id'=>19]]);
    }
    check6(vb_dep_close_notices($pdo,'order6',$decision)===2,'both notices closed');
    foreach(['123456','9000000123456'] as $chat){
        check6($edits[$chat][2]===['inline_keyboard'=>[]] && str_contains($edits[$chat][1],$decision),'review buttons removed');
    }
    check6(vb_dep_close_notices($pdo,'order6',$decision)===0,'idempotent close');
}
$unavailable='9000000123456';
foreach(['123456',$unavailable] as $chat)vb_dep_store_notice($pdo,'retry',$chat,['result'=>['message_id'=>23]]);
check6(vb_dep_close_notices($pdo,'retry','paid')===1,'first merchant notice');
check6(db_count($pdo,'SELECT COUNT(*) FROM payment_admin_notices WHERE chat_id=?',[$unavailable])===1,'failed notice retained');
$unavailable='';
check6(vb_dep_close_notices($pdo,'retry','paid')===1 && !db_count($pdo,'SELECT COUNT(*) FROM payment_admin_notices'),'only remaining notice retried');
echo "Panel session and authentication tests passed\n";
