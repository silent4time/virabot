<?php
$root=dirname(__DIR__);
require "$root/panel/inc/panel_types.php";
require "$root/base/panel/inc/service_value.php";
function ensureUi($value,$name){if(!$value)throw new RuntimeException($name);}
preg_match_all('/typepanel#([\w-]+)/',file_get_contents("$root/patch/keyboard.php"),$m);
$catalog=vp_types();
ensureUi(count($catalog)===17 && !array_diff($m[1],array_keys($catalog)),'catalog matches bot');
foreach($catalog as $type=>[$name,$mode]){
    if(in_array($type,['nvpanel','nexguard'],true))continue;
    try{
        $data=vp_panel_connection($type,['login'=>'operator','password'=>'fixture','url'=>'https://test.invalid','inbound'=>'openvpn']);

        ensureUi($data['type']===($type==='pasarguard'?'marzban':$type),'type '.$type);
        ensureUi($data['version_panel']===($type==='pasarguard'?'1':'0'),'version flag');
        ensureUi($data['username_panel']===($mode==='login'?'operator':'null'),'username');
        ensureUi($data['inboundid']===($type==='eylan'?'openvpn':'1'),'inbound');
    }catch(InvalidArgumentException $e){ensureUi($type==='nvpanel',$type);}
}
$nx=['url'=>'https://panel.invalid:8443/','password'=>'nx_key_fixture'];
$row=vp_panel_connection('nexguard',$nx);
ensureUi(vp_panel_kind($row)==='nexguard' && $row['type']==='marzban' && $row['version_panel']==='1','NexGuard dispatch');
ensureUi($row['url_panel']==='https://panel.invalid:8443' && $row['password_panel']===$nx['password'],'origin and key');
foreach([['url'=>'http://panel.invalid'],['url'=>'https://panel.invalid/dashboard'],['password'=>'ordinary'],['password'=>"nx_key_x\r\ny"]] as $bad){
    try{vp_panel_connection('nexguard',$bad+$nx);throw new RuntimeException('invalid NexGuard settings accepted');}
    catch(InvalidArgumentException $e){}
}
require_once "$root/patch/nvpanel.php";
$nv=['url'=>'https://gateway.invalid','password'=>'fixture-token'];
$GLOBALS['nvpanel_transport']=function($method,$url,$headers){
    ensureUi($method==='GET' && $url==='https://gateway.invalid/balance?cached=1','read only');
    ensureUi($headers['Authorization']==='Bearer fixture-token','bearer');
    return ['status'=>200,'body'=>'{"ok":true,"balance_toman":null}','error'=>''];
};
ensureUi(vp_panel_connection('nvpanel',$nv)['password_panel']==='fixture-token','token accepted');
$GLOBALS['nvpanel_transport']=fn()=>['status'=>401,'body'=>'{"ok":false}','error'=>''];
try{vp_panel_connection('nvpanel',$nv);throw new RuntimeException('unauthorized token');}
catch(InvalidArgumentException $e){}
unset($GLOBALS['nvpanel_transport']);
foreach(['bad','nexguard','nvpanel' ,'eylan','marzban','connectix'] as $bad){
    try{vp_panel_connection($bad,[]);throw new RuntimeException('invalid accepted: '.$bad);}
    catch(InvalidArgumentException $e){}
}
foreach([
    ['{"volumebuy":"50","Service_time":"30","oldvolume":1000}','50 گیگابایت · 30 روز'],
    ['{"volume_value":1.5}','1.5 گیگابایت'],['{"day":10}','10 روز'],
    ['{"old_panel":"A","new_panel":"B"}','از A به B'],['{invalid','—']
] as [$raw,$expected])ensureUi(vb_service_value(['value'=>$raw])===$expected,$expected);
foreach(['base/panel','panel'] as $dir){
    $layout=file_get_contents("$root/$dir/inc/layout_head.php");
    ensureUi(!str_contains($layout,'href="deposit.php"')&&str_contains($layout,'favicon.php'),'layout');
}
echo "Panel catalog and service formatting passed\n";
