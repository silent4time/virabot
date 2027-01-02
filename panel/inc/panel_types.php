<?php
function vp_types(): array {
    return [
        'marzban'=>['Marzban','login'],
        'marzneshin'=>['Marzneshin','login'],
        'pasarguard'=>['PasarGuard','login'],
        'mirza_agent'=>['Mirza Agent','token'],
        'x-ui_single'=>['X-UI Single','token'],
        'alireza_single'=>['3X-UI Alireza','login'],
        'Manualsale'=>['Manual Sale','manual'],
        'hiddify'=>['Hiddify','token'],
        'WGDashboard'=>['WGDashboard','token'],
        's_ui'=>['S-UI','token'],
        'ibsng'=>['IBSng','login'],
        'mikrotik'=>['MikroTik','login'],
        'rebecca'=>['Rebecca','login'],
        'eylan'=>['Eylan','token'],
        'connectix'=>['Connectix','token'],
        'nvpanel'=>['ViraNet','token'],
        'nexguard'=>['NexGuard','token'],
    ];
}
function vp_panel_kind(array $row): string {
    if($row['type']!=='marzban' || (string)$row['version_panel']!=='1')return $row['type'];
    return $row['username_panel']==='@nexguard:api'?'nexguard':'pasarguard';
}

function vp_panel_connection(string $kind,array $data): array {
    $mode=vp_types()[$kind][1]??null;
    if (!$mode || $mode==='pending') throw new InvalidArgumentException('این نوع از وب ثبت نمی‌شود.');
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
    if($kind==='eylan' && (!preg_match('/^[\pL\pN _.:-]{1,100}$/uD',$inbound) || is_numeric($inbound))) throw new InvalidArgumentException('نام متنی اینباند Eylan را وارد کنید.');
    if($kind==='nexguard'){
        if(!preg_match('/^nx_key_[\x21-\x7e]+$/D',$password) || strlen($password)>200)
            throw new InvalidArgumentException('کلید API نماینده با پیشوند nx_key_ لازم است.');
        if(!in_array(parse_url($url,PHP_URL_PATH),[null,'','/'],true) || str_contains($url,'\\'))
            throw new InvalidArgumentException('نشانی پایهٔ HTTPS را بدون مسیر وارد کنید.');
        $url=rtrim($url,'/');
        return ['type'=>'marzban','version_panel'=>'1','username_panel'=>'@nexguard:api',
            'url_panel'=>$url,'linksubx'=>$url,'password_panel'=>$password,'inboundid'=>'1','inbound_deactive'=>'1'];
    }
    if($kind==='nvpanel'){
        if(!function_exists('nvpanel_base_ok') || !nvpanel_base_ok($url) || parse_url($url,PHP_URL_PORT)!==null
            || strlen($password)<8 || strlen($password)>200 || preg_match('/[\x00-\x20\x7f]/',$password)
            || preg_match('/^(example|changeme|token|password|secret|YOUR_TOKEN)$/iD',$password))
            throw new InvalidArgumentException('دامنهٔ HTTPS بدون مسیر و توکن مصرف‌کنندهٔ معتبر وارد کنید.');
        $url=nvpanel_origin($url);
        $panel=['type'=>'nvpanel','url_panel'=>$url,'linksubx'=>$url,'password_panel'=>$password,
            'username_panel'=>'','version_panel'=>'0','inboundid'=>'0','inbound_deactive'=>'0'];
        if(!vp_nv_authenticated($panel)) throw new InvalidArgumentException('اتصال و توکن ویرانت تأیید نشد. تغییری ذخیره نشد.');
        return $panel;
    }
    if($kind==='hiddify')return ['type'=>$kind,'version_panel'=>'0','url_panel'=>$url,'username_panel'=>'null',
        'password_panel'=>'null','secret_code'=>$password,'inboundid'=>'1','inbound_deactive'=>'1'];
    $url=$mode==='manual'?'null':$url;
    return ['type'=>$kind==='pasarguard'?'marzban':$kind,'version_panel'=>$kind==='pasarguard'?'1':'0',
        'url_panel'=>$url,'linksubx'=>$url,'username_panel'=>$mode==='login'?$login:'null',
        'password_panel'=>in_array($mode,['login','token'],true)?$password:'null',
        'inboundid'=>$kind==='eylan'?$inbound:'1','inbound_deactive'=>$kind==='eylan'?$inbound:'1'];
}

function vp_nv_authenticated(array $panel): bool {
    try {
        $reply=nvpanel_request($panel,'GET','/balance?cached=1',null,20);
        return (int)$reply['status']===200 && !empty($reply['json']['ok'])
            && ($reply['json']['code']??'')!=='unauthorized';
    } catch(Throwable $e) {return false;}
}
