import assert from 'node:assert/strict';
import {execFileSync,spawn,spawnSync} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdir,stat,writeFile} from 'node:fs/promises';
import path from 'node:path';

await mkdir('artifacts',{recursive:true});
const token=Date.now()+'-'+randomUUID(),database=path.resolve('artifacts','concurrency-'+token+'.sqlite');
await writeFile(database,'',{flag:'wx'});
const env={...process.env,APP_ENV:'testing',APP_DEBUG:'false',APP_CONFIG_CACHE:database+'.config-not-present.php',DB_CONNECTION:'sqlite',DB_DATABASE:database,DB_URL:'',SHOP_DEMO:'true',CANBOSO_BUYER_KEY:'',QUEUE_CONNECTION:'database',CACHE_STORE:'database',SESSION_DRIVER:'database',BROADCAST_CONNECTION:'null',MAIL_MAILER:'array',BCRYPT_ROUNDS:'4',CONCURRENCY_DATABASE:database,CONCURRENCY_GATE:'',CONCURRENCY_NOW:'',CONCURRENCY_EXPECTED_END:'',CONCURRENCY_CASE:'',CONCURRENCY_STAFF_SLOT:'',CONCURRENCY_REVIEW_STATUS:'',CONCURRENCY_RECOVERY_CODE:'',CONCURRENCY_CRASH_POINT:''};
const php=process.env.NEXA_TEST_PHP??(process.platform==='win32'?'D:/xampp/php/php.exe':'php');
const invoke=(operation,extra={})=>JSON.parse(execFileSync(php,['tests/concurrency-worker.php',operation],{env:{...env,...extra},encoding:'utf8',timeout:30000,windowsHide:true}));
const report={startedAt:new Date().toISOString(),database:path.basename(database),scenarios:[],limits:'Isolated SQLite correctness races and five native worker-termination boundaries. Supplier acceptance/replay is a deterministic durable fixture, not a provider guarantee. Queue/lock expiry uses controlled time; no live supplier, SMTP, representative load/capacity or exhaustive crash-timing claim.'};

async function terminateAtBoundary(point,extra){
 const child=spawn(php,['tests/concurrency-worker.php','crash-deliver'],{env:{...env,...extra,CONCURRENCY_CRASH_POINT:point},windowsHide:true,stdio:['pipe','pipe','pipe']});
 let reached=false,killRequested=false,pending='',stderr='',timedOut=false;
 child.stdin.on('error',()=>{});
 child.stdout.on('data',chunk=>{
  pending+=chunk;
  if(pending.includes('KILLPOINT '+point+'\n')||pending.includes('KILLPOINT '+point+'\r\n')){
   if(!reached){reached=true;killRequested=child.kill('SIGTERM')}
  }
 });
 child.stderr.on('data',chunk=>stderr+=chunk);
 const terminal=new Promise((resolve,reject)=>{child.on('error',reject);child.on('close',(code,signal)=>resolve({code,signal}))});
 const deadline=setTimeout(()=>{timedOut=true;if(child.exitCode===null&&child.signalCode===null)child.kill('SIGTERM')},20000);
 try{
  const outcome=await terminal;
  assert.equal(timedOut,false,'Worker must reach its explicit crash boundary before the deadline: '+point);
  assert.equal(stderr,'','Worker must not fail before native termination: '+point);
  assert.equal(reached,true,'Worker did not announce the requested boundary: '+point+' '+pending);
  assert.equal(killRequested,true,'Native termination was not requested for the owned worker: '+point);
  assert(outcome.signal!==null||outcome.code!==0,'Worker exited normally rather than being terminated: '+point);
  return {participants:[{operation:'crash-deliver',pid:child.pid}],forcedTermination:{point,...outcome}};
 }finally{
  clearTimeout(deadline);
  if(child.exitCode===null&&child.signalCode===null)child.kill('SIGTERM');
  await terminal.catch(()=>{});
 }
}

