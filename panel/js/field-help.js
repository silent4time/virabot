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
    renew_same_only:'برای محدود کردن تمدید به آخرین محصول سرویس، فقط محصول فعلی را انتخاب کنید.',
    renew_price:'مبلغ تمدید را به تومان بنویسید. خالی یعنی قیمت روز خرید و صفر یعنی تمدید رایگان.',
    price_product:'قیمت فروش محصول را به تومان، بدون جداکننده بنویسید.',
    namepanel:'پنلی را انتخاب کنید که سرویس این محصول را می‌سازد.',
    agent_product:'گروه کاربری مجاز به خرید محصول را انتخاب کنید.',
    note_product:'توضیح کوتاهی دربارهٔ ویژگی‌های محصول بنویسید.',
    q:'بخشی از نام یا شناسه را برای جست‌وجو وارد کنید.'
  };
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
    const button=document.createElement('button');
    button.type='button';
    button.className='field-help';
    button.textContent='؟';
    const caption=()=>Array.from(label?.childNodes||[]).filter(n=>n.nodeType===3||n.tagName==='SPAN').map(n=>n.textContent).join(' ').split('·')[0].trim()||field.placeholder||'راهنمای فیلد';
    button.setAttribute('aria-label','راهنمای '+caption());
    button.setAttribute('aria-expanded','false');
    button.setAttribute('aria-controls',guide.id);
    button.onclick=e=>{
      e.preventDefault();
      e.stopPropagation();
      if(anchor===button)return closeGuide();
      closeGuide();
      const title=caption();
      const tip=field.dataset.help||tips[field.name]||
        (/^price/.test(field.name)?'مبلغ را به تومان بدون جداکننده بنویسید. خالی بماند، مبلغ قبلی حفظ می‌شود.':
        /^(main|max)(volume|time)$/.test(field.name)?title+' را به عدد برای همین گروه وارد کنید. خالی بماند، محدودیت قبلی حفظ می‌شود.':
        search?'بخشی از نام یا شناسه را برای فیلتر کردن فهرست بنویسید.':
        field.tagName==='SELECT'?'یکی از گزینه‌های «'+title+'» را انتخاب کنید.':
        field.type==='checkbox'?'برای فعال کردن «'+title+'» تیک بزنید.':
        '«'+title+'» را وارد کنید.'+(field.min?' حداقل '+field.min:'')+(field.max?' حداکثر '+field.max:'')+(field.maxLength>0?' تا '+field.maxLength+' نویسه':''));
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
