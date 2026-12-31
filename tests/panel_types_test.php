<?php
$root=dirname(__DIR__);
require "$root/panel/inc/panel_types.php";
require "$root/base/panel/inc/service_value.php";
function ensureUi($value,$name){if(!$value)throw new RuntimeException($name);}
preg_match_all('/typepanel#([\w-]+)/',file_get_contents("$root/patch/keyboard.php"),$m);
$catalog=vp_types();
ensureUi(count($catalog)===16 && !array_diff($m[1],array_keys($catalog)),'catalog matches bot');
foreach($catalog as $type=>[$name,$mode]){
    try{
        $data=vp_panel_connection($type,['login'=>'operator','password'=>'fixture','url'=>'https://test.invalid','inbound'=>'openvpn']);
        ensureUi($type!=='nvpanel','no web registration of ViraNet secrets');
        ensureUi($data['type']===($type==='pasarguard'?'marzban':$type),'type '.$type);
        ensureUi($data['version_panel']===($type==='pasarguard'?'1':'0'),'version flag');
        ensureUi($data['username_panel']===($mode==='login'?'operator':'null'),'username');
        ensureUi($data['inboundid']===($type==='eylan'?'openvpn':'1'),'inbound');
    }catch(InvalidArgumentException $e){ensureUi($type==='nvpanel',$type);}
}
foreach(['bad','nvpanel','eylan','marzban','connectix'] as $bad){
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