async function race(specifications){
 let released=false,deadlineError;
 const workers=specifications.map(({operation,extra={}})=>{
  let resolve,reject;
  const done=new Promise((accept,decline)=>{resolve=accept;reject=decline});
  const child=spawn(php,['tests/concurrency-worker.php',operation],{env:{...env,...extra,CONCURRENCY_GATE:'1'},windowsHide:true,stdio:['pipe','pipe','pipe']});
  const state={child,operation,ready:false,pending:'',lines:[],stderr:'',done};
  child.stdin.on('error',()=>{});
  child.stdout.on('data',chunk=>{
   state.pending+=chunk;
   let newline;
   while((newline=state.pending.indexOf('\n'))>=0){
    const line=state.pending.slice(0,newline).trim();state.pending=state.pending.slice(newline+1);
    if(line==='READY'){
     if(state.ready){reject(Error('A worker reached the barrier twice.'));continue}
     state.ready=true;
     if(workers.every(worker=>worker.ready)&&!released){
      released=true;
      for(const worker of workers)worker.child.stdin.end('GO\n');
     }
    }else if(line)state.lines.push(line);
   }
  });
  child.stderr.on('data',chunk=>state.stderr+=chunk);
  child.on('error',reject);
  child.on('close',(code,signal)=>{
   if(deadlineError){reject(deadlineError);return}
   if(code!==0||signal||!state.ready||!released||state.stderr){reject(Error(operation+' failed: '+state.stderr+state.lines.join('\n')+' (exit '+code+', signal '+signal+')'));return}
   try{if(state.pending.trim())state.lines.push(state.pending.trim());resolve(JSON.parse(state.lines.join('\n')))}catch(error){reject(error)}
  });
  return state;
 });
 const deadline=setTimeout(()=>{deadlineError=Error('Concurrency workers exceeded the explicit 30-second execution deadline.');for(const worker of workers)if(worker.child.exitCode===null&&worker.child.signalCode===null)worker.child.kill()},30000);
 try{
  const outcomes=await Promise.all(workers.map(worker=>worker.done));
  assert.equal(new Set(workers.map(worker=>worker.child.pid)).size,specifications.length,'Every participant must use a distinct PHP process.');
  return {participants:workers.map(worker=>({operation:worker.operation,pid:worker.child.pid})),barrierReleasedAfterAllReady:released,outcomes};
 }finally{
  clearTimeout(deadline);
  for(const worker of workers)if(worker.child.exitCode===null&&worker.child.signalCode===null)worker.child.kill();
  await Promise.allSettled(workers.map(worker=>worker.done));
 }
}

const record=(name,raceResult,verified)=>{
 report.scenarios.push({name,...raceResult,verified});
 console.log('Verified '+name+': '+JSON.stringify(verified));
};

const refusedDatabase=path.resolve('artifacts','refused-concurrency-'+token+'.sqlite');
await writeFile(refusedDatabase,'',{flag:'wx'});
const outsideDatabase=path.resolve('storage/framework/testing','concurrency-'+token+'.sqlite');
await mkdir(path.dirname(outsideDatabase),{recursive:true});await writeFile(outsideDatabase,'',{flag:'wx'});
const guardCases=[{name:'wrong filename',actual:refusedDatabase,expected:refusedDatabase},{name:'mismatched database token',actual:database,expected:refusedDatabase},{name:'outside artifacts',actual:outsideDatabase,expected:outsideDatabase}];
for(const guard of guardCases){
 const refused=spawnSync(php,['tests/concurrency-worker.php','prepare'],{env:{...env,DB_DATABASE:guard.actual,CONCURRENCY_DATABASE:guard.expected},encoding:'utf8',timeout:30000,windowsHide:true});
 assert.equal(refused.status,1,'Unsafe database selection must fail before migration: '+guard.name);
 assert.match(refused.stdout+refused.stderr,/refuses databases outside its generated artifacts path/);
 assert.equal((await stat(guard.actual)).size,0,'The refused database must remain untouched before migration/seed: '+guard.name);
}
report.databaseIsolationGuards=guardCases.map(guard=>guard.name);
const prepared=invoke('prepare');
assert.equal(prepared.journal_mode,'wal');
const purchases=await race([{operation:'purchase'},{operation:'purchase'}]);
assert.deepEqual([...purchases.outcomes].sort(),['accepted','insufficient']);
record('competing wallet purchases',purchases,invoke('check'));

invoke('prepare-exposure');
const exposure=await race([0,1].map(slot=>({operation:'exposure-purchase',extra:{CONCURRENCY_STAFF_SLOT:String(slot)}})));
assert.deepEqual([...exposure.outcomes].sort(),['accepted','limited']);
record('global supplier exposure across competing customers',exposure,invoke('check-exposure'));

