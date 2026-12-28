import {appUrl} from './app-url';
import {TableScroll} from './table-scroll';
import {PaymentMethodSummary} from './payment-method-summary';
import React,{useEffect} from 'react';
import {useSearchParams} from 'react-router-dom';
import {Action,api,Badge,date,Empty,mmk,Tr,useApp} from './lib';
import {Pagination} from './operations';
import {ContextChatLink} from './chat';
import {CustomerHistoryFilters,useCustomerHistory} from './customer-history';

function TopupAmount({amount,submittedAmount,status}:{amount:number,submittedAmount?:number|null,status:string}){
 if(status!=='approved'||submittedAmount==null||submittedAmount===amount)return <>{mmk(amount)}</>;
 return <div className="topup-amounts">
  <div><small><Tr>Submitted amount</Tr></small>{mmk(submittedAmount)}</div>
  <div><small><Tr>Approved amount</Tr></small><strong>{mmk(amount)}</strong></div>
 </div>;
}

export function WalletHistory({preferredType}:{preferredType?:string}){
 const {refresh,account,t}=useApp(),[params]=useSearchParams();
 const type=params.get('activity')==='topups'?'topups':'journals';
 const history=useCustomerHistory(type,JSON.stringify([account.topups.map((row:any)=>[row.id,row.status]),account.transactions.map((row:any)=>row.id)]));
 useEffect(()=>{if(preferredType==='topups')history.change({activity:'topups',status:''})},[preferredType]);
 return <section className="panel history-panel" aria-busy={history.loading}>
  <div className="panel-heading"><h2><Tr>Wallet activity</Tr></h2><div className="segmented">{(['journals','topups'] as const).map(value=><button className={type===value?'active':''} aria-pressed={type===value} key={value} onClick={()=>history.change({activity:value,status:''})}>{t(value==='journals'?'Transactions':'Top-up history')}</button>)}</div><button className="text-button" disabled={history.loading} onClick={history.retry}><Tr>Refresh</Tr></button></div>
  <CustomerHistoryFilters type={type} filters={history.filters} change={history.change}/>
  {history.error&&<div className="history-error" role="alert"><p>{history.error}</p><button className="button secondary small" onClick={history.retry}><Tr>Try again</Tr></button></div>}
  {history.loading&&<p className="history-loading" role="status"><Tr>Loading history…</Tr></p>}
  <TableScroll label={type==='journals'?'Wallet transactions':'Top-up history'}><table className={type==='topups'?'topup-history':undefined}><thead>{type==='journals'?<tr><th><Tr>Transaction</Tr></th><th><Tr>Reference</Tr></th><th><Tr>Date</Tr></th><th className="numeric"><Tr>Amount</Tr></th><th className="numeric"><Tr>Balance after</Tr></th></tr>:<tr><th><Tr>Reference</Tr></th><th><Tr>Amount</Tr></th><th><Tr>Payment method</Tr></th><th><Tr>Status</Tr></th><th><Tr>Submitted</Tr></th><th><Tr>Actions</Tr></th></tr>}</thead><tbody>
   {(history.page?.data??[]).map((row:any)=>type==='journals'?<tr key={row.id}><td><strong className="capitalize">{t(row.type)}</strong><small>{row.description}</small></td><td className="mono">{row.reference}</td><td>{date(row.created_at)}</td><td className="numeric">{mmk(row.amount)}</td><td className="numeric">{row.balance_after===null?'—':mmk(row.balance_after)}{row.balance_after!==null&&row.reserved_after!==null&&<><small><Tr>Available</Tr>: {mmk(row.balance_after-row.reserved_after)}</small><small><Tr>Reserved</Tr>: {mmk(row.reserved_after)}</small></>}</td></tr>:<tr key={row.id}><td><strong>{row.reference}</strong><small>{row.reason}</small></td><td><TopupAmount amount={row.amount} submittedAmount={row.submitted_amount} status={row.status}/></td><td>{row.method_snapshot.name}<PaymentMethodSummary method={row.method_snapshot}/></td><td><Badge value={row.status}/></td><td>{date(row.created_at)}</td><td><a className="text-button" href={appUrl(`api/v1/topups/${row.id}/proof`)} target="_blank" rel="noreferrer"><Tr>View proof</Tr></a><ContextChatLink type="topup" id={row.id} label="Chat about top-up"/>{row.status==='pending'&&<Action className="text-button" onClick={async()=>{await api(`topups/${row.id}/cancel`,'POST');await refresh();history.retry()}}><Tr>Cancel</Tr></Action>}</td></tr>)}
  </tbody></table>{!history.loading&&!history.error&&history.page&&!history.page.data.length&&<Empty title={t('No matching activity')} text={t('Try another date range or reference.')}/>}</TableScroll>
  {history.pagination&&<Pagination page={history.pagination} number={history.number} setNumber={history.setNumber} disabled={history.loading}/>}
 </section>;
}
