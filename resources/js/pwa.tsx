import {appUrl} from './app-url';
import {Tr,useApp,useOnlineStatus} from './lib';
import {useEffect} from 'react';
import {WifiOff} from 'lucide-react';

export function PwaStatus(){
 const {t}=useApp();
 const online=useOnlineStatus();
 useEffect(()=>{
  if(!('serviceWorker'in navigator)||!import.meta.env.PROD)return;
  // Let the browser activate updates when the old tabs close, preserving in-progress forms.
  navigator.serviceWorker.register(appUrl('sw.js'),{updateViaCache:'none'}).catch(()=>{});
 },[]);
 if(online)return null;
 return <aside className="pwa-status" aria-label={t('You’re offline')} aria-live="polite">
  <WifiOff size={20}/><div><strong><Tr>You’re offline</Tr></strong><p><Tr>Reconnect to use your wallet, purchases and support. Pending forms will not be submitted automatically.</Tr></p></div>
 </aside>;
}
