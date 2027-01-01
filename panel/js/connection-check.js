(()=>{
  for(const button of document.querySelectorAll('button[data-inline-check]')){
    const form=button.form;
    const result=document.createElement('output');
    result.setAttribute('aria-live','polite');
    result.style.cssText='display:block;flex-basis:100%;font-size:13px;overflow-wrap:anywhere';
    form.addEventListener('submit',async event=>{
      if(event.submitter!==button)return;
      event.preventDefault();
      event.stopPropagation();
      if(button.disabled)return;
      const body=new FormData(form);
      body.set(button.name,button.value);
      form.append(result);
      result.textContent='در حال بررسی اتصال…';
      result.style.color='inherit';
      button.disabled=true;
      const controller=new AbortController();
      const timeout=setTimeout(()=>controller.abort(),90000);
      try{
        const response=await fetch(form.action,{method:'POST',body,signal:controller.signal,
          headers:{'X-VB-Check':'1','Accept':'application/json'},redirect:'manual'});
        if(response.type==='opaqueredirect'||response.status===403){
          result.textContent='نشست یا دسترسی را بررسی کنید. تغییرات فرم هنوز در این صفحه هستند.';
          return;
        }
        if(!response.ok)throw Error();
        const data=await response.json();
        if(typeof data.message!=='string')throw Error();
        result.textContent=data.message;
        result.style.color=data.ok?'inherit':'var(--ac)';
      }catch{
        result.textContent='پاسخ آزمون دریافت نشد. اتصال را بررسی و دوباره تلاش کنید.';
      }finally{
        clearTimeout(timeout);
        button.disabled=false;
      }
    });
  }
})();
