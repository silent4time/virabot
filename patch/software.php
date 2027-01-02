<?php
const VB_APP_LIMIT = 536870912;
const VB_APP_EXT = ['apk','apks','xapk','ipa','exe','msi','msix','dmg','pkg','deb','rpm','appimage','zip','7z','rar','gz'];

function vb_app_origin(string $value):string {
    $value=rtrim(trim($value),'/');
    if(strlen($value)>255 || !preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?$~iD',$value) || !filter_var($value,FILTER_VALIDATE_URL))
        throw new InvalidArgumentException('نشانی HTTPS دامنه را بدون مسیر وارد کنید.');
    return $value;
}

function vb_app_base(PDO $pdo):string {
    global $domainhosts;
    $custom=$pdo->query('SELECT origin FROM vb_download_settings WHERE id=1')->fetchColumn();
    if($custom==='main')return 'https://'.rtrim(preg_replace('~^https?://~i','',(string)$domainhosts),'/');
    if(!$custom)return '';
    if(str_ends_with($custom,'/d'))return vb_app_origin(substr($custom,0,-2)).'/d';
    return vb_app_origin($custom);
}

function vb_app_url(string $base,string $token):string {
    return str_ends_with($base,'/d')?$base.'/'.$token:$base.'/panel/d.php?k='.$token;
}

function vb_app_path(string $key):string {
    if(!preg_match('/^[a-f0-9]{48}$/D',$key))throw new InvalidArgumentException('شناسهٔ فایل نامعتبر است.');
    return __DIR__.'/storage/software/'.$key.'.bin';
}

function vb_app_send(PDO $pdo,$chat,$selected):void {
    try {
        $ids=json_decode((string)$selected,true);
        if(!is_array($ids)||!$ids||!$chat)return;
        $ids=array_unique(array_map('intval',$ids));
        $q=$pdo->prepare('SELECT title,token FROM vb_software WHERE enabled=1 AND id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY title,id');
        $q->execute(array_values($ids));
        $base=vb_app_base($pdo);
        if($base==='')return;
        $links=[];
        foreach($q as $file){
            $links[]='📥 '.$file['title']."\n".vb_app_url($base,$file['token']);
        }
        foreach(array_chunk($links,8) as $chunk){
            telegram('sendMessage',['chat_id'=>$chat,'text'=>"دانلود نرم‌افزارهای سرویس\n\n".implode("\n\n",$chunk),'disable_web_page_preview'=>true]);
        }
    }catch(Throwable $e){error_log('Software delivery failed');}
}
