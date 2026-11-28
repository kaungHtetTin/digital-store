import React,{useState} from 'react';
import {ArrowUpRight,RefreshCw} from 'lucide-react';
import {Action,api,ApiError,Badge,date,Empty,Field,Loading,mmk,Modal,Row,Tr,uid,useApp} from './lib';
import {PageHeading} from './customer';
import {Pagination} from './operations';
import {ReportFilters} from './report-filters';
import {TableScroll} from './table-scroll';
import {useQueryResource} from './query-resource';

export function Withdrawals({admin=false,renderHeader}:{admin?:boolean,renderHeader?:(withdrawButton:React.ReactNode)=>React.ReactNode}){
 const {boot,account,refresh,notify,t}=useApp(),[applied,setApplied]=useState({search:'',status:'',from:'',to:''}),[number,setNumber]=useState(1);
 const endpoint=admin?'admin/withdrawals':'withdrawals',query=new URLSearchParams({...applied,page:String(number)}).toString();
 const {data,loading,error,reload,updateData}=useQueryResource(endpoint+'?'+query,true);
 const [create,setCreate]=useState(false),[form,setForm]=useState({amount:'',provider:'',account_name:boot.user.name,account_number:''});
 const [requestIntent,setRequestIntent]=useState<Row|null>(null),[reviewIntent,setReviewIntent]=useState<Row|null>(null),[record,setRecord]=useState<Row|null>(null),[reviewTarget,setReviewTarget]=useState<Row|null>(null);
 const [decision,setDecision]=useState('processing'),[reason,setReason]=useState(''),[reference,setReference]=useState(''),[password,setPassword]=useState(''),[noTransfer,setNoTransfer]=useState(false),[posting,setPosting]=useState(false);
 const user=account.user??boot.user,available=user.balance-user.reserved;
 const close=()=>{if(posting)return;setCreate(false);setRecord(null);setPassword('')};
 const clearReview=()=>{setRecord(null);setReviewIntent(null);setReviewTarget(null);setPassword('');setReason('');setReference('');setNoTransfer(false)};
 const refreshAfter=async()=>{const results=await Promise.allSettled([reload(),refresh()]);if(results.some(result=>result.status==='rejected'))notify('Saved. Refresh the history to see the latest balance.','error')};
 const submit=async()=>{
  const payload=requestIntent??{...form,amount:Number(form.amount),client_key:uid()};
  setRequestIntent(payload);setPosting(true);
  try{
   const result=await api('withdrawals','POST',payload);
   if(!Number.isSafeInteger(result.id)||!result.status)throw new Error('The server did not confirm this request. Retry the same request.');
   setRequestIntent(null);setCreate(false);setForm({...form,amount:'',account_number:''});notify('Withdrawal submitted for manual review.');await refreshAfter();
  }catch(error){if(error instanceof ApiError&&[400,401,403,409,422,429].includes(error.status))setRequestIntent(null);throw error}
  finally{setPosting(false)}
 };
 const review=async()=>{
  if(!record)return;
  const payload=reviewIntent??{status:decision,expected_status:record.status,reason,transfer_reference:decision==='paid'?reference:null,confirm_no_transfer:noTransfer,client_key:uid()};
  setReviewIntent(payload);setReviewTarget(record);setPosting(true);
  try{
   const result=await api('admin/withdrawals/'+record.id+'/review','POST',{...payload,password});
   if(result.id!==record.id||!result.status)throw new Error('The server did not confirm this decision. Retry the same decision.');
   updateData(current=>({...current,data:current.data.map((row:Row)=>row.id===result.id?{...row,...result}:row)}));
   clearReview();notify('Withdrawal decision saved.');
  }catch(error){
   if(error instanceof ApiError&&[400,401,403,409,422,429].includes(error.status)){setReviewIntent(null);if(error.status===409){clearReview();await reload()}}
   throw error;
  }finally{setPosting(false)}
 };
 const openReview=(row:Row)=>{setRecord(row);if(!reviewIntent){setDecision(row.status==='pending'?'processing':'paid');setReason('');setReference('');setNoTransfer(false)}setPassword('')};
 const withdrawButton=!admin&&boot.user.role==='customer'&&(available>0||!!requestIntent)&&<button className="button" disabled={!!boot.store.financial_maintenance&&!requestIntent} onClick={()=>setCreate(true)}><ArrowUpRight size={18}/><Tr>{requestIntent?'Resume withdrawal request':'Request withdrawal'}</Tr></button>;
 return <>
 {!admin&&renderHeader?.(withdrawButton)}
 {admin?<PageHeading title="Withdrawals" description="Review wallet withdrawals and record completed manual transfers."/>:null}
 <section className="panel withdrawals-panel">
  <div className="panel-heading"><div><h2><Tr>{admin?'Withdrawal requests':'Withdraw funds'}</Tr></h2><p className="muted"><Tr>Funds are reserved until paid, rejected or canceled. Transfers are handled manually.</Tr></p></div>{admin&&reviewIntent&&reviewTarget&&!record&&<button className="button" onClick={()=>openReview(reviewTarget)}><Tr>Resume withdrawal decision</Tr></button>}{!renderHeader&&withdrawButton}</div>
  <ReportFilters applied={applied} onApply={values=>{setNumber(1);setApplied({search:values.search??'',status:values.status??'',from:values.from??'',to:values.to??''})}} statuses={['pending','processing','paid','rejected','canceled']} busy={loading} searchPlaceholder={admin?'Customer name, email or withdrawal reference':'Withdrawal reference'}/>
  <div className="withdrawal-refresh"><Action className="button secondary small" onClick={reload}><RefreshCw size={16}/><Tr>Refresh</Tr></Action></div>
  {error?<div className="empty" role="alert">{error}<Action onClick={reload}><Tr>Try again</Tr></Action></div>:!data?<Loading/>:<>
   <TableScroll label="Withdrawal requests"><table><thead><tr>{admin&&<th><Tr>Customer</Tr></th>}<th><Tr>Reference / date</Tr></th><th><Tr>Amount</Tr></th><th><Tr>Payout account</Tr></th><th><Tr>Status</Tr></th><th><Tr>Decision / transfer reference</Tr></th><th/></tr></thead><tbody>{data.data.map((row:Row)=><tr key={row.id}>
    {admin&&<td><strong>{row.customer_name}</strong><small>{row.customer_email}</small></td>}
    <td><strong>{row.reference}</strong><small>{date(row.created_at)}</small></td><td>{mmk(row.amount)}</td><td><strong>{row.destination.provider}</strong><small>{row.destination.account_name}</small><small>{row.destination.account_number}</small></td><td><Badge value={row.status}/></td><td className="withdrawal-message">{row.reason??'—'}{row.transfer_reference&&<small>{row.transfer_reference}</small>}{admin&&row.reviewer_id&&<small><Tr>Reviewer ID</Tr>: {row.reviewer_id}</small>}</td><td>
    {admin&&['pending','processing'].includes(row.status)&&<button className="text-button" disabled={(!!reviewIntent&&reviewTarget?.id!==row.id)||(row.status==='processing'&&Number(row.reviewer_id)!==boot.user.id)} onClick={()=>openReview(row)}><Tr>Review withdrawal</Tr></button>}
    {!admin&&row.status==='pending'&&<Action className="button secondary small" onClick={async()=>{await api('withdrawals/'+row.id+'/cancel','POST');notify('Withdrawal canceled. Reserved funds are available again.');await refreshAfter()}}><Tr>Cancel withdrawal</Tr></Action>}
   </td></tr>)}</tbody></table>{!data.data.length&&<Empty title="No withdrawal requests" text="Your withdrawal activity will appear here."/>}</TableScroll>
   <Pagination page={data} number={number} setNumber={setNumber} disabled={loading}/>
  </>}
 </section>
 {create&&<Modal title="Request withdrawal" onClose={close}><div className="modal-body">
  <div className="summary-line"><span><Tr>Available to withdraw</Tr></span><strong>{mmk(available)}</strong></div><p className="muted"><Tr>Enter your bank or mobile wallet destination. Check these details before submitting. The requested amount is the payout amount; no withdrawal fee is deducted.</Tr></p>
  {requestIntent&&<div className="info-box warning"><Tr>Retry this exact request to confirm its result. Its details are locked until confirmed.</Tr></div>}
  <fieldset className="upload-fields" disabled={posting||!!requestIntent}>
   <Field name="amount" label="Withdrawal amount (MMK)"><input type="number" min="1" max={available} step="1" value={form.amount} onChange={e=>setForm({...form,amount:e.target.value})}/></Field>
   <Field name="provider" label="Bank / mobile wallet"><input maxLength={100} placeholder="KBZ Bank, KBZPay, Wave Money…" value={form.provider} onChange={e=>setForm({...form,provider:e.target.value})}/></Field>
   <Field name="account_name" label="Account holder name"><input maxLength={100} value={form.account_name} onChange={e=>setForm({...form,account_name:e.target.value})}/></Field>
   <Field name="account_number" label="Account number / phone"><input maxLength={100} value={form.account_number} onChange={e=>setForm({...form,account_number:e.target.value})}/></Field>
  </fieldset><Action disabled={posting} className="button full" onClick={submit}><Tr>{requestIntent?'Retry withdrawal request':'Submit withdrawal request'}</Tr></Action>
 </div></Modal>}
 {record&&<Modal title="Review withdrawal" onClose={close}><div className="modal-body">
  <span className="eyebrow">{record.reference}</span><h2>{mmk(record.amount)}</h2><Badge value={record.status}/><div className="payment-destination"><strong>{record.destination.provider}</strong><span>{record.destination.account_name}</span><b>{record.destination.account_number}</b></div>
  <div className="info-box warning"><div><Tr>Start processing before transferring money. Mark paid only after verifying the transfer. This screen does not send money.</Tr><p><Tr>Only the reviewer who starts processing can finalize this withdrawal.</Tr></p></div></div>
  {reviewIntent&&<div className="info-box"><Tr>Retry this exact decision to confirm its result. Do not send another transfer.</Tr></div>}
  <fieldset className="upload-fields" disabled={posting||!!reviewIntent}>
   <Field name="status" label="Withdrawal action"><select value={decision} onChange={e=>setDecision(e.target.value)}><option value={record.status==='pending'?'processing':'paid'}>{t(record.status==='pending'?'Start processing':'Mark as paid')}</option><option value="rejected">{t('Reject and release funds')}</option></select></Field>
   <Field name="reason" label="Message to customer"><textarea maxLength={1000} value={reason} onChange={e=>setReason(e.target.value)}/></Field>
   {decision==='paid'&&<Field name="transfer_reference" label="Payout transfer reference"><input maxLength={150} value={reference} onChange={e=>setReference(e.target.value)}/></Field>}
   {decision==='rejected'&&<label className="check-label"><input type="checkbox" checked={noTransfer} onChange={e=>setNoTransfer(e.target.checked)}/><Tr>I verified that no transfer was sent for this withdrawal.</Tr></label>}
  </fieldset>
  <Field name="password" label="Your admin password"><input disabled={posting} type="password" autoComplete="current-password" value={password} onChange={e=>setPassword(e.target.value)}/></Field>
  <Action disabled={posting} className="button full" onClick={review}><Tr>{reviewIntent?'Retry withdrawal decision':'Save withdrawal decision'}</Tr></Action>
 </div></Modal>}
 </>;
}
