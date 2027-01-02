<?php
require __DIR__.'/inc/operations.php';
require_once __DIR__.'/../software.php';
if($_SERVER['REQUEST_METHOD']==='POST'){
    $action=vp_input('action');
    if($action==='domain'){
        try{$origin=isset($_POST['main'])?'main':(vp_input('origin')===''?'':vb_app_origin(vp_input('origin')));}
        catch(InvalidArgumentException $e){vp_done($e->getMessage(),'error');}
        if($origin!=='' && $origin!=='main' && isset($_POST['short'])){
            if(strlen($origin)>253)vp_done('نام دامنه طولانی است.','error');
            $origin.='/d';
        }
        db_query($pdo,'REPLACE INTO vb_download_settings(id,origin) VALUES(1,?)',[$origin]);
        vp_audit('software.domain',1);
        vp_done('تنظیم دامنه ذخیره شد.');
    }
    if($action==='toggle'){
        $id=(int)vp_input('id');
        db_query($pdo,'UPDATE vb_software SET enabled=? WHERE id=?',[(int)(vp_input('enable')==='1'),$id]);
        vp_audit('software.toggle',$id);
        vp_done('وضعیت دانلود تغییر کرد.');
    }
    header('Content-Type: application/json; charset=utf-8');
    try{
        if($action!=='part')throw new InvalidArgumentException('درخواست نامعتبر است.');
        $part=$_FILES['part']??[];
        if(($part['error']??1)!==UPLOAD_ERR_OK || !is_uploaded_file($part['tmp_name']) || $part['size']<1 || $part['size']>524288)
            throw new InvalidArgumentException('دریافت بخش فایل ناموفق بود. محدودیت آپلود سرور را بررسی کنید.');
        $offset=(int)vp_input('offset');
        $key=vp_input('key');
        if($offset===0){
            $title=vp_input('title');
            $name=basename(str_replace('\\','/',vp_input('filename')));
            $size=(int)vp_input('size');
            if($title==='' || mb_strlen($title)>80 || mb_strlen($name)>180 || preg_match('/[[:cntrl:]]/',$name.$title)
                || !in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),VB_APP_EXT,true)
                || $size<1 || $size>VB_APP_LIMIT)throw new InvalidArgumentException('نام، پسوند یا حجم فایل معتبر نیست.');
            $key=bin2hex(random_bytes(24));
            $dir=dirname(vb_app_path($key));
            if(!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir))throw new RuntimeException();
            foreach(glob($dir.'/*.part')?:[] as $old)if(filemtime($old)<time()-86400)@unlink($old);
            $_SESSION['vb_upload']=compact('key','title','name','size');
        }
        $job=$_SESSION['vb_upload']??null;
        if(!$job || !hash_equals($job['key'],$key))throw new InvalidArgumentException('نشست آپلود تغییر کرده است. دوباره آغاز کنید.');
        $path=vb_app_path($key);
        $tmp=$path.'.part';
        $next=$offset+$part['size'];
        if($next>$job['size'] || ($offset!==0 && (!is_file($tmp)||filesize($tmp)!==$offset)))throw new RuntimeException();
        if(file_put_contents($tmp,file_get_contents($part['tmp_name']),FILE_APPEND|LOCK_EX)!==$part['size'])throw new RuntimeException();
        if($next===$job['size']){
            if(!rename($tmp,$path))throw new RuntimeException();
            try{
                db_query($pdo,'INSERT INTO vb_software(title,filename,bytes,storage_key,token) VALUES(?,?,?,?,?)',
                    [$job['title'],$job['name'],$next,$key,bin2hex(random_bytes(16))]);
            }catch(Throwable $e){@unlink($path);throw $e;}
            unset($_SESSION['vb_upload']);
            vp_audit('software.upload',$pdo->lastInsertId());
        }
        echo json_encode(['key'=>$key,'next'=>$next]);
    }catch(Throwable $e){
        http_response_code(400);
        echo json_encode(['error'=>$e instanceof InvalidArgumentException?$e->getMessage():'آپلود انجام نشد. فضای آزاد و دسترسی نوشتن سرور را بررسی کنید.']);
    }
    exit;
}
$base=vb_app_base($pdo);
$main=$pdo->query('SELECT origin FROM vb_download_settings WHERE id=1')->fetchColumn()==='main';
$short=!$main && str_ends_with($base,'/d');
$files=db_fetchAll($pdo,'SELECT id,title,filename,bytes,token,enabled FROM vb_software ORDER BY id DESC');
vp_head('نرم‌افزارها','software','فایل‌های مورد نیاز هر محصول را زیر توضیحات آن انتخاب کنید.');
?>
<div class="grid">
<section class="card"><h2>افزودن نرم‌افزار</h2>
<form id="upload" method="post" enctype="multipart/form-data"><?php vp_csrf() ?>
<label>نام نمایشی<input name="title" placeholder="مثلاً نسخهٔ اندروید" required maxlength="80"></label>
<label>فایل تا ۵۱۲ مگابایت<input type="file" name="binary" required accept=".<?=implode(',.',VB_APP_EXT)?>"></label>
<button class="btn btn-primary">آپلود فایل</button>
<progress hidden max="100" value="0"></progress><output aria-live="polite"></output>
</form><small dir="ltr"><?=implode(' · ',VB_APP_EXT)?></small></section>
<section class="card"><h2>دامنهٔ دانلود</h2>
<form method="post"><?php vp_csrf() ?><input type="hidden" name="action" value="domain">
<label>نشانی HTTPS<input name="origin" type="url" dir="ltr" value="<?=ve($main?'':($short?substr($base,0,-2):$base))?>" placeholder="https://dl.example.com"></label>
<label style="display:flex"><input type="checkbox" name="short" <?=$short?'checked':''?>>مسیر کوتاه روی دامنهٔ جدا</label>
<label style="display:flex"><input type="checkbox" name="main" <?=$main?'checked':''?>>نمایش دامنهٔ اصلی به مشتری</label>
<button class="btn btn-primary">ذخیره</button></form>
<p>برای دامنهٔ جدا، مسیر <bdi>/panel/d.php</bdi> را با حفظ پارامترها و بدون تغییر مسیر به سرور ربات وصل کنید. لینک را پیش از فروش آزمایش کنید.</p>
<details><summary>راهنمای مسیر کوتاه</summary>
<p>مثال لینک <bdi>https://dl.example.com/d/…</bdi></p>
<p>در میزبان HTTPS دامنهٔ دانلود، مسیر زیر را به‌صورت داخلی به فایل دانلود وصل کنید. نمونه برای Apache با ماژول rewrite و ریشهٔ یکسان با ربات در تنظیمات VirtualHost</p>
<pre dir="ltr" style="white-space:pre-wrap;overflow-wrap:anywhere">RewriteEngine On
RewriteRule ^/d/([a-f0-9]{32})$ /panel/d.php?k=$1 [L]</pre>
<p>روی دامنهٔ دانلود فقط مسیر دانلود را در دسترس بگذارید. این تنظیم به‌تنهایی DNS یا گواهی دامنه را ایجاد نمی‌کند.</p></details>
<?php if(!$base): ?><strong>تا انتخاب دامنه، ارسال لینک متوقف است.</strong><?php endif ?>
</section></div>
<section class="card"><h2>فایل‌ها · <?=count($files)?></h2>
<p>هر کسی که لینک را داشته باشد می‌تواند فایل را بگیرد. غیرفعال‌سازی، دانلود از لینک‌های قبلی را هم متوقف می‌کند.</p>
<?php if($files): ?><div class="ops-table"><table><thead><tr><th>نرم‌افزار</th><th>فایل</th><th>حجم</th><th>وضعیت</th><th>عملیات</th></tr></thead><tbody>
<?php foreach($files as $f): ?><tr><td><?=ve($f['title'])?></td><td dir="auto"><?=ve($f['filename'])?></td>
<td data-sort-value="<?=$f['bytes']?>"><?=number_format($f['bytes']/1048576,2)?> MB</td><td><?=$f['enabled']?'فعال':'غیرفعال'?></td>
<td><form method="post"><?php vp_csrf() ?><input type="hidden" name="id" value="<?=(int)$f['id']?>"><input type="hidden" name="action" value="toggle">
<button name="enable" value="<?=$f['enabled']?'0':'1'?>" class="btn btn-ghost"><?=$f['enabled']?'غیرفعال کردن':'فعال کردن'?></button>
<?php if($base && $f['enabled']): ?><a rel="noreferrer" href="<?=ve(vb_app_url($base,$f['token']))?>">آزمایش دانلود</a><?php endif ?>
</form></td></tr><?php endforeach ?></tbody></table></div><?php else: ?>هنوز فایلی آپلود نشده است.<?php endif ?></section>
<script>
const upload=document.getElementById('upload');
const mainDomain=document.querySelector('[name=main]');
mainDomain.onchange=()=>{
 mainDomain.form.elements.origin.disabled=mainDomain.checked;
 mainDomain.form.elements.short.disabled=mainDomain.checked;
};
mainDomain.onchange();
upload.onsubmit=async e=>{
 e.preventDefault();
 const file=upload.elements.binary.files[0], title=upload.elements.namedItem('title').value;
 const bar=upload.querySelector('progress'),out=upload.querySelector('output'),btn=upload.querySelector('button');
 if(!file.size||file.size><?=VB_APP_LIMIT?>){out.textContent='حجم فایل معتبر نیست.';return}
 btn.disabled=true;bar.hidden=false;bar.value=0;out.textContent='در حال آپلود…';
 try{
  let key='',offset=0;
  while(offset<file.size){
   const data=new FormData(),end=Math.min(file.size,offset+524288);
   for(const [k,v] of Object.entries({action:'part',_csrf:upload.elements._csrf.value,title,filename:file.name,size:file.size,key,offset,part:file.slice(offset,end)}))data.append(k,v);
   const response=await fetch('software.php',{method:'POST',body:data,redirect:'error'});
   const result=await response.json();
   if(result.error){out.textContent=result.error;return}
   if(!response.ok||result.next!==end)throw Error();
   key=result.key;offset=end;bar.value=100*offset/file.size;out.textContent=Math.floor(bar.value)+'٪';
  }
  location.replace('software.php');
 }catch{out.textContent='ارتباط قطع شد. نشست و محدودیت آپلود سرور را بررسی کنید.'}
 finally{btn.disabled=false}
};
</script>
<?php vp_end() ?>
