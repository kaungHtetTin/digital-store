import {chromium,expect} from '@playwright/test';
import {execFileSync,spawn} from 'node:child_process';
import {mkdir,writeFile} from 'node:fs/promises';
import {createServer} from 'node:net';
import path from 'node:path';

await mkdir('artifacts',{recursive:true});const database=path.resolve('artifacts','history-ui-'+Date.now()+'.sqlite');await writeFile(database,'',{flag:'wx'});
const storage=database.replace(/\.sqlite$/,'-storage');await Promise.all(['app/private','framework/views','framework/cache/data','framework/sessions','logs'].map(folder=>mkdir(path.join(storage,folder),{recursive:true})));
const php='D:/xampp/php/php.exe',env={...process.env,APP_ENV:'testing',LARAVEL_STORAGE_PATH:storage,APP_DEBUG:'false',SHOP_DEMO:'true',DB_CONNECTION:'sqlite',DB_DATABASE:database,DB_URL:'',HISTORY_DATABASE:database,CACHE_STORE:'database',SESSION_DRIVER:'database',QUEUE_CONNECTION:'database',MAIL_MAILER:'array',BROADCAST_CONNECTION:'null',BCRYPT_ROUNDS:'4'};
const fixture=JSON.parse(execFileSync(php,['tests/upload-browser-fixture.php'],{env,encoding:'utf8'}));
const port=await new Promise(resolve=>{const listener=createServer();listener.listen(0,'127.0.0.1',()=>{const port=listener.address().port;listener.close(()=>resolve(port))})}),base='http://127.0.0.1:'+port;
const server=spawn(php,['-d','variables_order=EGPCS','-S','127.0.0.1:'+port,'-t',path.resolve('public'),path.resolve('vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')],{env,cwd:path.resolve('public'),windowsHide:true,stdio:'ignore'});
const browser=await chromium.launch({executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',headless:true});
const errors=[];
async function login(page,email='alex@nexa.test',password='NexaCustomer!2026'){
 await page.goto(base+'/login');await page.getByLabel('Email address',{exact:true}).fill(email);await page.getByLabel('Password',{exact:true}).fill(password);await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.getByRole('heading',{name:'Find your next essential'}).waitFor();
}
try{
 const deadline=Date.now()+15000;while(true){try{if((await fetch(base+'/up')).ok)break}catch{}if(Date.now()>deadline)throw Error('Session server did not start');await new Promise(resolve=>setTimeout(resolve,100))}
 for(const fallback of [false,true]){
  const context=await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'});
  if(fallback)await context.addInitScript(()=>{window.BroadcastChannel=undefined});
  const a=await context.newPage(),b=await context.newPage();for(const page of [a,b]){page.setDefaultTimeout(15000);page.on('pageerror',error=>errors.push(error.message))}
  await login(a);await b.goto(base+'/orders');await b.getByRole('heading',{name:'My orders',exact:true}).waitFor();await b.getByRole('link',{name:'View details',exact:true}).first().click();await b.getByRole('button',{name:'Reveal private delivery details',exact:true}).click();await expect(b.getByRole('dialog')).toContainText('HISTORY-SECRET-60');
  let release,accepted;const gate=new Promise(resolve=>release=resolve),received=new Promise(resolve=>accepted=resolve);
  await a.route('**/api/v1/auth/logout',async route=>{const response=await route.fetch();accepted();await gate;await route.fulfill({response})});
  await a.getByRole('button',{name:'Sign out',exact:true}).click();await received;
  await expect(b.getByRole('dialog')).toHaveCount(0);await expect(b.locator('body')).not.toContainText('HISTORY-SECRET-60');await expect(b.locator('.profile-chip')).toHaveCount(0);
  release();await a.getByRole('link',{name:'Sign in',exact:true}).first().waitFor();await b.getByRole('heading',{name:'Your workspace is waiting',exact:true}).waitFor();await a.unroute('**/api/v1/auth/logout');
  await login(a,'admin@nexa.test','NexaAdmin!2026');await expect(b.locator('.profile-chip')).toContainText('Admin');await expect(b.locator('body')).not.toContainText('HISTORY-SECRET-60');
  if(await b.evaluate(()=>localStorage.getItem('nexa-session-signal'))!==null)throw Error('Transient session signal was persisted');
  // Cookie changes made outside the client signal still cannot apply a stale form.
  await b.goto(base+'/account');await b.getByRole('button',{name:'View active sessions',exact:true}).waitFor();
  const state=await(await context.request.get(base+'/api/v1/bootstrap')).json();const response=await context.request.post(base+'/api/v1/auth/login',{headers:{'X-CSRF-TOKEN':state.csrf,Accept:'application/json'},data:{email:'alex@nexa.test',password:'NexaCustomer!2026'}});if(!response.ok())throw Error('Controlled cookie switch failed');
  const rejected=b.waitForResponse(response=>response.url().endsWith('/api/v1/me/sessions'));await b.getByRole('button',{name:'View active sessions',exact:true}).click();if((await rejected).status()!==409)throw Error('Stale account read was accepted');await expect(b.locator('.profile-chip')).toContainText('Alex Morgan');
  // Full-document history restores must rebootstrap rather than revive a private React tree.
  await b.evaluate(()=>{window.__oldDocument=true;window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true}))});await expect(b.locator('#root')).toBeHidden();
  await Promise.all([b.waitForNavigation(),b.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})))]);await expect(b.locator('.profile-chip')).toContainText('Alex Morgan');if(await b.evaluate(()=>window.__oldDocument))throw Error('A restored private document was reused');
  await b.goto('about:blank');await a.reload();await a.locator('.profile-chip').waitFor();await a.getByRole('button',{name:'Sign out',exact:true}).click();await a.getByRole('link',{name:'Sign in',exact:true}).first().waitFor();await b.goBack();await b.getByRole('heading',{name:'Your workspace is waiting',exact:true}).waitFor();await expect(b.locator('.profile-chip')).toHaveCount(0);
  // Losing the sending tab must stay closed until a manual recheck or a real end signal.
  await b.clock.install();await a.evaluate(()=>{const payload=JSON.stringify({v:1,id:'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa',phase:'start'});localStorage.setItem('nexa-session-signal',payload);localStorage.removeItem('nexa-session-signal')});await expect(b.locator('.app-shell')).toHaveCount(0);await b.clock.fastForward(31000);await expect(b.locator('body')).toContainText('A session change could not be confirmed.');await expect(b.locator('.app-shell')).toHaveCount(0);
  await context.close();
 }
 const authorizing=await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'}),otherDevice=await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'});
 const current=await authorizing.newPage(),other=await otherDevice.newPage();for(const page of [current,other]){page.setDefaultTimeout(15000);page.on('pageerror',error=>errors.push(error.message))}
 await login(current);await login(other);await current.goto(base+'/account');await other.goto(base+'/account');await other.getByRole('button',{name:'View active sessions',exact:true}).waitFor();
 await current.getByLabel('Current password',{exact:true}).fill('NexaCustomer!2026');await current.getByLabel('New password',{exact:true}).fill('SessionBrowserChange!2026');await current.getByRole('button',{name:'Update password',exact:true}).click();await expect(current.getByLabel('New password',{exact:true})).toHaveValue('');await current.getByRole('button',{name:'View active sessions',exact:true}).click();await expect(current.locator('.session-list')).toContainText('This session');
 const revoked=other.waitForResponse(response=>response.url().endsWith('/api/v1/me/sessions'));await other.getByRole('button',{name:'View active sessions',exact:true}).click();if((await revoked).status()!==401)throw Error('A separate-device session survived password change');await other.getByRole('heading',{name:'Your workspace is waiting',exact:true}).waitFor();await expect(other.locator('.profile-chip')).toHaveCount(0);
 await current.getByRole('button',{name:'Sign out other sessions',exact:true}).click();await current.getByRole('button',{name:'View active sessions',exact:true}).click();await expect(current.locator('.session-list')).toContainText('This session');
 await current.getByLabel('Current password',{exact:true}).fill('SessionBrowserChange!2026');await current.getByLabel('New password',{exact:true}).fill('NexaCustomer!2026');await current.getByRole('button',{name:'Update password',exact:true}).click();await expect(current.getByLabel('New password',{exact:true})).toHaveValue('');await login(other);await current.reload();await current.locator('.profile-chip').waitFor();await current.getByRole('button',{name:'Sign out',exact:true}).click();await current.getByRole('link',{name:'Sign in',exact:true}).first().waitFor();await other.goto(base+'/account');await other.getByRole('button',{name:'View active sessions',exact:true}).click();await expect(other.locator('.session-list')).toContainText('This session');await authorizing.close();await otherDevice.close();
 if(errors.length)throw Error(errors.join('\n'));console.log('Verified shared-cookie cross-tab clearing before logout confirmation, native channel/storage fallback, account switch and stale-context rejection, transient public signals, history reload, orphan-signal fail-closed behavior and separate-device password revocation, current-session preservation and ordinary sign-out preserving the other device.');
}catch(error){for(const [i,context] of browser.contexts().entries())for(const [j,page] of context.pages().entries()){await page.screenshot({path:`artifacts/session-failure-${i}-${j}.png`,fullPage:true}).catch(()=>{});console.log({i,j,url:page.url(),heading:await page.locator('h1,h2').allTextContents(),errors})}throw error}finally{await browser.close();if(server.exitCode===null){try{execFileSync('taskkill',['/PID',String(server.pid),'/T','/F'],{windowsHide:true,stdio:'ignore'})}catch{server.kill()}}}
