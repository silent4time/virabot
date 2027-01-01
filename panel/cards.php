<?php
require __DIR__.'/inc/operations.php';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $id=vp_input('id');
    $old=$id!=='' ? vb_dep_find_card($pdo,$id) : null;
    if ($id!=='' && !$old) vp_done('کارت پیدا نشد.','error');
    $num=preg_replace('/[ -]/','',vb_dep_digits(vp_input('number')));
    $name=vp_input('holder');
    $account=vb_dep_normalize_card_detail('account_number',vp_input('account'));
    $iban=vb_dep_normalize_card_detail('iban',vp_input('iban'));
    $enabled=isset($_POST['enabled']) ? 1 : 0;
    $remove=vp_input('do')==='delete';
    if ($remove && (!$old || vp_input('confirm')!=='yes')) vp_done('حذف را تأیید کنید.','error');
    if (!$remove && (!preg_match('/^[0-9]{16}$/D',$num) || !$name || mb_strlen($name)>100 || strpbrk($name,'<>')!==false || $account===null || $iban===null))
        vp_done('شماره کارت ۱۶ رقمی، نام صاحب کارت، حساب و شبا را بررسی کنید.','error');
    try {
        $pdo->beginTransaction();
        if ($old && ($remove || $num!==$old['cardnumber'])) {
            $open=db_count($pdo,"SELECT COUNT(*) FROM Payment_report WHERE shown_last4=? AND payment_Status IN ('Unpaid','waiting')",[substr($old['cardnumber'],-4)]);
            if ($open) {
                $pdo->rollBack();
                vp_done('فاکتور باز با این چهار رقم پایانی وجود دارد. فعلاً کارت را غیرفعال کنید.','warning');
            }
        }
        if ($remove) {
            db_query($pdo,'DELETE FROM card_number WHERE cardnumber=?',[$old['cardnumber']]);
        } elseif ($old) {
            db_query($pdo,'UPDATE card_number SET cardnumber=?,namecard=?,account_number=?,iban=?,enabled=? WHERE cardnumber=?',[$num,$name,$account,$iban,$enabled,$old['cardnumber']]);
        } else {
            db_query($pdo,'INSERT INTO card_number(cardnumber,namecard,account_number,iban,enabled) VALUES (?,?,?,?,?)',[$num,$name,$account,$iban,$enabled]);
        }
        vp_audit($remove?'card.delete':($old?'card.edit':'card.add'),substr($remove?$old['cardnumber']:$num,-4));
        $pdo->commit();
    } catch(Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        vp_done('ذخیره نشد. تکراری بودن شماره کارت را بررسی کنید.','error');
    }
    vp_done($remove?'کارت حذف شد.':'کارت ذخیره شد.');
}
vp_head('کارت‌های بانکی','cards','فقط کارت‌های فعال برای فاکتور جدید انتخاب می‌شوند. اطلاعات کارت‌های قبلی را تا تسویه نگه دارید.');
$cards=vb_dep_cards($pdo);
if (!array_filter($cards,fn($c)=>$c['enabled'])) echo '<p class="notice notice-warn">هیچ کارت فعالی برای پرداخت وجود ندارد.</p>';
foreach(array_merge([[]],$cards) as $card):
?>
<details <?php if($card): ?> data-list-item data-sort-labels="صاحب کارت|وضعیت" data-k0="<?= htmlspecialchars((string)($card['namecard']??''),ENT_QUOTES) ?>" data-k1="<?= htmlspecialchars((string)($card['enabled']??''),ENT_QUOTES) ?>" <?php endif; ?> class="card" <?= !$cards?'open':'' ?>>
<summary><?= $card ? ve($card['namecard']).' · '.ve(substr($card['cardnumber'],-4)).($card['enabled']?' · فعال':' · غیرفعال') : '＋ افزودن کارت' ?></summary>
<form method="post"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= $card?vb_dep_card_id($card['cardnumber']):'' ?>">
<label>شماره کارت<input dir="ltr" inputmode="numeric" required name="number" value="<?= ve($card['cardnumber']??'') ?>"></label>
<label>صاحب کارت<input required maxlength="100" name="holder" value="<?= ve($card['namecard']??'') ?>"></label>
<label>حساب<input dir="ltr" name="account" value="<?= ve($card['account_number']??'') ?>"></label>
<label>شبا<input dir="ltr" name="iban" value="<?= ve($card['iban']??'') ?>"></label>
<label>فعال<input type="checkbox" name="enabled" <?= ($card['enabled']??1)?'checked':'' ?>></label>
<button class="btn btn-primary">ذخیره</button></form>
<?php if ($card): ?><form method="post"><?php vp_csrf(); ?>
<input type="hidden" name="id" value="<?= vb_dep_card_id($card['cardnumber']) ?>">
<label>حذف این کارت را تأیید می‌کنم<input type="checkbox" required name="confirm" value="yes"></label>
<button class="btn btn-ghost" name="do" value="delete">حذف</button></form><?php endif; ?>
</details>
<?php endforeach; vp_end();
