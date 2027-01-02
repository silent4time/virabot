<?php
require __DIR__.'/../panel/inc/network_probe.php';
$cases=[
    's_ui'=>['success'=>true,'obj'=>['clients'=>[]]],
    'WGDashboard'=>['status'=>true,'data'=>['configurationPeers'=>[]]],
    'x-ui_single'=>['success'=>true,'obj'=>[]],
    'alireza_single'=>['success'=>true],
    'mirza_agent'=>['obj'=>[]],
    'mikrotik'=>['version'=>'7','uptime'=>'12s'],
    'hiddify'=>['stats'=>['system'=>['ram_total'=>100]]],
];
foreach($cases as $type=>$good){
    if(!vp_probe_valid($type,$good) || vp_probe_valid($type,[]) ||
       vp_probe_valid($type,['error'=>'denied']+$good))throw new Exception($type);
}
foreach(['ibsng',...array_keys($cases)] as $type){
    if(vp_extra_probe(['type'=>$type,'url_panel'=>'http://example.invalid'])[0])throw new Exception('insecure probe');
}
$messages=[vp_probe_error(401),vp_probe_error(403),vp_probe_error(404)];
foreach([6,7,28,60] as $errno)$messages[]=vp_probe_error(0,$errno);
if(count(array_unique($messages))!==7)throw new Exception('diagnostics');
echo "Probe tests passed\n";
