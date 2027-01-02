<?php
require_once __DIR__ . '/inc/config.php';
require_once __DIR__ . '/inc/icons.php';
require_auth();
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='bulk'){
  csrf_check_post();
  require __DIR__.'/inc/product_bulk.php';
  try{
    $count=vb_bulk_products($pdo,$_POST);
    flash('success', $count.' محصول پردازش شد.');
  }catch(Throwable $error){
    flash('error',$error instanceof InvalidArgumentException?$error->getMessage():'عملیات انجام نشد. فهرست را دوباره بررسی کنید.');
  }
  header('Location: product.php?category='.(int)($_GET['category']??0),true,303);
  exit;
}
$software=db_fetchAll($pdo,'SELECT id,title,filename,enabled FROM vb_software ORDER BY title,id');
function softwareFields(array $files):void { ?>
<div class="field full"><fieldset style="border:1px solid var(--bd);padding:14px;border-radius:10px;display:grid;gap:12px;min-width:0">
<legend>نرم‌افزارهای همراه محصول</legend>
<small>لینک موارد انتخاب‌شده پس از خرید موفق و در صورت تنظیم دامنه برای مشتری ارسال می‌شود.</small>
<?php if(!$files): ?>هنوز فایلی ثبت نشده است.<?php endif ?>
<?php foreach($files as $file): ?>
<label style="display:flex;align-items:center;gap:10px;margin:0;overflow-wrap:anywhere">
<input style="width:18px;height:18px;flex-shrink:0" type="checkbox" name="software[]" value="<?=(int)$file['id']?>">
<span><?=htmlspecialchars($file['title'],ENT_QUOTES)?> · <bdi><?=htmlspecialchars($file['filename'],ENT_QUOTES)?></bdi><?=$file['enabled']?'':' (غیرفعال)'?></span></label>
<?php endforeach ?></fieldset></div>
<?php }
$categories=db_fetchAll($pdo,'SELECT id,remark,vb_enabled FROM category ORDER BY vb_position,remark');
$categoryNames=array_column($categories,'remark','id');
if($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['action']??'', ['add','edit'],true)){
  csrf_check_post();
  $picked=$_POST['software']??[];
  if(!is_array($picked)||array_filter($picked,fn($id)=>!is_string($id)||!ctype_digit($id))||array_diff($picked,array_column($software,'id'))){
    flash('error','فهرست نرم‌افزارها معتبر نیست.');header('Location: product.php');exit;
  }
  $selectedFiles=json_encode(array_values(array_unique(array_map('intval',$picked))));
  $renew=trim((string)($_POST['renew_price']??''));
  if(($renew!==''&&!preg_match('/^\d{1,12}$/D',$renew))||!preg_match('/^\d{1,12}$/D',(string)($_POST['price_product']??''))){
    flash('error','مبلغ را به تومان و با حداکثر ۱۲ رقم وارد کنید.');
    header('Location: product.php');exit;
  }
  $renew=$renew===''?null:(int)$renew;
  $category=$_POST['cetegory_product']??null;
  if($category!=='' && !in_array($category,$categoryNames,true)){
    $existing=$_POST['action']==='edit'?db_fetch($pdo,'SELECT category FROM product WHERE id=?',[(int)($_POST['edit_id']??0)]):null;
    if(!is_string($category)||!$existing||$category!==$existing['category']){
      flash('error','دستهٔ محصول معتبر نیست. دوباره انتخاب کنید.');
      header('Location: product.php');
      exit;
    }
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add') {
  csrf_check_post();
  $name = trim($_POST['name_product'] ?? '');
  if ($name === '') {
    flash('error', $textbotlang['panel']['productNameRequired']);
    header('Location: product.php');
    exit;
  }
  if (db_count($pdo, "SELECT COUNT(*) FROM product WHERE name_product = ?", [$name])) {
    flash('error', $textbotlang['panel']['productNameExists']);
    header('Location: product.php');
    exit;
  }
  $code = bin2hex(random_bytes(2));
  try {
    db_query(
      $pdo,
      "INSERT INTO product (name_product,code_product,price_product,Volume_constraint,Service_time,Location,agent,data_limit_reset,note,category,hide_panel,one_buy_status,vb_enabled,renew_price,vb_files) VALUES (?,?,?,?,?,?,?,'no_reset',?,?,'{}','0',?,?,?)",
      [$name, $code, (int) ($_POST['price_product'] ?? 0), (int) ($_POST['volume_product'] ?? 0), (int) ($_POST['time_product'] ?? 0), $_POST['namepanel'] ?? '', $_POST['agent_product'] ?? '', $_POST['note_product'] ?? '', $category,isset($_POST['sale_enabled'])?1:0,$renew,$selectedFiles]
    );
    flash('success', $textbotlang['panel']['productAddedPrefix'] . $name . $textbotlang['panel']['productAddedSuffix']);
  } catch (Exception $e) {
    flash('error', $textbotlang['panel']['productDbError'] . $e->getMessage());
  }
  header('Location: product.php');
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'edit') {
  csrf_check_post();
  $pid = (int) ($_POST['edit_id'] ?? 0);
  $name = trim($_POST['name_product'] ?? '');
  if ($pid && $name !== '') {
    $source=db_fetch($pdo,'SELECT nv_imported,Location FROM product WHERE id=?',[$pid]);
    if(!empty($source['nv_imported']) && (($source['Location']!==($_POST['namepanel']??'')) || (isset($_POST['sale_enabled']) && (int)($_POST['price_product']??0)<=0))){
      flash('error','برای فعال‌سازی محصول ویرانت قیمت فروش مثبت لازم است. پنل مبدأ را تغییر ندهید.');
      header('Location: product.php');exit;
    }
    try {
      db_query(
        $pdo,
        "UPDATE product SET name_product=?,price_product=?,Volume_constraint=?,Service_time=?,Location=?,agent=?,note=?,category=?,vb_enabled=?,renew_price=?,vb_files=? WHERE id=?",
        [$name, (int) ($_POST['price_product'] ?? 0), (int) ($_POST['volume_product'] ?? 0), (int) ($_POST['time_product'] ?? 0), $_POST['namepanel'] ?? '', $_POST['agent_product'] ?? '', $_POST['note_product'] ?? '', $category, isset($_POST['sale_enabled'])?1:0, $renew, $selectedFiles, $pid]
      );
      flash('success', $textbotlang['panel']['productEdited']);
    } catch (Exception $e) {
      flash('error', $textbotlang['panel']['productErrorPrefix'] . $e->getMessage());
    }
  }
  header('Location: product.php');
  exit;
}

if (isset($_GET['delete'])) {
  csrf_check_get();
  db_query($pdo, "DELETE FROM product WHERE id = ?", [(int) $_GET['delete']]);
  flash('success', $textbotlang['panel']['productDeleted']);
  header('Location: product.php');
  exit;
}

$panels = [];
try {
  $panels = db_fetchAll($pdo, "SELECT * FROM marzban_panel");
} catch (Exception $e) {
}
$filter=(int)($_GET['category']??0);
$products=isset($categoryNames[$filter])
  ? db_fetchAll($pdo,'SELECT * FROM product WHERE category=? ORDER BY id',[$categoryNames[$filter]])
  : db_fetchAll($pdo,"SELECT * FROM product ".($filter===-1?"WHERE category IS NULL OR category='' OR NOT EXISTS (SELECT 1 FROM category c WHERE c.remark=product.category)":"")." ORDER BY id");
$livePanelNames = array_map(function ($r) { return (string) $r['name_panel']; }, $panels);

$pageTitle = $textbotlang['panel']['productsTitle'];
$pageLede = $textbotlang['panel']['productsSubtitle'];
$activeNav = 'product';
include __DIR__ . '/inc/layout_head.php';
?>

<form method="get" class="catalog-filter">
<div class="catalog-choice">
<label for="category-filter">دسته‌بندی</label>
<select id="category-filter" name="category" class="select">
<option value="0">همهٔ دسته‌ها</option><option value="-1" <?= $filter===-1?'selected':'' ?>>بدون دسته یا قدیمی</option>
<?php foreach($categoryNames as $cid=>$title): ?><option value="<?= (int)$cid ?>" <?= $cid==$filter?'selected':'' ?>><?= htmlspecialchars($title) ?></option><?php endforeach; ?>
</select>
</div>
<div class="catalog-actions">
<button class="btn btn-ghost">نمایش</button>
<?php if($navOwner): ?><a class="btn btn-ghost" href="categories.php">مدیریت دسته‌بندی‌ها</a> <a class="btn btn-ghost" href="software.php">آپلود نرم‌افزارها</a><?php endif; ?>
</div>
</form>
<div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;margin-bottom:18px" class="fade-up">
  <div style="font-size:.85rem;color:var(--mute)"><?= count($products) ?> <?= $textbotlang['panel']['productsHeading'] ?></div>
  <button class="btn btn-primary" onclick="openModal('addModal')"><?= icon('plus', 14) ?> <?= $textbotlang['panel']['productAddProductBtn'] ?></button>
</div>

<div class="card fade-up d1">
  <?php if (empty($products)): ?>
    <div class="empty" style="padding:60px 20px">
      <svg class="ill" viewBox="0 0 200 160" fill="none" xmlns="http://www.w3.org/2000/svg">
        <rect x="40" y="30" width="120" height="100" rx="12" fill="var(--surface-3)" />
        <rect x="56" y="50" width="88" height="12" rx="6" fill="var(--border-strong)" />
        <rect x="56" y="72" width="60" height="8" rx="4" fill="var(--border)" />
        <rect x="56" y="90" width="72" height="8" rx="4" fill="var(--border)" />
        <rect x="56" y="108" width="44" height="8" rx="4" fill="var(--border)" />
        <circle cx="155" cy="125" r="22" fill="var(--accent-s)" stroke="var(--accent)" stroke-width="2" />
        <path d="M147 125h16M155 117v16" stroke="var(--accent)" stroke-width="2.5" stroke-linecap="round" />
      </svg>
      <p><?= $textbotlang['panel']['productColName'] ?></p>
      <button class="btn btn-primary" style="margin-top:14px" onclick="openModal('addModal')"><?= icon('plus', 14) ?>
        <?= $textbotlang['panel']['productColVolume'] ?></button>
    </div>
  <?php else: ?>
    <div class="toolbar">
      <div class="toolbar-title"><?= $textbotlang['panel']['productColTime'] ?> <small>(<?= count($products) ?>)</small></div>
      <div class="search-box" style="min-width:220px">
        <?= icon('search', 14) ?>
        <input type="text" placeholder="<?= htmlspecialchars($textbotlang['panel']['productSearchPlaceholder']) ?>" data-filter="prodTbl">
        <button type="button" class="search-clear">✕</button>
      </div>
    </div>
    <form method="post" id="product-bulk">
      <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
      <input type="hidden" name="action" value="bulk">
      <input type="hidden" name="confirmed" value="">
      <output aria-live="polite">۰ انتخاب‌شده</output>
      <label>عملیات گروهی<select name="operation" class="select" required>
        <option value="">انتخاب عملیات</option><option value="price">قیمت خرید</option>
        <option value="renew">قیمت تمدید</option><option value="price_pct">تغییر درصدی خرید</option>
        <option value="renew_pct">تغییر درصدی تمدید</option><option value="inherit">تمدید برابر خرید</option>
        <option value="category">دسته‌بندی</option><option value="volume">حجم (گیگابایت)</option>
        <option value="days">مدت (روز)</option><option value="panel">پنل</option><option value="enabled">وضعیت فروش</option><option value="delete">حذف گروهی</option>
      </select></label>
      <?php foreach(['price'=>'خرید (تومان)','renew'=>'تمدید (تومان)','price_pct'=>'درصد خرید (مثلاً ۱۰- یا ۱۵)','renew_pct'=>'درصد تمدید (مثلاً ۱۰- یا ۱۵)','volume'=>'حجم جدید به گیگابایت','days'=>'مدت جدید به روز'] as $field=>$caption): ?>
      <label data-bulk="<?= $field ?>" hidden><?= $caption ?><input disabled required class="input" name="<?= $field ?>" dir="ltr" inputmode="<?= str_ends_with($field,'_pct')?'text':'numeric' ?>" maxlength="<?= in_array($field,['price','renew'])?12:6 ?>"></label>
      <?php endforeach; ?>
      <label data-bulk="enabled" hidden>وضعیت فروش<select name="enabled" required disabled class="select"><option value="">انتخاب کنید</option><option value="1">فعال</option><option value="0">غیرفعال</option></select></label>
      <label data-bulk="category" hidden>دستهٔ جدید<select class="select" name="category" required disabled>
        <option value="" disabled selected>انتخاب کنید</option>
        <?php foreach($categoryNames as $id=>$name): ?><option value="<?= (int)$id ?>"><?= htmlspecialchars($name) ?></option><?php endforeach; ?>
        <option value="none">بدون دسته</option>
      </select></label>
      <label data-bulk="panel" hidden>پنل جدید<select required disabled class="select" name="panel">
        <option value="">انتخاب کنید</option>
        <?php foreach($panels as $panel): ?><option value="<?= (int)$panel['id'] ?>"><?= htmlspecialchars($panel['name_panel']) ?></option><?php endforeach; ?>
      </select></label>
      <button class="btn btn-primary" type="submit" disabled>اعمال تغییرات</button>
    </form>
    <div class="tbl-wrap">
      <table id="prodTbl" class="tbl-xl">
        <thead>
          <tr>
            <th><input type="checkbox" id="select-products" aria-label="انتخاب تمام محصولات قابل مشاهده"></th>
            <th>#</th>
            <th><?= $textbotlang['panel']['productColPrice'] ?></th>
            <th>قیمت خرید</th><th>قیمت تمدید</th>
            <th><?= $textbotlang['panel']['productNoProductFound'] ?></th>
            <th><?= $textbotlang['panel']['productNoProductYet'] ?></th>
            <th><?= $textbotlang['panel']['productAddProductTitle'] ?></th>
            <th><?= $textbotlang['panel']['productEditProductTitle'] ?></th>
            <th><?= $textbotlang['panel']['productFieldProductName'] ?></th>
            <th>وضعیت فروش</th><th data-nosort><?= $textbotlang['panel']['productFieldVolumeGb'] ?></th>
          </tr>
        </thead>
        <tbody>
          <?php $i = 1;
          foreach ($products as $p): ?>
            <tr>
              <td><input type="checkbox" form="product-bulk" class="product-select" data-buy="<?= (int)$p['price_product'] ?>" data-renew="<?= (int)($p['renew_price']??$p['price_product']) ?>" data-cost="<?= (int)($p['nv_wholesale']??0) ?>" name="ids[]" value="<?= (int)$p['id'] ?>" aria-label="انتخاب <?= htmlspecialchars($p['name_product']??'',ENT_QUOTES) ?>"></td>
              <td class="cf"><?= $i++ ?></td>
              <td class="cs"><?= htmlspecialchars($p['name_product'] ?? '') ?><?php if(!empty($p['nv_imported'])): ?><br><small>ویرانت · عمده <?= $p['nv_wholesale']===null?'نامشخص':number_format((int)$p['nv_wholesale']).' تومان' ?></small><?php endif ?></td>
              <td class="cn cs"><?= number_format((int) ($p['price_product'] ?? 0)) ?> <span class="cf"><?= $textbotlang['panel']['productFieldServiceDays'] ?></span></td>
              <?php $rp=$p['renew_price']??$p['price_product']??0; ?>
              <td class="cn" data-sort-value="<?= (int)$rp ?>"><?= number_format((int)$rp) ?> ت
                <?php if(!isset($p['renew_price'])): ?><br><small>برابر خرید</small><?php endif ?>
                <?php if(isset($p['nv_wholesale']) && min((int)$p['price_product'],(int)$rp)<(int)$p['nv_wholesale']): ?><br><strong style="color:var(--ac)">⚠ کمتر از عمده</strong><?php endif ?>
              </td>
              <td class="cn"><?= htmlspecialchars($p['Volume_constraint'] ?? '—') ?> <span class="cf">GB</span></td>
              <td class="cn"><?= htmlspecialchars($p['Service_time'] ?? '—') ?> <span class="cf"><?= $textbotlang['panel']['productFieldPriceToman'] ?></span></td>
              <td class="cf"><?= htmlspecialchars(trunc($p['Location'] ?? '—', 16)) ?><?php if (($p['Location'] ?? '') !== '/all' && !in_array((string) ($p['Location'] ?? ''), $livePanelNames, true)): ?> <span title="پنل این محصول حذف شده است" style="color:#c0392b">⚠️ پنل حذف‌شده</span><?php endif; ?></td>
              <td><?php if (!empty($p['category'])): ?><span
                    class="tag tag-info"><?= htmlspecialchars($p['category']) ?></span><?php else: ?><span
                    class="cf">—</span><?php endif; ?></td>
              <td class="cm" style="font-size:.72rem"><?= htmlspecialchars($p['code_product'] ?? '') ?></td>
              <td><span class="tag <?= $p['vb_enabled']?'tag-ok':'tag-no' ?>"><?= $p['vb_enabled']?'فعال':'غیرفعال' ?></span></td>
              <td>
                <div style="display:flex;gap:5px">
                  <button class="btn btn-ghost btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productEditBtn']) ?>"
                    onclick="openEditModal(<?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)">
                    <?= icon('edit', 13) ?>
                  </button>
                  <a href="product.php?delete=<?= (int) $p['id'] ?>&_csrf=<?= csrf_token() ?>"
                    class="btn btn-no btn-sm btn-icon" title="<?= htmlspecialchars($textbotlang['panel']['productDeleteBtn']) ?>"
                    data-confirm="<?= htmlspecialchars(sprintf($textbotlang['panel']['productConfirmDeleteProduct'], $p['name_product'])) ?>">
                    <?= icon('trash', 13) ?>
                  </a>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<div class="modal-veil" id="addModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= $textbotlang['panel']['productFieldProductType'] ?></h3>
      <button class="modal-x" onclick="closeModal('addModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="add">
        <label>فعال برای فروش <input type="checkbox" name="sale_enabled" checked></label>
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['productFieldDescription'] ?></label>
            <input type="text" name="name_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productNameExample']) ?>" required>
          </div>
          <div class="field">
            <label>قیمت خرید (تومان)</label>
            <input type="number" name="price_product" class="input" min="0" max="999999999999" required>
          </div>
          <div class="field">
            <label>قیمت تمدید (تومان)</label>
            <input type="number" name="renew_price" class="input" min="0" max="999999999999" placeholder="خالی = قیمت خرید" >
            <small>صفر یعنی تمدید رایگان.</small>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productVolumeGbSuffix'] ?></label>
            <input type="number" name="volume_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productFiftyValue']) ?>" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productCancelBtn'] ?></label>
            <input type="number" name="time_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productThirtyValue']) ?>" min="0">
          </div>
          <div class="field">
            <label>دسته‌بندی</label>
            <select name="cetegory_product" class="select" >
              <option value="">بدون دسته</option>
              <?php foreach($categories as $cat): ?><option value="<?= htmlspecialchars($cat['remark'],ENT_QUOTES) ?>"><?= htmlspecialchars($cat['remark']).($cat['vb_enabled']?'':' (غیرفعال)') ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productFieldCategory'] ?></label>
            <select name="namepanel" class="select">
              <option value=""><?= $textbotlang['panel']['productFieldNote'] ?></option>
              <?php foreach ($panels as $pl): ?>
                <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>">
                  <?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>
                </option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productColId'] ?></label>
            <select name="agent_product" class="select">
              <option value="f"><?= $textbotlang['panel']['productColType'] ?></option>
              <option value="n"><?= $textbotlang['panel']['productColLocation'] ?></option>
              <option value="n2"><?= $textbotlang['panel']['productColCategory'] ?></option>
            </select>
          </div>
          <div class="field full">
            <label><?= $textbotlang['panel']['productColDescription'] ?></label>
            <input type="text" name="note_product" class="input" placeholder="<?= htmlspecialchars($textbotlang['panel']['productDescriptionOptional']) ?>">
          </div>
          <?php softwareFields($software); ?>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('plus', 13) ?> <?= $textbotlang['panel']['productColNote'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('addModal')"><?= $textbotlang['panel']['productColCreatedAt'] ?></button>
      </div>
    </form>
  </div>
</div>

<div class="modal-veil" id="editModal">
  <div class="modal">
    <div class="modal-head">
      <h3><?= $textbotlang['panel']['productDetailTitle'] ?></h3>
      <button class="modal-x" onclick="closeModal('editModal')"><?= icon('close', 14) ?></button>
    </div>
    <form method="POST">
      <div class="modal-body">
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">
        <input type="hidden" name="action" value="edit">
        <label>فعال برای فروش <input type="checkbox" name="sale_enabled" id="edit_enabled"></label>
        <input type="hidden" name="edit_id" id="edit_id">
        <div class="form-grid">
          <div class="field full">
            <label><?= $textbotlang['panel']['productDetailName'] ?></label>
            <input type="text" name="name_product" id="edit_name" class="input" required>
          </div>
          <div class="field">
            <label>قیمت خرید (تومان)</label>
            <input type="number" name="price_product" class="input" min="0" max="999999999999" required id="edit_price">
          </div>
          <div class="field">
            <label>قیمت تمدید (تومان)</label>
            <input type="number" name="renew_price" class="input" min="0" max="999999999999" placeholder="خالی = قیمت خرید" id="edit_renew" >
            <small>صفر یعنی تمدید رایگان.</small>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productVolumeGbSuffix'] ?></label>
            <input type="number" name="volume_product" id="edit_volume" class="input" min="0">
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailTime'] ?></label>
            <input type="number" name="time_product" id="edit_time" class="input" min="0">
          </div>
          <div class="field">
            <label>دسته‌بندی</label>
            <select name="cetegory_product" class="select" id="edit_cat">
              <option value="">بدون دسته</option>
              <?php foreach($categories as $cat): ?><option value="<?= htmlspecialchars($cat['remark'],ENT_QUOTES) ?>"><?= htmlspecialchars($cat['remark']).($cat['vb_enabled']?'':' (غیرفعال)') ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailType'] ?></label>
            <select name="namepanel" id="edit_panel" class="select">
              <option value=""><?= $textbotlang['panel']['productDetailLocation'] ?></option>
              <?php foreach ($panels as $pl): ?>
                <option value="<?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>">
                  <?= htmlspecialchars($pl['name_panel'] ?? $pl['id']) ?>
                </option><?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label><?= $textbotlang['panel']['productDetailCategory'] ?></label>
            <select name="agent_product" id="edit_agent" class="select">
              <option value="f"><?= $textbotlang['panel']['productDetailDescription'] ?></option>
              <option value="n"><?= $textbotlang['panel']['productDetailNote'] ?></option>
              <option value="n2"><?= $textbotlang['panel']['productCloseBtn'] ?></option>
            </select>
          </div>
          <div class="field full">
            <label>توضیحات</label>
            <input type="text" name="note_product" id="edit_note" class="input">
          </div>
          <?php softwareFields($software); ?>
        </div>
      </div>
      <div class="modal-foot">
        <button type="submit" class="btn btn-primary"><?= icon('check', 13) ?> <?= $textbotlang['panel']['productDayUnit'] ?></button>
        <button type="button" class="btn btn-ghost" onclick="closeModal('editModal')"><?= $textbotlang['panel']['productTomanUnit'] ?></button>
      </div>
    </form>
  </div>
</div>

<script src="js/product.js?v=software1"></script>
<?php if(isset($_GET['add'])): ?><script>window.addEventListener('DOMContentLoaded',()=>openModal('addModal'))</script><?php endif; ?>

<?php include __DIR__ . '/inc/layout_foot.php'; ?>