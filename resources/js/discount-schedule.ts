import {useEffect,useRef} from 'react';
import type {Row} from './lib';

// datetime-local has no offset. Display the store's time even for overseas staff.
export function myanmarInput(utc?:string){
 return utc?new Date(Date.parse(utc)+390*60000).toISOString().slice(0,16):'';
}

export function usePriceRefresh(data:Row|null,refresh:()=>Promise<unknown>){
 const latest=useRef(refresh);
 latest.current=refresh;
 useEffect(()=>{
  if(!data?.server_time_ms||!data.products)return;
  let change=Infinity;
  for(const product of data.products){
   if(product.price_changes_at)change=Math.min(change,product.price_changes_at);
   if(product.discount_percent)for(const stamp of [product.discount_starts_at,product.discount_ends_at]){
    const time=Date.parse(stamp);
    if(time>data.server_time_ms)change=Math.min(change,time);
   }
  }
  if(!Number.isFinite(change))return;
  // Use elapsed time, independent of the customer device's clock or time zone.
  const deadline=Date.now()+change-data.server_time_ms;
  let timer:number,disposed=false,running=false;
  const check=async()=>{
   if(disposed||running)return;
   window.clearTimeout(timer);
   const left=deadline-Date.now();
   if(left>0){timer=window.setTimeout(check,Math.min(left,2147483647));return}
   running=true;
   try{await latest.current()}catch{/* Retry after a temporary connection failure. */}
   finally{running=false;if(!disposed)timer=window.setTimeout(check,5000)}
  };
  check();
  document.addEventListener('visibilitychange',check);
  window.addEventListener('online',check);
  return ()=>{disposed=true;window.clearTimeout(timer);document.removeEventListener('visibilitychange',check);window.removeEventListener('online',check)};
 },[data]);
}
