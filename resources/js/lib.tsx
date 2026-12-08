import {appUrl} from './app-url';
import React, {createContext, useCallback, useContext, useEffect, useId, useLayoutEffect, useRef, useState} from 'react';
import {X, LoaderCircle, CheckCircle2, AlertCircle, SearchX} from 'lucide-react';
import {useDialogFocus} from './dialog-focus';
import {uploadRequest} from './upload-transport';
import {beginSessionChange,endSessionChange} from './session-sync';

export type Row = Record<string, any>;
export const mmk=(n:number|string=0)=>new Intl.NumberFormat('en-US').format(Number(n))+' MMK';
export const date=(v?:string)=>v ? new Date(v.replace(' ','T')+(v.includes('Z')||v.includes('+')?'':'Z')).toLocaleString('en-GB',{day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'Asia/Rangoon'}):'—';
export const uid=()=>crypto.randomUUID();
let csrf=document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
export const csrfToken=()=>csrf;
let accountRevision=0;
let accountContext:number|null=null;
export const authRevision=()=>accountRevision;
export const setAccountContext=(id:number|null)=>{accountContext=id};
export const invalidateAccountRequests=()=>{accountRevision++;accountContext=null};
export class ApiError extends Error {
 constructor(message:string,public status:number,public errors:Record<string,string[]>={}){super(message);this.name='ApiError'}
}
export async function api(path:string,method='GET',body?:any,options:{keepalive?:boolean,onUploadProgress?:(value:number|null)=>void,accountId?:number}={}):Promise<any> {
  const expectedAccount=options.accountId??accountContext??0;
  const authRequest=['auth/login','auth/admin/login','auth/register','auth/logout'].includes(path)&&method==='POST';
  const signal=method!=='GET'&&(authRequest||['me/password','me/sessions','auth/reset-password'].includes(path))?beginSessionChange():null;
  try{
  if(authRequest){
    accountRevision++;
    window.dispatchEvent(new Event('nexa:auth-changing'));
  }
  const revision=accountRevision;
  const headers:Record<string,string>={'Accept':'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-TOKEN':csrf,'X-Account-Context':String(expectedAccount)};
  if(body && !(body instanceof FormData)) headers['Content-Type']='application/json';
  const response=await (body instanceof FormData&&options.onUploadProgress?uploadRequest(appUrl('api/v1/'+path),method,body,headers,options.onUploadProgress):fetch(appUrl('api/v1/'+path),{method,headers,credentials:'same-origin',keepalive:options.keepalive??false,body:body instanceof FormData ? body:body ? JSON.stringify(body):undefined})).catch(error=>{if(authRequest&&revision===accountRevision)window.dispatchEvent(new Event('nexa:auth-failed'));throw error});
  let decoded=true;
  const data=await response.json().catch(()=>{decoded=false;return {message:'The server returned an unexpected response.'}});
  if(revision===accountRevision&&(([401,419].includes(response.status)&&(response.status===419||!path.startsWith('auth/')))||(response.status===409&&data?.code==='account_context_changed'))){
    accountRevision++;
    window.dispatchEvent(new Event('nexa:auth-expired'));
    throw new Error('Your session has expired. Sign in again to continue.');
  }
  if(revision!==accountRevision)throw new Error('Your account session changed. Please try again.');
  if(!response.ok&&authRequest)window.dispatchEvent(new Event('nexa:auth-failed'));
  if(!response.ok) {
   const errors:Record<string,string[]>=response.status===422&&data?.errors&&typeof data.errors==='object'&&!Array.isArray(data.errors)?Object.fromEntries(Object.entries(data.errors).map(([key,value])=>[key,Array.isArray(value)?value.filter((message):message is string=>typeof message==='string'&&message.trim()!==''):[]]).filter(([,messages])=>(messages as string[]).length)):{};
   throw new ApiError(Object.values(errors).flat().join(' ')||(typeof data?.message==='string'?data.message:'Something went wrong. Please try again.'),response.status,errors);
  }
  if(options.onUploadProgress&&(!decoded||!data||typeof data!=='object'||Array.isArray(data)))throw new Error('The server did not confirm the upload. Retry the same request or check its history.');
  if(data?.csrf) csrf=data.csrf;
  return data;
  }finally{if(signal)endSessionChange(signal)}
}
export const AppContext=createContext<any>(null);
export const useApp=()=>useContext(AppContext);
export function useOnlineStatus(){
 const [online,setOnline]=useState(()=>navigator.onLine);
 useEffect(()=>{const update=()=>setOnline(navigator.onLine);window.addEventListener('online',update);window.addEventListener('offline',update);update();return()=>{window.removeEventListener('online',update);window.removeEventListener('offline',update)}},[]);
 return online;
}
export function Tr({children,values}:{children:string,values?:Record<string,string|number>}){const {t}=useApp();return <>{t(children,values)}</>}
type ValidationField={names:string[],control:()=>HTMLElement|null};
type ValidationContextValue={submitting:boolean,errors:Record<string,string[]>,run:<T>(action:()=>Promise<T>)=>Promise<T>,register:(id:string,field:ValidationField)=>()=>void};
const ValidationContext=createContext<ValidationContextValue|null>(null);
const fieldMessages=(errors:Record<string,string[]>,names:string[])=>Array.from(new Set(Object.entries(errors).filter(([key])=>names.some(name=>key===name||key.startsWith(name+'.')||name.startsWith(key+'.'))).flatMap(([,messages])=>messages)));

