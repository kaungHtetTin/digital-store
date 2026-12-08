import {appUrl} from './app-url';
import React,{useEffect,useLayoutEffect,useRef,useState} from 'react';
import Pusher from 'pusher-js';
import {Link,useNavigate,useSearchParams} from 'react-router-dom';
import {MessageCircle,Plus,Send,Paperclip,CheckCheck,ChevronLeft,X,LockKeyhole} from 'lucide-react';
import {Action,api,Badge,csrfToken,date,Empty,Field,Modal,Row,Tr,uid,useApp,useOnlineStatus,mmk} from './lib';
import {PageHeading} from './customer';
import {UploadProgress} from './upload-progress';
import {ChatActivityStatus,useChatActivity} from './chat-activity';

type ChatDraft={body:string,images:File[],privateNote:boolean,request:{key:string,fingerprint:string}};

export function ChatLauncher(){
 const {account,t,notify}=useApp(),unread=Number(account.chat_unread)||0,[open,setOpen]=useState(false),[busy,setBusy]=useState(false),drafts=useRef(new Map<number,ChatDraft>());
 const close=()=>{if(busy){notify(t('Wait for the current message to finish sending.'));return}setOpen(false)};
 return <><button type="button" className="chat-launcher" onClick={()=>setOpen(true)} aria-haspopup="dialog" aria-expanded={open} aria-label={t('Chat with support')+(unread?`, ${unread} ${t('unread messages')}`:'')}><MessageCircle size={22}/><span>{t('Chat with support')}</span>{unread>0&&<b aria-hidden="true">{unread>99?'99+':unread}</b>}</button>{open&&<Modal title="Chat with support" onClose={close}><div className="support-chat-dialog"><Chat embedded draftCache={drafts} onSendingChange={setBusy}/></div></Modal>}</>;
}

export function ContextChatLink({type,id,label='Chat about this request'}:{type:'order'|'topup'|'subscription',id:number,label?:string}){
 const navigate=useNavigate(),{t}=useApp();
 return <Action className="text-button" onClick={async()=>{const conversation=await api('conversations','POST',{subject:(type+' #'+id+' support').slice(0,150),context_type:type,context_id:id});navigate('/chat?conversation='+conversation.id)}}><MessageCircle size={16}/>{t(label)}</Action>
}

