import React,{useState} from 'react';
import {Link} from 'react-router-dom';
import {Action,api,Badge,date,Field,FormValidation,Loading,Modal,Row,Tr,useApp} from './lib';
import {PageHeading} from './customer';
import {TableScroll} from './table-scroll';
import {useQueryResource} from './query-resource';
import {Pagination} from './operations';

export function Suppliers(){
 const {boot,notify,refresh}=useApp(),{data,error,reload}=useQueryResource('admin/suppliers',true);
 const [form,setForm]=useState<Row|null>(null),[balances,setBalances]=useState<Record<number,Row>>({}),[confirm,setConfirm]=useState<Row|null>(null),[verified,setVerified]=useState(false);
 const can=(ability:string)=>boot.abilities.includes(ability);
 const sync=async(supplier:Row,empty=false)=>{try{await api(`admin/suppliers/${supplier.id}/sync`,'POST',{confirm_empty:empty});setConfirm(null);notify('Supplier catalog synchronized. Products remain under your publishing control.')}finally{await reload();await refresh()}};
 if(error)return <div className="empty" role="alert"><p><Tr>{error}</Tr></p><Action onClick={reload}><Tr>Try again</Tr></Action></div>;
 if(!data)return <Loading/>;
 return <><PageHeading title="Service providers" description="Manage supplier connections and catalogs. Publish products from Products management." action={can('suppliers.manage')&&<button className="button" onClick={()=>setForm({name:'',code:'',driver:'pending',base_url:'',api_key:'',enabled:false})}><Tr>Add provider</Tr></button>}/>
 <div className="info-box"><p><Tr>Each provider uses its own API adapter. Providers awaiting integration cannot sync or fulfill orders.</Tr></p></div>
 <section className="panel suppliers-panel"><TableScroll label="Service providers"><table><thead><tr><th><Tr>Provider</Tr></th><th><Tr>Integration</Tr></th><th><Tr>Catalog</Tr></th><th><Tr>Supplier balance</Tr></th><th><Tr>Actions</Tr></th></tr></thead><tbody>{data.suppliers.map((supplier:Row)=><tr key={supplier.id}>
 <td><strong>{supplier.name}</strong><small>{supplier.code}</small><Badge value={supplier.enabled?'active':'paused'}/></td>
 <td><Tr>{supplier.integrated?'API adapter ready':'Awaiting integration'}</Tr><small><Tr>{supplier.configured?'Credentials configured':supplier.credentials_saved?'Credentials saved':'Credentials not configured'}</Tr></small></td>
 <td>{supplier.products_count} <Tr>supplier products</Tr><small>{date(supplier.catalog_sync.last_success_at)}</small>{supplier.catalog_sync.state==='failed'&&<small className="danger-text"><Tr>{supplier.catalog_sync.message}</Tr></small>}</td>
 <td>{balances[supplier.id]?<>{balances[supplier.id].balance} {balances[supplier.id].walletCurrency}</>:<Tr>Not checked</Tr>}</td>
 <td><div className="card-actions">{can('suppliers.manage')&&<button className="text-button" onClick={()=>setForm({...supplier,original_driver:supplier.driver,api_key:'',base_url:supplier.base_url??''})}><Tr>Edit provider</Tr></button>}{can('suppliers.sync')&&<Action className="text-button" disabled={!supplier.enabled||!supplier.integrated} onClick={()=>sync(supplier)}><Tr>Sync catalog</Tr></Action>}{can('suppliers.balance')&&<Action className="text-button" disabled={!supplier.enabled||!supplier.integrated} onClick={async()=>{const balance=await api(`admin/suppliers/${supplier.id}/balance`);setBalances(previous=>({...previous,[supplier.id]:balance}))}}><Tr>Check balance</Tr></Action>}{can('suppliers.sync')&&supplier.catalog_sync.empty_confirmation_required&&<button className="text-button" onClick={()=>{setVerified(false);setConfirm(supplier)}}><Tr>Review empty catalog</Tr></button>}</div></td>
 </tr>)}</tbody></table></TableScroll></section>
 {can('products.manage')&&<p className="supplier-publishing-link"><Link className="text-button" to="/admin/products"><Tr>Manage product publishing</Tr></Link></p>}
 {form&&<Modal title={form.id?'Edit provider':'Add provider'} onClose={()=>setForm(null)}><FormValidation><div className="modal-body">
 <Field name="name" label="Provider name"><input value={form.name} onChange={e=>setForm({...form,name:e.target.value})}/></Field>
 <Field name="code" label="Provider code"><input value={form.code} disabled={!!form.id} onChange={e=>setForm({...form,code:e.target.value})}/></Field>
 <Field name="driver" label="API adapter"><select value={form.driver} disabled={!!form.id&&form.original_driver!=='pending'} onChange={e=>setForm({...form,driver:e.target.value,enabled:false,base_url:({canboso:'https://canboso.com',batman:'https://batman.sarl',bearai:'https://api.bearaiapp.com',csxstore:'https://api.cssx.store',aitoolify:'https://bot.aitoolifystudio.io'} as Record<string,string>)[e.target.value]??''})}><option value="pending"><Tr>Awaiting integration</Tr></option>{data.drivers.map((driver:string)=><option key={driver} value={driver}>{({canboso:'Canboso API',batman:'Batman Reseller API',bearai:'BearAI Partner API',csxstore:'CSxStore Reseller API',aitoolify:'AIToolify Reseller API'} as Record<string,string>)[driver]??driver}</option>)}</select></Field>
 {form.driver==='batman'&&<p className="muted"><Tr>Regular products use your Batman reseller key and USD conversion rate. Muse token top-ups are not supported. After rotating the key at Batman, replace it here. This connection uses order lookups rather than webhooks.</Tr></p>}
 {form.driver==='bearai'&&<p className="muted"><Tr>Use your BearAI partner API key. Your server outbound IP must be whitelisted by BearAI. Configure a separate USDT to MMK rate. Products deliver codes for activation on the supplier-provided website.</Tr></p>}
 {form.driver==='csxstore'&&<p className="muted"><Tr>Use your CSxStore API key and USD to MMK rate. Activation products require one email per order. Orders awaiting supplier approval require staff reconciliation.</Tr></p>}
 {form.driver==='aitoolify'&&<p className="muted"><Tr>Use your AIToolify API key and USDT to MMK rate. Email invitations support one unit per order. Products requiring customer passwords or 2FA secrets are unavailable.</Tr></p>}
 <Field name="base_url" label="API base URL" hint="The adapter must support this provider's API format."><input type="url" disabled={!!form.id&&form.original_driver!=='pending'} value={form.base_url} placeholder={form.code==='canboso'?'https://canboso.com':'https://api.example.com'} onChange={e=>setForm({...form,base_url:e.target.value})}/></Field>
 <Field name="api_key" label="Replace API key" hint="Leave blank to keep the configured key."><input type="password" autoComplete="new-password" value={form.api_key} onChange={e=>setForm({...form,api_key:e.target.value})}/></Field>
 <div className="form-grid">{['VND','USD','USDT'].map(currency=><Field key={currency} name={'supplier_min_balance_'+currency} label={'Low balance threshold ('+currency+')'}><input type="number" min="0" step="any" value={form.thresholds?.['supplier_min_balance_'+currency]??''} onChange={e=>setForm({...form,thresholds:{...form.thresholds,['supplier_min_balance_'+currency]:e.target.value||null}})}/></Field>)}</div>
 <label className="check-label"><input type="checkbox" checked={form.enabled} disabled={form.driver==='pending'} onChange={e=>setForm({...form,enabled:e.target.checked})}/><Tr>Enable provider</Tr></label>
 <Action onClick={async()=>{await api('admin/suppliers'+(form.id?'/'+form.id:''),form.id?'PATCH':'POST',{name:form.name,code:form.code,driver:form.driver,base_url:form.base_url||null,api_key:form.api_key,enabled:form.enabled,...form.thresholds});setForm(null);await reload();notify('Provider saved.')}}><Tr>Save provider</Tr></Action>
 </div></FormValidation></Modal>}
 {confirm&&<Modal title="Confirm an empty supplier catalog" onClose={()=>setConfirm(null)}><div className="modal-body"><p><Tr>Only products sourced from this provider will become unavailable. Other providers and local publishing settings are preserved.</Tr></p><label className="check-label"><input type="checkbox" checked={verified} onChange={e=>setVerified(e.target.checked)}/><Tr>I verified with the supplier that the current catalog has no products.</Tr></label><Action disabled={!verified} onClick={()=>sync(confirm,true)}><Tr>Confirm no supplier products</Tr></Action></div></Modal>}
 </>;
}

