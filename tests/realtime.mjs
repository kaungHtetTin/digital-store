import assert from 'node:assert/strict';
import {execFileSync,spawn,spawnSync} from 'node:child_process';
import {mkdir,readFile,writeFile} from 'node:fs/promises';
import {createServer} from 'node:net';
import path from 'node:path';
import {launchTestBrowser,expect,browserArtifact,browserToken,observeBrowserErrors} from './browser-runtime.mjs';

const php='D:/xampp/php/php.exe',token=browserToken();
await mkdir('artifacts',{recursive:true});
const database=path.resolve('artifacts','realtime-'+token+'.sqlite');
await writeFile(database,'',{flag:'wx'});
const storage=database.replace(/\.sqlite$/,'-storage');
await Promise.all(['app/private','framework/views','framework/cache/data','framework/sessions','logs'].map(folder=>mkdir(path.join(storage,folder),{recursive:true})));
const freePort=()=>new Promise(resolve=>{const listener=createServer();listener.listen(0,'127.0.0.1',()=>{const port=listener.address().port;listener.close(()=>resolve(port))})});
const httpPort=await freePort(),socketPort=await freePort(),base='http://127.0.0.1:'+httpPort;
const env={...process.env,APP_ENV:'testing',APP_DEBUG:'false',APP_URL:base,LARAVEL_STORAGE_PATH:storage,NEXA_REALTIME_TOKEN:token,SHOP_DEMO:'true',DB_CONNECTION:'sqlite',DB_DATABASE:database,DB_URL:'',DB_QUEUE_CONNECTION:'sqlite',CACHE_STORE:'database',SESSION_DRIVER:'database',QUEUE_CONNECTION:'database',MAIL_MAILER:'array',BROADCAST_CONNECTION:'reverb',REVERB_APP_ID:'fixture-'+token,REVERB_APP_KEY:'fixture-key-'+token,REVERB_APP_SECRET:'fixture-secret-'+token,REVERB_HOST:'127.0.0.1',REVERB_PORT:String(socketPort),REVERB_SCHEME:'http',REVERB_SERVER_HOST:'127.0.0.1',REVERB_SERVER_PORT:String(socketPort),REVERB_SCALING_ENABLED:'false',BCRYPT_ROUNDS:'4'};
execFileSync(php,['artisan','migrate','--seed','--force','--no-interaction'],{env,windowsHide:true,stdio:'pipe'});
const processes=[];
function start(args,options={}){const child=spawn(php,args,{env,windowsHide:true,stdio:'ignore',...options});processes.push(child);return child}
async function stop(child){if(child.exitCode!==null||child.signalCode!==null)return;try{execFileSync('taskkill',['/PID',String(child.pid),'/T','/F'],{windowsHide:true,stdio:'ignore'})}catch{child.kill()}await expect.poll(()=>child.exitCode!==null||child.signalCode!==null,{timeout:10000}).toBe(true)}
let browser;
try{
const http=start(['-d','variables_order=EGPCS','-S','127.0.0.1:'+httpPort,'-t',path.resolve('public'),path.resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{cwd:path.resolve('public')});
const startReverb=()=>start(['artisan','reverb:start','--host=127.0.0.1','--port='+socketPort,'--no-interaction']);
let reverb=startReverb();
browser=await launchTestBrowser();let customer=await browser.newPage({viewport:{width:1280,height:900},serviceWorkers:'block'});const staff=await browser.newPage({viewport:{width:1440,height:1000},serviceWorkers:'block'});
const diagnostics=await Promise.all([observeBrowserErrors(customer,'realtime-customer'),observeBrowserErrors(staff,'realtime-staff')]);
const rawErrors=[],authStatuses=[],crashCases=[],guardRejections=[];for(const page of [customer,staff]){page.setDefaultTimeout(15000);page.on('pageerror',error=>rawErrors.push(error.message))}
const records={customer:[],staff:[]};let holdCustomer=false,releaseStale,releaseReceipt,releaseReceiptPolls;const routeErrors=[];
for(const [name,page] of [['customer',customer],['staff',staff]]){
 await page.routeWebSocket('ws://127.0.0.1:'+socketPort+'/**',socket=>{
  const server=socket.connectToServer(),record={socket,server,channels:new Set(),frames:[],held:[],socketId:null};records[name].push(record);
  server.onMessage(message=>{
   let frame;try{frame=JSON.parse(String(message))}catch{socket.send(message);return}
   if(frame.event==='pusher:connection_established')record.socketId=JSON.parse(frame.data).socket_id;
   if(frame.event==='pusher_internal:subscription_succeeded')record.channels.add(frame.channel);
   if(frame.event==='chat.updated'){record.frames.push(frame);if(name==='customer'&&holdCustomer){record.held.push(frame);return}}
   socket.send(message);
  });
 });
}
const api=async(page,endpoint,method='GET',body)=>page.evaluate(async({endpoint,method,body})=>{
 const boot=await(await fetch('/api/v1/bootstrap',{headers:{Accept:'application/json'}})).json();
 const response=await fetch(endpoint.startsWith('/')?endpoint:'/api/v1/'+endpoint,{method,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':boot.csrf,'X-Account-Context':String(boot.user?.id??0)},body:body===undefined?undefined:JSON.stringify(body)});
 return {status:response.status,data:await response.json()};
},{endpoint,method,body});
const login=async(page,kind)=>{await page.goto(base+'/login');await page.getByRole('button',{name:'Fill '+kind+' account',exact:true}).click();await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.getByRole('heading',{name:'Find your next essential',exact:true}).waitFor()};
const drain=()=>execFileSync(php,['artisan','queue:work','database','--stop-when-empty','--sleep=0','--tries=1','--no-interaction'],{env,windowsHide:true,stdio:'pipe'});
const currentSocket=(name,id)=>records[name].findLast(record=>record.channels.has('private-chat.'+id));
let conversation,reconnectElapsedMs,passed=false;
try{
 await expect.poll(async()=>{if(http.exitCode!==null||reverb.exitCode!==null)throw Error('Isolated service stopped during startup');try{return (await fetch(base+'/up')).status}catch{return 0}},{timeout:15000}).toBe(200);
 await login(customer,'customer');await login(staff,'admin');await customer.goto(base+'/chat');
 const created=customer.waitForResponse(response=>response.url().endsWith('/api/v1/conversations')&&response.request().method()==='POST');await customer.getByRole('button',{name:'Start a conversation',exact:true}).click();conversation=(await(await created).json()).id;
 await staff.goto(base+'/admin/chat?conversation='+conversation);
 for(const name of ['customer','staff'])await expect.poll(()=>Boolean(currentSocket(name,conversation)),{timeout:15000}).toBe(true);
 const send=async(page,body)=>{await page.getByRole('textbox',{name:'Message',exact:true}).fill(body);const response=page.waitForResponse(result=>result.url().endsWith('/conversations/'+conversation+'/messages')&&result.request().method()==='POST');await page.getByRole('button',{name:'Send message',exact:true}).click();const result=await response;assert.equal(result.status(),200);return (await result.json()).id};
 const first=await send(customer,'Socket customer fixture');drain();await staff.locator('.message-area').getByText('Socket customer fixture',{exact:true}).waitFor();
 const second=await send(staff,'Socket staff fixture');drain();await customer.bringToFront();await customer.locator('.message-area').getByText('Socket staff fixture',{exact:true}).waitFor();
 await expect.poll(()=>currentSocket('customer',conversation).frames.length).toBeGreaterThan(0);
 await customer.waitForLoadState('networkidle');await staff.waitForLoadState('networkidle');drain();
 const foreign=await api(staff,'conversations','POST',{subject:'Staff-owned authorization fixture'});assert.equal(foreign.status,200);
 const socketId=currentSocket('customer',conversation).socketId;
 for(const channel of ['private-support','private-chat.'+foreign.data.id])assert.equal((await api(customer,'/broadcasting/auth','POST',{socket_id:socketId,channel_name:channel})).status,403);
 assert.equal((await api(customer,'/broadcasting/auth','POST',{socket_id:socketId,channel_name:'private-chat.'+conversation})).status,200);
 await customer.waitForLoadState('networkidle');drain();await customer.waitForLoadState('networkidle');drain();
 await customer.locator('.message.own > span').filter({hasText:'Read'}).waitFor();
 const unseenConversation=await api(customer,'conversations','POST',{subject:'Receipt cursor scope fixture'});assert.equal(unseenConversation.status,200);const unseenId=unseenConversation.data.id;
 assert.equal((await api(customer,'conversations/'+unseenId+'/messages','POST',{body:'Unseen in another conversation',client_key:crypto.randomUUID()})).status,200);
 const staffReadUrl='**/api/v1/conversations/'+conversation+'/read';await staff.route(staffReadUrl,route=>route.fulfill({json:{ok:true}}));
 const receiptBody='Receipt monotonic fixture',receiptId=await send(customer,receiptBody);drain();await staff.locator('.message-area').getByText(receiptBody,{exact:true}).waitFor();
 const receipt=customer.locator('.message.own').filter({has:customer.getByText(receiptBody,{exact:true})}),receiptStatus=receipt.locator(':scope > span');await expect(receiptStatus).toContainText('Sent');
 let receiptCaptured=false,receiptIntercepted=false,receiptFinished=false,receiptRequest,freezeReceiptPolls=false,freshReceiptRequests=0;const receiptGate=new Promise(resolve=>{releaseReceipt=resolve}),receiptPollGate=new Promise(resolve=>{releaseReceiptPolls=resolve});
 const receiptUrl='**/api/v1/conversations/'+conversation+'/messages*';
 await customer.route(receiptUrl,async route=>{try{if(route.request().method()!=='GET'){await route.continue();return}const specific=new URL(route.request().url()).searchParams.get('message_id')===String(receiptId);if(!specific||receiptIntercepted){if(freezeReceiptPolls)await receiptPollGate;freshReceiptRequests++;try{const response=await route.fetch();await route.fulfill({response})}finally{freshReceiptRequests--}return}receiptIntercepted=true;receiptRequest=route.request();const response=await route.fetch(),snapshot=await response.json();assert.equal(snapshot.read_cursors.some(cursor=>cursor.user_id!==snapshot.conversation.user_id&&cursor.last_message_id>=receiptId),false);receiptCaptured=true;await receiptGate;await route.fulfill({response});receiptFinished=true}catch(error){routeErrors.push(error.message)}});
 const receiptSocket=currentSocket('customer',conversation);receiptSocket.socket.send(JSON.stringify({event:'chat.updated',channel:'private-chat.'+conversation,data:JSON.stringify({conversation_id:conversation,message_id:receiptId})}));await expect.poll(()=>receiptCaptured).toBe(true);
 await staff.unroute(staffReadUrl);assert.equal((await api(staff,'conversations/'+conversation+'/read','POST',{last_message_id:receiptId})).status,200);drain();await expect(receiptStatus).toContainText('Read');
 freezeReceiptPolls=true;await expect.poll(()=>freshReceiptRequests).toBe(0);releaseReceipt();await expect.poll(()=>receiptFinished).toBe(true);await(await receiptRequest.response()).finished();await customer.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));await expect(receiptStatus).toContainText('Read',{timeout:500});releaseReceiptPolls();await customer.unrouteAll({behavior:'wait'});
 const originalSubject=(await api(customer,'conversations')).data.data.find(item=>item.id===conversation).subject,originalReceiptSocket=currentSocket('customer',conversation);
 await customer.locator('.conversation').filter({hasText:'Receipt cursor scope fixture'}).click();await expect(customer.locator('.message.own').filter({has:customer.getByText('Unseen in another conversation',{exact:true})}).locator(':scope > span')).toContainText('Sent');
 await customer.locator('.conversation').filter({hasText:originalSubject}).click();await expect.poll(()=>Boolean(currentSocket('customer',conversation)&&currentSocket('customer',conversation)!==originalReceiptSocket),{timeout:15000}).toBe(true);
 const beforePrivate=currentSocket('customer',conversation).frames.length;
 const privateNote=await api(staff,'conversations/'+conversation+'/messages','POST',{body:'PRIVATE-SOCKET-FIXTURE',private:true,client_key:crypto.randomUUID()});assert.equal(privateNote.status,200);drain();
 await expect.poll(()=>records.staff.flatMap(record=>record.frames).length).toBeGreaterThan(1);
 assert.equal(currentSocket('customer',conversation).frames.length,beforePrivate);
 assert.equal((await api(customer,'conversations/'+conversation+'/messages')).data.messages.some(message=>message.body==='PRIVATE-SOCKET-FIXTURE'),false);
 const publicFollowUp='Public follow-up after internal note';assert.equal((await api(staff,'conversations/'+conversation+'/messages','POST',{body:publicFollowUp,client_key:crypto.randomUUID()})).status,200);drain();await customer.bringToFront();await customer.locator('.message-area').getByText(publicFollowUp,{exact:true}).waitFor();await customer.waitForLoadState('networkidle');drain();
 const publicFollowUpRow=staff.locator('.message.own').filter({has:staff.getByText(publicFollowUp,{exact:true})}),privateNoteRow=staff.locator('.message.private-note').filter({has:staff.getByText('PRIVATE-SOCKET-FIXTURE',{exact:true})});await expect(publicFollowUpRow.locator(':scope > span')).toContainText('Read');await expect(privateNoteRow.locator('small')).toContainText('Private staff note');await expect(privateNoteRow.locator(':scope > span')).not.toContainText('Read');await expect(privateNoteRow.locator(':scope > span')).not.toContainText('Sent');
 const preCrashSockets=Object.fromEntries(['customer','staff'].map(name=>[name,currentSocket(name,conversation)]));
 const crashConversation=await api(customer,'conversations','POST',{subject:'Native crash fixture'});assert.equal(crashConversation.status,200);const crashId=crashConversation.data.id;
 const crashRead='**/api/v1/conversations/'+crashId+'/read';for(const page of [customer,staff])await page.route(crashRead,route=>route.fulfill({json:{ok:true}}));
 await customer.goto(base+'/chat?conversation='+crashId);await staff.goto(base+'/admin/chat?conversation='+crashId);for(const name of ['customer','staff'])await expect.poll(()=>Boolean(currentSocket(name,crashId)),{timeout:15000}).toBe(true);
 await customer.waitForLoadState('networkidle');await staff.waitForLoadState('networkidle');drain();
 const helper=(action,...args)=>JSON.parse(execFileSync(php,['tests/realtime-worker.php',action,...args.map(String)],{env,windowsHide:true,encoding:'utf8'}));
 for(const [name,overrides,reason] of [
  ['wrong database token',{NEXA_REALTIME_TOKEN:token+'1'},'An isolated realtime fixture database is required.'],
  ['wrong private storage',{LARAVEL_STORAGE_PATH:path.join(storage,'framework')},'Separate realtime private storage is required.'],
  ['nonlocal broadcaster',{REVERB_HOST:'example.invalid'},'Only local synthetic transports are permitted.']
 ]){const rejected=spawnSync(php,['tests/realtime-worker.php','boundary'],{env:{...env,...overrides},windowsHide:true,encoding:'utf8'});assert.equal(rejected.error,undefined);assert.notEqual(rejected.status,0);assert((rejected.stdout+rejected.stderr).includes(reason));guardRejections.push(name)}
 for(const phase of ['before','after','ack']){
  const boundary=helper('boundary'),body='Native crash boundary '+phase,submitted=await api(customer,'conversations/'+crashId+'/messages','POST',{body,client_key:crypto.randomUUID()});assert.equal(submitted.status,200);
  const messageId=submitted.data.id,state=helper('prepare',phase,messageId,boundary.last_job),socket=currentSocket('customer',crashId),framesBefore=socket.frames.length;
  const worker=start(['tests/realtime-worker.php','work',phase,String(messageId)]);let marker;
  await expect.poll(async()=>{if(worker.exitCode!==null||worker.signalCode!==null)throw Error('Crash fixture worker stopped before its barrier');try{marker=JSON.parse(await readFile(state.marker,'utf8'));return true}catch{return false}},{timeout:15000}).toBe(true);
  assert.equal(marker.pid,worker.pid);assert.equal(marker.uuid,state.uuid);assert.equal(marker.phase,phase);
  const beforeKill=helper('inspect',phase,messageId);assert.equal(beforeKill.messages,1);assert.equal(beforeKill.jobs.length,phase==='ack'?0:1);if(phase!=='ack'){assert.equal(beforeKill.jobs[0].attempts,1);assert.notEqual(beforeKill.jobs[0].reserved_at,null)}
  if(phase==='before')assert.equal(socket.frames.length,framesBefore);else await expect.poll(()=>socket.frames.length).toBe(framesBefore+1);
  await stop(worker);const reclaimed=helper('reclaim',phase,messageId);assert.equal(reclaimed.reclaimed,phase==='ack'?0:1);
  const recovery=helper('recover',phase,messageId);assert.deepEqual(recovery.processed,phase==='ack'?[]:[{uuid:state.uuid,attempts:2}]);
  await expect.poll(()=>socket.frames.length).toBe(framesBefore+(phase==='after'?2:1));
  await expect(customer.locator('.message-area').getByText(body,{exact:true})).toHaveCount(1);
  const history=await api(customer,'conversations/'+crashId+'/messages');assert.equal(history.data.messages.filter(message=>message.id===messageId).length,1);
  const recovered=helper('inspect',phase,messageId);assert.equal(recovered.messages,1);assert.equal(recovered.jobs.length,0);assert.equal(recovered.failed,0);
  crashCases.push({phase,worker:worker.pid,uuid:state.uuid,message:messageId,publications:socket.frames.length-framesBefore,reclaimed:reclaimed.reclaimed,recoveryAttempts:recovery.processed.map(job=>job.attempts),messages:recovered.messages});
 }
 for(const page of [customer,staff])await page.unroute(crashRead);
 await customer.goto(base+'/chat?conversation='+conversation);await staff.goto(base+'/admin/chat?conversation='+conversation);for(const name of ['customer','staff'])await expect.poll(()=>Boolean(currentSocket(name,conversation)&&currentSocket(name,conversation)!==preCrashSockets[name]),{timeout:15000}).toBe(true);
 holdCustomer=true;
 let captured=false,intercepted=false,staleFinished=false,staleRequest;const staleGate=new Promise(resolve=>{releaseStale=resolve});
 const staleUrl='**/api/v1/conversations/'+conversation+'/messages?message_id='+first;
 await customer.route(staleUrl,async route=>{try{if(intercepted){await route.continue();return}intercepted=true;staleRequest=route.request();const response=await route.fetch();assert.equal((await response.json()).messages[0].body,'Socket customer fixture');captured=true;await staleGate;await route.fulfill({response});staleFinished=true}catch(error){routeErrors.push(error.message)}});
 const active=currentSocket('customer',conversation);
 active.socket.send(JSON.stringify({event:'chat.updated',channel:'private-chat.'+conversation,data:JSON.stringify({conversation_id:conversation,message_id:first})}));
 await expect.poll(()=>captured).toBe(true);
 for(const id of [first,second])assert.equal((await api(staff,'messages/'+id+'/redact','POST',{reason:'Synthetic event-ordering check'})).status,200);
 drain();
 await expect.poll(()=>active.held.filter(frame=>JSON.parse(frame.data).message_id).length).toBeGreaterThanOrEqual(2);
 const redactions=active.held.filter(frame=>JSON.parse(frame.data).message_id);
 for(const frame of [...redactions].reverse())active.socket.send(JSON.stringify(frame));
 for(const frame of redactions)active.socket.send(JSON.stringify(frame));
 await expect(customer.locator('.message-area').getByText('Message redacted by support',{exact:true})).toHaveCount(2);
 releaseStale();await expect.poll(()=>staleFinished).toBe(true);await(await staleRequest.response()).finished();await customer.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));await customer.unroute(staleUrl);holdCustomer=false;
 await expect(customer.locator('.message-area').getByText('Socket customer fixture',{exact:true})).toHaveCount(0);
 await expect(customer.locator('.message-area').getByText('Socket staff fixture',{exact:true})).toHaveCount(0);
 await expect(customer.locator('.message-area').getByText('Message redacted by support',{exact:true})).toHaveCount(2);
 // Keep socket interception out of the native outage/reconnect phase.
 const fixtureSession=await customer.context().storageState();await customer.close();customer=await browser.newPage({viewport:{width:1280,height:900},serviceWorkers:'block',storageState:fixtureSession});
 diagnostics.push(await observeBrowserErrors(customer,'realtime-reconnect'));customer.setDefaultTimeout(15000);customer.on('pageerror',error=>rawErrors.push(error.message));customer.on('response',response=>{if(response.url().endsWith('/broadcasting/auth'))authStatuses.push(response.status())});
 customer.on('websocket',socket=>{const record={channels:new Set(),frames:[],socketId:null,native:true,closed:false,openedAt:Date.now()};records.customer.push(record);socket.on('close',()=>{record.closed=true;record.closedAt=Date.now()});socket.on('framereceived',event=>{let frame;try{frame=JSON.parse(String(event.payload))}catch{return}if(frame.event==='pusher:connection_established')record.socketId=JSON.parse(frame.data).socket_id;if(frame.event==='pusher_internal:subscription_succeeded')record.channels.add(frame.channel);if(frame.event==='chat.updated')record.frames.push(frame)})});
 await customer.goto(base+'/chat?conversation='+conversation);await expect.poll(()=>Boolean(records.customer.at(-1)?.native&&records.customer.at(-1)?.channels.has('private-chat.'+conversation)),{timeout:15000}).toBe(true);
 const originalNative=records.customer.findLast(record=>record.native&&!record.closed&&record.channels.has('private-chat.'+conversation));assert(originalNative);
 const draft='Preserved through actual Reverb restart';await customer.getByRole('textbox',{name:'Message',exact:true}).fill(draft);
 await stop(reverb);
 const outage=await api(staff,'conversations/'+conversation+'/messages','POST',{body:'Persisted while Reverb is stopped',client_key:crypto.randomUUID()});assert.equal(outage.status,200);
 drain();await customer.bringToFront();await customer.locator('.message-area').getByText('Persisted while Reverb is stopped',{exact:true}).waitFor();await expect(customer.getByRole('textbox',{name:'Message',exact:true})).toHaveValue(draft);
 const connectionsBefore=records.customer.length,reconnectStarted=Date.now();reverb=startReverb();
 await expect.poll(()=>records.customer.length,{timeout:75000}).toBeGreaterThan(connectionsBefore);
 const reconnected=()=>records.customer.findLast(record=>record.native&&!record.closed&&record.socketId!==originalNative.socketId&&record.channels.has('private-chat.'+conversation));await expect.poll(()=>Boolean(reconnected()),{timeout:75000}).toBe(true);
 reconnectElapsedMs=Date.now()-reconnectStarted;const activeNative=reconnected(),reconnectedFrames=activeNative.frames.length;const resumed=await api(staff,'conversations/'+conversation+'/messages','POST',{body:'Delivered after actual reconnect',client_key:crypto.randomUUID()});assert.equal(resumed.status,200);drain();await expect.poll(()=>activeNative.frames.length).toBeGreaterThan(reconnectedFrames);await customer.locator('.message-area').getByText('Delivered after actual reconnect',{exact:true}).waitFor();await expect(customer.locator('.message-area').getByText('Persisted while Reverb is stopped',{exact:true})).toHaveCount(1);await expect(customer.getByRole('textbox',{name:'Message',exact:true})).toHaveValue(draft);await customer.reload();await customer.locator('.message-area').getByText('Persisted while Reverb is stopped',{exact:true}).waitFor();
 for(const name of ['customer','staff'])for(const record of records[name])for(const frame of record.frames){const payload=JSON.parse(frame.data);assert.deepEqual(Object.keys(payload).sort(),['conversation_id','message_id']);assert.equal(JSON.stringify(payload).includes('PRIVATE-SOCKET-FIXTURE'),false)}
 for(const save of diagnostics)assert.equal(save.domErrors.length,0);assert.deepEqual(rawErrors,[]);assert.deepEqual(routeErrors,[]);
 await customer.screenshot({path:browserArtifact('realtime-customer.png'),fullPage:true,animations:'disabled'});
 await staff.screenshot({path:browserArtifact('realtime-staff.png'),fullPage:true,animations:'disabled'});
 passed=true;console.log('Verified isolated authenticated Reverb delivery, ownership denial, monotonic conversation-scoped read receipts, private-note isolation, native worker termination/reclaim at three publication boundaries, duplicate/reordered redaction events, stale-response protection, actual server interruption, polling/draft preservation and reconnect history.');
}finally{
 releaseStale?.();releaseReceipt?.();releaseReceiptPolls?.();await customer.unrouteAll({behavior:'wait'});
 await Promise.all(diagnostics.map(save=>save()));
 await writeFile(browserArtifact('realtime-report.json'),JSON.stringify({passed,browser:process.env.NEXA_BROWSER??'edge',ports:{http:httpPort,socket:socketPort},pids:processes.map(child=>child.pid),conversation,reconnectElapsedMs,guardRejections,crashCases,authStatuses,nativeSockets:records.customer.filter(record=>record.native).map(record=>({socketId:record.socketId,closed:record.closed,channels:[...record.channels],frames:record.frames.length,openedAt:record.openedAt,closedAt:record.closedAt})),connections:{customer:records.customer.length,staff:records.staff.length},frames:{customer:records.customer.reduce((sum,record)=>sum+record.frames.length,0),staff:records.staff.reduce((sum,record)=>sum+record.frames.length,0)}},null,2)+'\n');
}
}finally{
 await browser?.close();for(const child of processes.reverse())await stop(child);
}
