(()=>{
  const collator=new Intl.Collator('fa',{numeric:true,sensitivity:'base'});
  const normalize=value=>value.trim().replace(/[۰-۹٠-٩]/g,d=>String(d.charCodeAt(0)&15))
    .replace(/[\u200e\u200f\u2066-\u2069]/g,'').replace(/٫/g,'.').replace(/(\d)[,٬](?=\d)/g,'$1');
  function compare(a,b){
    const x=normalize(a),y=normalize(b);
    const numeric=/^[-+]?\d+(?:\.\d+)?(?:\s*(?:تومان|ت|روز|گیگ|GB|%|٪))?$/i;
    return numeric.test(x)&&numeric.test(y)?parseFloat(x)-parseFloat(y):collator.compare(x,y);
  }
  const query=new URLSearchParams(location.search);
  for(const table of document.querySelectorAll('main table')){
    const head=table.tHead?.rows[0]||table.rows[0],body=table.tBodies[table.tBodies.length-1];
    if(!head||!body)continue;
    const remote=table.hasAttribute('data-paged');
    for(const th of head.cells){
      const index=th.cellIndex;
      if(th.tagName!=='TH'||!th.textContent.trim()||th.querySelector('input,button,a')||th.hasAttribute('data-nosort')||/^(عملیات|اقدام|مدیریت)$/.test(th.textContent.trim()))continue;
      const btn=document.createElement('button');
      btn.type='button';
      btn.className='column-sort';
      btn.title='مرتب‌سازی بر اساس '+th.textContent.trim();
      while(th.firstChild)btn.append(th.firstChild);
      th.append(btn);
      if(remote&&query.get('sort')===String(index))th.setAttribute('aria-sort',query.get('dir')==='desc'?'descending':'ascending');
      btn.onclick=()=>{
        const desc=th.getAttribute('aria-sort')==='ascending';
        if(remote){
          const url=new URL(location.href);
          for(const k of ['page','p','delete','_csrf','action'])url.searchParams.delete(k);
          url.searchParams.set('sort',index);
          url.searchParams.set('dir',desc?'desc':'asc');
          location.assign(url);
          return;
        }
        const rows=Array.from(body.rows).filter(r=>r!==head&&r.cells.length===head.cells.length);
        const value=r=>r.cells[index].dataset.sortValue??r.cells[index].textContent;
        rows.sort((a,b)=>(desc?-1:1)*compare(value(a),value(b)));
        body.append(...rows);
        head.querySelectorAll('[aria-sort]').forEach(h=>h.removeAttribute('aria-sort'));
        th.setAttribute('aria-sort',desc?'descending':'ascending');
      };
    }
  }
  document.querySelectorAll('[data-sort-labels]').forEach(first=>{
    const items=Array.from(first.parentElement.children).filter(el=>el.hasAttribute('data-list-item'));
    if(items.length<2||items[0]!==first)return;
    const control=document.createElement('select');
    control.setAttribute('aria-label','مرتب‌سازی فهرست');
    control.className='select';
    control.style.cssText='max-width:100%;width:fit-content;margin-block:8px;grid-column:1/-1';
    control.add(new Option('ترتیب پیش‌فرض',''));
    first.dataset.sortLabels.split('|').forEach((label,i)=>{
      control.add(new Option(label+' ↑','k'+i+':asc'));
      control.add(new Option(label+' ↓','k'+i+':desc'));
    });
    first.before(control);
    control.onchange=()=>{
      const [key,direction]=control.value.split(':');
      const ordered=items.slice();
      if(key)ordered.sort((a,b)=>compare(a.dataset[key],b.dataset[key])*(direction==='desc'?-1:1));
      control.after(...ordered);
    };
  });
  const form=document.querySelector('#product-bulk');
  if(!form)return;
  const all=document.querySelector('#select-products');
  const boxes=Array.from(document.querySelectorAll('.product-select'));
  const visible=()=>boxes.filter(b=>b.closest('tr').style.display!=='none');
  const selected=()=>visible().filter(b=>b.checked);
  const action=form.elements.operation;
  const submit=form.querySelector('button[type=submit]');
  function refresh(){
    const rows=visible(),n=selected().length;
    all.checked=!!n&&n===rows.length;
    all.indeterminate=n>0&&n<rows.length;
    all.disabled=!rows.length;
    form.querySelector('output').textContent=n+' انتخاب‌شده';
    submit.disabled=!n||!action.value;
    submit.textContent=action.value==='delete'?'حذف انتخاب‌شده‌ها':'اعمال تغییرات';
    for(const label of form.querySelectorAll('[data-bulk]')){
      label.hidden=label.dataset.bulk!==action.value;
      label.querySelector('input,select').disabled=label.hidden;
    }
  }
  all.onchange=()=>{visible().forEach(b=>b.checked=all.checked);refresh()};
  boxes.forEach(b=>b.onchange=refresh);
  action.onchange=refresh;
  document.querySelector('[data-filter=prodTbl]').addEventListener('input',()=>{
    for(const b of boxes)if(b.closest('tr').style.display==='none')b.checked=false;
    refresh();
  });
  form.onsubmit=e=>{
    const n=selected().length;
    const field=form.querySelector('[data-bulk]:not([hidden]) :is(input,select)');
    const amount=field?.selectedOptions?.[0]?.textContent??field?.value;
    const message=action.value==='delete'?'حذف قطعی '+n+' محصول؟ این کار برگشت‌پذیر نیست.':
      action.selectedOptions[0].textContent+' برای '+n+' محصول به «'+amount+'» تغییر کند؟';
    const prompt=action.value==='inherit'?'قیمت تمدید مستقل '+n+' محصول پاک و برابر خرید شود؟':message;
    let warning='';
    if(['price','renew','price_pct','renew_pct','inherit'].includes(action.value)){
      const val=Number((amount||'').replace(/[۰-۹٠-٩]/g,d=>String(d.charCodeAt(0)&15)));
      const low=selected().filter(({dataset:d})=>{
        const base=Number(action.value==='renew_pct'?d.renew:d.buy);
        const next=action.value==='inherit'?base:action.value.endsWith('_pct')?Math.round(base*(100+val)/100):val;
        return next<Number(d.cost);
      });
      if(low.length)warning='\n⚠ قیمت جدید '+low.length+' محصول کمتر از عمده است.';
    }
    if(!n||!confirm(prompt+warning))e.preventDefault();
    else form.elements.confirmed.value=String(n);
  };
  refresh();
})();
