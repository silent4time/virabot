<?php
function v6_token(): string {
    return hash('sha256',session_id());
}
function v6_client(): string {
    $ua=$_SERVER['HTTP_USER_AGENT']??'';
    $os=preg_match('/Android|iPhone|iPad|Windows|Linux|Macintosh/i',$ua,$m)?$m[0]:'';
    $browser=preg_match('/Edg|Firefox|Chrome|Safari/i',$ua,$m)?$m[0]:'Browser';
    return trim("$os $browser");
}
function v6_session_open(PDO $pdo,$id):void {
    $now=time();
    db_query($pdo,'DELETE FROM vb_sessions WHERE seen<?',[$now-2592000]);
    db_query($pdo,'INSERT INTO vb_sessions (sid,owner,client,seen) VALUES(?,?,?,?)',[v6_token(),$id,v6_client(),$now]);
    $_SESSION['v6_owner']=(string)$id;
}
function v6_session_ok(PDO $pdo,$id): bool {
    if(!isset($_SESSION['v6_owner'])){
        // Existing pre-upgrade logins have a login timestamp and must sign in again.
        return false;
    }
    if((string)$id!==$_SESSION['v6_owner'])return false;
    $seen=db_count($pdo,'SELECT seen FROM vb_sessions WHERE sid=? AND owner=?',[v6_token(),$id]);
    if($seen<time()-2592000)return false;
    if($seen<time()-60)db_query($pdo,'UPDATE vb_sessions SET seen=? WHERE sid=? AND owner=?',[time(),v6_token(),$id]);
    return true;
}
function v6_base32(string $raw):string {
    $bits='';
    foreach(unpack('C*',$raw) as $b)$bits.=sprintf('%08b',$b);
    $out='';
    foreach(str_split($bits,5) as $group)$out.='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[bindec(str_pad($group,5,'0'))];
    return $out;
}
function v6_otp(string $raw,int $counter):string {
    $digest=hash_hmac('sha1',pack('J',$counter),$raw,true);
    $offset=ord($digest[19]) & 15;
    $value=unpack('N',substr($digest,$offset,4))[1] & 0x7fffffff;
    return sprintf('%06d',$value%1000000);
}
function v6_counter($raw,$code,$time):int {
    if(!is_string($code)||!preg_match('/^[0-9]{6}$/D',$code))return -1;
    $now=intdiv($time,30);
    foreach([$now,$now-1,$now+1] as $slot)if(hash_equals(v6_otp($raw,$slot),$code))return $slot;
    return -1;
}
function v6_vault($id):string {
    global $passworddb;
    if(empty($passworddb)||!function_exists('sodium_crypto_secretbox'))throw new RuntimeException('OTP vault unavailable');
    return hash_hkdf('sha256',$passworddb,32,'virabot/panel/otp/'.$id);
}
function v6_seal($id,$raw):string {
    $nonce=random_bytes(24);
    return base64_encode($nonce.sodium_crypto_secretbox($raw,$nonce,v6_vault($id)));
}
function v6_second(PDO $pdo,$id,$code):bool {
    $row=db_fetch($pdo,'SELECT * FROM vb_mfa WHERE owner=?',[$id]);
    if(!$row)return true;
    if(!is_string($code))return false;
    if(preg_match('/^[a-f0-9]{24}$/D',$code)){
        return db_query($pdo,"UPDATE vb_mfa SET recovery=NULL WHERE owner=? AND recovery=?",[$id,hash('sha256',$code)])->rowCount()===1;
    }
    try{
        $packed=base64_decode($row['sealed'],true);
        $raw=sodium_crypto_secretbox_open(substr($packed,24),substr($packed,0,24),v6_vault($id));
        if(!$raw)return false;
        $slot=v6_counter($raw,$code,time());
        return $slot>=0 && db_query($pdo,'UPDATE vb_mfa SET slot=? WHERE owner=? AND slot<? AND sealed=?',[$slot,$id,$slot,$row['sealed']])->rowCount()===1;
    }catch(Throwable $e){return false;}
}
