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
const browser=await chromium.launch({executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',headless:true}),page=await browser.newPage({viewport:{width:1440,height:1000},serviceWorkers:'block'});
const failures=[],skipped=[],measurements=[],errors=[];page.on('pageerror',error=>errors.push(error.message));page.setDefaultTimeout(15000);
async function capture(file){await page.mouse.move(0,0);await page.evaluate(()=>{document.activeElement?.blur();window.scrollTo({top:0,behavior:'instant'})});await expect.poll(()=>page.evaluate(()=>window.scrollY)).toBe(0);await page.screenshot({path:file,fullPage:true,animations:'disabled'})}
async function audit(route,theme,hover=false){
 await page.goto(base+route);await page.locator('.app-shell').waitFor();await expect(page.locator('.page-content .loading')).toHaveCount(0);if(route.startsWith('/admin'))await page.locator('.panel').first().waitFor();if(['/orders','/admin/products','/admin/topups','/admin/users','/admin/ledger'].includes(route))await page.locator('tbody tr').first().waitFor();
 await page.evaluate(theme=>{document.documentElement.dataset.theme=theme;localStorage.setItem('nexa-theme',theme)},theme);if(hover)await page.locator('.product-card').first().hover();
 const result=await page.evaluate(()=>{
  const failures=[],skipped=[];let checked=0,fields=0;
  const rgba=value=>{const n=value.match(/[\d.]+/g)?.map(Number);return n&&n.length>=3?[n[0]*(value.startsWith('color(srgb ')?255:1),n[1]*(value.startsWith('color(srgb ')?255:1),n[2]*(value.startsWith('color(srgb ')?255:1),n[3]??1]:null};
  const blend=(front,back)=>front.slice(0,3).map((n,i)=>n*front[3]+back[i]*(1-front[3]));
  const lum=color=>color.map(n=>{n/=255;return n<=.04045?n/12.92:Math.pow((n+.055)/1.055,2.4)}).reduce((n,v,i)=>n+v*[.2126,.7152,.0722][i],0);
  const elements=[...document.querySelectorAll('body *')].filter(element=>[...element.childNodes].some(node=>node.nodeType===Node.TEXT_NODE&&node.textContent.trim())||element.matches('input,textarea,select,.catalog-search,.composer-row,.upload-zone,.card-open'));
  for(const element of elements){
   const rect=element.getBoundingClientRect(),style=getComputedStyle(element);if(!rect.width||!rect.height||style.visibility!=='visible'||element.closest('[hidden],[aria-hidden="true"],:disabled,svg,option'))continue;
   let current=element,background=[255,255,255],layers=[],unsupported=false;
   while(current){const css=getComputedStyle(current);if(Number(css.opacity)<1||(css.backgroundImage!=='none'&&!current.matches('select'))){unsupported=true;break}const color=rgba(css.backgroundColor);if(color){layers.push(color);if(color[3]===1)break}current=current.parentElement}
   const selector=element.tagName.toLowerCase()+'.'+[...element.classList].join('.');if(unsupported){skipped.push(selector);continue}
   for(const color of layers.reverse())background=blend(color,background);
   const foreground=rgba(style.color);if(!foreground)continue;checked++;const color=blend(foreground,background),a=lum(color),b=lum(background),ratio=(Math.max(a,b)+.05)/(Math.min(a,b)+.05),large=parseFloat(style.fontSize)>=24||(parseFloat(style.fontSize)>=18.66&&parseInt(style.fontWeight)>=700),required=large||element.matches('.card-open')?3:4.5;
   if(ratio+0.005<required)failures.push({selector,foreground:style.color,background:background.map(Math.round),ratio:Number(ratio.toFixed(2)),required});
   if(element.matches('input:not([type=checkbox]):not([type=radio]),textarea,select,.catalog-search,.composer-row,.upload-zone')&&parseFloat(style.borderTopWidth)>0){
    fields++;const border=rgba(style.borderTopColor);if(border){const borderLum=lum(blend(border,background)),borderRatio=(Math.max(borderLum,b)+.05)/(Math.min(borderLum,b)+.05);if(borderRatio<3)failures.push({selector,kind:'field-boundary',ratio:Number(borderRatio.toFixed(2)),required:3})}
   }
   if(element.matches('input,textarea')&&element.getAttribute('placeholder')){
    const placeholder=rgba(getComputedStyle(element,'::placeholder').color);if(placeholder){const placeholderLum=lum(blend(placeholder,background)),placeholderRatio=(Math.max(placeholderLum,b)+.05)/(Math.min(placeholderLum,b)+.05);if(placeholderRatio<4.5)failures.push({selector,kind:'placeholder',ratio:Number(placeholderRatio.toFixed(2)),required:4.5})}
   }

  }
  return {failures,skipped,checked,fields};
 });
 if(result.checked<10)throw Error('Insufficient rendered elements for '+route);measurements.push({route,theme,state:hover?'hover':'default',checked:result.checked,fields:result.fields});failures.push(...result.failures.map(failure=>({route,theme,...failure})));skipped.push({route,theme,count:result.skipped.length});
}
async function touchAudit(route){
 await page.setViewportSize({width:320,height:800});await page.goto(base+route);await page.locator('.app-shell').waitFor();await expect(page.locator('.page-content .loading')).toHaveCount(0);if(route.startsWith('/admin'))await page.locator('.panel').first().waitFor();
 const targets=await page.evaluate(()=>[...document.querySelectorAll('button,a.button,a.text-button,a.card-open,input:not([type=hidden]),textarea,select')].flatMap(element=>{
  let target=element;if(element.matches('[type=checkbox],[type=radio]'))target=element.closest('label')??element;
  const rect=target.getBoundingClientRect(),css=getComputedStyle(target);if(!rect.width||!rect.height||css.visibility!=='visible'||target.closest('[hidden],:disabled'))return [];
  if(rect.width>=43.99&&rect.height>=43.99)return [];
  return [{selector:element.tagName.toLowerCase()+'.'+[...element.classList].join('.'),width:Math.round(rect.width),height:Math.round(rect.height)}];
 }));
 failures.push(...targets.map(target=>({route,theme:'touch-320',...target})));
 if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1))failures.push({route,theme:'touch-320',overflow:true});
}
try{
 const deadline=Date.now()+15000;while(true){try{if((await fetch(base+'/up')).ok)break}catch{}if(Date.now()>deadline)throw Error('Contrast server did not start');await new Promise(resolve=>setTimeout(resolve,100))}
 for(const theme of ['light','dark'])for(const route of ['/login','/register','/forgot-password'])await audit(route,theme);for(const route of ['/login','/register','/forgot-password'])await touchAudit(route);await page.setViewportSize({width:1440,height:1000});
 await page.goto(base+'/login');await page.getByLabel('Email address',{exact:true}).fill('alex@nexa.test');await page.getByLabel('Password',{exact:true}).fill('NexaCustomer!2026');await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.locator('.profile-chip').waitFor();
 for(const theme of ['light','dark']){for(const route of ['/','/wallet','/orders','/subscriptions','/chat','/account'])await audit(route,theme);await audit('/',theme,true);await capture(`artifacts/contrast-customer-${theme}.png`)}
 for(const route of ['/','/wallet','/orders','/subscriptions','/chat','/account'])await touchAudit(route);await capture('artifacts/contrast-mobile-account.png');await page.setViewportSize({width:1440,height:1000});
 await page.goto(base+'/login');await page.getByLabel('Email address',{exact:true}).fill('admin@nexa.test');await page.getByLabel('Password',{exact:true}).fill('NexaAdmin!2026');await page.getByRole('button',{name:'Sign in',exact:true}).click();await expect(page.locator('.profile-chip')).toContainText('Admin');
 for(const theme of ['light','dark'])for(const route of ['/admin','/admin/products','/admin/topups','/admin/users','/admin/ledger','/admin/reports','/admin/payments','/admin/settings'])await audit(route,theme);
 for(const route of ['/admin','/admin/products','/admin/topups','/admin/users','/admin/ledger','/admin/reports','/admin/payments','/admin/settings'])await touchAudit(route);await capture('artifacts/contrast-mobile-admin.png');
 await writeFile('artifacts/contrast-audit.json',JSON.stringify({measurements,failures,skipped,errors},null,2));
 const unique=[...new Map(failures.map(failure=>[JSON.stringify([failure.theme,failure.selector,failure.foreground,failure.background,failure.width,failure.height,failure.kind]),failure])).values()];if(unique.length)console.log(JSON.stringify(unique,null,2));if(errors.length)throw Error(errors.join('\n'));if(failures.length)throw Error('Rendered contrast/target/reflow failures: '+failures.length);console.log('Rendered text, placeholder and field-boundary contrast passed across guest/customer/admin routes in light/dark themes; sampled controls meet 44px at 320px with no page overflow. Gradient/opacity cases remain explicit manual checks.');
}finally{await browser.close();if(server.exitCode===null){try{execFileSync('taskkill',['/PID',String(server.pid),'/T','/F'],{windowsHide:true,stdio:'ignore'})}catch{server.kill()}}}
