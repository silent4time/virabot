<?php
// Exercise the shipped client and panel manager with an in-memory HTTP double.
$root = dirname(__DIR__);
$dir = sys_get_temp_dir().'/nx-contract-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$cwd = getcwd();
register_shutdown_function(static function() use ($dir,$cwd) {
    chdir($cwd);
    foreach(glob($dir.'/*') as $file) unlink($file);
    rmdir($dir);
});
chdir($dir);
foreach (['config','request','license_client','x-ui_single','hiddify','marzneshin','alireza_single','WGDashboard','s_ui','ibsng','mikrotik','mirza_agent','Rebecca'] as $file) {
    file_put_contents($file.'.php','<?php');
}
copy($root.'/base/Marzban.php','Marzban.php');
copy($root.'/patch/panels.php','panels.php');
require 'panels.php';
require $root.'/panel/inc/panel_types.php';
function verifyNx($value,$message){if(!$value)throw new RuntimeException($message);}
$panel = vp_panel_connection('nexguard',['url'=>'https://fixture.invalid:8443','password'=>'nx_key_fixture'])+
    ['name_panel'=>'test','code_panel'=>'nx','subvip'=>'offsubvip','inbounds'=>'[42]',
     'proxies'=>'{"vless":{}}','conecton'=>'offconecton','on_hold_test'=>'0'];
$textbotlang=['extracted'=>['index_php'=>['customVolumeButton'=>'custom']]];
$writes=[];
function select($table,...$args){
    global $panel;
    return $table==='invoice'?['id_invoice'=>7,'notifctions'=>'{"time":true,"volume":true}']:$panel;
}
function update(...$args){$GLOBALS['writes'][]=$args;}
function outputlink($url){
    verifyNx($url==='https://fixture.invalid:8443/sub/demo','subscription origin');
    return base64_encode('vless://fixture');
}
class CurlRequest {
    public static $row=[];
    public static $mode='ok';
    private $token;
    function __construct(private $url){}
    function setHeaders($headers){}
    function setBearerToken($token){$this->token=$token;}
    function check($path){
        verifyNx($this->token==='nx_key_fixture','key');
        verifyNx($this->url==='https://fixture.invalid:8443/api/'.$path,'path '.$this->url);
    }
    function reply($body,$status=200){return ['status'=>$status,'body'=>json_encode($body),'error'=>''];}
    function post($data){
        $this->check('user');
        if(self::$mode==='deny')return $this->reply([],403);
        self::$row=json_decode($data,true)+['subscription_url'=>'/sub/demo','used_traffic'=>321,'status'=>'active','online_at'=>null];
        verifyNx(self::$row['group_ids']===[42],'group');
        return $this->reply(self::$row,201);
    }
    function get(){
        if(str_contains($this->url,'sub_update'))return $this->reply(['updates'=>[]]);
        $this->check('user/demo');
        return self::$mode==='unauthorized'?$this->reply([],401):$this->reply(self::$row);
    }
    function put($body){
        $this->check('user/demo');
        $data=json_decode($body,true);
        if(isset($data['expire']))verifyNx(is_string($data['expire']),'ISO expiry');
        if(self::$mode==='deny')return $this->reply([],403);
        if(in_array(self::$mode,['ok','lost'],true))self::$row=$data+self::$row;
        if(self::$mode==='lost')return ['status'=>0,'error'=>'timeout'];
        return $this->reply(self::$row);
    }
}
$m=new ManagePanel();
$t=time()+86400;
$config=['expire'=>$t,'data_limit'=>1073741824,'username'=>'demo','from_id'=>7,'type'=>'test'];
$created=$m->createUser('test','usertest','demo',$config);
verifyNx($created['status']==='successful' && $created['configs']===['vless://fixture'],'create');
$user=$m->DataUser('test','demo');
verifyNx($user['used_traffic']===321 && $user['expire']===$t,'usage');
verifyNx($m->extra_time('demo','nx',2)['status'] && strtotime(CurlRequest::$row['expire'])===$t+172800,'time');
verifyNx($m->extra_volume('demo','nx',1)['status'] && CurlRequest::$row['data_limit']===2147483648,'volume');
verifyNx(count($writes)===4,'confirmed writes');
CurlRequest::$mode='lost';
verifyNx($m->extra_time('demo','nx',1)['status'] && strtotime(CurlRequest::$row['expire'])===$t+259200,'lost response');
CurlRequest::$mode='unchanged';
verifyNx(!empty($m->extra_time('demo','nx',1)['review']),'unconfirmed write');
$writes=[];
foreach(['unchanged','deny','unauthorized'] as $mode){
    CurlRequest::$mode=$mode;
    verifyNx(!$m->extra_volume('demo','nx',1)['status'] && !$writes,$mode);
}
verifyNx($m->DataUser('test','demo')['status']==='Unsuccessful','401');
CurlRequest::$mode='deny';
verifyNx($m->createUser('test','usertest','demo',$config)['status']==='Unsuccessful','403');
echo "NexGuard contract passed\n";
