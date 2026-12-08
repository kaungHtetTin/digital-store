const BASE=new URL(self.registration.scope).pathname;
const CACHE='nexa-public-'+encodeURIComponent(BASE)+'-__BUILD_VERSION__';
const PUBLIC_FILES=['offline.html','icon.svg','icon-192.png','icon-512.png'].map(path=>BASE+path);
self.addEventListener('install',event=>event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(PUBLIC_FILES))));
self.addEventListener('message',event=>{if(event.data?.type==='SKIP_WAITING')self.skipWaiting()});
self.addEventListener('activate',event=>event.waitUntil(Promise.all([
 caches.keys().then(keys=>Promise.all(keys.filter(key=>key.startsWith('nexa-public-'+encodeURIComponent(BASE)+'-')&&key!==CACHE).map(key=>caches.delete(key)))),
 self.clients.claim(),
])));
self.addEventListener('fetch',event=>{
 const url=new URL(event.request.url);
 if(event.request.method!=='GET'||url.origin!==self.location.origin||url.pathname.startsWith(BASE+'api/')||url.pathname.startsWith(BASE+'sanctum/'))return;
 if(event.request.mode==='navigate'){
  event.respondWith(fetch(event.request).catch(async()=>{const response=await caches.match(BASE+'offline.html');return new Response((await response.text()).replace('<head>','<head><meta name="app-base-path" content="'+self.registration.scope+'">'),{headers:{'Content-Type':'text/html; charset=utf-8'}})}));
  return;
 }
 if(url.pathname.startsWith(BASE+'build/')||PUBLIC_FILES.includes(url.pathname)){
  event.respondWith(caches.match(event.request).then(hit=>hit||fetch(event.request).then(async response=>{
   if(response.ok&&response.type==='basic'){
    const cache=await caches.open(CACHE);
    await cache.put(event.request,response.clone());
    const keys=await cache.keys();
    if(keys.length>80)await Promise.all(keys.filter(key=>!PUBLIC_FILES.includes(new URL(key.url).pathname)).slice(0,keys.length-80).map(key=>cache.delete(key)));
   }
   return response;
  })));
 }
});
