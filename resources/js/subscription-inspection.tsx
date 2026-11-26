import React,{useState} from 'react';
import {Link} from 'react-router-dom';
import {Action,Badge,date,Empty,Loading,mmk,Modal,Row,Tr,useApp} from './lib';
import {Pagination} from './operations';
import {TableScroll} from './table-scroll';
import {useQueryResource} from './query-resource';

const auditActions:Record<string,string>={
 'subscription.activate':'Subscription activation',
 'subscription.consent':'Renewal authorization changed',
 'subscription.reactivate':'Subscription reactivation',
 'subscription.pause':'Staff billing pause',
 'subscription.resume_eligibility':'Staff billing restriction removed',
 'subscription.unsent_renewal_canceled':'Undispatched renewal canceled',
};

export function SubscriptionInspection({id,onClose}:{id:number,onClose:()=>void}){
 const {t}=useApp(),[section,setSection]=useState<'cycles'|'audit'>('cycles'),[cyclesPage,setCyclesPage]=useState(1),[auditPage,setAuditPage]=useState(1);
 const {data,error,loading,reload}=useQueryResource(`admin/subscriptions/${id}?cycles_page=${cyclesPage}&audit_page=${auditPage}`);
 const subscription=data?.subscription,plan=subscription?.authorized_plan??{};
 const detail=(label:string,value:React.ReactNode)=><div><dt>{t(label)}</dt><dd>{value}</dd></div>;
 return <Modal title="Subscription inspection" onClose={onClose}><div className="modal-body subscription-inspection">
  {error?<div className="empty" role="alert"><p><Tr>{error}</Tr></p><Action onClick={reload}><Tr>Try again</Tr></Action></div>:!data||loading?<Loading/>:<>
   <span className="eyebrow">{subscription.reference}</span><h2>{subscription.product.name}</h2><p className="muted">{subscription.customer.name} · {subscription.customer.email}</p>
   <h3><Tr>Current authorization</Tr></h3><dl className="inspection-summary">
    {detail('Billing state',<Badge value={subscription.billing_status}/>)}
    {detail('Entitlement state',<Badge value={subscription.entitlement_status}/>)}
    {detail('Maximum authorized monthly amount',mmk(subscription.authorized_amount))}
    {detail('Auto-renew',t(subscription.auto_renew?'on':'off'))}
    {detail('Consent version',subscription.consent_version)}
    {detail('Terms version',subscription.terms_version)}
    {detail('Consent recorded at',date(subscription.consented_at))}
    {detail('Monthly anchor day',subscription.anchor_day)}
    {detail('Paid period starts',date(subscription.period_start))}
    {detail('Paid period ends',date(subscription.period_end))}
    {detail('Next due',date(subscription.next_due_at))}
    {detail('Authorized duration',plan.duration_kind==='calendar_month'?t('one calendar month'):plan.duration_days?t('{count} days',{count:plan.duration_days}):t('Not recorded'))}
    {detail('Verified renewal method',t(({same_service:'Same-service extension',replacement:'Replacement access',invitation:'Repeat invitation'} as Record<string,string>)[plan.renewal_method]??'Not verified'))}
    {subscription.admin_paused_at&&detail('Staff pause recorded at',date(subscription.admin_paused_at))}
   </dl>
   {subscription.pause_reason&&<p className="inspection-note"><strong><Tr>Pause reason</Tr>: </strong>{subscription.pause_reason}</p>}
   {subscription.last_error&&<p className="inspection-note"><strong><Tr>Latest billing message</Tr>: </strong>{subscription.last_error}</p>}
   <div className="segmented inspection-sections"><button aria-pressed={section==='cycles'} onClick={()=>setSection('cycles')}><Tr>Billing cycles</Tr></button>{data.can_view_audit&&<button aria-pressed={section==='audit'} onClick={()=>setSection('audit')}><Tr>Subscription audit</Tr></button>}</div>
   {section==='cycles'?<section className="inspection-cycles" aria-label={t('Billing cycles')}>
    <TableScroll label="Billing cycles"><table><thead><tr><th><Tr>Cycle / due date</Tr></th><th><Tr>Order</Tr></th><th><Tr>Amount</Tr></th><th><Tr>Cycle status</Tr></th><th><Tr>Order / payment state</Tr></th><th><Tr>Sent attempts</Tr></th></tr></thead><tbody>{data.cycles.data.map((cycle:Row)=><tr key={cycle.id}>
     <td><strong>{t(cycle.kind==='initial'?'Initial purchase':cycle.kind==='reactivation'?'Reactivation':'Renewal')}</strong><small>{date(cycle.due_at)}</small></td>
     <td>{cycle.order_id?<><Link className="text-button" to={'/admin/orders?search='+encodeURIComponent(cycle.reference)}>{cycle.reference}</Link><small>{cycle.product_name}</small><small>{t(data.can_view_attempts?'Open order to inspect attempts':'View order')}</small></>:<Tr>No order created</Tr>}</td>
     <td>{cycle.total===null?'—':mmk(cycle.total)}</td><td><Badge value={cycle.cycle_status}/></td><td>{cycle.order_id?<><Badge value={cycle.status}/><small>{t(cycle.payment_status).replaceAll('_',' ')}</small></>:'—'}</td><td>{cycle.attempts??'—'}{cycle.last_attempt_at&&<small>{date(cycle.last_attempt_at)}</small>}</td>
    </tr>)}</tbody></table></TableScroll>{!data.cycles.data.length&&<Empty title="No billing cycles recorded"/>}<Pagination page={data.cycles} number={cyclesPage} setNumber={setCyclesPage} disabled={loading}/>
   </section>:data.can_view_audit&&data.audit?<section className="inspection-audit" aria-label={t('Subscription audit')}>
    <TableScroll label="Subscription audit"><table><thead><tr><th><Tr>Action / date</Tr></th><th><Tr>Actor</Tr></th><th><Tr>Recorded changes</Tr></th></tr></thead><tbody>{data.audit.data.map((event:Row)=><tr key={event.id}>
     <td><strong>{t(auditActions[event.action]??event.action)}</strong><small>{date(event.created_at)}</small></td><td>{event.actor_name??t('System')}</td><td>
      {event.details.version!==undefined&&<small>{t('Consent version')}: {event.details.version}</small>}
      {event.details.authorized_amount!==undefined&&<small>{t('Maximum authorized monthly amount')}: {mmk(event.details.authorized_amount)}</small>}
      {event.details.auto_renew!==undefined&&<small>{t('Auto-renew')}: {t(event.details.auto_renew?'on':'off')}</small>}
      {event.details.terms_version!==undefined&&<small>{t('Terms version')}: {event.details.terms_version}</small>}
      {event.details.order&&<small>{event.details.order}</small>}{event.details.reason&&<p>{event.details.reason}</p>}
     </td>
    </tr>)}</tbody></table></TableScroll>{!data.audit.data.length&&<Empty title="No subscription audit recorded"/>}<Pagination page={data.audit} number={auditPage} setNumber={setAuditPage} disabled={loading}/><p className="muted"><Tr>Audit entries show the values recorded when each action occurred.</Tr></p>
   </section>:null}
   <p className="inspection-metadata">{data.timezone} · {data.currency} · {date(data.generated_at)}</p>
  </>}
 </div></Modal>;
}
