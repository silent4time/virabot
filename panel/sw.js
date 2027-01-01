// Keep all admin data online-only. Never cache authenticated pages or replay actions.
self.addEventListener('fetch', event => {
  const r = event.request;
  if (r.mode !== 'navigate' || r.method !== 'GET') return;
  event.respondWith(fetch(r).catch(() => new Response(
    '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>ویرابات</title><body style="background:#151411;color:#fff;font:18px sans-serif;padding:2rem"><h1>ویرابات</h1><p>ارتباط با سرور برقرار نیست. پس از اتصال، دوباره وارد پنل شوید.</p><a style="color:#f5c518" href="index.php">بازگشت به پنل</a></body></html>',
    {status:503,headers:{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'}}
  )));
});
