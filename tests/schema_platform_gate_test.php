<?php
declare(strict_types=1);
// Narrow schema CLI bypass, never for HTTP webhook/disabled transport.
$pass=0; $fail=0;
function check(bool $ok,string $name):void {
    global $pass,$fail; if ($ok) { $pass++; echo "ok $name\n"; } else { $fail++; echo "FAIL $name\n"; }
}
$dir=sys_get_temp_dir().'/vb-schema-gate-'.bin2hex(random_bytes(6)); mkdir($dir,0700);
copy(dirname(__DIR__).'/patch/botapi.php',$dir.'/botapi.php');
file_put_contents($dir.'/config.php',"<?php\n\$ENABLE_TELEGRAM=false; \$ENABLE_BALE=true; define('BALE_ID_OFFSET',9000000000000);");
file_put_contents($dir.'/entry.php',"<?php\ndefine('VIRABOT_SCHEMA_MIGRATION',true); require __DIR__.'/botapi.php'; echo 'SCHEMA_OK';");
file_put_contents($dir.'/normal.php',"<?php\nrequire __DIR__.'/botapi.php'; echo 'SCHEMA_OK';");
register_shutdown_function(static function () use($dir){foreach(glob($dir.'/*')?:[] as $f) @unlink($f); @rmdir($dir);});
$cli=proc_open([PHP_BINARY,$dir.'/entry.php'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes,$dir);
$body=stream_get_contents($pipes[1]);fclose($pipes[1]);$rc=proc_close($cli);
check($rc===0 && $body==='SCHEMA_OK','Bale-only explicit schema CLI continues');
$cli=proc_open([PHP_BINARY,$dir.'/normal.php'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes,$dir);
$body=stream_get_contents($pipes[1]);fclose($pipes[1]);proc_close($cli);
check($body==='','unrelated CLI keeps prior disabled-platform gate');
$sock=stream_socket_server('tcp://127.0.0.1:0',$errno,$errstr);$port=(int)substr(strrchr(stream_socket_get_name($sock,false),':'),1);fclose($sock);
$server=proc_open([PHP_BINARY,'-S',"127.0.0.1:$port",'-t',$dir],[0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']],$pipes,$dir);
$read=static function(string $q) use($port):array{
    $ch=curl_init("http://127.0.0.1:$port/entry.php".$q);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>2]);
    $body=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    return [$code,$body];
};
try{
    for($i=0;$i<30;$i++){[$status,$body]=$read('');if($status>0)break;usleep(50000);}
    check($status===403 && !str_contains((string)$body,'SCHEMA_OK'),'HTTP Telegram disabled stays 403 even if fixture defines schema constant');
    [$status,$body]=$read('?platform=bale');
    check($status===200 && $body==='SCHEMA_OK','HTTP active Bale still allowed through normal platform gate');
}finally{proc_terminate($server);proc_close($server);}
echo "\n$pass passed, $fail failed\n";
exit($fail?1:0);
