<?php
/** manage.sh copies every patch file the bot loads, in BOTH install and update. */
declare(strict_types=1);
$fail = 0;
$pass = 0;
function check(bool $ok, string $name): void
{
    global $fail, $pass;
    if ($ok) {
        $pass++;
        echo "ok  $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name\n";
}
$root = dirname(__DIR__);
$ms = file_get_contents("$root/manage.sh");
preg_match('/^PATCH_FILES=\(([^)]*)\)/m', $ms, $m);
$list = isset($m[1]) ? preg_split('/\s+/', trim($m[1])) : [];
check(count($list) > 10, 'PATCH_FILES array defined once at top level');
check(substr_count($ms, 'for f in "${PATCH_FILES[@]}"; do') === 1 && strpos($ms, 'auto_update_setup --manual') !== false, 'installer copies PATCH_FILES; worker coverage is verified by auto_update_worker_test.py');
check(substr_count($ms, 'cp -f "${src_patch}/cronbot/"*.php') === 1 && strpos(file_get_contents("$root/tools/auto_worker.py"), 'cronbot/" + p.name') !== false, 'installer and worker copy cronbot PHP files');
foreach ($list as $f) {
    check(is_file("$root/patch/$f"), "listed file exists: patch/$f");
}
// every patch/*.php reachable by require/include from the runtime entry points
$entries = ['function.php', 'index.php', 'admin.php', 'table.php', 'keyboard.php', 'botapi.php', 'deposit_api.php', 'panels.php'];
foreach (glob("$root/patch/cronbot/*.php") as $c) {
    $entries[] = 'cronbot/' . basename($c);
}
foreach (glob("$root/panel/*.php") as $c) {
    $entries[] = '../panel/' . basename($c);
}
$seen = [];
$queue = $entries;
while ($queue) {
    $e = array_shift($queue);
    $path = "$root/patch/$e";
    if (isset($seen[$e]) || !is_file($path)) {
        continue;
    }
    $seen[$e] = true;
    preg_match_all('~(?:require|include)(?:_once)?\s*\(?\s*(?:__DIR__\s*\.\s*)?[\'"](?:\.\./|/\.\./|/)?([A-Za-z0-9_]+\.php)[\'"]~', (string) file_get_contents($path), $mm);
    foreach ($mm[1] as $dep) {
        if (is_file("$root/patch/$dep")) {
            $queue[] = $dep;
        }
    }
}
$loaded = array_values(array_filter(array_keys($seen), function ($f) {
    return strpos($f, '/') === false;
}));
foreach ($loaded as $f) {
    check(in_array($f, $list, true), "runtime-loaded patch/$f is copied by install + update");
}
check(in_array('card_payment.php', $loaded, true) && in_array('nvpanel.php', $loaded, true) && in_array('nvpanel_ovpn.php', $loaded, true), 'card_payment.php and nvpanel*.php are detected as runtime files');
// nothing new can be forgotten: each top-level patch/*.php is listed or explicitly excluded
$excluded = ['config.template.php', 'admin_connectix_snippet.php', 'lang-fa.php', 'nvpanel_setup.php', 'nvpanel_ovpn_import.php'];
foreach (glob("$root/patch/*.php") as $pf) {
    $f = basename($pf);
    check(in_array($f, $list, true) || in_array($f, $excluded, true), "patch/$f is listed or deliberately excluded");
}
check((bool) preg_match('~SCRIPT_DIR\}/patch/nvpanel_setup\.php~', $ms) && (bool) preg_match('~SCRIPT_DIR\}/patch/nvpanel_ovpn_import\.php~', $ms), 'excluded CLI tools run from the source tree (virabot nvpanel-setup / nvpanel-ovpn-import)');
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