export function ProductSources({product,onChanged}:{product:Row,onChanged:()=>Promise<void>}){
 const {notify}=useApp(),[search,setSearch]=useState(''),[supplier,setSupplier]=useState(''),[page,setPage]=useState(1);
 const {data:sources,error:sourceError,reload:reloadSources}=useQueryResource(`admin/products/${product.id}/sources`,true);
 const {data:providers}=useQueryResource('admin/suppliers',true);
 const {data:offers,error,reload}=useQueryResource('admin/supplier-products?'+new URLSearchParams({search,supplier_id:supplier,page:String(page)}),true);
 const map=async(offer:Row,primary:boolean)=>{await api(`admin/products/${product.id}/sources`,'POST',{supplier_product_id:offer.id,primary});await reloadSources();if(primary){notify('Default source changed. Review and publish this product again.');await onChanged()}};
 return <details className="product-sources"><summary><Tr>Supplier sources</Tr></summary><p><Tr>Link alternative sources and choose the default. Changing the default unpublishes the product for review. Existing orders keep their original supplier.</Tr></p>
 {sourceError||error?<div role="alert"><p>{sourceError||error}</p><Action className="text-button" onClick={async()=>{await reloadSources();await reload()}}><Tr>Try again</Tr></Action></div>:null}
 {sources&&<div className="source-list">{sources.sources.map((offer:Row)=><div className="source-item" key={offer.id}><div><strong>{offer.supplier.name}</strong><small>{offer.name} · {offer.external_id}</small></div>{sources.primary_supplier_product_id===offer.id?<span className="badge active"><Tr>Default source</Tr></span>:<div className="card-actions"><Action className="text-button" onClick={()=>map(offer,true)}><Tr>Set default</Tr></Action><Action className="text-button danger-text" onClick={async()=>{await api(`admin/products/${product.id}/sources/${offer.id}`,'DELETE');await reloadSources()}}><Tr>Remove source</Tr></Action></div>}</div>)}</div>}
 <div className="form-grid"><Field label="Provider"><select value={supplier} onChange={e=>{setSupplier(e.target.value);setPage(1)}}><option value=""><Tr>All providers</Tr></option>{providers?.suppliers.map((item:Row)=><option key={item.id} value={item.id}>{item.name}</option>)}</select></Field><Field label="Find supplier product"><input value={search} onChange={e=>{setSearch(e.target.value);setPage(1)}}/></Field></div>
 {!offers&&!error?<Loading/>:offers&&<><div className="source-list">{offers.data.map((offer:Row)=><div className="source-item" key={offer.id}><div><strong>{offer.name}</strong><small>{offer.supplier.name} · {offer.external_id} · {offer.native_amount} {offer.native_currency}</small></div><Action className="text-button" disabled={sources?.sources.some((source:Row)=>source.id===offer.id)} onClick={()=>map(offer,false)}><Tr>Link source</Tr></Action></div>)}{!offers.data.length&&<p><Tr>No supplier products found. Sync a configured provider first.</Tr></p>}</div><Pagination page={offers} number={page} setNumber={setPage}/></>}
 </details>;
}
