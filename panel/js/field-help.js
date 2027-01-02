(()=>{
  const page=location.pathname.split("/").pop().replace(/\.php$/, "");
  const tips={
    "network": {
      "kind": "نوع نرم‌افزار پنل مقصد را انتخاب کنید تا مشخصات اتصال متناسب با آن نمایش داده شود.",
      "name": "نام یکتا و قابل تشخیص برای نمایش به کاربر وارد کنید.",
      "capacity": "سقف تعداد سرویس‌های پنل را به عدد وارد کنید. صفر فروش جدید را می‌بندد. برای برداشتن سقف، نامحدود را تیک بزنید. هنگام ویرایش، کادر خالی ظرفیت قبلی را حفظ می‌کند.",
      "unlimited": "برای فروش بدون سقف این گزینه را فعال کنید. برای محدود کردن دوباره، تیک را بردارید و ظرفیت عددی بنویسید.",
      "active": "پس از بررسی اتصال و تنظیمات سرویس، پنل را برای فروش فعال کنید.",
      "url": "نشانی پایهٔ پنل را با پروتکل و در صورت نیاز پورت بنویسید. نشانی صفحهٔ ورود را وارد نکنید.",
      "login": "نام کاربری حساب مجاز در پنل مقصد را بنویسید.",
      "inbound": "نام اینباند ایلان را دقیقاً مطابق تنظیمات سرویس وارد کنید.",
      "inboundid": "شناسهٔ اینباند اصلی برای ایجاد سرویس جدید را وارد کنید.",
      "inbound_deactive": "شناسهٔ اینباند مربوط به سرویس غیرفعال را وارد کنید.",
      "inbounds": "گروه‌ها یا اینباندهای مجاز این پنل را به صورت JSON وارد کنید.",
      "proxies": "پروتکل‌ها یا شناسه‌های سرویس را مطابق ساختار JSON پنل مقصد وارد کنید.",
      "access": "گروهی را انتخاب کنید که اجازهٔ خرید از این پنل دارد.",
      "sublink": "برای تحویل نشانی اشتراک به کاربر فعال کنید.",
      "config": "برای ارسال مستقیم کانفیگ سرویس فعال کنید.",
      "status_extend": "برای اجازهٔ تمدید سرویس کاربران این پنل فعال کنید.",
      "TestAccount": "برای ارائهٔ حساب آزمایشی روی این پنل فعال کنید.",
      "renew_same_only": "برای محدود کردن تمدید به آخرین محصول سرویس، فقط محصول فعلی را انتخاب کنید.",
      "priceextravolume": "قیمت هر گیگابایت حجم اضافه برای این گروه را به تومان وارد کنید.",
      "priceextratime": "هزینهٔ هر روز اضافه برای این گروه را به تومان وارد کنید.",
      "pricecustomvolume": "قیمت هر گیگابایت سرویس سفارشی این گروه را به تومان بنویسید.",
      "pricecustomtime": "قیمت هر روز سرویس سفارشی این گروه را به تومان بنویسید.",
      "mainvolume": "کمترین حجم قابل سفارش این گروه را به گیگابایت وارد کنید.",
      "maxvolume": "بیشترین حجم قابل سفارش این گروه را به گیگابایت وارد کنید.",
      "maintime": "کوتاه‌ترین مدت سفارش این گروه را به روز وارد کنید.",
      "maxtime": "طولانی‌ترین مدت سفارش این گروه را به روز وارد کنید.",
      "conecton": "در صورت پشتیبانی پنل، اعتبار زمانی از اولین اتصال کاربر شروع می‌شود."
    },
    "categories": {
      "remark": "یک نام یکتا تا ۸۰ حرف وارد کنید. تغییر نام روی محصولات مرتبط هم اعمال می‌شود.",
      "enabled": "برای نمایش دسته در فهرست خرید ربات فعال کنید.",
      "position": "عدد ۰ تا ۹۹۹۹۹۹ بنویسید. دسته با عدد کوچک‌تر بالاتر قرار می‌گیرد.",
      "destination": "همهٔ محصولات دستهٔ فعلی به دستهٔ انتخابی منتقل می‌شوند."
    },
    "product": {
      "category": "برای محدود کردن فهرست، یک دسته را انتخاب کنید و نمایش را بزنید.",
      "cetegory_product": "دستهٔ نمایش محصول در ربات را انتخاب کنید. مدیر اصلی می‌تواند دستهٔ جدید را در مدیریت دسته‌بندی‌ها بسازد.",
      "name_product": "نام محصول را برای نمایش در فهرست خرید بنویسید.",
      "volume_product": "حجم سرویس را بر حسب گیگابایت بنویسید.",
      "time_product": "مدت اعتبار سرویس را به روز وارد کنید.",
      "renew_price": "مبلغ تمدید را به تومان بنویسید. خالی یعنی قیمت روز خرید و صفر یعنی تمدید رایگان.",
      "price_product": "قیمت فروش محصول را به تومان، بدون جداکننده بنویسید.",
      "namepanel": "پنلی را انتخاب کنید که سرویس این محصول را می‌سازد.",
      "agent_product": "گروه کاربری مجاز به خرید محصول را انتخاب کنید.",
      "note_product": "توضیح کوتاهی دربارهٔ ویژگی‌های محصول بنویسید.",
      "software[]": "برای ارسال لینک دانلود این نرم‌افزار به خریداران همین محصول، آن را انتخاب کنید.",
      "sale_enabled": "با برداشتن تیک، این محصول از فهرست خرید مشتریان پنهان می‌شود.",
      "q": "بخشی از متن ردیف محصول، مثل نام یا کد آن را بنویسید."
    },
    "security": {
      "password": "برای تأیید هویت، رمز فعلی ورود به پنل مدیریت ویرابات را وارد کنید.",
      "otp": "برای غیرفعال کردن ورود دومرحله‌ای، کد فعلی رمزساز یا یک کد بازیابی استفاده‌نشده را وارد کنید."
    },
    "settings": {
      "current_password": "رمز فعلی حسابی را که با آن وارد پنل مدیریت ویرابات شده‌اید وارد کنید.",
      "new_password": "برای ورود بعدی به پنل مدیریت، رمزی تازه با حداقل ۶ نویسه انتخاب کنید.",
      "confirm_password": "رمز جدید را عیناً تکرار کنید. حروف بزرگ و کوچک باید یکسان باشند.",
      "backup": "فایل پشتیبان SQL پایگاه دادهٔ ویرابات را برای بازیابی انتخاب کنید.",
      "confirm_restore": "بازیابی می‌تواند داده‌های فعلی را جایگزین کند. پس از بررسی فایل پشتیبان این گزینه را علامت بزنید."
    },
    "bots": {
      "password": "برای تأیید تغییر اتصال ربات، رمز ورود مالک به پنل مدیریت ویرابات را وارد کنید.",
      "key": "برای تعویض توکن، توکن جدید همین ربات را از پیام‌رسان مربوط به آن دریافت و کامل وارد کنید."
    },
    "health": {
      "key": "برای جایگزینی مجوز فروش، کلید لایسنس جدید ویرابات را وارد کنید.",
      "start": "ساعت شروع پشتیبان‌گیری را بین ۰ تا ۲۳ وارد کنید. صفر یعنی نیمه‌شب.",
      "interval": "فاصلهٔ بین دو پشتیبان‌گیری را به ساعت وارد کنید. برای اجرای روزانه ۲۴ بنویسید."
    },
    "team": {
      "password": "برای ورود مدیر جدید به پنل ویرابات، رمزی با حداقل ۱۲ نویسه تعیین کنید.",
      "login": "نام کاربری یکتای مدیر جدید را با حروف لاتین و به طول ۴ تا ۶۴ نویسه بنویسید.",
      "id": "شناسهٔ عددی کاربر ثبت‌شده در ربات را برای افزودن به مدیران وارد کنید.",
      "role": "سطح دسترسی این مدیر به امکانات ویرابات را انتخاب کنید.",
      "credit": "سقف اعتبار نمایندهٔ پیشرفته را به تومان وارد کنید. کادر خالی اعتبار قبلی را حفظ می‌کند."
    },
    "user": {
      "amount": "مبلغی را که باید به موجودی این کاربر اضافه شود به تومان وارد کنید. حداقل مبلغ ۱۰۰۰ تومان است.",
      "new_role": "گروه کاربری جدید این حساب را انتخاب کنید."
    },
    "users": {
      "status": "فهرست کاربران را بر اساس وضعیت حساب محدود کنید.",
      "role": "گروه کاربری مورد نظر را برای فیلتر فهرست انتخاب کنید.",
      "q": "شناسه، نام کاربری، نام سفارشی یا شمارهٔ تلفن کاربر را جست‌وجو کنید."
    },
    "cards": {
      "number": "شمارهٔ ۱۶ رقمی کارت مقصد واریز را وارد کنید.",
      "holder": "نام و نام خانوادگی صاحب کارت را مطابق اطلاعات بانک وارد کنید.",
      "account": "شمارهٔ حساب بانکی متصل به این کارت را وارد کنید.",
      "iban": "شمارهٔ شبای حساب متصل به این کارت را بنویسید.",
      "enabled": "برای استفاده از این کارت در پرداخت کارت‌به‌کارت، آن را فعال کنید.",
      "confirm": "پس از بررسی شماره و نام صاحب کارت، حذف همین کارت را تأیید کنید."
    },
    "deposit": {
      "deposit_api_enabled": "برای دریافت اطلاعات واریز از ویراپی گوشی مدیر، ارتباط با سرور را فعال کنید.",
      "deposit_shadow": "برای آزمایش تطبیق، تصمیم ویراپی را بدون تأیید خودکار پرداخت ثبت کنید.",
      "deposit_auto": "برای تأیید خودکار واریزهای منطبق با قوانین این صفحه، این گزینه را فعال کنید.",
      "deposit_unique_direction": "جهت تغییر مبلغ فاکتور را هنگام اعمال دنبالهٔ یکتا انتخاب کنید.",
      "deposit_unique_min": "حد پایین دنبالهٔ مبلغ یکتا را به تومان وارد کنید. این عدد نباید از حد بالا بیشتر باشد.",
      "deposit_unique_max": "حد بالای دنبالهٔ مبلغ یکتا را به تومان وارد کنید.",
      "deposit_match_mode": "مشخص کنید برای تطبیق، رسید لازم باشد یا یک واریز با تنها یک فاکتور منطبق کافی باشد.",
      "deposit_tol": "بیشترین اختلاف مجاز زمان رسید و واریز را به ثانیه بنویسید.",
      "deposit_skew_before": "مشخص کنید واریز تا چند ثانیه پیش از صدور فاکتور پذیرفتنی باشد.",
      "deposit_future": "حداکثر اختلاف مجاز زمان واریز جلوتر از ساعت سرور را به ثانیه وارد کنید.",
      "deposit_margin": "حداقل اختلاف زمانی لازم بین دو گزینهٔ تطبیق را به ثانیه وارد کنید.",
      "deposit_window": "بازهٔ جست‌وجوی فاکتور برای تطبیق بدون رسید را به ثانیه بنویسید.",
      "deposit_competitor_win": "بازهٔ بررسی فاکتورهای رقیب برای همان واریز را به ثانیه بنویسید.",
      "deposit_hold_minutes": "مدت انتظار برای دریافت رسید را به دقیقه وارد کنید.",
      "deposit_max_age": "مشخص کنید تا چند ثانیه پس از واریز، امکان بررسی آن وجود داشته باشد.",
      "ocr_enabled": "برای استخراج اطلاعات از تصویر رسید، خواندن خودکار تصویر را فعال کنید.",
      "ocr_endpoint": "نشانی کامل سرویس تشخیص متن رسید را وارد کنید.",
      "ocr_model": "شناسهٔ مدل خواندن تصویر را مطابق تنظیمات سرویس تشخیص متن بنویسید.",
      "ocr_key": "کلید دسترسی سرویس خواندن رسید را وارد کنید. برای حفظ کلید قبلی کادر را خالی بگذارید.",
      "ocr_min_conf": "حداقل اطمینان قابل قبول برای خواندن رسید را بین ۰٫۷ و ۱ وارد کنید.",
      "account_number": "شمارهٔ حساب مقصد را مطابق اطلاعات بانک برای تطبیق واریز وارد کنید.",
      "iban": "شبای حساب مقصد واریز را مطابق اطلاعات بانک بنویسید.",
      "qr_name": "نامی برای شناسایی این اتصال در ویراپی گوشی مدیر انتخاب کنید.",
      "include_token": "با انتخاب این گزینه، کد QR حاوی توکن اتصال خواهد بود. آن را فقط با گوشی مدیر اسکن کنید."
    },
    "gateways": {
      "bonus": "درصد پاداش پرداخت از این درگاه را از ۰ تا ۱۰۰ وارد کنید.",
      "wallet": "نشانی دریافت TRX را بررسی کنید. تغییر آن روی همهٔ روش‌های وابسته اثر می‌گذارد.",
      "min": "کمترین مبلغ مجاز پرداخت با این روش را به تومان وارد کنید.",
      "max": "بیشترین مبلغ مجاز پرداخت با این روش را به تومان وارد کنید.",
      "credential": "کلید جدید پذیرنده را از حساب همین درگاه دریافت کنید و کامل وارد کنید."
    },
    "discounts": {
      "id": "کدی با ۳ تا ۴۰ نویسه از حروف لاتین، عدد، خط تیره یا زیرخط بنویسید.",
      "pct": "درصد تخفیف را بدون علامت درصد وارد کنید.",
      "limit": "سقف تعداد دفعات استفاده از این کد را بنویسید.",
      "days": "مدت اعتبار کد تخفیف را به روز وارد کنید."
    },
    "events": {
      "mode": "نوع رویدادهایی را که می‌خواهید ببینید انتخاب کنید.",
      "q": "نام مدیر، رویداد یا مرجع مورد نظر را جست‌وجو کنید.",
      "from": "تاریخ شمسی شروع جست‌وجو را مانند 1405/01/01 وارد کنید.",
      "to": "تاریخ شمسی پایان جست‌وجو را مانند 1405/01/31 وارد کنید."
    },
    "messages": {
      "body": "متن پیام ربات را ویرایش کنید. جای‌نگهدارهای اطلاعات متغیر را بدون تغییر نگه دارید."
    },
    "invoice": {
      "status": "وضعیت سفارش‌های مورد نظر را برای نمایش انتخاب کنید.",
      "q": "شمارهٔ سفارش، شناسهٔ خریدار، نام محصول یا نام کاربری را جست‌وجو کنید."
    },
    "payment": {
      "status": "وضعیت تراکنش‌هایی را که می‌خواهید ببینید انتخاب کنید.",
      "q": "شمارهٔ سفارش یا شناسهٔ پرداخت‌کننده را جست‌وجو کنید."
    },
    "service": {
      "status": "وضعیت پرداخت سرویس‌های مورد نظر را انتخاب کنید.",
      "q": "شناسهٔ کاربر، نام کاربری یا نوع سرویس را جست‌وجو کنید."
    },
    "receipts": {
      "sort": "مشخص کنید رسیدها بر اساس کدام ستون مرتب شوند.",
      "dir": "ترتیب صعودی یا نزولی نمایش رسیدها را انتخاب کنید.",
      "checked": "پس از مقایسهٔ مبلغ و مشخصات رسید با واریز بانکی، بررسی را تأیید کنید.",
      "reason": "علت رد همین رسید را کوتاه و روشن بنویسید."
    },
    "reports": {
      "month": "ماه مربوط به هزینه‌های ثبت‌شده را انتخاب کنید.",
      "amount": "مجموع هزینه‌های ماه انتخابی را به تومان وارد کنید.",
      "period": "درآمد را به تفکیک روز یا ماه نمایش دهید.",
      "method": "برای مشاهدهٔ گزارش یک روش پرداخت، درگاه مربوط به آن را انتخاب کنید."
    },
    "search": {
      "q": "برای جست‌وجو در کاربران، سفارش‌ها و سرویس‌ها نام کاربری یا شناسه را وارد کنید."
    },
    "software": {
      "title": "نامی بنویسید که مشتری کنار لینک دانلود می‌بیند، مثلاً نسخهٔ اندروید.",
      "binary": "فایل نصب نرم‌افزار را با حجم حداکثر ۵۱۲ مگابایت انتخاب کنید.",
      "origin": "نشانی HTTPS دامنهٔ دانلود را وارد کنید، مثلاً https://dl.example.com",
      "short": "اگر مسیر کوتاه دانلود روی دامنهٔ جدا تنظیم شده است این گزینه را فعال کنید.",
      "main": "با انتخاب این گزینه مشتری دامنهٔ اصلی ویرابات را در لینک دانلود می‌بیند."
    }
  };
  function helpFor(field,search){
    if(field.dataset.help)return field.dataset.help;
    const name=field.name||(search?'q':'');
    if(name==='q'&&field.form?.getAttribute('action')?.endsWith('search.php'))return tips.search.q;
    const control=key=>field.form?.elements.namedItem(key);
    if(page==='security'&&name==='otp'&&control('cmd')?.value==='enable')
      return 'کد شش‌رقمی فعلی ویرابات را از برنامهٔ رمزساز وارد کنید تا ورود دومرحله‌ای فعال شود.';
    if(page==='team'&&control('credit')){
      if(name==='role')return 'گروه قیمت‌گذاری کاربر را برای خرید از ربات انتخاب کنید.';
      if(name==='id')return 'شناسهٔ عددی کاربری را که گروه قیمت او تغییر می‌کند وارد کنید.';
    }
    if(page==='network'){
      const option=control('kind')?.selectedOptions?.[0];
      const row=field.closest('[data-panel-kind]');
      const kind=option?.value||row?.dataset.panelKind;
      const auth=option?.dataset.mode||row?.dataset.panelAuth;
      if(name==='password'){
        if(kind==='nvpanel')return 'توکن مصرف‌کننده را از پنل ویرانت کپی کنید و کامل وارد کنید.';
        if(kind==='nexguard')return 'کلید API نمایندهٔ نکست‌گارد را با پیشوند nx_key_ وارد کنید.';
        if(kind==='eylan')return 'کلید API پنل ایلان را برای دسترسی ربات وارد کنید.';
        if(kind==='hiddify')return 'کلید مدیر هیدیفای را برای اتصال به همین پنل وارد کنید.';
        return auth==='token'?'کلید API اتصال به این پنل را کامل وارد کنید.':'رمز حساب کاربری بالا را همان‌طور که در پنل مقصد تنظیم شده وارد کنید.';
      }
      if(name==='url'){
        if(['ibsng','mikrotik'].includes(kind))return 'فقط نام دامنه یا IP میزبان را بدون پروتکل و مسیر وارد کنید.';
        if(kind==='nexguard')return 'نشانی HTTPS و پورت پنل را بدون مسیر وارد کنید، مثلاً https://panel.example.com:8443';
      }
      if(name==='inbounds'&&['pasarguard','nexguard'].includes(kind))
        return 'شناسه‌های عددی گروه‌های مجاز را به صورت آرایه بنویسید، مثلاً [1,2].';
    }
    return tips[page]?.[name];
  }
  const guide=document.createElement('aside');
  guide.id='field-guide';
  guide.hidden=true;
  guide.setAttribute('role','status');
  guide.innerHTML='<strong></strong><p></p>';
  if(guide.showPopover)guide.popover='manual';
  document.body.append(guide);
  let anchor=null;
  function closeGuide(){
    if(!anchor)return;
    anchor.setAttribute('aria-expanded','false');
    anchor.removeAttribute('aria-describedby');
    anchor=null;
    guide.hidePopover?.();
    guide.hidden=true;
  }
  function positionGuide(){
    if(!anchor)return;
    const r=anchor.getBoundingClientRect();
    const w=document.documentElement.clientWidth,h=window.innerHeight;
    if(!r.width||r.bottom<0||r.top>h||r.right<0||r.left>w)return closeGuide();
    const gap=8;
    const width=guide.offsetWidth,height=guide.offsetHeight;
    const clamp=(n,max)=>Math.max(gap,Math.min(n,max-gap));
    let x,y;
    if(r.left>=width+2*gap||w-r.right>=width+2*gap){
      x=r.left>=width+2*gap?r.left-width-gap:r.right+gap;
      y=clamp(r.top+(r.height-height)/2,h-height);
    }else{
      x=clamp(r.left+(r.width-width)/2,w-width);
      y=clamp(h-r.bottom>=height+2*gap||h-r.bottom>=r.top?r.bottom+gap:r.top-height-gap,h-height);
    }
    guide.style.left=x+'px';
    guide.style.top=y+'px';
  }
  document.addEventListener('click',e=>{
    if(anchor&&!guide.contains(e.target)&&!anchor.contains(e.target))closeGuide();
  },true);
  document.addEventListener('keydown',e=>{
    if(anchor&&e.key==='Escape'){
      e.preventDefault();
      e.stopPropagation();
      closeGuide();
    }
  },true);
  window.addEventListener('scroll',positionGuide,true);
  window.addEventListener('resize',positionGuide);
  document.addEventListener('toggle',e=>{
    if(anchor&&e.target.matches('details'))positionGuide();
  },true);
  document.querySelectorAll('main input:not([type=hidden],[type=submit],[type=button]),main select,main textarea,.modal .field :is(input:not([type=hidden]),textarea,select)').forEach(field=>{
    if(field.matches('[data-list-sort],.product-select,#select-products')||field.closest('#product-bulk'))return;
    const label=field.labels?.[0]||field.closest('.field')?.querySelector('label');
    const search=field.closest('.search-box');
    if(!label&&!search&&!field.name)return;
    if(!helpFor(field,search))return;
    const button=document.createElement('button');
    button.type='button';
    button.className='field-help';
    button.textContent='؟';
    const caption=()=>Array.from(label?.childNodes||[]).filter(n=>n.nodeType===3||n.tagName==='SPAN').map(n=>n.textContent).join(' ').split('·')[0].trim()||field.getAttribute('aria-label')||field.placeholder||(search?'جست‌وجو':'راهنما');
    const syncCaption=()=>button.setAttribute('aria-label',caption()==='راهنما'?'راهنما':'راهنمای '+caption());
    syncCaption();
    if(page==='network')field.form?.elements.namedItem('kind')?.addEventListener('change',()=>{closeGuide();syncCaption()});
    button.setAttribute('aria-expanded','false');
    button.setAttribute('aria-controls',guide.id);
    button.onclick=e=>{
      e.preventDefault();
      e.stopPropagation();
      if(anchor===button)return closeGuide();
      closeGuide();
      const title=caption();
      const tip=helpFor(field,search);
      guide.querySelector('strong').textContent=title;
      guide.querySelector('p').textContent=tip+(field.required?' این فیلد الزامی است.':'');
      anchor=button;
      guide.hidden=false;
      guide.showPopover?.();
      guide.scrollTop=0;
      positionGuide();
      button.setAttribute('aria-expanded','true');
      button.setAttribute('aria-describedby',guide.id);
    };
    if(label){label.classList.add('help-label');label.append(button)}
    else if(search)search.before(button);
    else field.after(button);
  });
})();
