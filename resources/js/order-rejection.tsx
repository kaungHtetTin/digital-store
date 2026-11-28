import React,{useRef,useState} from 'react';
import {Action,api,ApiError,Field,FormValidation,mmk,Row,Tr,uid,useApp} from './lib';

export function OrderRejection({order,intent,onIntent,onUpdated}:{order:Row,intent?:Row,onIntent:(payload:Row|null)=>void,onUpdated:(order:Row)=>Promise<void>}){
 const {notify,t}=useApp(),key=useRef(intent?.client_key??uid());
 const [form,setForm]=useState<Row>(intent??{reason:'',evidence_reference:'',confirm_terminal:false}),[password,setPassword]=useState(''),[posted,setPosted]=useState(false);
 const dispatched=Number(order.attempts)>0;
 const change=(name:string,value:any)=>setForm(previous=>({...previous,[name]:value}));
 const submit=async()=>{
  const payload=intent??{action:'reject',reason:form.reason,evidence_reference:form.evidence_reference||null,confirm_terminal:form.confirm_terminal,client_key:key.current};
  onIntent(payload);
  let result:Row;
  try{
   result=await api(`admin/orders/${order.id}`,'POST',{...payload,password});
   if(result.id!==order.id||result.status!=='rejected'||result.payment_status!=='released')throw new Error(t('The rejection was not confirmed. Retry the same request or review the order.'));
  }catch(error){
   if(error instanceof ApiError&&[400,403,422,423].includes(error.status)){
    onIntent(null);
    if(error.status!==403)try{const latest=await api(`admin/orders/${order.id}/supplier-events`);await onUpdated(latest.order)}catch{}
   }
   throw error;
  }
  setPosted(true);setPassword('');onIntent(null);notify('Order rejected. Reserved funds returned to the customer wallet.');
  await onUpdated(result);
 };
 return <FormValidation><section className="order-rejection info-box warning"><div><h3><Tr>Reject unaccepted order</Tr></h3><p><Tr>Return reserved funds to the customer and stop this order from being purchased.</Tr></p><p><Tr>Amount to return</Tr>: <strong>{mmk(order.total)}</strong></p><p><Tr>This releases a reservation. It does not add a second credit or refund the supplier wallet.</Tr></p>{posted?<p role="status"><Tr>Order rejected. Reserved funds returned to the customer wallet.</Tr></p>:<>
 {dispatched&&<p><Tr>This order was dispatched. Obtain definitive supplier confirmation that it was not accepted or charged. A timeout or missing order alone is not confirmation.</Tr></p>}
 <Field name="reason" label="Rejection reason"><textarea maxLength={1000} disabled={!!intent} value={form.reason} onChange={event=>change('reason',event.target.value)}/></Field>
 {dispatched&&<Field name="evidence_reference" label="Supplier non-acceptance evidence"><input maxLength={250} disabled={!!intent} value={form.evidence_reference??''} onChange={event=>change('evidence_reference',event.target.value)}/></Field>}
 <Field name="password" label="Your administrator password" hint="Use your Monelix sign-in password."><input type="password" autoComplete="current-password" value={password} onChange={event=>setPassword(event.target.value)}/></Field>
 <label className="check-label"><input type="checkbox" disabled={!!intent} checked={!!form.confirm_terminal} onChange={event=>change('confirm_terminal',event.target.checked)}/><Tr>I confirm the supplier has not accepted or charged this order.</Tr></label>
 {intent&&<p role="status"><Tr>This rejection needs confirmation. Retry the original request unchanged, or review the order and wallet history.</Tr></p>}
 <Action disabled={!password||!form.reason?.trim()||!form.confirm_terminal||(dispatched&&!form.evidence_reference?.trim())} onClick={submit}><Tr>{intent?'Retry same request':'Reject order & return funds'}</Tr></Action>
 </>}</div></section></FormValidation>;
}
