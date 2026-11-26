import React,{useRef,useState} from 'react';
import {FormValidation,Action,api,ApiError,Field,mmk,Row,Tr,uid,useApp} from './lib';

export function WalletCorrection({kind,target,intent,onIntent,onUpdated}:{kind:'refund'|'adjustment',target:Row,intent?:Row,onIntent:(payload:Row|null)=>void,onUpdated:()=>Promise<void>}){
 const {notify,t}=useApp(),key=useRef(intent?.client_key??uid());
 const [input,setInput]=useState<Row>(intent??{amount:'',direction:'credit',reason:''}),[posted,setPosted]=useState(false);
 const change=(name:string,value:string)=>setInput(previous=>({...previous,[name]:value}));
 const submit=async()=>{
  const payload=intent??{amount:input.amount,reason:input.reason,client_key:key.current,...kind==='refund'?{action:'refund'}:{direction:input.direction}};
  onIntent(payload);
  try{
   const result=await api(kind==='refund'?`admin/orders/${target.id}`:`admin/users/${target.id}/adjustment`,'POST',payload);
   if(kind==='adjustment'?result.ok!==true:result.id!==target.id||!['partially_refunded','refunded'].includes(result.payment_status)||!Number.isSafeInteger(result.refunded)||result.refunded<Number(payload.amount))throw new Error(t('The server did not confirm this correction. Retry the same request or review the ledger.'));
  }catch(error){
   if(error instanceof ApiError&&[400,403,422].includes(error.status))onIntent(null);
   if(!(error instanceof ApiError)||error.status>=500)throw new Error(t('Could not confirm posting. Retry the same request or review the ledger.'));
   throw error;
  }
  setPosted(true);onIntent(null);notify(t(kind==='refund'?'Refund posting confirmed.':'Wallet adjustment posting confirmed.'));
  try{await onUpdated()}catch{throw new Error(t('Posting was confirmed, but records could not refresh. Review the ledger before starting another correction.'))}
 };
 return <FormValidation key={kind+":"+target.id}><section className="wallet-correction"><hr/><h3><Tr>{kind==='refund'?'Refund to customer wallet':'Controlled wallet adjustment'}</Tr></h3>
  {posted?<p role="status"><Tr>Posting confirmed. Review refreshed records before another correction.</Tr></p>:<>
   <Field name="amount" label={kind==='refund'?'Refund amount MMK':'Adjustment amount MMK'}><input type="number" min="1" max={kind==='refund'?target.total-target.refunded:10000000} disabled={Boolean(intent)} value={input.amount} onChange={event=>change('amount',event.target.value)}/></Field>
   {kind==='adjustment'&&<Field name="direction" label="Direction"><select disabled={Boolean(intent)} value={input.direction} onChange={event=>change('direction',event.target.value)}><option value="credit"><Tr>Credit</Tr></option><option value="debit"><Tr>Debit</Tr></option></select></Field>}
   <Field name="reason" label={kind==='refund'?'Refund reason':'Adjustment reason'}><textarea disabled={Boolean(intent)} maxLength={1000} value={input.reason} onChange={event=>change('reason',event.target.value)}/></Field>
   {kind==='refund'&&<p><Tr>Remaining refundable: </Tr>{mmk(target.total-target.refunded)}</p>}
   {intent&&<div className="info-box warning"><p><Tr>This request needs confirmation. Retry the original amount and reason unchanged. Keep the admin workspace open; after leaving or reloading, review the ledger before creating another correction.</Tr></p></div>}
   <Action className={kind==='refund'?'button':'button secondary'} onClick={submit}><Tr>{intent?'Retry same request':kind==='refund'?'Refund to customer wallet':'Post adjustment'}</Tr></Action>
  </>}
 </section></FormValidation>;
}
