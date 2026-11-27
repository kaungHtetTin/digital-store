import {TableScroll} from './table-scroll';
import React,{useEffect,useState} from 'react';
import {Plus} from 'lucide-react';
import {FormValidation,Action,api,Badge,Empty,Field,Loading,Modal,Row,Tr,useApp} from './lib';
import {PageHeading} from './customer';

export function Categories(){
 const {notify,refresh}=useApp(),[rows,setRows]=useState<Row[]|null>(null),[form,setForm]=useState<Row|null>(null),[error,setError]=useState('');
 const load=async()=>{try{setRows(await api('admin/categories'));setError('')}catch(e){setError((e as Error).message)}};
 useEffect(()=>{load()},[]);
 const change=(key:string,value:any)=>setForm({...form,[key]:value});
 return <><PageHeading title="A place for every digital essential" description="Organize your storefront. Archiving a category hides its products from new purchases while preserving history." action={<button className="button" onClick={()=>setForm({name:'',active:true,sort_order:0})}><Plus size={17}/><Tr>Add category</Tr></button>}/><section className="panel">{error?<div className="empty"><p><Tr>{error}</Tr></p><Action onClick={load}><Tr>Try again</Tr></Action></div>:!rows?<Loading/>:<TableScroll label={'Categories'}><table><thead><tr><th><Tr>Category</Tr></th><th><Tr>Display order</Tr></th><th><Tr>Status</Tr></th><th><Tr>Actions</Tr></th></tr></thead><tbody>{rows.map(row=><tr key={row.id}><td><strong>{row.name}</strong><small>{row.slug}</small></td><td>{row.sort_order}</td><td><Badge value={row.active?'active':'archived'}/></td><td><div className="card-actions"><button className="text-button" onClick={()=>setForm(row)}><Tr>Edit</Tr></button><Action className="text-button danger-text" onClick={async()=>{await api('admin/categories/'+row.id,'DELETE');await load();await refresh();notify('Category archived or removed if unused.')}}><Tr>Archive</Tr></Action></div></td></tr>)}</tbody></table>{!rows.length&&<Empty title="Create your first category"/>}</TableScroll>}</section>{form&&<Modal key={form.id??'new'} title="Category settings" onClose={()=>setForm(null)}><div className="modal-body"><Field name="name" label="Category name"><input value={form.name} onChange={e=>change('name',e.target.value)}/></Field><Field name="name_my" label="Myanmar category name" hint="Blank uses the default category name."><input lang="my" maxLength={100} value={form.name_my??''} onChange={e=>change('name_my',e.target.value)}/></Field><Field name="sort_order" label="Display order"><input type="number" value={form.sort_order} onChange={e=>change('sort_order',Number(e.target.value))}/></Field><label className="check-label"><input type="checkbox" checked={!!form.active} onChange={e=>change('active',e.target.checked)}/><Tr>Visible in storefront</Tr></label><Action onClick={async()=>{await api('admin/categories'+(form.id?'/'+form.id:''),'POST',form);setForm(null);await load();await refresh();notify('Category saved.')}}><Tr>Save category</Tr></Action></div></Modal>}</>
}

export {ImageUpload} from './image-upload';

export function DurationPricing({value,allowed,onChange}:{value:Row|null,allowed:number[],onChange:(prices:Row)=>void}){
 const {t}=useApp();
 if(!allowed?.length)return null;
 return <div className="duration-pricing"><h3><Tr>Duration-specific retail prices</Tr></h3><p><Tr>Configure an explicit MMK price for each supported duration. Unpriced durations cannot be purchased.</Tr></p>{allowed.map(months=><Field name={`duration_prices.${months}`} label={months+' months · MMK'} key={months}><input type="number" min="1" value={value?.[String(months)]??''} onChange={e=>{const next={...value};if(e.target.value)next[String(months)]=Number(e.target.value);else delete next[String(months)];onChange(next)}}/></Field>)}</div>
}
