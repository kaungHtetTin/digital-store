import {launchTestBrowser,expect,browserArtifact,browserToken,observeBrowserErrors} from './browser-runtime.mjs';
import {execFileSync,spawn} from 'node:child_process';
import {mkdir,readFile,writeFile} from 'node:fs/promises';
import {createServer} from 'node:net';
import path from 'node:path';

await mkdir('artifacts',{recursive:true});const database=path.resolve('artifacts','history-ui-'+browserToken()+'.sqlite');await writeFile(database,'',{flag:'wx'});
const storage=database.replace(/\.sqlite$/,'-storage');await Promise.all(['app/private','framework/views','framework/cache/data','framework/sessions','logs'].map(folder=>mkdir(path.join(storage,folder),{recursive:true})));
const php='D:/xampp/php/php.exe',env={...process.env,APP_ENV:'testing',LARAVEL_STORAGE_PATH:storage,APP_DEBUG:'false',SHOP_DEMO:'true',DB_CONNECTION:'sqlite',DB_DATABASE:database,DB_URL:'',HISTORY_DATABASE:database,CACHE_STORE:'database',SESSION_DRIVER:'database',QUEUE_CONNECTION:'database',MAIL_MAILER:'array',BROADCAST_CONNECTION:'null',BCRYPT_ROUNDS:'4'};
execFileSync(php,['artisan','migrate','--seed','--force','--no-interaction'],{env,encoding:'utf8',windowsHide:true});
const original=await readFile('public/sw.js','utf8'),workerFile=database.replace(/\.sqlite$/,'-sw.js');await writeFile(workerFile,original,{flag:'wx'});env.PWA_WORKER_FILE=workerFile;
const port=await new Promise(resolve=>{const listener=createServer();listener.listen(0,'127.0.0.1',()=>{const port=listener.address().port;listener.close(()=>resolve(port))})}),base='http://127.0.0.1:'+port;
const startServer=()=>spawn(php,['-d','variables_order=EGPCS','-S','127.0.0.1:'+port,'-t',path.resolve('public'),path.resolve('tests/pwa-router.php')],{env,cwd:path.resolve('public'),windowsHide:true,stdio:'ignore'});
const browser=await launchTestBrowser();
let server=startServer();
const context=await browser.newContext({viewport:{width:390,height:844}}),page=await context.newPage(),errors=[];
const saveDiagnostics=await observeBrowserErrors(page,'pwa');
page.setDefaultTimeout(15000);page.on('pageerror',error=>errors.push(error.message));
async function waitForServer(){const deadline=Date.now()+15000;while(true){try{if((await fetch(base+'/up')).ok)return}catch{}if(Date.now()>deadline)throw Error('PWA server did not start');await new Promise(resolve=>setTimeout(resolve,100))}}
async function stopServer(){
 const child=server;if(child.exitCode!==null||child.signalCode!==null)return;
 let timer;const stopped=new Promise((resolve,reject)=>{child.once('close',resolve);timer=setTimeout(()=>reject(Error('The owned PWA server did not stop.')),5000)});
 try{try{execFileSync('taskkill',['/PID',String(child.pid),'/T','/F'],{windowsHide:true,stdio:'ignore'})}catch{child.kill()}await stopped}finally{clearTimeout(timer)}
}
async function restartServer(){server=startServer();await waitForServer()}
try{
 await waitForServer();
 await page.goto(base+'/login');await page.getByLabel('Email address',{exact:true}).fill('alex@nexa.test');await page.getByLabel('Password',{exact:true}).fill('NexaCustomer!2026');await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.getByRole('heading',{name:'Find your next essential'}).waitFor();
 if(await page.locator('script[src*="/@vite/client"]').count())throw Error('PWA checks require built assets, not the Vite development server.');await page.waitForFunction(()=>Boolean(navigator.serviceWorker.controller),null,{timeout:15000});
 await page.goto(base+'/chat');await page.getByRole('button',{name:'New conversation',exact:true}).click();const composer=page.getByRole('textbox',{name:'Message',exact:true}),sendMessage=page.getByRole('button',{name:'Send message',exact:true});await composer.fill('A draft prepared before disconnection');await page.getByLabel('Attach images',{exact:true}).setInputFiles('public/icon-192.png');await expect(sendMessage).toBeEnabled();
 let messagePosts=0;page.on('request',request=>{if(request.method()==='POST'&&/\/conversations\/\d+\/messages$/.test(new URL(request.url()).pathname))messagePosts++});
 await context.setOffline(true);await expect(sendMessage).toBeDisabled();await expect(page.locator('#chat-compose-help')).toHaveText('Offline. Reconnect to send.');await composer.fill('A draft edited while offline');await composer.press('Control+Enter');await page.getByRole('alert').filter({hasText:'Reconnect before sending. Your draft is kept in this tab.'}).waitFor();await expect(composer).toHaveValue('A draft edited while offline');await expect(page.getByRole('button',{name:'Remove image',exact:true})).toHaveCount(1);if(messagePosts!==0)throw Error('Offline shortcut attempted to submit a chat message');
 await context.setOffline(false);await expect(sendMessage).toBeEnabled();await page.waitForResponse(response=>/\/conversations\/\d+\/messages(?:\?|$)/.test(response.url())&&response.request().method()==='GET');await expect(composer).toHaveValue('A draft edited while offline');if(messagePosts!==0)throw Error('Reconnection automatically submitted an offline draft');await sendMessage.click();await expect(page.getByRole('article').filter({hasText:'A draft edited while offline'})).toHaveCount(1);await expect(composer).toHaveValue('');if(messagePosts!==1)throw Error('Explicit chat send did not create exactly one request');await page.reload();await expect(page.getByRole('article').filter({hasText:'A draft edited while offline'})).toHaveCount(1);const privateImage=page.getByRole('article').filter({hasText:'A draft edited while offline'}).locator('img');await expect.poll(()=>privateImage.evaluate(image=>image.complete&&image.naturalWidth>0)).toBe(true);const privateImagePath=await privateImage.getAttribute('src');if(!privateImagePath?.startsWith('/api/v1/messages/'))throw Error('Private attachment was not loaded through its protected endpoint');
 await page.goto(base+'/account');await page.getByLabel('Full name',{exact:true}).fill('Unsaved draft name');
 for(let iteration=1;iteration<=2;iteration++){
  await writeFile(workerFile,original+'\n// Update verification '+Date.now()+'-'+iteration+'\n');
  await page.evaluate(async()=>{const registration=await navigator.serviceWorker.getRegistration();await registration.update()});
  await page.getByText('A new version is ready',{exact:true}).waitFor();
  if(await page.getByLabel('Full name',{exact:true}).inputValue()!=='Unsaved draft name')throw Error('Update replaced an unsaved form before consent');
  if(iteration===1){await page.getByRole('button',{name:'Later',exact:true}).click();await page.getByText('A new version is ready',{exact:true}).waitFor({state:'hidden'})}
 }
 await page.screenshot({path:browserArtifact('pwa-update-mobile.png'),fullPage:false,animations:'disabled'});
 await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'Reload app',exact:true}).click()]);
 await page.getByRole('heading',{name:'Your account, your way'}).waitFor();
 if(await page.getByLabel('Full name',{exact:true}).inputValue()==='Unsaved draft name')throw Error('Accepted reload did not reload the document');
 const cached=await page.evaluate(async()=>{const result=[];for(const name of await caches.keys()){for(const request of await(await caches.open(name)).keys())result.push(new URL(request.url).pathname)}return result});
 if(!cached.includes('/offline.html')||cached.some(path=>!['/offline.html','/icon.svg','/icon-192.png','/icon-512.png'].includes(path)&&!path.startsWith('/build/')))throw Error('Unexpected private/navigation cache: '+JSON.stringify(cached));
 await context.setOffline(true);await page.getByText('You’re offline',{exact:true}).waitFor();
 const apiWorked=await page.evaluate(()=>fetch('/api/v1/account').then(()=>true).catch(()=>false));if(apiWorked)throw Error('Private account API was served while offline');const privateFileWorked=await page.evaluate(path=>fetch(path).then(response=>response.ok).catch(()=>false),privateImagePath);if(privateFileWorked)throw Error('Previously viewed private chat attachment was available offline');
 await stopServer();await context.setOffline(false);await page.goto(base+'/wallet');await page.getByRole('heading',{name:'You’re offline'}).waitFor();
 await restartServer();await context.setOffline(false);await page.getByRole('link',{name:'Try again'}).click();await page.getByRole('heading',{name:'Find your next essential'}).waitFor();
 await page.getByRole('button',{name:'Open menu',exact:true}).click();await page.getByRole('button',{name:'Sign out',exact:true}).click();await page.goto(base+'/register');await page.locator('.footer select').selectOption('my');await expect(page.locator('html')).toHaveAttribute('lang','my');await page.locator('input[autocomplete="name"]').fill('Myanmar unsaved draft');
 await writeFile(workerFile,original+'\n// Myanmar update verification '+Date.now()+'\n');await page.evaluate(async()=>{await(await navigator.serviceWorker.getRegistration()).update()});await page.getByText('ဗားရှင်းအသစ် အဆင်သင့်ဖြစ်ပါပြီ',{exact:true}).waitFor();await expect(page.locator('input[autocomplete="name"]')).toHaveValue('Myanmar unsaved draft');await page.screenshot({path:browserArtifact('pwa-update-myanmar-mobile.png'),fullPage:false,animations:'disabled'});if(await page.evaluate(()=>document.documentElement.scrollWidth)>390)throw Error('Myanmar update banner overflow');
 for(const viewport of [{width:320,height:568},{width:568,height:320},{width:768,height:1024},{width:1440,height:900}]){await page.setViewportSize(viewport);const bounds=await page.locator('.pwa-status').boundingBox();if(!bounds||bounds.x<0||bounds.y<0||bounds.x+bounds.width>viewport.width||bounds.y+bounds.height>viewport.height)throw Error('Myanmar update banner outside '+JSON.stringify(viewport));await expect(page.getByRole('button',{name:'အက်ပ် ပြန်ဖွင့်ရန်',exact:true})).toBeVisible()}
 await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:'နောက်မှ လုပ်ရန်',exact:true}).click();await context.setOffline(true);await page.getByText('အင်တာနက် ချိတ်ဆက်မထားပါ',{exact:true}).waitFor();await expect(page.locator('input[autocomplete="name"]')).toHaveValue('Myanmar unsaved draft');await context.setOffline(false);await page.getByText('အင်တာနက် ချိတ်ဆက်မထားပါ',{exact:true}).waitFor({state:'hidden'});
 await writeFile(workerFile,original+'\n// Myanmar accepted update '+Date.now()+'\n');await page.evaluate(async()=>{await(await navigator.serviceWorker.getRegistration()).update()});await page.getByText('ဗားရှင်းအသစ် အဆင်သင့်ဖြစ်ပါပြီ',{exact:true}).waitFor();await Promise.all([page.waitForNavigation(),page.getByRole('button',{name:'အက်ပ် ပြန်ဖွင့်ရန်',exact:true}).click()]);await expect(page.locator('html')).toHaveAttribute('lang','my');await expect(page.locator('input[autocomplete="name"]')).toHaveValue('');
 await context.setOffline(true);await stopServer();await context.setOffline(false);await page.goto(base+'/wallet');await expect(page.locator('html')).toHaveAttribute('lang','my');await page.getByRole('heading',{name:'အင်တာနက် ချိတ်ဆက်မထားပါ',exact:true}).waitFor();await page.getByRole('combobox',{name:'ဘာသာစကား',exact:true}).selectOption('en');await page.getByRole('heading',{name:'You’re offline',exact:true}).waitFor();await page.getByRole('combobox',{name:'Language',exact:true}).selectOption('my');await page.screenshot({path:browserArtifact('pwa-offline-myanmar-mobile.png'),fullPage:false,animations:'disabled'});await restartServer();await context.setOffline(false);await page.getByRole('link',{name:'ထပ်ကြိုးစားရန်',exact:true}).click();await expect(page.locator('html')).toHaveAttribute('lang','my');
 if(saveDiagnostics.domErrors.length)throw new Error('Uncaught DOM errors: '+saveDiagnostics.domErrors.map(error=>error.message).join(' | '));
if(errors.length)throw Error(errors.join('\n'));
 console.log('Verified offline chat submission/shortcut blocking, editable text/image draft preservation, no automatic send after reconnect, explicit persisted send, English/Myanmar optional PWA updates, form preservation, online recovery, localized offline fallback, network-only private APIs/files and public-only caches.');
}catch(error){await page.screenshot({path:browserArtifact('pwa-failure.png'),animations:'disabled'}).catch(()=>{});console.log(await page.evaluate(async()=>({url:location.pathname,registrations:(await navigator.serviceWorker.getRegistrations()).map(registration=>({scope:registration.scope,active:registration.active?.state,waiting:registration.waiting?.state,installing:registration.installing?.state}))})).catch(()=>({closed:true})));throw error}finally{
 await saveDiagnostics();
 await writeFile(workerFile,original);
 await context.setOffline(false);
 await page.evaluate(async()=>{for(const registration of await navigator.serviceWorker.getRegistrations())await registration.unregister()}).catch(()=>{});
 await browser.close();await stopServer();
}
