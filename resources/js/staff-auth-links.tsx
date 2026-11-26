import React,{useState} from 'react';
import {FormValidation,Action,api,ApiError,Field,Row,Tr,uid,useApp} from './lib';

export function StaffAuthLinks({user}:{user:Row}){
 const {boot,t}=useApp(),[reason,setReason]=useState(''),[pending,setPending]=useState<Row|null>(null),[sending,setSending]=useState(false),[result,setResult]=useState(''),[verified,setVerified]=useState(Boolean(user.email_verified_at));
 const allowed=boot.user.role==='super_admin'||boot.user.role==='admin'&&user.role==='customer';
 if(!allowed)return null;
 const submit=async(kind:string)=>{
  if(sending)return;
  const intent=pending??{kind,reason,client_key:uid()};
  setPending(intent);setSending(true);setResult('');
  try{
   const receipt=await api(`admin/users/${user.id}/auth-link`,'POST',intent);
   if(receipt.ok!==true||receipt.user_id!==user.id||receipt.kind!==intent.kind||!['queued','already_verified'].includes(receipt.result)||typeof receipt.replayed!=='boolean')throw new Error(t('The server did not confirm this link request. Retry the original request.'));
   setPending(null);setReason('');
   if(receipt.result==='already_verified'){setVerified(true);setResult('This email address is already verified.')}
   else setResult(intent.kind==='verification'?'Verification link request recorded. Inbox delivery is not confirmed.':'Password reset link request recorded. Inbox delivery is not confirmed.');
  }catch(error){
   if(error instanceof ApiError&&[400,403,422].includes(error.status))setPending(null);
   if(!(error instanceof ApiError)||error.status>=500)throw new Error(t('The link request needs confirmation. Retry the original request.'));
   throw error;
  }finally{setSending(false)}
 };
 return <FormValidation key={user.id}><section className="staff-auth-links"><hr/><h3><Tr>Account recovery links</Tr></h3><p><Tr>Send a standard account link to the saved email address. Up to two links can be queued per account every ten minutes; password-reset cooldown also applies.</Tr></p>
  {user.status!=='active'||user.anonymized_at?<p><Tr>Account links require an active retained account.</Tr></p>:!boot.user.email_verified_at?<p><Tr>Verify your email before requesting account links.</Tr></p>:<>
   <Field name="reason" label="Link request reason"><textarea maxLength={1000} disabled={Boolean(pending)||sending} value={pending?.reason??reason} onChange={event=>{setReason(event.target.value);setResult('')}}/></Field>
   {pending?<><div className="info-box warning"><p><Tr>Retry the original link request unchanged. After closing this dialog, review the user's audit history before sending again.</Tr></p></div><Action className="button secondary" disabled={sending} onClick={()=>submit(pending.kind)}><Tr>Retry original link request</Tr></Action></>:<div className="card-actions">
    <Action className="button secondary" disabled={sending||verified||!reason.trim()} onClick={()=>submit('verification')}><Tr>Send verification link</Tr></Action>
    <Action className="button secondary" disabled={sending||!reason.trim()} onClick={()=>submit('password_reset')}><Tr>Send password reset link</Tr></Action>
   </div>}
   {verified&&<small><Tr>This email address is already verified.</Tr></small>}{result&&<p role="status"><Tr>{result}</Tr></p>}
  </>}
 </section></FormValidation>;
}
