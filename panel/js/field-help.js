(()=>{
  const tips={
    kind:'نوع نرم‌افزار پنل مقصد را انتخاب کنید تا مشخصات اتصال متناسب با آن نمایش داده شود.',
    name:'نام یکتا و قابل تشخیص برای نمایش به کاربر وارد کنید.',
    capacity:'سقف تعداد سرویس‌های پنل را به عدد وارد کنید. صفر فروش جدید را می‌بندد. برای برداشتن سقف، نامحدود را تیک بزنید. هنگام ویرایش، کادر خالی ظرفیت قبلی را حفظ می‌کند.',
    unlimited:'برای فروش بدون سقف این گزینه را فعال کنید. برای محدود کردن دوباره، تیک را بردارید و ظرفیت عددی بنویسید.',
    active:'پس از بررسی اتصال و تنظیمات سرویس، پنل را برای فروش فعال کنید.',
    url:'نشانی پایهٔ پنل را همراه پورت لازم وارد کنید، مثلاً https://panel.example.com:8443. اگر برچسب دامنه یا IP است فقط میزبان را بنویسید.',
    login:'نام کاربری حساب مجاز در پنل مقصد را بنویسید.',
    password:'رمز حساب یا کلید معتبر سرویس انتخابی را وارد کنید. برای ویرانت توکن مصرف‌کننده و برای NexGuard کلید nx_key_ لازم است.',
    inbound:'شناسهٔ اینباند را از تنظیمات سرویس در پنل مقصد بردارید.',
    inboundid:'شناسهٔ اینباند اصلی برای ایجاد سرویس جدید را وارد کنید.',
    inbound_deactive:'شناسهٔ اینباند مربوط به سرویس غیرفعال را وارد کنید.',
    inbounds:'گروه‌های مجاز را مطابق قالب JSON پنل بنویسید. مثال برای پاسارگارد و نکست‌گارد [1,2] است.',
    proxies:'پروتکل‌ها یا شناسه‌های سرویس را مطابق ساختار JSON پنل مقصد وارد کنید.',
    access:'گروهی را انتخاب کنید که اجازهٔ خرید از این پنل دارد.',
    sublink:'برای تحویل نشانی اشتراک به کاربر فعال کنید.',
    config:'برای ارسال مستقیم کانفیگ سرویس فعال کنید.',
    status_extend:'برای اجازهٔ تمدید سرویس کاربران این پنل فعال کنید.',
    TestAccount:'برای ارائهٔ حساب آزمایشی روی این پنل فعال کنید.',
    conecton:'در صورت پشتیبانی پنل، اعتبار زمانی از اولین اتصال کاربر شروع می‌شود.',
    remark:'یک نام یکتا تا ۸۰ حرف وارد کنید. تغییر نام روی محصولات مرتبط هم اعمال می‌شود.',
    enabled:'برای نمایش دسته در فهرست خرید ربات فعال کنید.',
    position:'عدد ۰ تا ۹۹۹۹۹۹ بنویسید. دسته با عدد کوچک‌تر بالاتر قرار می‌گیرد.',
    destination:'همهٔ محصولات دستهٔ فعلی به دستهٔ انتخابی منتقل می‌شوند.',
    category:'برای محدود کردن فهرست، یک دسته را انتخاب کنید و نمایش را بزنید.',
    cetegory_product:'دستهٔ نمایش محصول در ربات را انتخاب کنید. مدیر اصلی می‌تواند دستهٔ جدید را در مدیریت دسته‌بندی‌ها بسازد.',
    name_product:'نام محصول را برای نمایش در فهرست خرید بنویسید.',
    volume_product:'حجم سرویس را بر حسب گیگابایت بنویسید.',
    time_product:'مدت اعتبار سرویس را به روز وارد کنید.',
    price_product:'قیمت فروش محصول را به تومان، بدون جداکننده بنویسید.',
    namepanel:'پنلی را انتخاب کنید که سرویس این محصول را می‌سازد.',
    agent_product:'گروه کاربری مجاز به خرید محصول را انتخاب کنید.',
    note_product:'توضیح کوتاهی دربارهٔ ویژگی‌های محصول بنویسید.',
    q:'بخشی از نام یا شناسه را برای جست‌وجو وارد کنید.'
  };
  const dialog=document.createElement('dialog');
  dialog.id='field-guide';
  dialog.setAttribute('aria-labelledby','guide-title');
  dialog.innerHTML='<h3 id="guide-title"></h3><p></p><button type="button" class="btn btn-primary">بستن</button>';
  dialog.querySelector('button').onclick=()=>dialog.close();
  document.body.append(dialog);
  document.querySelectorAll('main input:not([type=hidden],[type=submit],[type=button]),main select,main textarea,.modal .field :is(input:not([type=hidden]),textarea,select)').forEach(field=>{
    const label=field.labels?.[0]||field.closest('.field')?.querySelector('label');
    const search=field.closest('.search-box');
    if(!label&&!search&&!field.name)return;
    const button=document.createElement('button');
    button.type='button';
    button.className='field-help';
    button.textContent='؟';
    const caption=()=>Array.from(label?.childNodes||[]).filter(n=>n.nodeType===3||n.tagName==='SPAN').map(n=>n.textContent).join(' ').split('·')[0].trim()||field.placeholder||'راهنمای فیلد';
    button.setAttribute('aria-label','راهنمای '+caption());
    button.onclick=e=>{
      e.preventDefault();
      e.stopPropagation();
      const title=caption();
      const tip=field.dataset.help||tips[field.name]||
        (/^price/.test(field.name)?'مبلغ را به تومان بدون جداکننده بنویسید. خالی بماند، مبلغ قبلی حفظ می‌شود.':
        /^(main|max)(volume|time)$/.test(field.name)?title+' را به عدد برای همین گروه وارد کنید. خالی بماند، محدودیت قبلی حفظ می‌شود.':
        search?'بخشی از نام یا شناسه را برای فیلتر کردن فهرست بنویسید.':
        field.tagName==='SELECT'?'یکی از گزینه‌های «'+title+'» را انتخاب کنید.':
        field.type==='checkbox'?'برای فعال کردن «'+title+'» تیک بزنید.':
        '«'+title+'» را وارد کنید.'+(field.min?' حداقل '+field.min:'')+(field.max?' حداکثر '+field.max:'')+(field.maxLength>0?' تا '+field.maxLength+' نویسه':''));
      dialog.querySelector('h3').textContent=title;
      dialog.querySelector('p').textContent=tip+(field.required?' این فیلد الزامی است.':'');
      dialog.showModal();
    };
    if(label){label.classList.add('help-label');label.append(button)}
    else if(search)search.before(button);
    else field.after(button);
  });
})();
