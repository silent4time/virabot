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
imagepng($icon);