const recovery=invoke('prepare-recovery');
const recoveryRace=await race([{operation:'recovery',extra:{CONCURRENCY_RECOVERY_CODE:recovery.code}},{operation:'recovery',extra:{CONCURRENCY_RECOVERY_CODE:recovery.code}}]);
assert.deepEqual([...recoveryRace.outcomes].sort(),['accepted','rejected']);
record('one-use MFA recovery',recoveryRace,invoke('check-recovery'));

invoke('prepare-review',{CONCURRENCY_CASE:'approval'});
const approvals=await race([0,1].map(slot=>({operation:'review',extra:{CONCURRENCY_CASE:'approval',CONCURRENCY_STAFF_SLOT:String(slot),CONCURRENCY_REVIEW_STATUS:'approved'}})));
assert.deepEqual(approvals.outcomes,['approved','approved']);
record('simultaneous top-up approvals',approvals,invoke('check-review',{CONCURRENCY_CASE:'approval'}));

invoke('prepare-review',{CONCURRENCY_CASE:'decision'});
const decisions=await race([{operation:'review',extra:{CONCURRENCY_CASE:'decision',CONCURRENCY_STAFF_SLOT:'0',CONCURRENCY_REVIEW_STATUS:'approved'}},{operation:'review',extra:{CONCURRENCY_CASE:'decision',CONCURRENCY_STAFF_SLOT:'1',CONCURRENCY_REVIEW_STATUS:'rejected'}}]);
assert.equal(decisions.outcomes.filter(value=>value==='conflict').length,1);
assert.equal(decisions.outcomes.filter(value=>['approved','rejected'].includes(value)).length,1);
record('approval versus rejection',decisions,invoke('check-review',{CONCURRENCY_CASE:'decision'}));

const renewal=invoke('prepare-renewal'),clock={CONCURRENCY_NOW:renewal.clock};
const rechecks=await race([{operation:'scheduler',extra:clock},{operation:'approve-and-recheck',extra:clock}]);
assert.deepEqual(rechecks.outcomes,['scanned','approved-and-rechecked']);
record('scheduler versus approved-top-up recheck',rechecks,invoke('check-renewal',clock));

async function verifyDeliveries(label,deliveryClock){
 invoke('prepare-delivery',deliveryClock);
 const deliveries=await race([{operation:'deliver',extra:deliveryClock},{operation:'deliver',extra:deliveryClock}]);
 assert(deliveries.outcomes.every(value=>['processed','released'].includes(value)));
 assert(deliveries.outcomes.includes('processed'));
 const firstCapture=invoke('check-delivery',deliveryClock);
 const laterClock=new Date(Date.parse(deliveryClock.CONCURRENCY_NOW)+61000).toISOString();
 const retry=invoke('finish-delivery',{CONCURRENCY_NOW:laterClock});
 const afterRetry=invoke('check-delivery',{CONCURRENCY_NOW:laterClock,CONCURRENCY_EXPECTED_END:firstCapture.period_end});
 assert.deepEqual(afterRetry,firstCapture,'Acknowledging a duplicate must not change the capture or paid subscription period.');
 record(label,deliveries,{...afterRetry,releasedRetryPresent:retry.retry_present});
 return laterClock;
}
const laterClock=await verifyDeliveries('duplicate durable renewal deliveries',clock);
const following=invoke('prepare-next-renewal',{CONCURRENCY_NOW:laterClock}),followingClock={CONCURRENCY_NOW:following.clock};
const schedulers=await race([{operation:'scheduler',extra:followingClock},{operation:'scheduler',extra:followingClock}]);
assert.deepEqual(schedulers.outcomes,['scanned','scanned']);
record('two scheduler scans in the following month',schedulers,invoke('check-renewal',followingClock));
const finalClock=await verifyDeliveries('duplicate deliveries in the following month',followingClock);
for(const label of ['scheduler','dispatch','pause','committed']){
 const prepared=invoke('prepare-cancel',{CONCURRENCY_CASE:label});
 const extra={CONCURRENCY_CASE:label,CONCURRENCY_NOW:prepared.clock};
 const result=await race([{operation:'cancel-toggle',extra},{operation:label==='scheduler'?'cancel-scheduler':'cancel-dispatch',extra}]);
 assert.deepEqual(result.outcomes,['stopped',label==='scheduler'?'scanned':'processed']);
 record(label==='scheduler'?'cancellation versus scheduler':label==='pause'?'staff pause versus dispatch':label==='committed'?'cancellation after committed dispatch':'cancellation versus dispatch',result,invoke('check-cancel',extra));
}
invoke('prepare-logout');
const logout=await race([{operation:'logout-late-rotation'},{operation:'logout-current'}]);
assert.deepEqual([...logout.outcomes].sort(),['late_rotation_refused','signed_out']);
record('late session rotation after sign-out',logout,invoke('check-logout'));