export function Chat({staff=false,embedded=false,draftCache,onSendingChange}:{staff?:boolean,embedded?:boolean,draftCache?:React.MutableRefObject<Map<number,ChatDraft>>,onSendingChange?:(busy:boolean)=>void}){
 const {boot,notify,t}=useApp(),[params,setParams]=useSearchParams(),online=useOnlineStatus();
 const [conversations,setConversations]=useState<Row[]>([]),[selected,setSelected]=useState<number|null>(embedded?null:Number(params.get('conversation'))||null);
 const [messages,setMessages]=useState<Row[]>([]),[body,setBody]=useState(''),[images,setImages]=useState<File[]>([]),[privateNote,setPrivate]=useState(false);
 const [activeConversation,setActiveConversation]=useState<Row|null>(null),[context,setContext]=useState<Row|null>(null),[contextError,setContextError]=useState(''),[contextOpen,setContextOpen]=useState(false);
 const [filter,setFilter]=useState('all'),[search,setSearch]=useState(''),[loaded,setLoaded]=useState(false),[status,setStatus]=useState('Connecting…');
 const [upload,setUpload]=useState<number|null|undefined>(undefined);
 const [supportError,setSupportError]=useState(''),openingSupport=useRef(false),mounted=useRef(true);
 useEffect(()=>{mounted.current=true;return()=>{mounted.current=false}},[]);
 const [nextCursor,setNextCursor]=useState<string|null>(null),[older,setOlder]=useState(false),[sending,setSending]=useState(false),[redacting,setRedacting]=useState<Row|null>(null),[reason,setReason]=useState(''),[newMessages,setNewMessages]=useState(false);
 const selectedRef=useRef(selected),latest=useRef(0),readCursor=useRef(0),scrollNewest=useRef(0),prepend=useRef<number|null>(null);
 const scroller=useRef<HTMLDivElement>(null),composerInput=useRef<HTMLTextAreaElement>(null),requestKey=useRef<ChatDraft['request']>({key:uid(),fingerprint:''}),loadRef=useRef<()=>Promise<any>>(async()=>{});
 const localDrafts=useRef(new Map<number,ChatDraft>()),drafts=draftCache??localDrafts,draft=useRef<ChatDraft>({body,images,privateNote,request:requestKey.current}),atBottom=useRef(true),heading=useRef<HTMLHeadingElement>(null),focused=useRef<number|null>(null);
 const redactionCount=useRef(0),redactionRequest=useRef(0),oldestLoaded=useRef(0);
 const participantReads=useRef(new Map<number,number>());
 draft.current={body,images,privateNote,request:requestKey.current};
 useLayoutEffect(()=>{const input=composerInput.current;if(!embedded||!input)return;input.style.height='0px';input.style.height=Math.min(96,Math.max(40,input.scrollHeight))+'px'},[body,embedded]);
 useEffect(()=>()=>{if(selectedRef.current)drafts.current.set(selectedRef.current,draft.current)},[drafts]);
 const inboxQuery=new URLSearchParams({...search?{search}:{},...(filter==='unread'?{unread:'1'}:filter==='mine'?{mine:'1'}:filter==='unassigned'?{unassigned:'1'}:filter!=='all'?{status:filter}:{})}).toString();
 const inboxAdvanced=useRef(false);const inboxRef=useRef(inboxQuery);inboxRef.current=inboxQuery;selectedRef.current=selected;
 const conversationsRef=useRef(conversations),inboxRequest=useRef(0);conversationsRef.current=conversations;

 const merge=(response:Row,id:number)=>{
  if(selectedRef.current!==id)return;
  response.read_cursors.forEach((cursor:Row)=>participantReads.current.set(cursor.user_id,Math.max(participantReads.current.get(cursor.user_id)??0,cursor.last_message_id??0)));
  const first=response.messages[0]?.id;if(first)oldestLoaded.current=oldestLoaded.current?Math.min(oldestLoaded.current,first):first;
  latest.current=Math.max(latest.current,...response.messages.map((message:Row)=>message.id),0);
  setMessages(previous=>{
   const map=new Map<number,Row>(previous.map(message=>[message.id,message]));response.messages.forEach((message:Row)=>{const existing=map.get(message.id);map.set(message.id,existing?.redacted_at&&!message.redacted_at?{...message,body:existing.body,attachments:[],redacted_at:existing.redacted_at}:message)});
   return [...map.values()].sort((a,b)=>a.id-b.id).map(message=>({...message,read:!message.private&&[...participantReads.current].some(([userId,cursor])=>userId!==boot.user.id&&cursor>=message.id)}));
  });
  setActiveConversation(response.conversation);
  setConversations(previous=>previous.map(item=>item.id===id?{...item,...response.conversation}:item));
 };
 const loadMessages=async(id:number,specific?:number)=>{
  const initial=latest.current===0;const query=specific?'?message_id='+specific:initial?'':'?after='+latest.current;
  const response=await api(`conversations/${id}/messages`+query);if(selectedRef.current!==id)return;
  merge(response,id);if(initial&&!specific)setOlder(response.has_more);
  if(response.redaction_count>redactionCount.current&&oldestLoaded.current){
   const request=++redactionRequest.current,through=latest.current;let after=oldestLoaded.current-1;const removed=new Set<number>();
   while(true){
    const page=await api(`conversations/${id}/redactions?after_id=${after}&through_id=${through}`);if(selectedRef.current!==id||request!==redactionRequest.current)return;
    page.ids.forEach((messageId:number)=>removed.add(messageId));if(page.next_after_id===null)break;after=page.next_after_id;
   }
   setMessages(previous=>previous.map(message=>removed.has(message.id)?{...message,body:'Message redacted by support',attachments:[],redacted_at:true}:message));redactionCount.current=response.redaction_count;
  }
 };
 const markRead=async()=>{
  const id=selectedRef.current,cursor=latest.current;if(!id||!atBottom.current||document.visibilityState!=='visible'||cursor<=readCursor.current)return;
  const previous=readCursor.current;readCursor.current=cursor;
  try{await api(`conversations/${id}/read`,'POST',{last_message_id:cursor})}catch{if(selectedRef.current===id&&readCursor.current===cursor)readCursor.current=previous}
 };
 const loadList=async(cursor?:string)=>{
  const query=inboxRef.current,request=++inboxRequest.current,ids=cursor?[]:conversationsRef.current.map(item=>item.id),refreshed:Row[]=[];let response:Row|null=null;
  for(let offset=0;offset<Math.max(1,ids.length);offset+=100){
   const extra=new URLSearchParams();ids.slice(offset,offset+100).forEach(id=>extra.append('refresh_ids[]',String(id)));if(cursor)extra.set('cursor',cursor);
   const page=await api('conversations?'+query+'&'+extra.toString());if(query!==inboxRef.current||request!==inboxRequest.current)return;
   response??=page;refreshed.push(...page.refreshed);
  }
  if(!response)return;const page=response;
  setConversations(previous=>{
   const requested=new Set(ids),map=new Map<number,Row>(previous.filter(item=>!requested.has(item.id)).map(item=>[item.id,item]));[...page.data,...refreshed].forEach((item:Row)=>map.set(item.id,item));
   return [...map.values()].sort((a,b)=>String(b.updated_at).localeCompare(String(a.updated_at))||b.id-a.id);
  });if(cursor){inboxAdvanced.current=true;setNextCursor(page.next_cursor)}else if(!inboxAdvanced.current)setNextCursor(page.next_cursor);setLoaded(true);
 };
 const load=async()=>{if(staff)await loadList();const id=selectedRef.current;if(id){try{await loadMessages(id);if(!staff&&selectedRef.current===id)setSupportError('')}catch(error){if(!staff&&mounted.current&&selectedRef.current===id)setSupportError((error as Error).message);throw error}}};loadRef.current=load;
 const changeConversation=(id:number|null)=>{
  if(selectedRef.current)drafts.current.set(selectedRef.current,draft.current);
  const restored=id?drafts.current.get(id):undefined;
  selectedRef.current=id;participantReads.current.clear();latest.current=0;readCursor.current=0;scrollNewest.current=0;prepend.current=null;atBottom.current=true;focused.current=null;oldestLoaded.current=0;redactionCount.current=0;redactionRequest.current++;
  setUpload(undefined);setMessages([]);setSelected(id);setActiveConversation(null);setContext(null);setContextError('');setContextOpen(false);setBody(restored?.body??'');setImages(restored?.images??[]);setPrivate(restored?.privateNote??false);setOlder(false);setNewMessages(false);setRedacting(null);setSupportError('');requestKey.current=restored?.request??{key:uid(),fingerprint:''};
 };
 const choose=(id:number|null)=>{if(sending){notify(t('Wait for the current message to finish sending.'));return;}changeConversation(id);if(!embedded)setParams(id?{conversation:String(id)}:{})};
 const openSupport=async()=>{
  if(staff||selectedRef.current||openingSupport.current||!navigator.onLine)return;
  openingSupport.current=true;setSupportError('');
  try{const conversation=await api('conversations','POST',{subject:'General support',reuse_general:true});if(!Number.isSafeInteger(conversation?.id)||conversation.id<1)throw new Error(t('Could not open support chat. Please try again.'));if(!mounted.current||selectedRef.current)return;changeConversation(conversation.id);if(!embedded)setParams({conversation:String(conversation.id)},{replace:true})}
  catch(error){if(mounted.current&&!selectedRef.current)setSupportError((error as Error).message)}finally{openingSupport.current=false}
 };
 useEffect(()=>{if(embedded)return;const id=Number(params.get('conversation'))||null;if(id!==selectedRef.current)changeConversation(id)},[params.toString(),embedded]);
 useEffect(()=>{if(!staff&&!selected&&online)openSupport()},[staff,selected,online]);
 useEffect(()=>{const visible=()=>{markRead().catch(()=>{})};document.addEventListener('visibilitychange',visible);return()=>document.removeEventListener('visibilitychange',visible)},[]);
 useEffect(()=>{inboxAdvanced.current=false;conversationsRef.current=[];setConversations([]);setNextCursor(null);setLoaded(false)},[inboxQuery]);
 const loadContext=async(id:number)=>{try{const result=await api(`conversations/${id}/context`);if(selectedRef.current===id){setContext(result);setContextError('')}}catch(error){if(selectedRef.current===id)setContextError((error as Error).message)}};
 useEffect(()=>{setContext(null);setContextError('');if(staff&&selected)loadContext(selected)},[staff,selected]);
 useEffect(()=>{loadRef.current().catch(error=>notify(error.message,'error'));const timer=setInterval(()=>{if(document.visibilityState==='visible')loadRef.current().catch(()=>setStatus('Checking for updates… Your saved messages are safe.'))},4000);return()=>clearInterval(timer)},[selected,inboxQuery,staff]);
 useEffect(()=>{
  let connection:Pusher|undefined,disposed=false;
  api('realtime').then(config=>{
   if(disposed||!config.enabled){setStatus('Updates every few seconds');return;}
   connection=new Pusher(config.key,{wsHost:config.host,wsPort:Number(config.port),wssPort:Number(config.port),forceTLS:config.tls,enabledTransports:['ws','wss'],disableStats:true,cluster:'local',channelAuthorization:{endpoint:'/broadcasting/auth',transport:'ajax',headersProvider:()=>({'X-CSRF-TOKEN':csrfToken()})}});
   connection.connection.bind('connected',()=>setStatus('Connected · live updates'));connection.connection.bind('unavailable',()=>setStatus('Connection interrupted · checking for updates'));
   const changed=(event:Row)=>{loadRef.current().catch(()=>{});if(event.message_id&&event.conversation_id===selectedRef.current)loadMessages(event.conversation_id,event.message_id).catch(()=>{})};
   if(staff)connection.subscribe('private-support').bind('chat.updated',changed);
   if(selected)connection.subscribe('private-chat.'+selected).bind('chat.updated',changed);
  }).catch(()=>setStatus('Updates every few seconds'));
  return()=>{disposed=true;connection?.disconnect()};
 },[selected,staff]);
 useLayoutEffect(()=>{
  if(prepend.current!==null&&scroller.current){scroller.current.scrollTop=scroller.current.scrollHeight-prepend.current;prepend.current=null;return;}
  const last=messages[messages.length-1]?.id??0;if(last>scrollNewest.current){
   if(atBottom.current){scroller.current?.scrollTo({top:scroller.current.scrollHeight});setNewMessages(false);markRead().catch(()=>{})}else setNewMessages(true);
   scrollNewest.current=last;
  }
 },[messages]);
 const current=activeConversation?.id===selected?activeConversation:conversations.find(item=>item.id===selected);
 const {activity,typed}=useChatActivity(selected,boot.user.id,Boolean(current&&current.status!=='archived'),privateNote,sending);
 useLayoutEffect(()=>{if(current&&focused.current!==selected){heading.current?.focus({preventScroll:true});focused.current=selected}},[current?.id,selected]);
 useEffect(()=>{const element=scroller.current;if(!element)return;const observer=new ResizeObserver(()=>{if(atBottom.current)element.scrollTop=element.scrollHeight});observer.observe(element);return()=>observer.disconnect()},[current?.id]);
 const start=async()=>{const conversation=await api('conversations','POST',{subject:'General support'});choose(conversation.id);await loadList()};
 const send=async()=>{
  if(!navigator.onLine)throw new Error(t('Reconnect before sending. Your draft is kept in this tab.'));
  const id=selectedRef.current;if(!id)return;
  const fingerprint=JSON.stringify([id,body,privateNote,images.map(image=>[image.name,image.size,image.lastModified])]);
  if(requestKey.current.fingerprint!==fingerprint)requestKey.current={key:uid(),fingerprint};
  const form=new FormData();form.append('body',body);form.append('client_key',requestKey.current.key);form.append('private',privateNote?'1':'0');images.forEach(image=>form.append('images[]',image));
  setSending(true);onSendingChange?.(true);try{const result=await api(`conversations/${id}/messages`,'POST',form,images.length?{onUploadProgress:value=>{if(selectedRef.current===id)setUpload(value)}}:{});if(!Number.isSafeInteger(result?.id)||result.id<1)throw new Error(t('The server did not confirm the message. Retry the same request.'));setUpload(undefined);drafts.current.delete(id);if(selectedRef.current===id){setBody('');setImages([]);requestKey.current={key:uid(),fingerprint:''};atBottom.current=true;}try{await load()}catch{throw new Error(t('Message sent, but updates could not refresh. Reconnect to review the conversation.'))}}finally{setSending(false);onSendingChange?.(false);setUpload(undefined)}
 };
 return <>{staff&&<PageHeading eyebrow={t(staff?'HUMAN CONNECTION, SIMPLIFIED':'WE’RE HERE FOR YOU')} title={staff?'Support inbox':'Let’s talk'} description={staff?t('Keep every customer conversation moving forward.'):`${t('A real person, a helpful answer.')} ${boot.store.support_hours}.`}/>}
 <div className={'chat-workspace panel '+(!staff?'customer-chat-workspace ':'')+(selected?'has-selection':'')}>
  {staff&&<aside className="chat-sidebar"><div className="chat-list-heading"><h3>{t(staff?'Conversations':'Your conversations')}</h3>{!staff&&<Action className="icon-button" onClick={start}><Plus size={20}/><span className="sr-only"><Tr>New conversation</Tr></span></Action>}</div>
   <input className="chat-search" aria-label={t('Search conversations')} placeholder={t('Search conversations')} value={search} onChange={event=>setSearch(event.target.value)}/>
   {staff&&<select aria-label={t('Filter conversations')} value={filter} onChange={event=>setFilter(event.target.value)}>{['all','unread','mine','unassigned','open','waiting_for_customer','resolved','archived'].map(value=><option key={value} value={value}>{t(value).replaceAll('_',' ')}</option>)}</select>}
   <div className="chat-conversations" aria-busy={!loaded}>{conversations.map(conversation=><button disabled={sending} className={'conversation '+(selected===conversation.id?'active':'')} aria-current={selected===conversation.id?'true':undefined} key={conversation.id} onClick={()=>choose(conversation.id)}><span className="avatar">{(staff?conversation.customer_name??'Customer':boot.store.name).slice(0,1)}</span><span><strong>{staff?conversation.customer_name:conversation.subject}</strong><small>{staff&&<span className="conversation-subject">{conversation.subject}<br/></span>}{conversation.preview||t('Start a conversation')}</small><span className="conversation-meta">{t(conversation.status).replaceAll('_',' ')} {conversation.unread>0&&<b>{conversation.unread}</b>}</span></span></button>)}{loaded&&!conversations.length&&<Empty title={t('A conversation starts with hello')} text={t(staff?'Customer messages will appear here.':'Tap + to send your first message.')}/>} {nextCursor&&<Action className="text-button more-conversations" onClick={()=>loadList(nextCursor)}><Tr>Load more conversations</Tr></Action>}</div>
   <div className="chat-hours"><LockKeyhole size={14}/><Tr>Private conversations. Real support.</Tr></div>
  </aside>}
  <section className="chat-main">{current?<>
   <header className="chat-header">{staff&&<button className="icon-button chat-back" aria-label={t('Back to conversations')} disabled={sending} onClick={()=>choose(null)}><ChevronLeft/></button>}<span className="avatar purple">{staff?(current.customer_name??'C')[0]:Array.from(boot.store.name)[0]}</span><div><h2 ref={heading} tabIndex={-1} title={staff?current.customer_name:t('{store} support',{store:boot.store.name})}>{staff?current.customer_name:t('{store} support',{store:boot.store.name})}</h2><small role="status">{t(status)}</small></div><Badge value={current.status}/></header>
   {current.context_type&&<div className="chat-context"><span><Tr>Linked request</Tr>: {t(current.context_type)} #{current.context_id}</span>{!staff&&current.context_type==='order'&&<Link to={'/orders/'+current.context_id}><Tr>View order</Tr></Link>}{!staff&&current.context_type==='subscription'&&<Link to={'/subscriptions#subscription-'+current.context_id}><Tr>View subscription</Tr></Link>}</div>}
   {staff&&<div className="chat-staff-actions"><select aria-label={t('Conversation status')} value={current.status} onChange={async event=>{try{await api(`conversations/${selected}`,'PATCH',{status:event.target.value});await load()}catch(error){notify((error as Error).message,'error')}}}>{['open','waiting_for_customer','resolved','archived'].map(value=><option key={value} value={value}>{t(value).replaceAll('_',' ')}</option>)}</select><Action className="text-button" onClick={async()=>{await api(`conversations/${selected}`,'PATCH',{assigned_to:boot.user.id});await load()}}><Tr>Assign to me</Tr></Action><select aria-label={t('Assign conversation')} disabled={sending||!context} value={current.assigned_to??''} onChange={async event=>{try{await api(`conversations/${selected}`,'PATCH',{assigned_to:event.target.value?Number(event.target.value):null});await load()}catch(error){notify((error as Error).message,'error')}}}><option value="">{t('Unassigned')}</option>{context?.staff.map((person:Row)=><option value={person.id} key={person.id}>{person.name}</option>)}</select><button className="text-button" onClick={()=>{setContext(null);setContextError('');setContextOpen(true);loadContext(selected!)}}><Tr>Customer & request</Tr></button></div>}
   <div className="message-area" ref={scroller} role="region" aria-label={t('Conversation messages')} tabIndex={0} onScroll={()=>{const element=scroller.current;if(!element)return;atBottom.current=element.scrollHeight-element.scrollTop-element.clientHeight<32;if(atBottom.current){setNewMessages(false);markRead().catch(()=>{})}}}>
    {older&&<Action className="text-button older-messages" onClick={async()=>{const id=selectedRef.current;if(!id||!messages.length)return;const response=await api(`conversations/${id}/messages?before=`+messages[0].id);if(id!==selectedRef.current)return;prepend.current=(scroller.current?.scrollHeight??0)-(scroller.current?.scrollTop??0);merge(response,id);setOlder(response.has_more)}}><Tr>Load earlier messages</Tr></Action>}
    <div className="chat-introduction"><LockKeyhole size={18}/><p><Tr values={{store:boot.store.name}}>{'Private conversation with {store} support.'}</Tr><br/><Tr>Please don’t share passwords, OTPs, or payment PINs.</Tr></p></div>
    {messages.map(message=><article key={message.id} aria-label={t('Message from')+' '+message.sender_name} className={'message '+(message.sender_id===boot.user.id?'own':'')+(message.private?' private-note':'')}><small>{message.private?t('Private staff note')+' - ':''}{message.sender_name}</small><div className="message-bubble">{message.body&&<p>{message.redacted_at?t('Message redacted by support'):message.body}</p>}{message.attachments?.map((file:Row,index:number)=><a key={index} href={appUrl(`api/v1/messages/${message.id}/attachments/${index}`)} target="_blank" rel="noreferrer"><img src={appUrl(`api/v1/messages/${message.id}/attachments/${index}`)} alt={t('Chat attachment')+' '+(index+1)} loading="lazy"/></a>)}</div><span>{date(message.created_at)} {message.sender_id===boot.user.id&&!message.private&&<><CheckCheck size={13}/>{t(message.read?'Read':'Sent')}</>} {staff&&!message.redacted_at&&<button className="message-redact" aria-label={t('Redact message from')+' '+message.sender_name+' - '+date(message.created_at)} onClick={()=>{setRedacting(message);setReason('')}}><Tr>Redact</Tr></button>}</span></article>)}
   </div>
   {newMessages&&<div className="chat-new-messages"><span className="sr-only" role="status"><Tr>New messages are available below.</Tr></span><button className="button small" aria-label={t('New messages')} onClick={()=>{atBottom.current=true;scroller.current?.scrollTo({top:scroller.current.scrollHeight});setNewMessages(false);markRead().catch(()=>{})}}><Tr>New messages</Tr> <span aria-hidden="true">&darr;</span></button></div>}
   {current.status!=='archived'&&<ChatActivityStatus activity={activity} staff={staff}/>}
   <div className="chat-compose">{staff&&<label className="check-label"><input type="checkbox" disabled={sending} checked={privateNote} onChange={event=>setPrivate(event.target.checked)}/><Tr>Private note · visible to staff only</Tr></label>}
    {images.length>0&&<div className="attachment-chips">{images.map((image,index)=><span key={index}>{image.name}<button disabled={sending} aria-label={t('Remove image')} onClick={()=>setImages(images.filter((_,item)=>item!==index))}><X size={13}/></button></span>)}</div>}
    <UploadProgress value={upload}/><div className="composer-row"><label className="icon-button" ><Paperclip size={20}/><input className="sr-only" disabled={sending||current.status==='archived'} aria-label={t('Attach images')} type="file" accept="image/png,image/jpeg,image/webp" multiple onChange={event=>setImages(Array.from(event.target.files??[]).slice(0,3))}/></label><textarea ref={composerInput} aria-label={t('Message')} aria-describedby="chat-compose-help" maxLength={4000} disabled={sending||current.status==='archived'} placeholder={t(privateNote?'Add a private staff note…':'Write your message…')} value={body} onChange={event=>{setBody(event.target.value);typed(Boolean(event.target.value.trim()))}} onKeyDown={event=>{if(event.key==='Enter'&&(event.ctrlKey||event.metaKey)&&!event.nativeEvent.isComposing){event.preventDefault();if(!sending&&(body.trim()||images.length)&&current.status!=='archived')send().catch(error=>notify(error.message,'error'))}}} rows={embedded?1:2}/><Action className="button send-button" disabled={!online||sending||(!body.trim()&&!images.length)||current.status==='archived'} onClick={send}><Send size={19}/><span className="sr-only"><Tr>Send message</Tr></span></Action></div><small id="chat-compose-help" role={online?undefined:'status'}>{!online?<Tr>Offline. Reconnect to send.</Tr>:<>{embedded&&<span className="compact-chat-connection" role="status">{t(status)}{' ? '}</span>}<span className="chat-shortcut-help"><Tr>Ctrl or Command + Enter to send. Enter adds a new line.</Tr> </span><Tr>Up to 3 images, 5 MB each.</Tr></>}</small>
   </div>
  </>:!staff?<div className="chat-welcome">{supportError?<><h2><Tr>Could not open support chat. Please try again.</Tr></h2><p role="alert">{supportError}</p><Action disabled={!online} onClick={async()=>{setSupportError('');if(selectedRef.current)await load();else await openSupport()}}><Tr>Try again</Tr></Action></>:<p role="status"><Tr>{online?'Loading support chat...':'Offline. Reconnect to send.'}</Tr></p>}</div>:<div className="chat-welcome"><span><MessageCircle size={40}/></span><h2>{t(staff?'Good support starts here.':'A little help makes a big difference.')}</h2><p>{t(staff?'Choose a conversation to help a customer.':'Select a conversation or start a new one. We’ll get back to you during support hours.')}</p>{!staff&&<Action onClick={start}><Tr>Start a conversation</Tr></Action>}</div>}</section>
 </div>{contextOpen&&staff&&<Modal title={t('Customer & request')} onClose={()=>setContextOpen(false)}><div className="modal-body chat-context-summary">{contextError?<><p role="alert">{contextError}</p><Action onClick={()=>loadContext(selected!)}><Tr>Try again</Tr></Action></>:!context?<p role="status"><Tr>Loading request details...</Tr></p>:<><h3>{context.customer.name}</h3><p>{context.customer.email}</p><Badge value={context.customer.status}/>{boot.sections.includes('users')&&<Link className="text-button" to={'/admin/users?search='+encodeURIComponent(context.customer.email)}><Tr>View customer</Tr></Link>}<hr/>{context.linked?<><span className="eyebrow">{t(context.linked.type)}</span><h3>{context.linked.record.reference}</h3><dl>{Object.entries(context.linked.record).filter(([key])=>!['id','reference'].includes(key)).map(([key,value])=><div key={key}><dt>{t(({product_name:'Product',quantity:'Quantity',total:'Customer charge',amount:'Amount',status:'Status',payment_status:'Payment status',fulfillment_status:'Fulfillment status',created_at:'Date',authorized_amount:'Authorized monthly amount',billing_status:'Billing',entitlement_status:'Entitlement',period_end:'Paid until',next_due_at:'Next renewal'} as Record<string,string>)[key]??key)}</dt><dd>{['total','amount','authorized_amount'].includes(key)?mmk(value as number):['created_at','period_end','next_due_at'].includes(key)?date(value as string):key.includes('status')?<Badge value={String(value)}/>:String(value??'-')}</dd></div>)}</dl>{context.linked.url&&<Link className="button secondary" to={context.linked.url}><Tr>Open request workspace</Tr></Link>}</>:<p><Tr>No linked request.</Tr></p>}</>}</div></Modal>}{redacting&&<Modal title={t('Redact this message')} onClose={()=>setRedacting(null)}><div className="modal-body"><p><Tr>The message will show a redaction placeholder. Its original content remains encrypted for authorized retention handling.</Tr></p><Field name="reason" label="Required reason"><textarea value={reason} onChange={event=>setReason(event.target.value)}/></Field><Action onClick={async()=>{await api(`messages/${redacting.id}/redact`,'POST',{reason});const id=selectedRef.current;if(id)await loadMessages(id,redacting.id);setRedacting(null);notify(t('Message redacted.'))}}><Tr>Confirm redaction</Tr></Action></div></Modal>}</>
}
