<?php
require_once __DIR__ . '/icons.php';
$pageLede = $pageLede ?? '';
$activeNav = $activeNav ?? '';
$showPageHead = $showPageHead ?? true;
$currentUser = $_SESSION['admin_user'] ?? $textbotlang['panel']['layoutDefaultAdminName'];
$initials = mb_strtoupper(mb_substr($currentUser, 0, 1, 'UTF-8'), 'UTF-8');
$navRole = db_fetch($pdo,'SELECT rule FROM admin WHERE username=?',[$currentUser])['rule']??'';
$navOwner = $navRole==='administrator';
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="theme-color" content="#0F172A" id="mtc">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="apple-touch-icon" href="favicon.php?size=192">
  <script>if('serviceWorker' in navigator && window.isSecureContext)navigator.serviceWorker.register('./sw.js').catch(()=>{});</script>
  <link rel="icon" type="image/png" href="favicon.php?v=2">
  <title><?= htmlspecialchars($pageTitle) ?> · ویرابات</title>
  <link rel="stylesheet" href="css/style.css?v=20261011b">
  <link rel="stylesheet" href="css/virabot.css">
  <style>
  .sidebar details>summary::-webkit-details-marker{display:none}
  .sidebar details>a.nav-item{padding-inline-start:24px}
  .sidebar .nav-label{font-size:14px}
  .sidebar .nav-item:not(.active):not(:hover){color:#dcd7cc}
  .content,.main,.card{min-width:0}
  .content :focus-visible,.sidebar :focus-visible{outline:2px solid #e7bb4a;outline-offset:3px}
  @media(max-width:680px){.content input,.content textarea,.content select{max-width:100%;font-size:16px}.content .btn{min-height:44px}.page-head h1{font-size:1.25rem}.content .card-body{overflow-x:auto}}
  html[data-theme=light]:root{--bg:#f7f5ee;--sf:#fff;--sf2:#fbfaf5;--sf3:#eee9df;--sfh:#efe9d7;--hl:#fff4cd;--bd:#ded9cc;--bds:#aca693;--ac:#775300;--ach:#573900;--text:#211d15;--text2:#423d32;--mute:#514c3e;--dim:#655e4f;--fade:#827c70;--ok:#166438;--no:#ae2733;--warn:#905600;--grad:linear-gradient(120deg,#f5c518,#ffdb71)}
  html[data-theme=light] body,html[data-theme=light] .main,html[data-theme=light] .content{background:#f7f5ee!important;color:#211d15!important}
  html[data-theme=light] :is(.sidebar,.topbar,.card,.card-head,.stat,.ops input,.ops select,.ops textarea,.vp-body input,.vp-body select){background:#fff!important;color:#211d15!important}
  html[data-theme=light] :is(.sidebar .nav-item,.ops a,.vp-body summary,.gw-list a:not(.btn-primary),.topbar-title,.gw-list .gw-on,.net-row summary:after){color:#684900!important}
  html[data-theme=light] :is(.btn-primary,.nav-item.active){background:#ffd65d!important;color:#211d15!important}
  html[data-theme=light] .icon-btn{background:#fff!important;color:#684900!important}
  </style>
  <script>
    (function () {
      var t = localStorage.getItem('panel-theme') || 'navy';
      var bg = {
        navy: '#0F172A', vira: '#12110e', carunit: '#0d0d0d', purple: '#180D2E', emerald: '#0A1F1C',
        sunset: '#1A0D0D', slate: '#080808', light: '#F1F5F9',
        linen: '#FAF7F2', mint: '#F0FDF4', lavender: '#FAF5FF'
      };

      var root = document.documentElement;
      root.style.backgroundColor = bg[t] || '#0F172A';
      root.setAttribute('data-theme', t);

      root.style.colorScheme = (t === 'light' || t === 'linen' || t === 'mint' || t === 'lavender') ? 'light' : 'dark';
      var mtc = document.getElementById('mtc');
      if (mtc && bg[t]) mtc.content = bg[t];
      if (localStorage.getItem('panel-sb-collapsed') === '1' && window.innerWidth > 768)
        root.classList.add('sb-pre-collapsed');
    }());
  </script>
  <script>
    window.PANEL_I18N = <?= json_encode(
      array_filter(
        $textbotlang['panel'] ?? [],
        fn($k) => strncmp($k, 'js_', 3) === 0,
        ARRAY_FILTER_USE_KEY
      ),
      JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    ) ?>;
    window.t = function (key, vars) {
      var s = (window.PANEL_I18N && window.PANEL_I18N[key]) || key;
      if (vars) {
        for (var k in vars) {
          if (Object.prototype.hasOwnProperty.call(vars, k)) {
            s = s.replace('{' + k + '}', vars[k]);
          }
        }
      }
      return s;
    };
  </script>
<style>
@media(max-width:760px){.topbar .v6-wide,.topbar-tools .v6-wide{display:none}.topbar-tools{gap:4px}.topbar-tools .icon-btn{min-width:30px}}
.ops .card input:not([type=checkbox]),.ops .card select,.ops .card textarea{min-width:0;max-width:100%;box-sizing:border-box}
.ops .card label{min-width:0;overflow-wrap:anywhere}
@media(max-width:560px){.ops .card form>label:not(:has([type=checkbox])){flex:1 1 100%}.ops .card form .btn{white-space:normal;max-width:100%}}
</style><style>
.search-box{min-width:0!important;width:min(100%,22rem);max-width:100%;flex:1 1 18rem}
.search-box input,input[name=q],input[type=search],[data-filter]{min-width:0;box-sizing:border-box;text-overflow:ellipsis;padding-inline:1rem!important}
.search-box button{flex-shrink:0}
label.help-label{position:relative;padding-inline-end:1.75rem}
label.help-label:has(input,select,textarea){row-gap:8px;line-height:1.5rem}
.catalog-filter{display:flex;flex-wrap:wrap;align-items:end;gap:12px;margin:0 0 24px}
.catalog-choice{display:grid;gap:8px;flex:0 1 24rem;min-width:0;width:100%}
.catalog-choice .select{width:100%;margin:0;min-height:44px}
.catalog-actions{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.catalog-actions .btn{min-height:44px;margin:0}
.catalog-choice label,.field label.help-label{display:inline-flex;align-items:center;gap:8px;padding:0;width:fit-content;margin:0}
.catalog-choice label>.field-help,.field label.help-label>.field-help{position:static}
@media(max-width:680px){.catalog-choice,.catalog-actions{flex:1 1 100%}.catalog-actions .btn{flex:auto}}
button.field-help{display:inline-grid;place-items:center;box-sizing:border-box;width:1.25rem;height:1.25rem;min-width:0;min-height:0;padding:0;border:1px solid currentColor;border-radius:50%;color:var(--ac);background:transparent;cursor:pointer;font-weight:700;line-height:1;flex:none}
.help-label>.field-help{position:absolute;top:0;inset-inline-end:0}
.field-help:focus-visible,.field-help:hover{outline:2px solid currentColor;outline-offset:2px}
#field-guide[hidden]{display:none}
#field-guide{position:fixed;inset:auto;margin:0;z-index:10000;width:min(17rem,100vw - 20px);max-height:calc(50vh - 24px);overflow:auto;box-sizing:border-box;padding:10px 12px;border-radius:10px;color:var(--text);background:var(--sf2);border:1px solid var(--bd);box-shadow:0 4px 20px #0004;text-align:start;font:inherit;font-size:12px;line-height:1.75;overflow-wrap:anywhere}
#field-guide strong{font-size:13px;color:var(--ac)}
#field-guide p{margin:3px 0 0;font:inherit}
button.column-sort{display:inline-flex;align-items:center;gap:6px;white-space:nowrap;cursor:pointer;background:none;border:none;color:inherit;font:inherit;padding:5px 0}
.column-sort::after{content:'↕';opacity:.65}
[aria-sort=ascending] .column-sort::after{content:'↑'}
[aria-sort=descending] .column-sort::after{content:'↓'}
[aria-sort] .column-sort,.column-sort:hover{color:var(--ac)}
#product-bulk{display:flex;align-items:end;flex-wrap:wrap;gap:12px;padding:16px;border-block:1px solid var(--bd)}
#product-bulk label{display:grid;gap:8px;min-width:0;max-width:100%}
#product-bulk [hidden]{display:none}
#product-bulk output{align-self:center}
#product-bulk button:disabled{opacity:.55;cursor:not-allowed}
#prodTbl input[type=checkbox]{width:17px;height:17px;accent-color:var(--ac);cursor:pointer;vertical-align:middle}
@media(max-width:600px){#product-bulk>*{flex:1 1 100%}}
</style>
</head>

<body>

  <div id="load-bar"></div>
  <div id="toast-area"></div>

  <div class="confirm-veil" id="confirm-veil">
    <div class="confirm-box">
      <div class="confirm-icon"><?= icon('block', 26) ?></div>
      <h4 id="confirm-title"><?= $textbotlang['panel']['layoutNavDashboard'] ?></h4>
      <p id="confirm-msg"><?= $textbotlang['panel']['layoutNavUsers'] ?></p>
      <div class="confirm-btns">
        <button class="btn btn-no" id="confirm-ok"><?= $textbotlang['panel']['layoutNavOrders'] ?></button>
        <button class="btn btn-ghost"
          onclick="closeConfirm()"><?= $textbotlang['panel']['layoutNavServices'] ?></button>
      </div>
    </div>
  </div>

  <div class="app">
    <div class="sidebar-backdrop" id="backdrop" onclick="closeSidebar()"></div>

    <aside class="sidebar" id="sidebar">
      <div class="sidebar-brand">
        <div class="brand-mark">V</div>
        <div class="brand-name"><?= $textbotlang['panel']['layoutNavProducts'] ?><span>
            <?= $textbotlang['panel']['layoutNavPayments'] ?></span></div>
      </div>
      <nav class="sidebar-nav">
        <div class="nav-section">
          <div class="nav-heading"><?= $textbotlang['panel']['layoutNavKeyboard'] ?></div>
          <a href="index.php" class="nav-item <?= $activeNav === 'dashboard' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleDashboard'] ?>">
            <span class="nav-icon"><?= icon('dashboard') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutNavSettings'] ?></span>
          </a>
        </div>
        <div class="nav-section">
          <div class="nav-heading"><?= $textbotlang['panel']['layoutNavLogout'] ?></div>
          <a href="users.php" class="nav-item <?= $activeNav === 'users' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleUsers'] ?>">
            <span class="nav-icon"><?= icon('users') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutMenuSectionMain'] ?></span>
          </a>
          <a href="invoice.php" class="nav-item <?= $activeNav === 'invoice' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleInvoice'] ?>">
            <span class="nav-icon"><?= icon('invoice') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutMenuSectionManagement'] ?></span>
          </a>
          <a href="service.php" class="nav-item <?= $activeNav === 'service' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleService'] ?>">
            <span class="nav-icon"><?= icon('server') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutMenuSectionFinancial'] ?></span>
          </a>
          <details <?= in_array($activeNav,['product','categories','discounts','software'],true)?'open':'' ?>>
          <summary class="nav-item" style="cursor:pointer"><span class="nav-icon"><?= icon('package') ?></span><span class="nav-label">محصولات ▾</span></summary>
          <?php foreach(['product'=>'فهرست محصولات','product.php?add=1'=>'افزودن محصول']+($navOwner?['software'=>'نرم‌افزارها','categories'=>'مدیریت دسته‌بندی‌ها','discounts'=>'مدیریت تخفیف‌ها']:[]) as $path=>$caption): ?>
          <a href="<?= $path==='product.php?add=1'?$path:$path.'.php' ?>" class="nav-item <?= $activeNav===$path?'active':'' ?>"><span class="nav-label"><?= $caption ?></span></a>
          <?php endforeach; ?></details>
          <details <?= in_array($activeNav,['cards','gateways','viraypay','reports','receipts','payment'],true)?'open':'' ?>>
          <summary class="nav-item" style="cursor:pointer"><span class="nav-icon"><?= icon('wallet') ?></span><span class="nav-label">مدیریت مالی ▾</span></summary>
          <?php if ($navOwner) foreach(['reports'=>'گزارش مالی','receipts'=>'رسیدهای منتظر','cards'=>'کارت‌های بانکی'] as $route=>$label): ?>
          <a href="<?= $route ?>.php" class="nav-item <?= $activeNav===$route?'active':'' ?>"><span class="nav-icon"><?= icon(['reports'=>'chart','receipts'=>'receipt','cards'=>'card'][$route]) ?></span><span class="nav-label"><?= $label ?></span></a>
          <?php endforeach; ?>
          <a href="payment.php" class="nav-item <?= $activeNav === 'payment' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitlePayment'] ?>">
            <span class="nav-icon"><?= icon('arrows') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutSearchBoxPlaceholder'] ?></span>
          </a>
          <a href="gateways.php" class="nav-item <?= in_array($activeNav,['gateways','viraypay'],true) ? 'active' : '' ?>">
            <span class="nav-icon"><?= icon('bank') ?></span><span class="nav-label">تنظیمات درگاه‌ها</span>
          </a>
          </details>
          <?php if ($navOwner) foreach(['network'=>'پنل‌های شبکه','team'=>'مدیران و فروش','messages'=>'متن‌های ربات','health'=>'عملیات و سیستم','events'=>'مرکز اعلان‌ها','search'=>'جست‌وجوی سراسری','bots'=>'اتصال ربات‌ها'] as $route=>$label): ?>
          <a href="<?= $route ?>.php" class="nav-item <?= $activeNav===$route?'active':'' ?>"><span class="nav-icon"><?= icon(['network'=>'network','team'=>'team','messages'=>'bubble','health'=>'pulse','events'=>'bell','search'=>'magnify','bots'=>'botlink'][$route]) ?></span><span class="nav-label"><?= $label ?></span></a>
          <?php endforeach; unset($route,$label); ?>
          <a href="keyboard.php" class="nav-item <?= $activeNav === 'keyboard' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleKeyboard'] ?>">
            <span class="nav-icon">
              <?= icon('keys') ?>
            </span><span class="nav-label"><?= $textbotlang['panel']['layoutThemeToggleLabel'] ?></span>
          </a>
        </div>
        <div class="nav-section">
          <div class="nav-heading"><?= $textbotlang['panel']['layoutSidebarToggleLabel'] ?></div>
          <a href="settings.php" class="nav-item <?= $activeNav === 'settings' ? 'active' : '' ?>"
            title="<?= $textbotlang['panel']['layoutPageTitleSettings'] ?>">
            <span class="nav-icon"><?= icon('settings') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutProfileMenuLabel'] ?></span>
          </a>
          <?php if ($navOwner): ?>
          <a href="about.php" class="nav-item <?= $activeNav==='about'?'active':'' ?>" title="درباره">
            <span class="nav-icon"><?= icon('info') ?></span><span class="nav-label">درباره</span>
          </a>
          <?php endif ?>
          <a href="security.php" class="nav-item <?= $activeNav==='security'?'active':'' ?>"><span class="nav-icon"><?= icon('lock') ?></span><span class="nav-label">امنیت و رمز ورود</span></a>
          <a href="logout.php" class="nav-item" title="<?= $textbotlang['panel']['layoutPageTitleLogout'] ?>">
            <span class="nav-icon"><?= icon('logout') ?></span><span
              class="nav-label"><?= $textbotlang['panel']['layoutNotificationsLabel'] ?></span>
          </a>
        </div>
      </nav>
      <div class="sidebar-foot">
        <div class="user-pill">
          <div class="user-mono"><?= htmlspecialchars($initials) ?></div>
          <div class="user-info">
            <div class="uname"><?= htmlspecialchars($currentUser) ?></div>
              <div class="urole"><?= ['administrator'=>'مدیر اصلی','Seller'=>'فروشنده','support'=>'پشتیبان'][$navRole]??'مدیر محدود' ?></div>
          </div>
        </div>
      </div>
    </aside>

    <div class="main">
      <header class="topbar">
        <div class="topbar-left">
          <button class="icon-btn menu-toggle" onclick="openSidebar()"><?= icon('menu', 18) ?></button>
          <button class="icon-btn sb-toggle" onclick="toggleSidebar()"><?= icon('menu', 17) ?></button>
          <div>
          <div class="topbar-title"><?= $showPageHead?'ویرابات':htmlspecialchars($pageTitle) ?></div>
          </div>
        </div>
        <div class="topbar-tools">
        <button class="icon-btn" aria-label="تغییر حالت روشن و تاریک" title="تغییر حالت روشن و تاریک" onclick="const root=document.documentElement;const light=root.dataset.theme!=='light';root.dataset.theme=light?'light':'vira';root.style.colorScheme=light?'light':'dark';root.style.backgroundColor=light?'#f1f5f9':'#12110e';localStorage.setItem('panel-theme',root.dataset.theme)"><?= icon('sun',17) ?></button>
        <?php if($navOwner):
        $unread=db_count($pdo,"SELECT COUNT(*) FROM vb_panel_log WHERE id>COALESCE((SELECT last_id FROM vb_read_events WHERE owner=?),0) AND (event LIKE '%failed%' OR event LIKE '%error%' OR event LIKE '%limited%' OR event='network.recovered')",[$_SESSION['v6_owner']]);
        ?>
        <a class="icon-btn" href="events.php?mode=unread" aria-label="هشدارهای خوانده‌نشده <?= $unread ?>"><?= icon('bell',15) ?><?= $unread?min(99,$unread):'' ?></a>
        <?php endif; if($navOwner && $activeNav==='dashboard'): ?>
        <a class="btn btn-ghost v6-wide" href="receipts.php">رسیدهای منتظر · <?= db_count($pdo,"SELECT COUNT(*) FROM Payment_report WHERE payment_Status='waiting' AND Payment_Method IN ('cart to cart','arze digital offline')") ?></a>
        <?php endif; ?>
          <a href="settings.php" class="icon-btn"
            title="<?= $textbotlang['panel']['layoutPageTitleSettings'] ?>"><?= icon('settings', 16) ?></a>
          <a href="logout.php" class="icon-btn"
            title="<?= $textbotlang['panel']['layoutPageTitleLogout'] ?>"><?= icon('logout', 16) ?></a>
        </div>
      </header>
      <main class="content">
        <?php
        $layoutSuccess = get_flash('success');
        $e = get_flash('error');
        $w = get_flash('warning');
        if ($layoutSuccess): ?>
          <div class="notice notice-ok"><?= htmlspecialchars($layoutSuccess) ?></div><?php endif;
        if ($e): ?>
          <div class="notice notice-no"><?= htmlspecialchars($e) ?></div><?php endif;
        if ($w): ?>
          <div class="notice notice-warn"><?= htmlspecialchars($w) ?></div><?php endif;
        if ($showPageHead): ?>
          <div class="page-head fade-up">
            <h1><?= htmlspecialchars($pageTitle) ?></h1>
            <?php if ($pageLede): ?>
              <p><?= htmlspecialchars($pageLede) ?></p><?php endif; ?>
          </div>
        <?php endif; ?>
