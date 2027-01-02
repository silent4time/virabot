<?php
// Only fixed, read-only API calls or an isolated login. Never return response bodies.
function vp_probe_error(int $http,int $errno=0):string {
    return match($errno){
        6=>'دامنه پیدا نشد. نشانی و DNS سرور ربات را بررسی کنید.',
        7=>'اتصال برقرار نشد. پورت، فایروال و اجرای پنل را بررسی کنید.',
        28=>'زمان پاسخ تمام شد. مسیر شبکه و بار سرور را بررسی کنید.',
        35,51,58,60,77,83,90,91=>'خطای TLS. نام دامنه، اعتبار گواهی و زنجیرهٔ صادرکننده را بررسی کنید.',
        default=>match($http){
            0=>'پاسخی دریافت نشد. نشانی HTTPS، پورت و دسترسی سرور را بررسی کنید.',
            401=>'احراز هویت رد شد (401). کلید یا مشخصات ورود را بررسی کنید.',
            403=>'دسترسی رد شد (403). مجوز حساب و محدودیت IP را بررسی کنید.',
            404=>'مسیر API پیدا نشد (404). نسخه و نشانی پایه را بررسی کنید.',
            429=>'محدودیت درخواست (429). کمی بعد دوباره امتحان کنید.',
            301,302,303,307,308=>'تغییر مسیر دریافت شد. نشانی نهایی HTTPS را وارد کنید.',
            default=>"پاسخ مورد انتظار دریافت نشد (HTTP $http). نسخهٔ API و مجوز حساب را بررسی کنید."
        }
    };
}

function vp_probe_valid(string $kind,array $data):bool {
    if(!empty($data['error']) || ($data['success']??true)===false)return false;
    return match($kind){
        'mirza_agent'=>is_array($data['obj']??null),
        'x-ui_single'=>($data['success']??false)===true && is_array($data['obj']??null),
        's_ui'=>($data['success']??false)===true && is_array($data['obj']['clients']??null),
        'alireza_single'=>($data['success']??false)===true,
        'WGDashboard'=>($data['status']??false)===true && is_array($data['data']??null),
        'mikrotik'=>isset($data['version'],$data['uptime']),
        'hiddify'=>isset($data['stats']['system']) || isset($data['cpu_percent']) || isset($data['cpu']) || isset($data['memory']) || isset($data['ram_percent']),
        default=>false
    };
}

function vp_extra_probe(array $panel):array {
    $kind=$panel['type'];
    $url=rtrim(trim($panel['url_panel']),'/');
    if(in_array($kind,['mikrotik','ibsng'],true) && !str_contains($url,'://'))$url='https://'.$url;
    if(!filter_var($url,FILTER_VALIDATE_URL) || parse_url($url,PHP_URL_SCHEME)!=='https'
        || parse_url($url,PHP_URL_USER)!==null || strpbrk($url,'?#')!==false)
        return [false,'نشانی پایهٔ HTTPS معتبر لازم است.'];
    $key=(string)($kind==='hiddify'?($panel['secret_code']??''):$panel['password_panel']);
    $login=(string)($panel['username_panel']??'');
    if(in_array(trim($key),['','null'],true) || strpbrk($key,"\r\n")!==false)
        return [false,'کلید یا رمز ثبت نشده است. اطلاعات اتصال را ویرایش کنید.'];
    $headers=['Accept: application/json'];
    $opts=[];
    switch($kind){
        case 'mikrotik':
            $url.='/rest/system/resource';
            $opts[CURLOPT_USERPWD]=$login.':'.$key;
            break;
        case 'ibsng':
        case 'alireza_single':
            $url.=$kind==='ibsng'?'/IBSng/admin/':'/login';
            $opts[CURLOPT_POSTFIELDS]=http_build_query(['username'=>$login,'password'=>$key]);
            break;
        case 'WGDashboard':
            $url.='/api/getWireguardConfigurationInfo?configurationName='.rawurlencode($panel['inboundid']);
            $headers[]='wg-dashboard-apikey: '.$key;
            break;
        case 's_ui':
            $url.='/apiv2/clients';
            $headers[]='Token: '.$key;
            break;
        case 'hiddify':
            $url.='/api/v2/admin/server_status/';
            $headers[]='Hiddify-API-Key: '.$key;
            break;
        case 'mirza_agent':
        case 'x-ui_single':
            $url.=$kind==='mirza_agent'?'?actions=list_panel':'/panel/api/inbounds/list';
            $headers[]='Authorization: Bearer '.$key;
            break;
        default:return [false,'نوع پنل ناشناخته است.'];
    }
    $ch=curl_init($url);
    curl_setopt_array($ch,$opts+[
        CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15
    ]);
    $body=curl_exec($ch);
    $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $redirect=(string)curl_getinfo($ch,CURLINFO_REDIRECT_URL);
    $errno=curl_errno($ch);
    curl_close($ch);
    if($errno)return [false,vp_probe_error($code,$errno)];
    if($kind==='ibsng'){
        $ok=($code===200 && str_contains((string)$body,'admin_index')) ||
            (in_array($code,[302,303],true) && parse_url($redirect,PHP_URL_HOST)===parse_url($url,PHP_URL_HOST)
            && str_contains((string)parse_url($redirect,PHP_URL_PATH),'/IBSng/admin/admin_index'));
    }else{
        $data=json_decode((string)$body,true);
        $ok=$code===200 && is_array($data) && vp_probe_valid($kind,$data);
    }
    return [$ok,$ok?'دسترسی پنل تأیید شد.':vp_probe_error($code)];
}
