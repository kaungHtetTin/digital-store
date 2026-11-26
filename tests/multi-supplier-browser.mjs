import {launchTestBrowser,expect,browserArtifact,browserToken} from './browser-runtime.mjs';
import {execFileSync,spawn} from 'node:child_process';
import {mkdir,writeFile} from 'node:fs/promises';
import {createServer} from 'node:net';
import path from 'node:path';

await mkdir('artifacts',{recursive:true});
const database=path.resolve('artifacts','history-ui-'+browserToken()+'.sqlite');await writeFile(database,'',{flag:'wx'});
const storage=database.replace(/\.sqlite$/,'-storage');await Promise.all(['app/private','framework/views','framework/cache/data','framework/sessions','logs'].map(folder=>mkdir(path.join(storage,folder),{recursive:true})));
const php='D:/xampp/php/php.exe',env={...process.env,APP_ENV:'testing',APP_DEBUG:'false',LARAVEL_STORAGE_PATH:storage,SHOP_DEMO:'true',INITIAL_ADMIN_EMAIL:'',INITIAL_ADMIN_PASSWORD:'',DB_CONNECTION:'sqlite',DB_DATABASE:database,DB_URL:'',HISTORY_DATABASE:database,CACHE_STORE:'database',SESSION_DRIVER:'database',QUEUE_CONNECTION:'database',MAIL_MAILER:'array',BROADCAST_CONNECTION:'null',BCRYPT_ROUNDS:'4'};
execFileSync(php,['tests/history-browser-fixture.php'],{env,encoding:'utf8',windowsHide:true});
const port=await new Promise(resolve=>{const listener=createServer();listener.listen(0,'127.0.0.1',()=>{const port=listener.address().port;listener.close(()=>resolve(port))})}),base='http://127.0.0.1:'+port;
const server=spawn(php,['artisan','serve','--host=127.0.0.1','--port='+port,'--no-reload'],{env,windowsHide:true,stdio:'ignore'});
const browser=await launchTestBrowser(),page=await browser.newPage({viewport:{width:1440,height:900},serviceWorkers:'block'}),errors=[];
page.setDefaultTimeout(15000);page.on('pageerror',error=>errors.push(error.message));
try{
 const deadline=Date.now()+15000;while(true){try{if((await fetch(base+'/up')).ok)break}catch{}if(Date.now()>deadline)throw Error('Supplier fixture server did not start');await new Promise(resolve=>setTimeout(resolve,100))}
 await page.goto(base+'/admin/login');await page.getByLabel('Email address',{exact:true}).fill('admin@nexa.test');await page.getByLabel('Password',{exact:true}).fill('NexaAdmin!2026');await page.getByRole('button',{name:'Sign in to admin',exact:true}).click();await page.waitForURL(base+'/admin');
 await page.goto(base+'/admin/suppliers');await page.getByRole('heading',{name:'Service providers',exact:true}).waitFor();
 await page.getByRole('button',{name:'Add provider',exact:true}).click();let dialog=page.getByRole('dialog');await dialog.getByLabel('Provider name',{exact:true}).fill('Future API provider');await dialog.getByLabel('Provider code',{exact:true}).fill('future-api');await dialog.getByLabel('Replace API key',{exact:true}).fill('ISOLATED-TEST-PRIVATE-KEY');await expect(dialog.getByLabel('Enable provider',{exact:true})).toBeDisabled();await dialog.getByRole('button',{name:'Save provider',exact:true}).click();await dialog.waitFor({state:'hidden'});
 const providerRow=page.getByRole('row').filter({hasText:'Future API provider'});await expect(providerRow).toContainText('Awaiting integration');await expect(providerRow.getByRole('button',{name:'Sync catalog',exact:true})).toBeDisabled();await providerRow.getByRole('button',{name:'Edit provider',exact:true}).click();dialog=page.getByRole('dialog');await expect(dialog.getByLabel('Replace API key',{exact:true})).toHaveValue('');await dialog.getByRole('button',{name:'Close dialog',exact:true}).click();
 await page.screenshot({path:browserArtifact('multi-suppliers-desktop.png'),animations:'disabled'});
 await page.goto(base+'/admin/products');await page.getByRole('heading',{name:'Products',exact:true}).waitFor();
 const productRow=()=>page.getByRole('row').filter({has:page.getByText('ChatGPT Plus',{exact:true})});await productRow().getByRole('button',{name:'Edit product',exact:true}).click();dialog=page.getByRole('dialog');await dialog.locator('.product-sources summary').click();const sources=dialog.locator('.product-sources');await sources.getByText('Default source',{exact:true}).waitFor();
 await sources.locator('.source-item').filter({hasText:'Gemini Advanced'}).getByRole('button',{name:'Link source',exact:true}).click();
 const linked=sources.locator('.source-list').first().locator('.source-item').filter({hasText:'Gemini Advanced'});await linked.getByRole('button',{name:'Set default',exact:true}).click();await dialog.waitFor({state:'hidden'});await expect(productRow()).toContainText(/draft/i);
 await productRow().getByRole('button',{name:'Edit product',exact:true}).click();dialog=page.getByRole('dialog');await expect(dialog.getByLabel('Publish in storefront',{exact:true})).not.toBeChecked();await dialog.locator('.product-sources summary').click();await expect(dialog.locator('.source-list').first().locator('.source-item').filter({hasText:'Gemini Advanced'})).toContainText('Default source');await dialog.getByRole('button',{name:'Close dialog',exact:true}).click();
 await page.goto(base+'/admin/suppliers');await page.getByRole('heading',{name:'Service providers',exact:true}).waitFor();await page.setViewportSize({width:390,height:844});await page.evaluate(()=>new Promise(requestAnimationFrame));if(await page.evaluate(()=>document.documentElement.scrollWidth)>390)throw Error('Provider page overflows mobile');await page.screenshot({path:browserArtifact('multi-suppliers-mobile.png'),animations:'disabled'});
 await page.getByRole('button',{name:'Use dark theme',exact:true}).click();await page.screenshot({path:browserArtifact('multi-suppliers-dark.png'),animations:'disabled'});
 if(errors.length)throw Error(errors.join('\n'));console.log('Verified provider management, encrypted-key redaction, pending integration controls, source mapping, explicit re-publishing and responsive light/dark layouts.');
}catch(error){await page.screenshot({path:browserArtifact('multi-suppliers-failure.png'),fullPage:true}).catch(()=>{});throw error}finally{await browser.close();if(server.exitCode===null){try{execFileSync('taskkill',['/PID',String(server.pid),'/T','/F'],{windowsHide:true,stdio:'ignore'})}catch{server.kill()}}}
