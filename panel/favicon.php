<?php
// Render just the V mark of the existing 1594×549 wordmark for browser tabs.
header('Cache-Control: public, max-age=604800');
header('Content-Type: image/png');
$path=__DIR__.'/virabot-logo.png';
if (!function_exists('imagecreatefrompng') || !($logo=imagecreatefrompng($path))) {
    readfile($path);
    exit;
}
$icon=imagecreatetruecolor(96,96);
imagefill($icon,0,0,imagecolorallocate($icon,25,22,17));
imagecopyresampled($icon,$logo,3,8,0,0,90,79,632,549);
imagesavealpha($icon,true);
imagealphablending($icon,false);
$clear=imagecolorallocatealpha($icon,0,0,0,127);
for($x=0;$x<22;$x++)for($y=0;$y<22;$y++){
    if(($x-21.5)**2+($y-21.5)**2<=22**2)continue;
    foreach([$x,95-$x] as $i)foreach([$y,95-$y] as $j)imagesetpixel($icon,$i,$j,$clear);
}
$size=(int)($_GET['size']??96);
if(in_array($size,[192,512],true)){
    $scaled=imagescale($icon,$size,$size);
    imagesavealpha($scaled,true);
    imagepng($scaled);
}else imagepng($icon);
