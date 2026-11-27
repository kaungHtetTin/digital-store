import {TableScroll} from './table-scroll';
import React,{useState} from 'react';
import {Action,api,Field,mmk,Modal,Row,Tr,useApp} from './lib';

export function BulkPricing({filters,total,matching,close,done}:{filters:Row,total:number,matching:number,close:()=>void,done:()=>Promise<any>}){
 const {notify}=useApp(),[scope,setScope]=useState('all'),[type,setType]=useState('percent'),[markup,setMarkup]=useState('25'),[increment,setIncrement]=useState(100),[preview,setPreview]=useState<Row|null>(null),[page,setPage]=useState(1),[busy,setBusy]=useState(false);
 const count=scope==='all'?total:matching;
 const reset=()=>{setPreview(null);setPage(1)};
 const pages=preview?Math.ceil(preview.rows.length/25):0;
 return <Modal title="Bulk retail pricing" onClose={()=>{if(!busy)close()}}><div className="modal-body">
  <Field name="scope" label="Products to update"><select disabled={busy} value={scope} onChange={e=>{setScope(e.target.value);reset()}}><option value="all"><Tr>All products</Tr> ({total})</option><option value="filtered"><Tr>All products matching applied filters</Tr> ({matching})</option></select></Field>
  <p><Tr>Preview cost-based MMK prices for </Tr>{count}<Tr> products across all pages using configured conversion rates. Duration-specific price maps remain separate.</Tr></p>
  <Field name="type" label="Markup method"><select disabled={busy} value={type} onChange={e=>{setType(e.target.value);reset()}}><option value="percent"><Tr>Percentage on converted cost</Tr></option><option value="fixed"><Tr>Fixed MMK above converted cost</Tr></option></select></Field>
  <div className="form-grid"><Field name="markup" label={type==='percent'?'Markup percent':'Fixed markup MMK'}><input disabled={busy} type="number" min="0" max="10000000" step="any" value={markup} onChange={e=>{setMarkup(e.target.value);reset()}}/></Field><Field name="increment" label="Round up to MMK increment"><input disabled={busy} type="number" min="1" max="10000" value={increment} onChange={e=>{setIncrement(Number(e.target.value));reset()}}/></Field></div>
  <Action className="button secondary" disabled={busy||!count} onClick={async()=>{setBusy(true);reset();try{const {page:ignoredPage,per_page:ignoredPerPage,...appliedFilters}=filters;setPreview(await api('admin/pricing/preview','POST',{...(scope==='filtered'?appliedFilters:{}),scope,type,markup,increment}))}finally{setBusy(false)}}}><Tr>Preview changes</Tr></Action>
  {preview&&<>
   <p role="status"><Tr>Products in this preview</Tr>: {preview.total}</p>
   <TableScroll label="Bulk pricing"><table><thead><tr><th><Tr>Product</Tr></th><th><Tr>Current</Tr></th><th><Tr>Proposed</Tr></th></tr></thead><tbody>{preview.rows.slice((page-1)*25,page*25).map((row:Row)=><tr key={row.id}><td>{row.name}</td><td>{mmk(row.old)}</td><td>{mmk(row.new)}</td></tr>)}</tbody></table></TableScroll>
   {pages>1&&<div className="card-actions"><button className="button secondary small" disabled={busy||page===1} onClick={()=>setPage(page-1)}><Tr>Previous</Tr></button><span>{page} / {pages}</span><button className="button secondary small" disabled={busy||page===pages} onClick={()=>setPage(page+1)}><Tr>Next</Tr></button></div>}
   <Action className="button full" disabled={busy} onClick={async()=>{setBusy(true);try{await api('admin/pricing/apply','POST',{token:preview.token});setPreview(null);await done();close();notify('Retail prices updated.')}finally{setBusy(false)}}}><Tr>Apply reviewed prices</Tr></Action>
  </>}
 </div></Modal>
}
