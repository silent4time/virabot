<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once __DIR__.'/inc/config.php';
if(isset($_SESSION['v6_owner'])) db_query($pdo,'DELETE FROM vb_sessions WHERE sid=? AND owner=?',[v6_token(),$_SESSION['v6_owner']]);
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
}
session_destroy();
header('Location: login.php');
echo '<meta http-equiv="refresh" content="0;url=login.php">';
exit;
