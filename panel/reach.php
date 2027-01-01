<?php
require __DIR__.'/inc/operations.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit;}
$id=(int)vp_input('id');
$row=db_fetch($pdo,'SELECT url_panel,type FROM marzban_panel WHERE id=?',[$id]);
if(!$row||$row['type']==='Manualsale'){echo 'null';exit;}
$old=db_fetch($pdo,'SELECT * FROM vb_panel_health WHERE panel_id=?',[$id]);
if($old && $old['checked']>time()-60){echo json_encode($old);exit;}
session_write_close();
$parts=parse_url($row['url_panel']);
$host=$parts['host']??'';
$port=$parts['port']??443;
if(($parts['scheme']??'')!=='https'||!filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)
    ||isset($parts['user'])||!function_exists('curl_init')){echo 'null';exit;}
$ip=gethostbyname($host);
if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)){
    echo 'null';exit;
}
$ch=curl_init("https://$host:$port/");
curl_setopt_array($ch,[CURLOPT_TIMEOUT=>6,CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true,
    CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>["$host:$port:$ip"]]);
$ok=curl_exec($ch)!==false && curl_getinfo($ch,CURLINFO_HTTP_CODE)>0;
$ms=(int)round(1000*curl_getinfo($ch,CURLINFO_TOTAL_TIME));
curl_close($ch);
$now=time();
db_query($pdo,'REPLACE INTO vb_panel_health(panel_id,checked,latency,reachable) VALUES(?,?,?,?)',[$id,$now,$ms,(int)$ok]);
if((int)($old['reachable']??1)!==(int)$ok)vp_audit($ok?'network.recovered':'network.failed',$id);
echo json_encode(['reachable'=>(int)$ok,'latency'=>$ms,'checked'=>$now]);
