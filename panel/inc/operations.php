<?php
require_once __DIR__.'/config.php';
require_auth();
require_once __DIR__.'/../../deposit.php';
$actor = db_fetch($pdo, 'SELECT id_admin,rule FROM admin WHERE username=?', [$_SESSION['admin_user']]);
if (($actor['rule'] ?? '') !== 'administrator') {
    http_response_code(403);
    exit('این بخش مخصوص مدیر اصلی است.');
}
define('VB_PANEL_OUTBOUND',true);
function ve($s) {return htmlspecialchars((string)$s, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');}
function vp_input($name) {return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';}
function vp_csrf() {echo '<input type="hidden" name="_csrf" value="'.ve(csrf_token()).'">';}
function vp_done($message, $type='success') {
    if(($_SERVER['HTTP_X_VB_CHECK']??'')==='1' && (vp_input('action')==='probe'||vp_input('cmd')==='check')){
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>$type==='success','message'=>$message],JSON_UNESCAPED_UNICODE);
        exit;
    }
    flash($type, $message);
    header('Location: '.basename($_SERVER['SCRIPT_NAME']),true,303);
    exit;
}
function vp_audit($event,$ref) {
    global $pdo,$actor;
    db_query($pdo,'INSERT INTO vb_panel_log (actor,event,reference,created) VALUES (?,?,?,?)',
        [$actor['id_admin'],$event,substr((string)$ref,0,80),time()]);
}
function vp_head($title,$nav,$lede='') {
    global $textbotlang,$pdo;
    $pageTitle=$title; $activeNav=$nav; $pageLede=$lede;
    include __DIR__.'/layout_head.php';
    echo '<style>
    .ops{display:grid;gap:16px;min-width:0}.ops .card{padding:18px;overflow:auto;margin:0}
    .ops summary{cursor:pointer;font-weight:700;padding-block:10px}
    .ops .card details{padding-block:6px}.ops .card details+details{border-top:1px solid #88714344}.ops .card{overflow-wrap:anywhere}
    .ops form,.ops .bar{display:flex;flex-wrap:wrap;align-items:end;gap:12px;margin:10px 0}
    .ops label{display:grid;gap:6px;max-width:100%}
    .ops input,.ops select,.ops textarea{color:inherit;background:var(--bg,#211f1b);border:1px solid #817047;border-radius:8px;padding:10px;max-width:100%;font:inherit}
    .ops .ops-table{max-width:100%;overflow-x:auto;overscroll-behavior-inline:contain}
    .ops .ops-table:focus-visible{outline:2px solid #e7bb4a;outline-offset:2px}
    .ops option{background:#211f1b;color:#fff}.ops table{border-collapse:collapse;width:100%}
    .ops td,.ops th{padding:12px;text-align:right;border-bottom:1px solid #88714355;white-space:nowrap}
    .ops img{max-width:100%;max-height:420px}.ops .muted{opacity:.8}.ops a{color:#e7bb4a}
    .ops .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(280px,100%),1fr));gap:12px}
    </style><div class="ops">';
}
function vp_end(){global $textbotlang;echo '</div>';include __DIR__.'/layout_foot.php';}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf_token();
    csrf_check_post();
}
