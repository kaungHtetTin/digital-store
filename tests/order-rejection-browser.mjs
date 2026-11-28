import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {launchTestBrowser,expect,browserArtifact} from './browser-runtime.mjs';

const base=process.env.NEXA_BASE_URL??'http://127.0.0.1:8000';
const user={id:999999,name:'Order manager',email:'admin@example.invalid',role:'super_admin',status:'active',locale:'en'};
const makeOrder=(id,total,attempts)=>({id,reference:'SYNTHETIC-'+id,product_name:'Service '+id,quantity:1,total,attempts,status:attempts?'review_required':'queued',payment_status:'reserved',fulfillment_status:'pending',provider_code:null,refunded:0,cost_mmk:null,cost_status:'unvalued',supplier_refunded_mmk:0,created_at:'2026-11-28T10:00:00Z',user:{name:'Synthetic customer'}});
const orders=[makeOrder(1,28000,0),makeOrder(2,20000,1)],requests=[],posts=[];
let lostResponse=true;
const browser=await launchTestBrowser(),context=await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'}),page=await context.newPage(),errors=[];
page.on('pageerror',error=>errors.push(error.message));
try{
 await mkdir('artifacts',{recursive:true});
 await page.route('**/api/v1/**',async route=>{
  const request=route.request(),endpoint=new URL(request.url()).pathname.slice('/api/v1/'.length);requests.push(request.method()+' '+endpoint);
  if(endpoint==='bootstrap')return route.fulfill({json:{user,csrf:'synthetic',locale:'en',sections:['orders'],abilities:['orders.manage','finance.read'],demo:true,google_enabled:false,products:[],categories:[],payment_methods:[],store:{name:'Monelix',logo_url:null,financial_maintenance:false}}});
  if(endpoint==='account')return route.fulfill({json:{user,orders:[],topups:[],transactions:[],subscriptions:[],notifications:[]}});
  if(endpoint==='admin/data')return route.fulfill({json:{orders,abilities:['orders.manage','finance.read'],page:{current_page:2,last_page:2,per_page:25,total:27},filter_options:{}}});
  if(endpoint==='admin/orders/1'&&request.method()==='POST'){
   const body=request.postDataJSON();assert.equal(body.action,'reject');posts.push(body);
   if(lostResponse){lostResponse=false;return route.abort('failed')}
   orders[0]={...orders[0],status:'rejected',payment_status:'released',fulfillment_status:'failed'};
   return route.fulfill({json:orders[0]});
  }
  if(endpoint==='admin/orders/2'&&request.method()==='POST'){
   const body=request.postDataJSON();posts.push(body);
   if(body.action==='reject'){
    assert.equal(body.evidence_reference,'SUPPLIER-TICKET-123');
    orders[1]={...orders[1],status:'processing',payment_status:'captured',provider_code:'SUPPLIER-ACCEPTED',fulfillment_status:'awaiting_supplier'};
    return route.fulfill({status:422,json:{message:'Supplier acceptance evidence exists. Reconcile the purchase before returning funds.'}});
   }
   assert.equal(body.action,'refund');assert.equal(Number(body.amount),20000);
   orders[1]={...orders[1],status:'refunded',payment_status:'refunded',refunded:20000};return route.fulfill({json:orders[1]});
  }
  if(endpoint==='admin/orders/2/supplier-events')return route.fulfill({json:{order:orders[1]}});
  throw Error('Unexpected API request: '+request.method()+' '+endpoint);
 });
 await page.goto(base+'/admin/orders?page=2');
 await page.getByRole('row').filter({hasText:'SYNTHETIC-1'}).getByRole('button',{name:'Manage',exact:true}).click();
 let dialog=page.getByRole('dialog',{name:'Order operations'});
 await expect(dialog.getByRole('heading',{name:'Reject unaccepted order'})).toBeVisible();
 await expect(dialog.getByRole('button',{name:'Reject order & return funds'})).toBeDisabled();
 await dialog.getByLabel('Rejection reason',{exact:true}).fill('Supplier cannot accept the purchase.');
 await dialog.getByLabel('Your administrator password',{exact:true}).fill('SYNTHETIC-ADMIN-PASSWORD');
 await dialog.getByRole('checkbox',{name:'I confirm the supplier has not accepted or charged this order.'}).check();
 await page.setViewportSize({width:390,height:900});
 await dialog.screenshot({path:browserArtifact('order-rejection-mobile.png')});
 await dialog.getByRole('button',{name:'Reject order & return funds'}).click();
 await expect(dialog.getByRole('button',{name:'Retry same request',exact:true})).toBeVisible();
 await expect(dialog.getByLabel('Rejection reason',{exact:true})).toBeDisabled();
 await dialog.getByRole('button',{name:'Close dialog',exact:true}).click();
 await page.getByRole('button',{name:/Resume order rejection/}).click();
 dialog=page.getByRole('dialog',{name:'Order operations'});
 await expect(dialog.getByLabel('Your administrator password',{exact:true})).toHaveValue('');
 await dialog.getByLabel('Your administrator password',{exact:true}).fill('SYNTHETIC-ADMIN-PASSWORD');
 const readsBeforeRetry=requests.filter(value=>value.startsWith('GET ')).length;
 await dialog.getByRole('button',{name:'Retry same request',exact:true}).click();
 await expect(dialog.getByRole('heading',{name:'Reject unaccepted order'})).toHaveCount(0);
 assert.equal(posts[0].client_key,posts[1].client_key);assert.equal(posts[0].reason,posts[1].reason);
 assert.equal(requests.filter(value=>value.startsWith('GET ')).length,readsBeforeRetry);
 assert(page.url().endsWith('?page=2'));
 await dialog.getByRole('button',{name:'Close dialog',exact:true}).click();
 await page.getByRole('row').filter({hasText:'SYNTHETIC-2'}).getByRole('button',{name:'Manage',exact:true}).click();
 dialog=page.getByRole('dialog',{name:'Order operations'});
 await dialog.getByLabel('Rejection reason',{exact:true}).fill('Supplier confirmed no acceptance.');
 await dialog.getByLabel('Your administrator password',{exact:true}).fill('SYNTHETIC-ADMIN-PASSWORD');
 await dialog.getByRole('checkbox',{name:'I confirm the supplier has not accepted or charged this order.'}).check();
 await expect(dialog.getByRole('button',{name:'Reject order & return funds'})).toBeDisabled();
 await dialog.getByLabel('Supplier non-acceptance evidence',{exact:true}).fill('SUPPLIER-TICKET-123');
 await dialog.getByRole('button',{name:'Reject order & return funds'}).click();
 await expect(dialog.getByRole('heading',{name:'Reject unaccepted order'})).toHaveCount(0);
 await expect(dialog.getByRole('heading',{name:'Refund to customer wallet'})).toBeVisible();
 await dialog.getByLabel('Refund amount MMK',{exact:true}).fill('20000');
 await dialog.getByLabel('Refund reason',{exact:true}).fill('Refund after supplier acceptance review.');
 await dialog.getByRole('button',{name:'Refund to customer wallet',exact:true}).click();
 await expect(page.getByRole('dialog')).toHaveCount(0);
 await expect(page.getByRole('row').filter({hasText:'SYNTHETIC-2'})).toContainText(/refunded/i);
 assert.deepEqual(errors,[]);
 console.log('Verified rejection form, explicit confirmation, mobile layout, unknown-response retry with original key, password cleared on close, row-only updates, dispatched evidence, acceptance conflict refresh, and existing refund flow. All financial responses were mocked.');
}finally{await context.close();await browser.close()}
