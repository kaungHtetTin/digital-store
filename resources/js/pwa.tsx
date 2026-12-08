import {appUrl} from './app-url';
import {Tr,useApp,useOnlineStatus} from './lib';
import React,{useEffect,useRef,useState} from 'react';
import {RefreshCw,WifiOff} from 'lucide-react';

export function PwaStatus(){
 const {t}=useApp();
 const online=useOnlineStatus(),[waiting,setWaiting]=useState<ServiceWorker|null>(null),[dismissed,setDismissed]=useState(false),[updating,setUpdating]=useState(false);
 const accepted=useRef(false);
 useEffect(()=>{
  if(!('serviceWorker'in navigator)||!import.meta.env.PROD)return;
  let disposed=false,registration:ServiceWorkerRegistration|undefined;
  const ready=()=>{if(!disposed&&registration?.waiting&&navigator.serviceWorker.controller){setWaiting(registration.waiting);setDismissed(false)}};
  const found=()=>{const worker=registration?.installing;worker?.addEventListener('statechange',()=>{if(worker.state==='installed')ready()})};
  const changed=()=>{if(accepted.current)location.reload()};
  navigator.serviceWorker.addEventListener('controllerchange',changed);
  navigator.serviceWorker.register(appUrl('sw.js'),{updateViaCache:'none'}).then(value=>{if(disposed)return;registration=value;ready();value.addEventListener('updatefound',found);value.update().catch(()=>{})}).catch(()=>{});
  const check=()=>{if(document.visibilityState==='visible'&&navigator.onLine)registration?.update().catch(()=>{})};
  document.addEventListener('visibilitychange',check);
  return()=>{disposed=true;document.removeEventListener('visibilitychange',check);navigator.serviceWorker.removeEventListener('controllerchange',changed);registration?.removeEventListener('updatefound',found)};
 },[]);
 if(online&&(!waiting||dismissed))return null;
 return <aside className="pwa-status" aria-label={t('Connection and app updates')} aria-live="polite">
  {!online?<><WifiOff size={20}/><div><strong><Tr>You’re offline</Tr></strong><p><Tr>Reconnect to use your wallet, purchases and support. Pending forms will not be submitted automatically.</Tr></p></div></>:<><RefreshCw size={20}/><div><strong><Tr>A new version is ready</Tr></strong><p><Tr>Reload when you’ve finished your current task. Unsaved form entries will be cleared.</Tr></p><div className="pwa-actions"><button className="button small" disabled={updating} onClick={()=>{accepted.current=true;setUpdating(true);if(waiting?.state==='activated'||waiting?.state==='redundant')location.reload();else waiting?.postMessage({type:'SKIP_WAITING'})}}>{t(updating?'Updating…':'Reload app')}</button><button className="text-button" disabled={updating} onClick={()=>setDismissed(true)}><Tr>Later</Tr></button></div></div></>}
 </aside>;
}
