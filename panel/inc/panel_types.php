<?php
function vp_types(): array {
    return [
        'marzban'=>['Marzban','login'],
        'marzneshin'=>['Marzneshin','login'],
        'pasarguard'=>['PasarGuard','login'],
        'mirza_agent'=>['Mirza Agent','token'],
        'x-ui_single'=>['X-UI Single','token'],
        'alireza_single'=>['3X-UI Alireza','login'],
        'Manualsale'=>['فروش دستی','manual'],
        'hiddify'=>['Hiddify','url'],
        'WGDashboard'=>['WGDashboard','token'],
        's_ui'=>['S-UI','token'],
        'ibsng'=>['IBSng','login'],
        'mikrotik'=>['MikroTik','login'],
        'rebecca'=>['Rebecca','login'],
        'eylan'=>['ایلان','token'],
        'connectix'=>['کانکتیکس','token'],
        'nvpanel'=>['ViraNet','terminal'],
    ];
}
function vp_panel_connection(string $kind,array $data): array {
    $mode=vp_types()[$kind][1]??null;
    if (!$mode || $mode==='terminal') throw new InvalidArgumentException('این نوع از وب ثبت نمی‌شود.');
    $url=trim($data['url']??'');
    $login=trim($data['login']??'');
    $password=$data['password']??'';
    $inbound=trim($data['inbound']??'');
    if($mode!=='manual'){
        $hostOnly=in_array($kind,['mikrotik','ibsng'],true) && (filter_var($url,FILTER_VALIDATE_IP) || filter_var($url,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME));
        if(!$hostOnly && (!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https' || parse_url($url,PHP_URL_USER)!==null || strpbrk($url,'?#')!==false))
            throw new InvalidArgumentException('نشانی معتبر پنل را وارد کنید.');
        if($mode==='login' && $login==='') throw new InvalidArgumentException('نام کاربری را وارد کنید.');
        if(in_array($mode,['login','token'],true) && trim($password)==='') throw new InvalidArgumentException('رمز یا کلید اتصال لازم است.');
    }
    if(mb_strlen($login)>200 || mb_strlen($password)>200 || mb_strlen($url)>2000) throw new InvalidArgumentException('طول اطلاعات اتصال بیش از ظرفیت پایگاه است.');
    if($kind==='eylan' && (!preg_match('/^[\pL\pN _.:-]{1,100}$/uD',$inbound) || is_numeric($inbound))) throw new InvalidArgumentException('نام متنی اینباند ایلان را وارد کنید.');
    $url=$mode==='manual'?'null':$url;
    return ['type'=>$kind==='pasarguard'?'marzban':$kind,'version_panel'=>$kind==='pasarguard'?'1':'0',
        'url_panel'=>$url,'linksubx'=>$url,'username_panel'=>$mode==='login'?$login:'null',
        'password_panel'=>in_array($mode,['login','token'],true)?$password:'null',
        'inboundid'=>$kind==='eylan'?$inbound:'1','inbound_deactive'=>$kind==='eylan'?$inbound:'1'];
}
