import React,{useEffect,useRef,useState} from 'react';
import {useSearchParams} from 'react-router-dom';
import {api,Row,Tr,useApp} from './lib';

export const historyStatuses={orders:['queued','purchasing','processing','completed','rejected','failed','review_required','refunded'],topups:['pending','approved','rejected','canceled'],journals:['topup','purchase','reservation','release','refund','adjustment','withdrawal','withdrawal_reservation','withdrawal_release'],notifications:['read','unread']};
export type HistoryType=keyof typeof historyStatuses;

export function useCustomerHistory(type:HistoryType,refreshToken:string,endpoint=type==='notifications'?'notifications':'account/history'){
 const [params,setParams]=useSearchParams(),[version,setVersion]=useState(0),sequence=useRef(0);
 const filters=Object.fromEntries(['search','from','to','status'].map(key=>[key,params.get(key)??'']));
 const rawPage=Number(params.get('page')),number=Number.isSafeInteger(rawPage)&&rawPage>0&&rawPage<=1000000?rawPage:1;
 const filterKey=JSON.stringify([endpoint,type,filters]),query=new URLSearchParams({type,page:String(number),...filters}).toString();
 const [state,setState]=useState<{page:Row|null,error:string,query:string,loading:boolean}>({page:null,error:'',query:'',loading:true});
 useEffect(()=>{
  let active=true;const request=++sequence.current;
  setState(previous=>({...previous,query,loading:true,error:''}));
  api(endpoint+'?'+query).then(result=>{if(active&&request===sequence.current){if(number>result.last_page){const next=new URLSearchParams(params);next.set('page',String(Math.max(1,result.last_page)));setParams(next,{replace:true});return;}setState({page:{...result,_query:query,_filters:filterKey},query,loading:false,error:''})}}).catch(error=>{if(active&&request===sequence.current)setState(previous=>({...previous,query,loading:false,error:error.message}))});
  return()=>{active=false;sequence.current++};
 },[endpoint,query,refreshToken,version]);
 const change=(values:Record<string,string>,pageChange=false)=>{
  const next=new URLSearchParams(params);next.delete('page');
  Object.entries(values).forEach(([key,value])=>{if(value)next.set(key,value);else next.delete(key)});
  setParams(next,{replace:!pageChange});
 };
 const loading=state.query!==query||state.loading,error=state.query===query?state.error:'';
 const page=state.page?._query===query&&!error?state.page:null,pagination=state.page?._filters===filterKey?state.page:null;
 return {params,filters,number,loading,error,page,pagination,change,setNumber:(number:number)=>change({page:String(number)},true),retry:()=>setVersion(value=>value+1)};
}

export function CustomerHistoryFilters({filters,change,type}:{filters:Record<string,string>,change:(values:Record<string,string>)=>void,type:HistoryType}){
 const {t}=useApp();
 return <div className="history-filters"><label><Tr>{type==='orders'?'Search orders':'Reference'}</Tr><input maxLength={100} aria-label={t(type==='orders'?'Search orders':'Reference')} value={filters.search} placeholder={t(type==='orders'?'Product or reference':'Search reference')} onChange={event=>change({search:event.target.value})}/></label><label><Tr>From</Tr><input type="date" value={filters.from} onChange={event=>change({from:event.target.value})}/></label><label><Tr>To</Tr><input type="date" min={filters.from||undefined} value={filters.to} onChange={event=>change({to:event.target.value})}/></label><label><Tr>{type==='journals'?'Transaction type':'Status'}</Tr><select aria-label={t(type==='journals'?'Transaction type':'Status')} value={filters.status} onChange={event=>change({status:event.target.value})}><option value="">{t('All')}</option>{historyStatuses[type].map(status=><option key={status} value={status}>{t(status).replaceAll('_',' ')}</option>)}</select></label><button className="text-button" onClick={()=>change({search:'',from:'',to:'',status:''})}><Tr>Reset filters</Tr></button></div>;
}