for(const label of ['reset','password','mixed','late']){
 const extra={CONCURRENCY_CASE:label};invoke('prepare-credentials',extra);
 const specifications=label==='late'?[{operation:'credential-late-login',extra},{operation:'credential-reset-after-verification',extra:{...extra,CONCURRENCY_STAFF_SLOT:'0'}}]:[0,1].map(slot=>({operation:label==='password'||(label==='mixed'&&slot===1)?'credential-password':'credential-reset',extra:{...extra,CONCURRENCY_STAFF_SLOT:String(slot)}}));
 const result=await race(specifications);
 assert.deepEqual([...result.outcomes].sort(),label==='late'?['accepted','late_session_refused']:['accepted','rejected']);
 record(label==='late'?'late verified session write after reset':label==='reset'?'competing uses of one reset token':label==='password'?'competing current-password changes':'reset versus current-password change',result,invoke('check-credentials',extra));
}
for(const label of ['same_request','changed_quote','different_keys']){
 const extra={CONCURRENCY_CASE:label};invoke('prepare-checkout',extra);
 const result=await race([0,1].map(slot=>({operation:'checkout-retry',extra:{...extra,CONCURRENCY_STAFF_SLOT:String(slot)}})));
 assert.deepEqual(result.outcomes.map(outcome=>outcome.status).sort(),label==='changed_quote'?['accepted','conflict']:['accepted','accepted']);
 assert.equal(new Set(result.outcomes.filter(outcome=>outcome.status==='accepted').map(outcome=>outcome.order)).size,1,'All accepted checkout retries must return the same order.');
 record(label==='same_request'?'concurrent identical checkout requests':label==='changed_quote'?'same checkout key with conflicting quote':'same quote with competing client keys',result,invoke('check-checkout',extra));
}
for(const label of ['refund_same','refund_limit','adjustment_same','debit_limit']){
 const extra={CONCURRENCY_CASE:label};invoke('prepare-money',extra);
 const result=await race([0,1].map(slot=>({operation:'money-action',extra:{...extra,CONCURRENCY_STAFF_SLOT:String(slot)}})));
 assert.deepEqual([...result.outcomes].sort(),label.endsWith('_same')?['accepted','accepted']:['accepted','rejected']);
 record(label==='refund_same'?'concurrent unchanged refund retries':label==='refund_limit'?'competing full refunds':label==='adjustment_same'?'concurrent unchanged wallet adjustment retries':'competing wallet debits',result,invoke('check-money',extra));
}
for(const point of ['prepared','supplier_accepted','response_received','accepted_uncommitted','accepted_committed']){
 const prepared=invoke('prepare-crash',{CONCURRENCY_CASE:point});
 const extra={CONCURRENCY_CASE:point,CONCURRENCY_NOW:prepared.clock};
 const termination=await terminateAtBoundary(point,extra);
 const afterTermination=invoke('check-crash',extra);
 const recovered=invoke('recover-crash',{...extra,CONCURRENCY_NOW:new Date(Date.parse(prepared.clock)+91000).toISOString()});
 record('native worker termination at '+point,termination,{afterTermination,...recovered});
}
report.financialReconciliation=invoke('check-final',{CONCURRENCY_NOW:finalClock});
report.completedAt=new Date().toISOString();
const reportPath=path.resolve('artifacts','concurrency-'+token+'.json');
await writeFile(reportPath,JSON.stringify(report,null,2)+'\n',{flag:'wx'});
console.log('Verified final wallet/journal reconciliation; no failed jobs. Report: '+reportPath);
