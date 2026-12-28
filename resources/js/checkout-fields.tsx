import {useEffect,useState} from 'react';
import {Copy,Check} from 'lucide-react';
import {api,Field,Row,Tr,useApp} from './lib';

const labels:Record<string,string>={
 email:'Email for this order',account:'Account ID',phone:'Contact phone number',additional:'Additional information',
};
const supplierLabels:Record<string,string>={
 customer_email:'Invitation email',customer_accounts:'Account identifiers',activation_identifier:'Activation identifier',
};
function supplied(product:Row,key:string){
 return (key==='email'&&(product.type==='slot'||product.requirements?.customerEmail))||
        (key==='account'&&product.type==='upgrade_account');
}

export function CheckoutSettings({product,change}:{product:Row,change:(fields:Row)=>void}){
 const fields=product.checkout_fields??{};
 return <section className="checkout-settings">
  <h3><Tr>Required at checkout</Tr></h3>
  {Object.entries(labels).map(([key,label])=>{
   const locked=supplied(product,key);
   return <label key={key} className="check-label"><input type="checkbox" checked={!!(locked||fields[key])} disabled={locked}
    onChange={e=>change({...fields,[key]:e.target.checked})}/><span><Tr>{label}</Tr>{locked&&<> · <Tr>Supplier required</Tr></>}</span></label>
  })}
  {fields.additional&&<Field name="checkout_fields.prompt" label="Question for the customer (optional)" hint="Never request passwords, OTPs or session data.">
   <input maxLength={160} value={fields.prompt??''} onChange={e=>change({...fields,prompt:e.target.value})}/>
  </Field>}
 </section>
}

export function CheckoutQuestions({product,answers,change}:{product:Row,answers:Row,change:(values:Row)=>void}){
 const fields=product.checkout_fields??{};
 const keys=Object.keys(labels).filter(key=>fields[key]&&!supplied(product,key));
 if(!keys.length)return null;
 return <section className="checkout-settings">
  <h3><Tr>Required at checkout</Tr></h3>
  <small><Tr>Only share information needed for this order. Never enter passwords, OTPs or session data.</Tr></small>
  {keys.map(key=>{
   const name='store_'+key;
   const props={required:true,value:answers[name]??'',onChange:(e:React.ChangeEvent<HTMLInputElement|HTMLTextAreaElement>)=>change({...answers,[name]:e.target.value})};
   return <Field key={key} name={name} label={key==='additional'&&fields.prompt?fields.prompt:labels[key]}>
    {key==='additional'?<textarea {...props} rows={3} maxLength={1000}/>:<input {...props} type={key==='phone'?'tel':key==='email'?'email':'text'} maxLength={key==='phone'?30:key==='email'?254:150}/>}
   </Field>
  })}
 </section>
}

export function CheckoutDetails({id}:{id:number}){
 const [data,setData]=useState<Row|null>(null);
 useEffect(()=>{
  let active=true;
  api('admin/orders/'+id+'/checkout-details').then(result=>{if(active)setData(result)}).catch(()=>{if(active)setData({error:true})});
  return ()=>{active=false};
 },[id]);
 if(!data)return null;
 if(data.error)return <p role="alert"><Tr>Could not load checkout details. Reopen this order to retry.</Tr></p>;
 return <CheckoutAnswers data={data} title="Customer checkout details"/>
}

export function CheckoutAnswers({data,title,onEdit,disabled}:{data?:Row,title:string,onEdit?:(key:string)=>void,disabled?:boolean}){
 const {t}=useApp();
 const [copied,setCopied]=useState(''),[failed,setFailed]=useState(false);
 if(!data?.fields)return null;
 const entries=Object.entries(data.fields);
 if(!entries.length)return null;
 return <section className="checkout-settings"><h3><Tr>{title}</Tr></h3>
  {entries.map(([key,value])=>{
   const text=Array.isArray(value)?value.join('\n'):String(value);
   const label=key==='store_additional'&&data.prompt?data.prompt:t(supplierLabels[key]??labels[key.slice(6)]);
   return <div className="checkout-answer" key={key}>
    <div><small>{label}</small><div dir="auto">{text}</div></div>
    {onEdit?<button type="button" className="button secondary" disabled={disabled} aria-label={t('Edit')+' '+label} onClick={()=>onEdit(key)}><Tr>Edit</Tr></button>:
    <button className="button secondary" type="button" aria-label={t('Copy')+' '+label} onClick={async()=>{
     try{await navigator.clipboard.writeText(text);setCopied(key);setFailed(false)}
     catch{setCopied('');setFailed(true)}
    }}>{copied===key?<Check size={15}/>:<Copy size={15}/>}<span aria-live="polite">{t(copied===key?'Copied':'Copy')}</span></button>}
   </div>
  })}
  {failed&&<small role="alert"><Tr>Select the text and copy it manually.</Tr></small>}
 </section>
}
