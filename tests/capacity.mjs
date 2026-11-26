import assert from 'node:assert/strict';
import {execFileSync,spawn} from 'node:child_process';
import {randomUUID} from 'node:crypto';
import {mkdir,writeFile} from 'node:fs/promises';
import path from 'node:path';

const clients=Number(process.env.NEXA_CAPACITY_CLIENTS??50);
const exposureGuards=process.env.NEXA_CAPACITY_GUARDS??'0';
assert(['0','1'].includes(exposureGuards),'NEXA_CAPACITY_GUARDS must be 0 or 1.');
assert(Number.isInteger(clients)&&clients>=1&&clients<=50,'Choose 1–50 local process clients with NEXA_CAPACITY_CLIENTS.');
await mkdir('artifacts',{recursive:true});
const token=Date.now()+'-'+randomUUID(),database=path.resolve('artifacts','concurrency-'+token+'.sqlite');
await writeFile(database,'',{flag:'wx'});
const drainSeconds=Math.max(30,Math.ceil(clients/45)*65+15);
const php=process.env.NEXA_TEST_PHP??(process.platform==='win32'?'D:/xampp/php/php.exe':'php');
const env={...process.env,APP_ENV:'testing',APP_DEBUG:'false',APP_CONFIG_CACHE:database+'.config-not-present.php',DB_CONNECTION:'sqlite',DB_DATABASE:database,DB_URL:'',SHOP_DEMO:'true',CANBOSO_BUYER_KEY:'',QUEUE_CONNECTION:'database',DB_QUEUE:'capacity',CACHE_STORE:'database',SESSION_DRIVER:'database',BROADCAST_CONNECTION:'null',MAIL_MAILER:'array',BCRYPT_ROUNDS:'4',CONCURRENCY_DATABASE:database,CONCURRENCY_GATE:'',CONCURRENCY_NOW:'',CONCURRENCY_EXPECTED_END:'',CONCURRENCY_CASE:'',CONCURRENCY_STAFF_SLOT:'',CONCURRENCY_CRASH_POINT:'',CONCURRENCY_CLIENTS:String(clients),CONCURRENCY_EXPOSURE_GUARDS:exposureGuards,CONCURRENCY_DRAIN_SECONDS:String(drainSeconds)};
const invoke=operation=>JSON.parse(execFileSync(php,['tests/concurrency-worker.php',operation],{env,encoding:'utf8',timeout:30000,windowsHide:true}));

async function burst(operation,count,deadlineSeconds=45){
 let released=false,releasedAt=0,deadlineError;
 const started=performance.now();
 const workers=Array.from({length:count},(_,slot)=>{
  let resolve,reject;
  const done=new Promise((accept,decline)=>{resolve=accept;reject=decline});
  const child=spawn(php,['tests/concurrency-worker.php',operation],{env:{...env,CONCURRENCY_GATE:'1',CONCURRENCY_STAFF_SLOT:String(slot)},windowsHide:true,stdio:['pipe','pipe','pipe']});
  const state={child,ready:false,pending:'',lines:[],stderr:'',done};
  child.stdin.on('error',()=>{});
  child.stdout.on('data',chunk=>{
   state.pending+=chunk;
   let newline;
   while((newline=state.pending.indexOf('\n'))>=0){
    const line=state.pending.slice(0,newline).trim();state.pending=state.pending.slice(newline+1);
    if(line==='READY'){
     if(state.ready){reject(Error('Duplicate capacity barrier'));continue}
     state.ready=true;
     if(workers.every(worker=>worker.ready)&&!released){released=true;releasedAt=performance.now();for(const worker of workers)worker.child.stdin.end('GO\n')}
    }else if(line)state.lines.push(line);
   }
  });
  child.stderr.on('data',chunk=>state.stderr+=chunk);
  child.on('error',reject);
  child.on('close',(code,signal)=>{
   if(deadlineError){reject(deadlineError);return}
   if(code!==0||signal||state.stderr||!state.ready||!released){reject(Error(operation+' failed: '+state.stderr+state.lines.join('\n')+' exit='+code+' signal='+signal));return}
   try{if(state.pending.trim())state.lines.push(state.pending.trim());resolve(JSON.parse(state.lines.join('\n')))}catch(error){reject(error)}
  });
  return state;
 });
 const deadline=setTimeout(()=>{deadlineError=Error('Capacity phase exceeded its '+deadlineSeconds+'-second execution deadline.');for(const worker of workers)if(worker.child.exitCode===null&&worker.child.signalCode===null)worker.child.kill()},deadlineSeconds*1000);
 try{
  const outcomes=await Promise.all(workers.map(worker=>worker.done));
  return {processes:count,distinctPids:new Set(workers.map(worker=>worker.child.pid)).size,startup_ms:releasedAt-started,execution_ms:performance.now()-releasedAt,outcomes};
 }finally{
  clearTimeout(deadline);
  for(const worker of workers)if(worker.child.exitCode===null&&worker.child.signalCode===null)worker.child.kill();
  await Promise.allSettled(workers.map(worker=>worker.done));
 }
}
function distribution(values){
 assert(values.length>0,'A latency distribution requires observations.');
 const sorted=[...values].sort((a,b)=>a-b),at=percentile=>Number(sorted[Math.max(0,Math.ceil(sorted.length*percentile)-1)].toFixed(2));
 return {samples:values.length,min_ms:Number(sorted[0].toFixed(2)),p50_ms:at(.5),p95_ms:at(.95),max_ms:Number(sorted.at(-1).toFixed(2))};
}

