import React,{useEffect,useState} from 'react';
import {Link} from 'react-router-dom';
import {Action,Badge,date,Empty,Loading,mmk,Modal,Row,Tr,useApp} from './lib';
import {Pagination} from './operations';
import {TableScroll} from './table-scroll';
import {useQueryResource} from './query-resource';

const sectionLabels:Record<string,string>={profile:'Profile',wallet:'Wallet history',topups:'Top-up history',orders:'Order history',subscriptions:'Subscriptions',support:'Support records',sessions:'Recorded sessions',audit:'User audit'};

export function UserInspection({id,onClose}:{id:number,onClose:()=>void}){
 const {t}=useApp(),[section,setSection]=useState('profile'),[number,setNumber]=useState(1),[sections,setSections]=useState<string[]>(['profile']);
 const {data,error,loading,reload}=useQueryResource(`admin/users/${id}?section=${section}&page=${number}`);
 useEffect(()=>{if(data?.user.id===id)setSections(data.sections)},[data,id]);
 const user=data?.user,detail=(label:string,value:React.ReactNode)=><div><dt>{t(label)}</dt><dd>{value}</dd></div>;
 return <Modal title="User inspection" onClose={onClose}><div className="modal-body user-inspection">
  <div className="segmented inspection-sections" aria-label={t('User record sections')}>{sections.map(key=><button key={key} disabled={loading} aria-pressed={section===key} onClick={()=>{setSection(key);setNumber(1)}}>{t(sectionLabels[key])}</button>)}</div>
  {error?<div className="empty" role="alert"><p><Tr>{error}</Tr></p><Action onClick={reload}><Tr>Try again</Tr></Action></div>:!data||loading?<Loading/>:<>
   <h2>{user.name}</h2><p className="muted user-inspection-email">{user.email}</p><h3>{t(sectionLabels[section])}</h3>
   {section==='profile'?<dl className="inspection-summary">
    {detail('Role',t(user.role))}{detail('Account status',<Badge value={user.status}/>)}
    {detail('Phone number',user.phone||t('Not recorded'))}{detail('Language',t(user.locale==='my'?'Myanmar':'English'))}
    {detail('Joined',date(user.created_at))}{detail('Email verified at',date(user.email_verified_at))}
    {user.closed_at&&detail('Account closed at',date(user.closed_at))}{user.anonymized_at&&detail('Profile anonymized at',date(user.anonymized_at))}
    {user.wallet&&<>{detail('Wallet balance',mmk(user.wallet.balance))}{detail('Reserved balance',mmk(user.wallet.reserved))}{detail('Available balance',mmk(user.wallet.available))}</>}
   </dl>:<>
    <section className="user-inspection-records" aria-label={t(sectionLabels[section])}><UserRecords section={section} rows={data.records.data}/>{!data.records.data.length&&<Empty title="No matching records"/>}<Pagination page={data.records} number={number} setNumber={setNumber} disabled={loading}/></section>
    {section==='wallet'&&<Link className="text-button" to={'/admin/ledger?customer_id='+user.id}><Tr>Open customer financial ledger</Tr></Link>}
   </>}
   <p className="inspection-metadata">{data.timezone} · {data.currency} · {date(data.generated_at)}</p>
  </>}
 </div></Modal>;
}

function UserRecords({section,rows}:{section:string,rows:Row[]}){
 const {t}=useApp();
 const headers:Record<string,string[]>={wallet:['Date','Reference','Type','Amount','Wallet after','Reserved balance'],topups:['Top-up','Payment method','Amount','Status','Date'],orders:['Order','Product','Amount','Status','Payment state','Date'],subscriptions:['Subscription','Authorized amount','Billing state','Entitlement state','Next due'],support:['Conversation','Status','Updated'],sessions:['Device / browser','Last activity'],audit:['Action','Target','Actor','Date']};
 const cells=(row:Row):React.ReactNode[]=>{
  if(section==='wallet')return [date(row.created_at),row.reference,t(row.type),mmk(row.amount),row.balance_after===null?'—':mmk(row.balance_after),row.reserved_after===null?'—':mmk(row.reserved_after)];
  if(section==='topups')return [<Link className="text-button" to={'/admin/topups?search='+encodeURIComponent(row.reference)}>{row.reference}</Link>,row.payment_method??t('Not recorded'),mmk(row.amount),<Badge value={row.status}/>,date(row.created_at)];
  if(section==='orders')return [<Link className="text-button" to={'/admin/orders?search='+encodeURIComponent(row.reference)}>{row.reference}</Link>,row.product_name,mmk(row.total),<Badge value={row.status}/>,t(row.payment_status).replaceAll('_',' '),date(row.created_at)];
  if(section==='subscriptions')return [<Link className="text-button" to={'/admin/subscriptions?search='+encodeURIComponent(row.reference)}>{row.reference}</Link>,mmk(row.authorized_amount),<Badge value={row.billing_status}/>,<Badge value={row.entitlement_status}/>,date(row.next_due_at)];
  if(section==='support')return [<Link className="text-button" to={'/admin/chat?conversation='+row.id}>{row.subject}</Link>,<Badge value={row.status}/>,date(row.updated_at)];
  if(section==='sessions')return [<>{row.user_agent||t('Unknown device')}{row.current&&<small><Tr>This session</Tr></small>}</>,date(row.last_activity)];
  return [row.action,row.target,row.actor_id??t('System'),date(row.created_at)];
 };
 return <TableScroll label={sectionLabels[section]}><table><thead><tr>{headers[section].map(label=><th key={label}>{t(label)}</th>)}</tr></thead><tbody>{rows.map((row,index)=><tr key={row.id??index}>{cells(row).map((cell,column)=><td key={column} className={section==='sessions'&&column===0?'user-session-agent':undefined}>{cell}</td>)}</tr>)}</tbody></table></TableScroll>;
}
