import React,{useRef,useState} from 'react';
import {RefreshCw} from 'lucide-react';
import {Link} from 'react-router-dom';
import {Action,api,authRevision,Row,Tr,useApp} from './lib';

export function CatalogSyncPanel({onRefresh}:{onRefresh:()=>Promise<void>}){
 const {boot,t,notify}=useApp(),[results,setResults]=useState<Row[]>([]),[syncing,setSyncing]=useState(false),running=useRef(false);
 const sync=async()=>{
  if(running.current)return;
  running.current=true;setSyncing(true);setResults([]);
  const revision=authRevision();
  const ensureSession=()=>{if(authRevision()!==revision)throw new Error('Your account session changed. Please try again.')};
  try{
   const {suppliers}=await api('admin/suppliers');ensureSession();
   const entries:Row[]=suppliers.map((supplier:Row)=>({...supplier,state:!supplier.enabled||!supplier.integrated||(!boot.demo&&!supplier.configured)?'skipped':'pending',message:!supplier.enabled?'Provider is disabled.':!supplier.integrated?'Awaiting integration':!boot.demo&&!supplier.configured?'Credentials not configured':''}));
   setResults(entries);
   if(!entries.some(supplier=>supplier.state==='pending')){notify('No enabled, configured providers are available to sync.','error');return}
   const update=(id:number,changes:Row)=>setResults(previous=>previous.map(result=>result.id===id?{...result,...changes}:result));
   let completed=0,failed=0;
   for(const supplier of entries){
    if(supplier.state==='skipped')continue;
    ensureSession();update(supplier.id,{state:'syncing'});
    try{
     const result=await api(`admin/suppliers/${supplier.id}/sync`,'POST');ensureSession();
     update(supplier.id,{state:'completed',count:result.count});completed++;
    }catch(error){
     ensureSession();update(supplier.id,{state:'failed',message:(error as Error).message});failed++;
    }
   }
   await onRefresh();ensureSession();
   notify(t('Provider sync finished: {completed} completed, {failed} failed.',{completed,failed}),failed?'error':'success');
  }finally{running.current=false;setSyncing(false)}
 };
 return <section className="panel catalog-sync-panel" aria-label={t('Provider catalogs')}><div className="catalog-sync-toolbar"><div><strong><Tr>Provider catalogs</Tr></strong><p><Tr>Local prices and content stay under your control.</Tr></p></div><div className="card-actions">{boot.abilities.includes('suppliers.sync')&&<Action disabled={syncing} onClick={sync}>{!syncing&&<RefreshCw size={17}/>}<Tr>{syncing?'Syncing providers...':'Sync all providers'}</Tr></Action>}<Link className="text-button" to="/admin/suppliers"><Tr>Manage providers</Tr></Link></div></div>{results.length>0&&<ul className="catalog-sync-results" aria-live="polite" aria-relevant="text additions" aria-busy={syncing}>{results.map(result=><li key={result.id}><strong>{result.name}</strong><div><span className={'badge '+(result.state==='completed'?'active':result.state==='failed'?'pending':'processing')}><Tr>{result.state==='syncing'?'Syncing...':result.state==='skipped'?'Skipped':result.state}</Tr></span>{result.state==='completed'&&<span>{t('{count} products',{count:result.count})}</span>}{result.message&&<span className={result.state==='failed'?'danger-text':'muted'}><Tr>{result.message}</Tr></span>}</div></li>)}</ul>}</section>;
}