export function FormValidation({children,onSubmit}:{children:React.ReactElement<React.HTMLAttributes<HTMLElement>>,onSubmit?:()=>Promise<any>}){
 const [errors,setErrors]=useState<Record<string,string[]>>({}),[submitting,setSubmitting]=useState(false),running=useRef(false),sequence=useRef(0),active=useRef(false),fields=useRef(new Map<string,ValidationField>()),{notify}=useApp();
 useLayoutEffect(()=>{active.current=true;return()=>{active.current=false;sequence.current++}},[]);
 const register=useCallback((id:string,field:ValidationField)=>{fields.current.set(id,field);return()=>{if(fields.current.get(id)===field)fields.current.delete(id)}},[]);
 const clear=()=>{sequence.current++;setErrors({})};
 const run=async<T,>(action:()=>Promise<T>):Promise<T>=>{
  if(onSubmit&&running.current)return undefined as T;
  if(onSubmit){running.current=true;setSubmitting(true)}
  const request=++sequence.current;setErrors({});
  try{return await action()}catch(error){
   if(error instanceof ApiError&&error.status===422){
    if(!active.current||request!==sequence.current)return undefined as T;
    setErrors(error.errors);
   }
   throw error;
  }finally{if(onSubmit){running.current=false;if(active.current)setSubmitting(false)}}
 };
 useLayoutEffect(()=>{
  if(!Object.keys(errors).length)return;
  const invalid=Array.from(fields.current.values()).filter(field=>fieldMessages(errors,field.names).length).map(field=>field.control()).filter((control):control is HTMLElement=>!!control&&control.isConnected&&!control.matches(':disabled')&&!control.closest('[hidden],[inert]')&&control.getClientRects().length>0);
  invalid.sort((a,b)=>a.compareDocumentPosition(b)&Node.DOCUMENT_POSITION_FOLLOWING?-1:1);
  invalid[0]?.focus();
 },[errors]);
 const content=React.cloneElement(children,{
  onChangeCapture:event=>{clear();children.props.onChangeCapture?.(event)},
  onClickCapture:event=>{if((event.target as HTMLElement).closest('button'))clear();children.props.onClickCapture?.(event)},
  ...(onSubmit?{onSubmit:(event:React.FormEvent<HTMLElement>)=>{event.preventDefault();run(onSubmit).catch(error=>notify((error as Error).message,'error'))}}:{}),
 });
 return <ValidationContext.Provider value={{submitting,errors,run,register}}>{content}</ValidationContext.Provider>;
}

