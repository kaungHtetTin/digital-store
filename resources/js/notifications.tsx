import React from 'react';
import {Link} from 'react-router-dom';
import {Bell,CheckCircle2} from 'lucide-react';
import {Action,api,date,Empty,Loading,Row,Tr,useApp} from './lib';
import {PageHeading} from './customer';
import {Pagination} from './operations';
import {useCustomerHistory} from './customer-history';

export function Notifications({admin=false}:{admin?:boolean}){
 const {account,refresh,notify,t}=useApp();
 const endpoint=admin?'admin/notifications':'notifications';
 const token=JSON.stringify([account.notifications_unread,account.notifications.map((row:Row)=>[row.id,row.read_at])]);
 const {filters,page,pagination,number,loading,error,change,setNumber,retry}=useCustomerHistory('notifications',token,endpoint);
 const mark=async(id:number)=>{await api(endpoint+'/'+id+'/read','POST');await refresh();retry()};
 return <><PageHeading title={admin?'Notifications':'You’re in the loop'} description={admin?'Platform activity and updates that need your attention.':'Updates from your wallet, purchases and support conversations.'} action={<Action className="button secondary" onClick={async()=>{await api(endpoint+'/read','POST');await refresh();retry()}}><Tr>Mark all read</Tr></Action>}/>
  <section className="panel notification-history" aria-busy={loading}>
   <div className="panel-heading"><h2><Bell size={18}/><Tr>Notifications</Tr></h2><label className="field"><span><Tr>Status</Tr></span><select aria-label={t('Notification status')} value={filters.status} onChange={event=>change({status:event.target.value})}><option value=""><Tr>All</Tr></option><option value="unread"><Tr>Unread</Tr></option><option value="read"><Tr>Read</Tr></option></select></label></div>
   {error?<div className="empty" role="alert"><p><Tr>{error}</Tr></p><button className="button secondary" onClick={retry}><Tr>Try again</Tr></button></div>:loading?<Loading/>:<div className="notification-list">{page?.data.map((notice:Row)=><div className={'notification-item '+(notice.read_at?'':'unread')} key={notice.id}>
    <Link to={notice.link} onClick={()=>{if(!notice.read_at)mark(notice.id).catch((error:Error)=>notify(error.message,'error'))}}><span className="stat-icon"><CheckCircle2/></span><div><strong>{notice.title}</strong><p>{notice.body}</p><small>{date(notice.created_at)}</small><span className="notification-read-status"><Tr>{notice.read_at?'Read':'Unread'}</Tr></span></div></Link>
    {!notice.read_at&&<Action className="text-button" onClick={()=>mark(notice.id)}><Tr>Mark as read</Tr></Action>}
   </div>)}{!page?.data.length&&<Empty title={filters.status?'No matching notifications':'All quiet for now'}/>}</div>}
   {pagination&&<Pagination page={pagination} number={number} setNumber={setNumber} disabled={loading}/>}
  </section>
 </>;
}
