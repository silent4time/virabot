<?php
declare(strict_types=1);
// Root-owned helper, always called by the unprivileged updater. Reads the live
// app config only as the existing app user; credentials go to a private temp file.
if (PHP_SAPI !== 'cli' || (!function_exists('posix_geteuid') || posix_geteuid() === 0) || count($argv) !== 3) {
    exit(1);
}
$root = realpath($argv[1]);
$target = $argv[2];
$parent = realpath(dirname($target));
if ($root === false || !is_file($root . '/config.php') || is_link($root . '/config.php')
    || $parent === false || !str_starts_with($parent, '/tmp/virabot-auto-')
    || basename($target) !== 'client.cnf') {
    exit(1);
}
ob_start();
require $root . '/config.php';
ob_end_clean();
if (!isset($pdo) || !($pdo instanceof PDO) || !isset($dbname, $usernamedb, $passworddb)) {
    exit(1);
}
if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string) $dbname)
    || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', (string) $usernamedb)) {
    exit(1);
}
foreach ([$dbhost ?? 'localhost', $usernamedb, $passworddb] as $v) {
    if (preg_match('/[\x00\r\n]/', (string) $v)) {
        exit(1);
    }
}
$esc = static fn ($v) => str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v);
$cnf = "[client]\nhost=\"" . $esc($dbhost ?? 'localhost') . "\"\nuser=\"" . $esc($usernamedb)
     . "\"\npassword=\"" . $esc($passworddb) . "\"\n";
$fp = fopen($target, 'x');
if ($fp === false || !chmod($target, 0600) || fwrite($fp, $cnf) !== strlen($cnf)) {
    exit(1);
}
fclose($fp);
echo $dbname;
