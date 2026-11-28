import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {launchTestBrowser,expect,browserArtifact} from './browser-runtime.mjs';

const base=process.env.NEXA_BASE_URL??'http://127.0.0.1:8000',boot=await(await fetch(base+'/api/v1/bootstrap')).json();
const user={id:999999,name:'Catalog tester',email:'catalog@example.test',role:'catalog',locale:'en',status:'active'};
const product=(id,name)=>({id,name,slug:'code-'+id,description:'Code description',category:'Digital services',brand:'Example',type:'digital_item',duration:'See product description',price:20000,published:false,featured:false,subscribable:false,requirements:{},stock:10,native_amount:'5',native_currency:'USDT',supplier_name:'BearAI',retail_summary:{price:20000,uses_variants:false,duration:'See product description'},pricing_summary:{estimated_cost_mmk:15000,fx_rate:'3000',profit_mmk:5000,margin_percent:'25.00',markup_percent:'33.33',minimum_margin_percent:4,status:'meets_minimum'}});
const products=[product(101,'First code'),product(102,'Another code')],requests=[],patches=[];
let releaseFirst,holdFirst=true,failNext=false,unconfirmedNext=false;
const gate=new Promise(resolve=>releaseFirst=resolve);
const browser=await launchTestBrowser(),context=await browser.newContext({viewport:{width:1440,height:760},serviceWorkers:'block'}),page=await context.newPage(),errors=[];
page.on('pageerror',error=>errors.push(error.message));
try{
 await mkdir('artifacts',{recursive:true});
 await page.route('**/api/v1/**',async route=>{
  const request=route.request(),url=new URL(request.url()),endpoint=url.pathname.slice('/api/v1/'.length);requests.push(request.method()+' '+endpoint);
  if(endpoint==='bootstrap')return route.fulfill({json:{...boot,user,locale:'en',sections:['products'],abilities:['products.manage'],products:[]}});
  if(endpoint==='account')return route.fulfill({json:{user,orders:[],topups:[],transactions:[],subscriptions:[],notifications:[]}});
  if(endpoint==='admin/data')return route.fulfill({json:{products,abilities:['products.manage'],page:{current_page:3,last_page:3,per_page:25,total:52},filter_options:{categories:['Digital services'],brands:['Example'],suppliers:[]}}});
  if(endpoint==='admin/products/101/publication'&&request.method()==='PATCH'){
   const body=request.postDataJSON();assert.deepEqual(Object.keys(body),['published']);patches.push(body);
   if(holdFirst){holdFirst=false;await gate}
   if(failNext){failNext=false;return route.fulfill({status:422,json:{message:'Configure a retail price before publishing.'}})}
   if(unconfirmedNext){unconfirmedNext=false;return route.fulfill({json:{id:999,published:body.published}})}
   products[0].published=body.published;return route.fulfill({json:{id:101,published:body.published,updated_at:new Date().toISOString()}});
  }
  throw Error('Unexpected API request: '+request.method()+' '+endpoint);
 });
 await page.goto(base+'/admin/products?page=3&search=code&currency=USDT');
 const table=page.getByRole('region',{name:'Products',exact:true}),first=table.getByRole('row').filter({hasText:'First code'}),other=table.getByRole('row').filter({hasText:'Another code'}),toggle=first.getByRole('switch');
 await expect(toggle).toHaveAttribute('aria-checked','false');
 await expect(table.locator('thead th').first()).toHaveText('Publish');
 await expect(table.locator('thead th').last()).toHaveText('Estimated margin');
 assert((await table.locator('thead th').last().boundingBox()).width>=290);
 const otherNode=await other.elementHandle();
 await toggle.scrollIntoViewIfNeeded();
 const before={url:page.url(),scroll:await page.evaluate(()=>scrollY),left:await table.evaluate(el=>el.scrollLeft),requests:requests.length};
 await toggle.click();await expect(toggle).toBeDisabled();await expect(other.getByRole('switch')).toBeEnabled();assert.equal(patches.length,1);assert.deepEqual(patches[0],{published:true});
 releaseFirst();
 await expect(toggle).toHaveAttribute('aria-checked','true');await expect(toggle).toBeEnabled();
 assert.equal(page.url(),before.url);assert.equal(await page.evaluate(()=>scrollY),before.scroll);assert.equal(await table.evaluate(el=>el.scrollLeft),before.left);
 assert.equal(requests.length,before.requests+1);assert(await otherNode.evaluate(el=>el.isConnected));await expect(other.getByRole('switch')).toHaveAttribute('aria-checked','false');
 await toggle.focus();await page.keyboard.press('Space');await expect(toggle).toHaveAttribute('aria-checked','false');assert.deepEqual(patches[1],{published:false});
 failNext=true;await toggle.click();await expect(page.getByRole('alert').filter({hasText:'Configure a retail price'})).toBeVisible();await expect(toggle).toHaveAttribute('aria-checked','false');await expect(toggle).toBeEnabled();
 unconfirmedNext=true;await toggle.click();await expect(page.getByRole('alert').filter({hasText:'The publication change was not confirmed'})).toBeVisible();await expect(toggle).toHaveAttribute('aria-checked','false');
 assert(requests.slice(before.requests).every(request=>request==='PATCH admin/products/101/publication'));
 for(const width of [1440,390]){
  await page.setViewportSize({width,height:900});await table.evaluate(el=>el.scrollLeft=el.scrollWidth);
  if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1))throw Error('Products page overflows at '+width);
  await table.screenshot({path:browserArtifact('product-publication-'+width+'.png')});
 }
 assert.deepEqual(errors,[]);
 console.log('Verified last margin column with 290px width, row-only publication patches, no refresh requests, busy and failure states, keyboard toggle, preserved filters/page/scroll and unchanged other-row DOM. Supplier/product writes were mocked.');
}finally{releaseFirst();await context.close();await browser.close()}
