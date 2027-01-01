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
echo "Panel session and authentication tests passed\n";
