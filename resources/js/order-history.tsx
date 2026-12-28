import {TableScroll} from './table-scroll';
import React,{useEffect,useRef,useState} from 'react';
import {Link,useLocation,useNavigate,useParams} from 'react-router-dom';
import {Eye} from 'lucide-react';
import {CheckoutAnswers} from './checkout-fields';
import {Action,api,Badge,date,Empty,mmk,Modal,Row,Tr,useApp} from './lib';
import {PageHeading} from './customer';
import {Pagination} from './operations';
import {ContextChatLink} from './chat';
import {CustomerHistoryFilters,useCustomerHistory} from './customer-history';

export function Orders(){
 const {id}=useParams(),{account,notify,t}=useApp(),navigate=useNavigate(),location=useLocation();
 const history=useCustomerHistory('orders',JSON.stringify(account.orders.map((row:Row)=>[row.id,row.status,row.payment_status,row.fulfillment_status])));
 const [detail,setDetail]=useState<{id:string,order:Row|null,error:string}>({id:'',order:null,error:''}),[detailVersion,setDetailVersion]=useState(0);
 const [delivery,setDelivery]=useState<{id:string,data:Row}|null>(null),currentId=useRef(id),revealSequence=useRef(0);currentId.current=id;
 useEffect(()=>{setDelivery(null);revealSequence.current++},[id]);
 useEffect(()=>{
  if(!id)return;let active=true;
  setDetail(previous=>previous.id===id?{...previous,error:''}:{id,order:null,error:''});
  api('orders/'+id).then(order=>{if(active)setDetail({id,order,error:''})}).catch(error=>{if(active)setDetail({id,order:null,error:error.message})});
  return()=>{active=false};
 },[id,account.orders,detailVersion]);
 useEffect(()=>()=>{revealSequence.current++},[]);
 const selected=detail.id===id?detail.order:null,detailError=detail.id===id?detail.error:'';
 const revealed=delivery&&delivery.id===id?delivery.data:null;
 return <><PageHeading eyebrow="YOUR DIGITAL COLLECTION" title="My orders" description="Every purchase, every possibility. Track it all here."/>
  <section className="panel history-panel" aria-busy={history.loading}><div className="panel-heading"><h2><Tr>Purchase history </Tr>{history.pagination&&<span className="count">{history.pagination.total}</span>}</h2><button className="text-button" disabled={history.loading} onClick={history.retry}><Tr>Refresh</Tr></button></div>
   <CustomerHistoryFilters type="orders" filters={history.filters} change={history.change}/>
   {history.error&&<div className="history-error" role="alert"><p>{history.error}</p><button className="button secondary small" onClick={history.retry}><Tr>Try again</Tr></button></div>}
   {history.loading&&<p className="history-loading" role="status"><Tr>Loading history…</Tr></p>}
   <TableScroll label={'Purchase history'}><table><thead><tr><th><Tr>Product</Tr></th><th><Tr>Order reference</Tr></th><th><Tr>Date</Tr></th><th><Tr>Total</Tr></th><th><Tr>Status</Tr></th><th/></tr></thead><tbody>{(history.page?.data??[]).map((order:Row)=><tr key={order.id}><td><strong>{order.product_name}</strong><small><Tr>Quantity: </Tr>{order.quantity}</small></td><td className="mono">{order.reference}</td><td>{date(order.created_at)}</td><td>{mmk(order.total)}</td><td><Badge value={order.status}/></td><td><Link className="text-button" to={'/orders/'+order.id+location.search}><Tr>View details</Tr></Link></td></tr>)}</tbody></table>{!history.loading&&!history.error&&history.page&&!history.page.data.length&&<Empty title={t('Your next great tool is waiting')} text={t('Your purchases and delivery details will appear here.')}/>}</TableScroll>
   {history.pagination&&<Pagination page={history.pagination} number={history.number} setNumber={history.setNumber} disabled={history.loading}/>}
  </section>
  {id&&<Modal title="Order details" onClose={()=>navigate('/orders'+location.search)}><div className="modal-body">{detailError?<div role="alert"><p>{detailError}</p><button className="button secondary" onClick={()=>setDetailVersion(value=>value+1)}><Tr>Try again</Tr></button></div>:!selected?<p role="status"><Tr>Loading order details…</Tr></p>:<>
   <span className="eyebrow">{selected.reference}</span><h2>{selected.product_name}</h2><Badge value={selected.status}/><div className="summary-line"><span><Tr>Total paid / reserved</Tr></span><strong>{mmk(selected.total)}</strong></div><div className="summary-line"><span><Tr>Payment status</Tr></span><Badge value={selected.payment_status}/></div><p>{date(selected.created_at)}</p>{selected.error&&<div className="info-box warning">{selected.error}</div>}{selected.status==='processing'&&<p><Tr>The supplier is preparing your service. Your payment has been accepted.</Tr></p>}
   <CheckoutAnswers key={selected.id} data={selected.checkout_details} title="Your checkout details"/>
   <Action className="button secondary full" onClick={async()=>{const request=++revealSequence.current,orderId=id;const response=await api(`orders/${orderId}/delivery`,'POST');if(currentId.current===orderId&&request===revealSequence.current){setDelivery({id:orderId,data:response.delivery??{}});notify(t('Private delivery details revealed.'))}}}><Eye size={17}/><Tr>Reveal private delivery details</Tr></Action>
   {revealed?.activation_url&&<p><a className="text-button" href={revealed.activation_url} target="_blank" rel="noopener noreferrer"><Tr>Open activation website</Tr></a></p>}{revealed&&<div className="delivery-box">{revealed.items?.length?revealed.items.map((item:string,index:number)=><div key={index}><p><strong><Tr>Delivery item</Tr> {index+1}</strong><code style={{whiteSpace:'pre-wrap',overflowWrap:'anywhere'}}>{item}</code></p></div>):null}{revealed.accounts?.length?revealed.accounts.map((entry:Row,index:number)=><div key={index}>{Object.entries(entry).map(([key,value])=><p key={key}><strong>{key}</strong><code>{String(value??'—')}</code></p>)}</div>):null}{revealed.message&&<p>{revealed.message}</p>}{!revealed.items?.length&&!revealed.accounts?.length&&!revealed.message&&<p><Tr>No account credentials are available. Invitations and upgrades may use your submitted account. Contact support if fulfillment is incomplete.</Tr></p>}</div>}
   <ContextChatLink type="order" id={selected.id} label="Chat about this order"/>
  </>}</div></Modal>}
 </>;
}
