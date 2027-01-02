(()=>{
  const all=document.getElementById('probe-all');
  const progress=document.getElementById('probe-progress');
  const probes=[];
  let running=false;
  for(const button of document.querySelectorAll('button[data-inline-check]')){
    const form=button.form;
    const state=button.closest('.net-row')?.querySelector('[data-probe-state]');
    const result=document.createElement('output');
    result.setAttribute('aria-live','polite');
    result.style.cssText='display:block;flex-basis:100%;font-size:13px;overflow-wrap:anywhere';
    form.addEventListener('submit',event=>{
      if(event.submitter!==button)return;
      event.preventDefault();
      event.stopPropagation();
      if(!button.disabled&&!running)check();
    });
    if(state)probes.push({button,check});
    async function check(){
      const start=performance.now();
      let ok=false;
      const body=new FormData(form);
      body.set(button.name,button.value);
      form.append(result);
      result.textContent='در حال بررسی اتصال…';
      if(state)state.textContent='API · در حال بررسی…';
      result.style.color='inherit';
      button.disabled=true;
      const controller=new AbortController();
      const timeout=setTimeout(()=>controller.abort(),90000);
      try{
        // Buttons named "action" shadow form.action in the browser.
        const target=new URL(form.getAttribute('action') || location.href,document.baseURI);
        if(target.origin!==location.origin)throw Error();
        const response=await fetch(target,{method:'POST',body,signal:controller.signal,
          headers:{'X-VB-Check':'1','Accept':'application/json'},redirect:'manual'});
        if(response.type==='opaqueredirect'||response.status===403){
          result.textContent='نشست یا دسترسی را بررسی کنید. تغییرات فرم هنوز در این صفحه هستند.';
          return;
        }
        if(!response.ok)throw Error();
        const data=await response.json();
        if(typeof data.message!=='string')throw Error();
        result.textContent=data.message;
        ok=data.ok===true;
        result.style.color=data.ok?'inherit':'var(--ac)';
      }catch{
        result.textContent='پاسخ آزمون دریافت نشد. اتصال را بررسی و دوباره تلاش کنید.';
      }finally{
        clearTimeout(timeout);
        button.disabled=running;
        if(state){
          const date=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{dateStyle:'short',timeStyle:'medium',timeZone:'Asia/Tehran'}).format(new Date());
          const title=ok?'متصل':/401|پذیرفته نشد/.test(result.textContent)?'احراز هویت ناموفق':/403|مجوز/.test(result.textContent)?'دسترسی ناکافی':'تأیید نشد';
          state.textContent='API · '+title+' · '+Math.round(performance.now()-start)+' ms · '+date;
          state.title=result.textContent;
          state.className=ok?'tag tag-ok':'tag tag-no';
        }
      }
      return ok;
    }
  }
  if(!all||!probes.length)return;
  all.hidden=false;
  all.addEventListener('click',async()=>{
    if(running||probes.some(p=>p.button.disabled)){
      progress.textContent='منتظر پایان آزمون جاری بمانید.';
      return;
    }
    running=true;
    all.disabled=true;
    probes.forEach(p=>p.button.disabled=true);
    let passed=0,done=0;
    try{
      for(const probe of probes){
        progress.textContent='بررسی '+(done+1)+' از '+probes.length;
        if(await probe.check())passed++;
        done++;
      }
      progress.textContent=passed+' متصل · '+(done-passed)+' تأیید نشد';
    }finally{
      running=false;
      all.disabled=false;
      probes.forEach(p=>p.button.disabled=false);
    }
  });
})();
