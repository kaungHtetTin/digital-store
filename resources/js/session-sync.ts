type Signal={v:1,id:string,phase:'start'|'end'};
const key='nexa-session-signal',listeners=new Set<(signal:Signal)=>void>(),active=new Set<string>();
let channel:BroadcastChannel|null=null,initialized=false;
function receive(value:unknown){
 if(!value||typeof value!=='object')return;
 const signal=value as Signal;
 if(signal.v!==1||typeof signal.id!=='string'||!/^[a-f0-9-]{36}$/.test(signal.id)||!['start','end'].includes(signal.phase))return;
 listeners.forEach(listener=>listener(signal));
}
function initialize(){
 if(initialized)return;initialized=true;
 try{channel=new BroadcastChannel(key);channel.onmessage=event=>receive(event.data)}catch{}
 window.addEventListener('storage',event=>{if(event.key!==key||!event.newValue||event.newValue.length>256)return;try{receive(JSON.parse(event.newValue))}catch{}});
}
function publish(signal:Signal){
 initialize();try{channel?.postMessage(signal)}catch{}
 try{localStorage.setItem(key,JSON.stringify(signal));localStorage.removeItem(key)}catch{}
}
export function subscribeSession(listener:(signal:Signal)=>void){initialize();listeners.add(listener);return()=>{listeners.delete(listener)}}
export function beginSessionChange(){const id=crypto.randomUUID();active.add(id);publish({v:1,id,phase:'start'});return id}
export function endSessionChange(id:string){active.delete(id);publish({v:1,id,phase:'end'});window.dispatchEvent(new Event('nexa:session-settled'))}
export const sessionChangeActive=()=>active.size>0;

// Hide a frozen document before it enters history. A restored document must prove its session afresh.
window.addEventListener('pagehide',()=>{const root=document.getElementById('root');if(root){root.hidden=true;root.inert=true}});
window.addEventListener('pageshow',event=>{if(event.persisted)location.reload()});