const report={started_at:new Date().toISOString(),environment:{platform:process.platform,architecture:process.arch,node:process.version,php:execFileSync(php,['-v'],{encoding:'utf8',windowsHide:true}).split(/\r?\n/)[0]},profile:{concurrent_clients:clients,queue_processes:Math.min(4,clients),queue_drain_deadline_seconds:drainSeconds,per_client:{account_reads:3,checkout_quotes:1,purchase_acceptances:1,chat_messages:2,synthetic_provider_budget_probes:5}},limitations:['Local application/controller operations; excludes HTTP middleware, TLS, browser rendering and network latency.','Each phase starts native PHP processes and releases its barrier only after all are ready; operation timings exclude bootstrap.','Real SQLite/WAL, database cache/queue, persistent chat, outbox and financial services. Supplier HTTP is an explicit fake; mail is array and broadcast transport is null.','Queue age uses database integer-second created_at timestamps and has up to one second measurement granularity.','The customer count is owner-confirmed; this synthetic all-at-once operation mix is not an agreed production arrival profile, fairness guarantee, deployed-host benchmark or live integration.']};
invoke('prepare');const prepared=invoke('prepare-capacity');assert.equal(prepared.clients,clients);report.profile.synthetic_exposure_policy=prepared.exposure_policy;
const submissions=await burst('capacity-client',clients);assert.equal(submissions.distinctPids,clients);
console.log('Completed '+clients+' concurrent local clients; draining durable queue.');
const deliveries=await burst('capacity-drain',Math.min(4,clients),drainSeconds+15);
console.log('Completed queue phase; measuring shared synthetic supplier budget.');
let budgetBefore=invoke('capacity-budget-state');if(budgetBefore.window_remaining_seconds>0&&budgetBefore.window_remaining_seconds<15){console.log('Waiting for the nearly expired supplier-budget window before probe measurement.');await new Promise(resolve=>setTimeout(resolve,(budgetBefore.window_remaining_seconds+1)*1000));budgetBefore=invoke('capacity-budget-state')}
const budgetStarted=performance.now(),budget=await burst('capacity-budget',clients),checked=invoke('check-capacity');
const wireRequests=deliveries.outcomes.reduce((sum,row)=>sum+row.synthetic_http_requests,0),acceptedProbes=budget.outcomes.reduce((sum,row)=>sum+row.accepted,0),deferredProbes=budget.outcomes.reduce((sum,row)=>sum+row.deferred_before_http,0);
const deferredReasons=budget.outcomes.reduce((sum,row)=>({lock_busy:sum.lock_busy+row.deferred_reasons.lock_busy,window_exhausted:sum.window_exhausted+row.deferred_reasons.window_exhausted}),{lock_busy:0,window_exhausted:0});assert.equal(deferredReasons.lock_busy+deferredReasons.window_exhausted,deferredProbes);
assert.equal(wireRequests,clients,'Each capacity order must produce one synthetic HTTP acceptance.');
assert.equal(acceptedProbes+deferredProbes,clients*5);
assert(performance.now()-budgetStarted<(budgetBefore.window_remaining_seconds||60)*1000,'Keep the probe observation within its recorded provider budget window.');
assert.equal(checked.provider_all_attempts,budgetBefore.all+acceptedProbes,'Shared counters must match the pre-probe window plus actual synthetic HTTP probes from every process.');
report.latencies={account_read:distribution(submissions.outcomes.flatMap(row=>row.read_ms)),quote:distribution(submissions.outcomes.map(row=>row.quote_ms)),purchase_acceptance:distribution(submissions.outcomes.map(row=>row.accept_ms)),chat_write:distribution(submissions.outcomes.flatMap(row=>row.chat_ms)),purchase_delivery_lag:distribution(deliveries.outcomes.flatMap(row=>row.purchase_delivery_lag_ms))};
report.phases={submissions,deliveries,budget};report.provider_budget={order_http_requests:wireRequests,probe_accepted:acceptedProbes,probe_deferred_before_http:deferredProbes,probe_deferred_reasons:deferredReasons,probe_window_before:budgetBefore,per_process:budget.outcomes,...checked};
report.financial_reconciliation=invoke('check-final');report.completed_at=new Date().toISOString();
const reportPath=path.resolve('artifacts','capacity-'+token+'.json');await writeFile(reportPath,JSON.stringify(report,null,2)+'\n',{flag:'wx'});
console.log(JSON.stringify({profile:report.profile,latencies:report.latencies,provider_budget:{...report.provider_budget,per_process:undefined},reconciliation:report.financial_reconciliation,report:reportPath},null,2));