export function Field({label,children,hint,name,aliases=[],error}:{label:string,children:React.ReactNode,hint?:string,name?:string,aliases?:string[],error?:string}) {
 const {t}=useApp(),hintId=useId(),root=useRef<HTMLLabelElement>(null),validation=useContext(ValidationContext),names=[...(name?[name]:[]),...aliases];
 const namesKey=JSON.stringify(names),register=validation?.register;
 useLayoutEffect(()=>register?.(hintId,{names:JSON.parse(namesKey),control:()=>root.current?.querySelector<HTMLElement>('input,select,textarea')??null}),[register,hintId,namesKey]);
 const messages=[...(error?[error]:[]),...fieldMessages(validation?.errors??{},names)],errorId=hintId+'-error';
 const control=React.isValidElement<React.HTMLAttributes<HTMLElement>&{placeholder?:string}>(children)&&typeof children.type==='string'&&['input','select','textarea'].includes(children.type)?React.cloneElement(children,{
  'aria-label':children.props['aria-label']??t(label),
  'aria-describedby':[children.props['aria-describedby'],hint?hintId:undefined,messages.length?errorId:undefined].filter(Boolean).join(' ')||undefined,
  'aria-invalid':messages.length?true:children.props['aria-invalid'],
  ...(name?{name}:{}),
  placeholder:children.props.placeholder?t(children.props.placeholder):undefined,
 }):children;
 return <label ref={root} className="field"><span>{t(label)}</span>{control}{hint&&<small id={hintId}>{t(hint)}</small>}{messages.length>0&&<small className="field-error" id={errorId}>{messages.map(message=>t(message)).join(' ')}</small>}</label>;
}
export function Badge({value}:{value:string}) {const {t}=useApp();return <span className={'badge '+value}>{t(value)?.replaceAll('_',' ')}</span>}
export function Empty({title='Nothing here yet',text='Your activity will appear here.'}:{title?:string,text?:string}) {return <div className="empty"><SearchX size={34}/><h3><Tr>{title}</Tr></h3><p><Tr>{text}</Tr></p></div>}
export function Loading(){return <div className="loading"><LoaderCircle className="spin"/> <Tr>Loading your workspace…</Tr></div>}
export function Modal({title,children,onClose}:{title:string,children:React.ReactNode,onClose:()=>void}) {
 const root=React.useRef<HTMLElement>(null),{t}=useApp();useDialogFocus(root,true,onClose);
 return <div className="overlay" onClick={onClose}><FormValidation><section ref={root} className="modal" role="dialog" aria-modal="true" aria-label={t(title)} tabIndex={-1} onClick={e=>e.stopPropagation()}><header><h2>{t(title)}</h2><button className="icon-button" onClick={onClose} aria-label={t('Close dialog')}><X/></button></header>{children}</section></FormValidation></div>
}
export function Action({children,onClick,className='button',disabled=false,type='button'}:{children:React.ReactNode,onClick:()=>Promise<any>,className?:string,disabled?:boolean,type?:'button'|'submit'}) {const [busy,setBusy]=useState(false);const {notify,t}=useApp(),validation=useContext(ValidationContext);return <button type={type} className={className} disabled={disabled||busy||validation?.submitting} onClick={type==='submit'?undefined:async()=>{setBusy(true);try{await (validation?validation.run(onClick):onClick())}catch(e){notify((e as Error).message,'error')}finally{setBusy(false)}}}>{busy||validation?.submitting?<LoaderCircle size={17} className="spin"/>:null}{typeof children==='string'?t(children):children}</button>}
export function Toast({toast}:{toast:{message:string,type:string}|null}){return toast?<div className={'toast '+toast.type} data-dialog-announcement role={toast.type==='error'?'alert':'status'} aria-atomic="true">{toast.type==='error'?<AlertCircle size={19}/>:<CheckCircle2 size={19}/>}<span>{toast.message}</span></div>:null}
