import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {launchTestBrowser,expect,browserArtifact} from './browser-runtime.mjs';

const base=process.env.NEXA_BASE_URL??'http://127.0.0.1:8000';
const boot=await (await fetch(base+'/api/v1/bootstrap')).json();
const user={id:999999,name:'Catalog sync tester',email:'sync@example.test',role:'catalog',locale:'en',status:'active'};
const supplier=(id,name,extra={})=>({id,name,enabled:true,integrated:true,configured:true,...extra});
let suppliers=[supplier(1,'Canboso'),supplier(2,'Batman'),supplier(3,'BearAI'),supplier(4,'Disabled provider',{enabled:false}),supplier(5,'Missing key',{configured:false}),supplier(6,'Pending adapter',{integrated:false})];
let reads=0,releaseFirst,holdFirst=true;
const gate=new Promise(resolve=>releaseFirst=resolve),sent=[];
const browser=await launchTestBrowser(),context=await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'}),page=await context.newPage(),errors=[];
page.on('pageerror',error=>errors.push(error.message));
try{
 await mkdir('artifacts',{recursive:true});
 await page.route('**/api/v1/**',async route=>{
  const request=route.request(),url=new URL(request.url()),endpoint=url.pathname.slice('/api/v1/'.length);
  if(endpoint==='bootstrap')return route.fulfill({json:{...boot,user,locale:'en',demo:false,sections:['products','categories','suppliers','notifications'],abilities:['products.manage','suppliers.sync'],products:[]}});
  if(endpoint==='account')return route.fulfill({json:{user,orders:[],topups:[],transactions:[],subscriptions:[],notifications:[]}});
  if(endpoint==='admin/data'){reads++;return route.fulfill({json:{products:[],page:{current_page:1,last_page:1,per_page:25,total:0},filter_options:{categories:[],brands:[],suppliers:[]}}})}
  if(endpoint==='admin/suppliers'&&request.method()==='GET')return route.fulfill({json:{suppliers,drivers:['canboso','batman','bearai']}});
  const match=endpoint.match(/^admin\/suppliers\/(\d+)\/sync$/);
  if(match&&request.method()==='POST'){
   const id=Number(match[1]);sent.push(id);assert.notEqual(request.postDataJSON()?.confirm_empty,true);
   if(id===1&&holdFirst){holdFirst=false;await gate}
   if(id===2)return route.fulfill({status:409,json:{message:'The supplier returned no products. The previous catalog was retained.',reason:'empty_catalog'}});
   return route.fulfill({json:{count:id===1?31:7}});
  }
  throw Error('Unexpected API request: '+request.method()+' '+endpoint);
 });
 await page.goto(base+'/admin/products');
 const panel=page.getByRole('region',{name:'Provider catalogs'});
 const button=panel.getByRole('button',{name:'Sync all providers',exact:true});
 await expect(button).toBeVisible();await expect(page.getByText('Canboso catalog sync',{exact:true})).toHaveCount(0);
 const initialReads=reads;
 await button.click();await expect(panel.getByRole('button',{name:'Syncing providers...',exact:true})).toBeDisabled();
 await expect(panel.locator('li')).toHaveCount(6);assert.deepEqual(sent,[1]);
 releaseFirst();
 await expect(button).toBeEnabled();assert.deepEqual(sent,[1,2,3]);
 await expect(panel.locator('li').filter({hasText:'Canboso'})).toContainText('31 products');
 await expect(panel.locator('li').filter({hasText:'BearAI'})).toContainText('7 products');
 await expect(panel.locator('li').filter({hasText:'Batman'})).toContainText('previous catalog was retained');
 await expect(panel.locator('li').filter({hasText:'Missing key'})).toContainText('Credentials not configured');
 await expect(panel.locator('li').filter({hasText:'Disabled provider'})).toContainText('Skipped');
 await expect.poll(()=>reads).toBeGreaterThan(initialReads);
 await expect(panel.getByRole('link',{name:'Manage providers'})).toHaveAttribute('href','/admin/suppliers');
 for(const width of [1440,390]){
  await page.setViewportSize({width,height:1000});
  if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1))throw Error('Catalog sync overflows at '+width);
  await panel.screenshot({path:browserArtifact('catalog-sync-'+width+'.png')});
 }
 suppliers=[];await button.click();await expect(page.getByRole('alert').filter({hasText:'No enabled, configured providers'})).toBeVisible();assert.deepEqual(sent,[1,2,3]);
 assert.deepEqual(errors,[]);
 console.log('Verified sync-all ordering, busy state, failure isolation, skipped providers, explicit empty-catalog review, product refresh, no-provider handling and desktop/mobile layouts. All supplier responses were mocked.');
}finally{releaseFirst();await context.close();await browser.close()}
