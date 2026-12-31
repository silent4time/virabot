<?php
require_once __DIR__.'/inc/operations.php';
$root = dirname(__DIR__);
require_once $root.'/update_channel.php';
header('Cache-Control: no-store');

function panel_update_snapshot(string $root): array {
    $file = vb_update_storage($root).'/update-status.json';
    $status = json_decode((string)@file_get_contents($file), true);
    $status = is_array($status) ? $status : [];
    $steps = vb_update_progress_steps();
    $index = array_search($status['detail'] ?? '', array_keys($steps), true);
    $state = $status['state'] ?? '';
    $active = in_array($state, ['queued','running'], true);
    $done = $state === 'applied' ? count($steps) : ($state === 'running' ? $index : 0);
    $text = vb_update_progress_text($status);
    return ['active'=>$active, 'done'=>$done, 'max'=>count($steps),
        'text'=>preg_replace('/\n[🟩⬜]+.*$/u','',$text)];
}
$snapshot = panel_update_snapshot($root);
if (isset($_GET['status'])) {
    header('Content-Type: application/json');
    echo json_encode($snapshot);
    exit;
}
$busy = vb_update_active_queue($root);
$worker = vb_update_worker_registered($root);
$info = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check_post();
    $cmd = vp_input('cmd');
    $ticket = $_SESSION['about_install'] ?? [];
    unset($_SESSION['about_install']);
    if ($busy) vp_done('درخواست دیگری در حال اجراست.', 'error');
    if ($cmd === 'install') {
        if (!$worker || empty($ticket['nonce']) || !hash_equals($ticket['nonce'], vp_input('nonce'))
            || $ticket['expires'] < time()) vp_done('دوباره نسخه را بررسی کنید.', 'error');
        $info = vb_update_availability($root, null, true);
        if ($info['state'] !== 'available' || $info['remote'] !== $ticket['version'])
            vp_done('نسخهٔ انتخابی تأیید نشد. دوباره بررسی کنید.', 'error');
        $job = vb_update_enqueue($root, ['from_id'=>(string)$actor['id_admin'],
            'rule'=>'administrator','in_admin_ids'=>true], $ticket['version'], time());
        if (empty($job['ok'])) vp_done('ثبت درخواست نصب ممکن نشد. وضعیت صف را بررسی کنید.', 'error');
        vp_audit('update.queued', $ticket['version']);
        vp_done('درخواست نصب روی سرور ثبت شد.');
    }
    if ($cmd === 'check') {
        $info = vb_update_availability($root, null, true);
        if ($worker && $info['state'] === 'available') {
            $_SESSION['about_install'] = ['nonce'=>bin2hex(random_bytes(24)),
                'version'=>$info['remote'], 'expires'=>time()+600];
        }
    }
}
vp_head('دربارهٔ ویرابات','about');
?>
<section class="card">
<h2>ویرابات <bdi dir="ltr"><?= ve(vb_update_local_version($root)) ?></bdi></h2>
<p>سازنده <a dir="ltr" href="https://github.com/silent4time/virabot">silent4time</a></p>
<form method="post"><?php vp_csrf() ?>
<button class="btn btn-primary" name="cmd" value="check" <?= $busy?'disabled':'' ?>>بررسی به‌روزرسانی</button>
</form>
<?php if ($info): ?>
<p role="status"><?= nl2br(ve($info['message'])) ?></p>
<?php if ($info['state']==='available'): ?>
<form method="post" onsubmit="return confirm('نصب این نسخه روی سرور شروع شود؟')">
<?php vp_csrf() ?>
<input type="hidden" name="nonce" value="<?= ve($_SESSION['about_install']['nonce']??'') ?>">
<button class="btn btn-primary" name="cmd" value="install" <?= $worker?'':'disabled' ?>>نصب نسخهٔ <?= ve($info['remote']) ?></button>
</form>
<?php endif; endif; ?>
<?php if (!$worker): ?><p>نصب خودکار روی این سرور ثبت نشده است. برای راه‌اندازی، مدیر سرور یک بار <code dir="ltr">sudo virabot update-bootstrap</code> را اجرا کند.</p><?php endif ?>
</section>
<section class="card">
<h3>وضعیت دانلود و نصب روی سرور</h3>
<p id="phase" style="white-space:pre-line" aria-live="polite"><?= ve($snapshot['text'] ?: 'هنوز گزارشی ثبت نشده است.') ?></p>
<progress id="installProgress" aria-label="مراحل تکمیل‌شده" style="width:100%;accent-color:#eaba24" max="<?= $snapshot['max'] ?>" <?php if($snapshot['done']!==false): ?>value="<?= $snapshot['done'] ?>"<?php endif ?>></progress>
<p id="connection"></p>
<a href="about.php">تازه‌سازی وضعیت</a>
</section>
<?php if ($busy || $snapshot['active']): ?>
<script>
const phase = document.getElementById('phase'), bar = document.getElementById('installProgress');
async function updatePhase() {
    const note = document.getElementById('connection');
    try {
        const res = await fetch('about.php?status=1', {cache:'no-store',signal:AbortSignal.timeout(12000)});
        if (res.redirected || res.status===403) {
            note.textContent='برای مشاهدهٔ وضعیت دوباره وارد شوید.';
            return;
        }
        if (!res.ok) throw Error();
        const s = await res.json();
        if (!s.text) throw Error();
        if (!s.active) return location.replace('about.php');
        phase.textContent=s.text;
        if (s.done===false) bar.removeAttribute('value');
        else bar.value=s.done;
        note.textContent='';
    } catch {
        note.textContent='ارتباط با سرور برقرار نشد. تلاش دوباره…';
    }
    setTimeout(updatePhase,3000);
}
setTimeout(updatePhase,2000);
</script>
<?php endif; vp_end(); ?>
