import {useEffect,useRef,useState} from 'react';
import {api,authRevision,uid,useApp} from './lib';

type Activity={available:boolean,support_typing:boolean,customer_typing:boolean,staff:{id:number,name:string,state:'viewing'|'reply'|'note'}[]};
const empty:Activity={available:false,support_typing:false,customer_typing:false,staff:[]};

export function useChatActivity(conversation:number|null,user:number,enabled:boolean,privateNote:boolean,sending:boolean){
 const [snapshot,setSnapshot]=useState<{conversation:number|null,data:Activity}>({conversation:null,data:empty});
 const publish=useRef<(force?:boolean)=>void>(()=>{}),recentInput=useRef(0),mode=useRef({privateNote,sending});
 mode.current={privateNote,sending};
 useEffect(()=>{
  recentInput.current=0;setSnapshot({conversation,data:empty});
  if(!conversation||!enabled)return;
  const revision=authRevision(),token=uid();let disposed=false,sequence=0,lastPublish=0,lastResponse=0,lastSuccess=0,pending:ReturnType<typeof setTimeout>|undefined;
  const heartbeat=(force=false,leaving=false)=>{
   if(revision!==authRevision()||disposed&&!leaving)return;
   const now=Date.now(),active=!leaving&&document.visibilityState==='visible'&&navigator.onLine;
   if(!force&&now-lastPublish<2000){pending??=setTimeout(()=>{pending=undefined;heartbeat()},2000-(now-lastPublish));return;}
   clearTimeout(pending);pending=undefined;
   lastPublish=now;const request=++sequence;
   if(!active&&!disposed)setSnapshot({conversation,data:empty});
   if(!navigator.onLine)return;
   api(`conversations/${conversation}/activity`,'POST',{client_key:token,sequence:request,active,typing:active&&!mode.current.sending&&now-recentInput.current<4500,private_note:mode.current.privateNote},{keepalive:leaving}).then(data=>{
    if(disposed||revision!==authRevision()||request<lastResponse||document.visibilityState!=='visible')return;
    lastResponse=request;lastSuccess=Date.now();setSnapshot({conversation,data});
   }).catch(()=>{if(!disposed&&request>=lastResponse){lastResponse=request;setSnapshot({conversation,data:empty})}});
  };
  publish.current=heartbeat;
  const visibility=()=>{recentInput.current=0;heartbeat(true)},leave=()=>heartbeat(true,true);
  const timer=setInterval(()=>{if(document.visibilityState==='visible')heartbeat();if(Date.now()-lastSuccess>7000)setSnapshot({conversation,data:empty})},4000);
  document.addEventListener('visibilitychange',visibility);window.addEventListener('online',visibility);window.addEventListener('offline',visibility);window.addEventListener('pagehide',leave);
  heartbeat(true);
  return()=>{disposed=true;publish.current=()=>{};clearTimeout(pending);clearInterval(timer);document.removeEventListener('visibilitychange',visibility);window.removeEventListener('online',visibility);window.removeEventListener('offline',visibility);window.removeEventListener('pagehide',leave);leave()};
 },[conversation,user,enabled]);
 useEffect(()=>{recentInput.current=0;publish.current(true)},[privateNote,sending]);
 return {activity:snapshot.conversation===conversation?snapshot.data:empty,typed:(hasText:boolean)=>{recentInput.current=hasText?Date.now():0;publish.current(!hasText)}};
}

export function ChatActivityStatus({activity,staff}:{activity:Activity,staff:boolean}){
 const {t}=useApp();
 const labels={viewing:t('Viewing this conversation'),reply:t('Preparing a reply'),note:t('Writing a private note')};
 return <div className="chat-activity" data-available={activity.available?'true':'false'}>
  <div role="status" aria-live="polite" aria-atomic="true">{staff?<>{activity.customer_typing&&<span>{t('Customer is typing…')}</span>}{activity.staff.map(person=><span key={person.id}>{person.name} · {labels[person.state]}</span>)}</>:activity.support_typing?<span>{t('Support is preparing a reply…')}</span>:null}</div>
  {staff&&<small>{t('Activity is approximate and does not mark messages as read.')}</small>}
 </div>;
}
