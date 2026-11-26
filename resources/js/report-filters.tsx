import React,{useEffect,useState} from 'react';
import {Download,Filter,RotateCcw} from 'lucide-react';
import {Row,Tr,useApp} from './lib';

export type RecordFilterField={key:string,label:string,type?:'text'|'email'|'number'|'date'|'select',options?:{value:string,label:string}[],min?:number,max?:number};

export function ReportFilters({applied,onApply,statuses=[],busy=false,exportUrl,searchable=true,fields=[],searchPlaceholder='Name or reference',draftValue,onDraftChange}:{applied:Row,onApply:(filters:Row)=>void,statuses?:string[],busy?:boolean,exportUrl?:string,searchable?:boolean,fields?:RecordFilterField[],searchPlaceholder?:string,draftValue?:Row,onDraftChange?:(filters:Row)=>void}){
 const {t}=useApp();
 const [localDraft,setLocalDraft]=useState<Row>(applied);
 useEffect(()=>setLocalDraft(applied),[JSON.stringify(applied)]);
 const draft=draftValue??localDraft,setDraft=(value:Row)=>{setLocalDraft(value);onDraftChange?.(value)};
 const update=(key:string,value:string)=>setDraft({...draft,[key]:value});
 return <form className="report-filters" aria-label={t('Report filters')} onSubmit={e=>{e.preventDefault();onApply(draft)}}>
  <div className="report-filter-scroll"><div className="report-filter-fields">
   {searchable&&<label className="report-filter-search"><span><Tr>Search</Tr></span><input aria-label={t('Search records')} value={draft.search??''} onChange={e=>update('search',e.target.value)} placeholder={t(searchPlaceholder)}/></label>}
   {statuses.length>0&&<label className="report-filter-select"><span><Tr>Status / type</Tr></span><select aria-label={t('Status / type')} value={draft.status??''} onChange={e=>update('status',e.target.value)}><option value=""><Tr>All</Tr></option>{statuses.map(status=><option key={status} value={status}>{t(status).replaceAll('_',' ')}</option>)}</select></label>}
   {fields.map(field=><label key={field.key} className={'report-filter-extra '+(field.type==='date'?'report-filter-date':'')}><span>{t(field.label)}</span>{field.type==='select'?<select aria-label={t(field.label)} value={draft[field.key]??''} onChange={e=>update(field.key,e.target.value)}><option value="">{t('All')}</option>{draft[field.key]&&!field.options?.some(option=>option.value===String(draft[field.key]))&&<option value={draft[field.key]}>{t('Selected value')}</option>}{field.options?.map(option=><option key={option.value} value={option.value}>{option.label}</option>)}</select>:<input aria-label={t(field.label)} type={field.type??'text'} min={field.min??(field.key==='due_to'?draft.due_from||undefined:undefined)} max={field.max} step={field.type==='number'?1:undefined} value={draft[field.key]??''} onChange={e=>update(field.key,e.target.value)}/>}</label>)}
   <label className="report-filter-date"><span><Tr>From</Tr></span><input type="date" value={draft.from??''} onChange={e=>update('from',e.target.value)}/></label>
   <label className="report-filter-date"><span><Tr>To</Tr></span><input type="date" value={draft.to??''} min={draft.from||undefined} onChange={e=>update('to',e.target.value)}/></label>
  </div></div>
  <div className="report-filter-actions"><button className="button" type="submit" disabled={busy}><Filter size={16}/><Tr>Apply</Tr></button><button className="icon-button" type="button" disabled={busy} aria-label={t('Reset filters')} onClick={()=>{setDraft({});onApply({})}}><RotateCcw size={17}/></button>{exportUrl&&<a className={'button secondary '+(busy?'disabled-link':'')} aria-disabled={busy} tabIndex={busy?-1:0} href={busy?undefined:exportUrl}><Download size={17}/><Tr>Export CSV</Tr></a>}</div>
 </form>
}

export function queryString(filters:Row):string{const params=new URLSearchParams();Object.entries(filters).forEach(([key,value])=>{if(value!==undefined&&value!==null&&value!=='')params.set(key,String(value))});return params.toString()}
