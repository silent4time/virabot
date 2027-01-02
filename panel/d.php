<?php
require_once __DIR__.'/../config.php';
require_once __DIR__.'/../software.php';
$key=$_GET['k']??'';
if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)){http_response_code(404);exit;}
if(!in_array($_SERVER['REQUEST_METHOD'],['GET','HEAD'],true)){http_response_code(405);exit;}
$q=$pdo->prepare('SELECT storage_key,filename FROM vb_software WHERE enabled=1 AND token=?');
$q->execute([$key]);
$file=$q->fetch(PDO::FETCH_ASSOC);
if(!$file || !is_readable($path=vb_app_path($file['storage_key']))){http_response_code(404);exit;}
$size=filesize($path);
$start=0;
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');
header('Content-Type: application/octet-stream');
header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($file['filename']));
header('Accept-Ranges: bytes');
$end=$size-1;
if(isset($_SERVER['HTTP_RANGE'])){
    if(!preg_match('/^bytes=(\d*)-(\d*)$/D',$_SERVER['HTTP_RANGE'],$m) || ($m[1]==='' && $m[2]==='')){
        header("Content-Range: bytes */$size",true,416);exit;
    }
    $start=$m[1]===''?max(0,$size-(int)$m[2]):(int)$m[1];
    if($m[1]!=='' && $m[2]!=='')$end=min($end,(int)$m[2]);
    if($start>$end){header("Content-Range: bytes */$size",true,416);exit;}
    header("Content-Range: bytes $start-$end/$size",true,206);
}
header('Content-Length: '.($end-$start+1));
if($_SERVER['REQUEST_METHOD']==='HEAD')exit;
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
$input=fopen($path,'rb');
stream_copy_to_stream($input,fopen('php://output','wb'),$end-$start+1,$start);
