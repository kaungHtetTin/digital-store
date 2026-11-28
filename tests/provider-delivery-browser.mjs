import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {launchTestBrowser,expect,browserArtifact} from './browser-runtime.mjs';

const base=process.env.NEXA_BASE_URL??'http://127.0.0.1:8000';
const user={id:999999,name:'Delivery tester',email:'customer@example.invalid',role:'customer',status:'active',locale:'en',balance:150000,reserved:0};
const product=(id,type,requirements={})=>({id,type,requirements,name:'Service '+id,slug:'service-'+id,category:'Digital services',brand:'Example',description:'Service description',price:20000,stock:10,duration:'1 month',subscribable:false,retail_summary:{price:20000,uses_variants:false,duration:'1 month'}});
const products=[product(1,'account'),product(2,'slot',{customerEmail:true,quantityFixed:1}),product(3,'upgrade_account',{customerAccounts:true}),product(4,'digital_item',{activationIdentifier:true,quantityFixed:1}),product(5,'digital_item',{digitalDelivery:true,minQuantity:2,maxQuantity:5,purchaseTerms:'Synthetic purchase terms',activationUrl:'https://activate.example/test'})];
products[0].description='Terms and delivery\r\n\r\n1. Activation guidelines\r\n\r\n\u2022 Follow the supplied instructions\r\n\u2022 Keep your delivery details private\r\n\r\nActivation website:\r\nhttps://activate.example/instructions.\r\n\r\n<script>window.descriptionExecuted=true</script>\r\njavascript:alert(1)';
const order={id:1,reference:'SYNTHETIC-DELIVERY',product_name:'Service 1',quantity:1,total:20000,status:'completed',payment_status:'captured',created_at:'2026-11-28T10:00:00Z'};
let quoteRequests=0,bootstrapReads=0;
let delivery={accounts:[{user:'synthetic@example.invalid',password:'SYNTHETIC-PRIVATE-PASSWORD',otherInfo:'2FA: SYNTHETIC-PRIVATE-CODE'}],message:'Private instructions alongside credentials'};
const browser=await launchTestBrowser(),context=await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'}),page=await context.newPage(),errors=[];
page.on('pageerror',error=>errors.push(error.message));
try{
 await mkdir('artifacts',{recursive:true});
 await page.route('**/api/v1/**',async route=>{
  const request=route.request(),endpoint=new URL(request.url()).pathname.slice('/api/v1/'.length);
  if(endpoint==='bootstrap'){bootstrapReads++;return route.fulfill({json:{user,csrf:'synthetic',locale:'en',sections:[],abilities:[],demo:true,google_enabled:false,google_connected:false,products,categories:[{name:'Digital services',label:'Digital services'}],payment_methods:[],store:{name:'Monelix',logo_url:null,financial_maintenance:false}}})};
  if(endpoint==='checkout/quotes'&&request.method()==='POST'){
   quoteRequests++;
   if(quoteRequests===1){
    products[4]={...products[4],requirements:{...products[4].requirements,purchaseTerms:'Updated purchase terms'}};
    return route.fulfill({status:422,json:{message:'Product details changed. Review the updated product before continuing.',errors:{product:['Product details changed. Review the updated product before continuing.']}}});
   }
   assert.equal(request.postDataJSON().accept_purchase_terms,true);
   return route.fulfill({json:{id:'synthetic-quote',product_name:'Service 5',quantity:2,total:40000,duration:'1 month',expires_in:120,available:150000}});
  }
  if(endpoint==='account')return route.fulfill({json:{user,orders:[order],topups:[],transactions:[],subscriptions:[],notifications:[]}});
  if(endpoint==='account/history')return route.fulfill({json:{data:[order],current_page:1,last_page:1,per_page:15,total:1}});
  if(endpoint==='orders/1'&&request.method()==='GET')return route.fulfill({json:order});
  if(endpoint==='orders/1/delivery'&&request.method()==='POST')return route.fulfill({json:{delivery}});
  throw Error('Unexpected API request: '+request.method()+' '+endpoint);
 });
 const fields=[['Invitation email',2],['Account identifiers',3],['Activation identifier',4]];
 await page.goto(base+'/products/service-1');
 await expect(page.getByRole('heading',{name:'Your digital upgrade'})).toBeVisible();
 const description=page.locator('.product-description');
 await expect(description.getByRole('heading',{name:'1. Activation guidelines'})).toBeVisible();
 await expect(description.getByRole('listitem')).toHaveCount(2);
 await expect(description.locator('p')).toHaveCount(3);
 await expect(description.getByRole('link')).toHaveAttribute('href','https://activate.example/instructions');
 await expect(description.getByRole('link')).toHaveAttribute('rel','noopener noreferrer');
 await expect(description.locator('script')).toHaveCount(0);
 await expect(description.getByText('<script>window.descriptionExecuted=true</script>',{exact:false})).toBeVisible();
 assert.equal(await page.evaluate(()=>window.descriptionExecuted),undefined);
 await description.screenshot({path:browserArtifact('product-description-desktop.png')});
 await page.setViewportSize({width:390,height:844});
 await description.screenshot({path:browserArtifact('product-description-mobile.png')});
 assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false);
 await page.setViewportSize({width:1440,height:1000});
 for(const [label]of fields)await expect(page.getByLabel(label,{exact:true})).toHaveCount(0);
 for(const [label,id]of fields){await page.goto(base+'/products/service-'+id);await expect(page.getByLabel(label,{exact:true})).toBeVisible()}
 await page.goto(base+'/products/service-5');
 await expect(page.getByRole('heading',{name:'Product purchase and activation terms'})).toBeVisible();
 await expect(page.getByLabel('Quantity',{exact:true})).toHaveValue('2');
 await expect(page.getByRole('link',{name:'Activation website'})).toHaveAttribute('href','https://activate.example/test');
 const readsBeforeChange=bootstrapReads;
 await page.getByRole('checkbox',{name:/Accept product terms/}).check();
 await page.getByRole('button',{name:'Continue to checkout',exact:true}).click();
 await expect(page.getByText('Updated purchase terms',{exact:true})).toBeVisible();
 await expect(page.getByRole('checkbox',{name:/Accept product terms/})).not.toBeChecked();
 assert(bootstrapReads>readsBeforeChange);
 await page.getByRole('checkbox',{name:/Accept product terms/}).check();
 await page.getByRole('button',{name:'Continue to checkout',exact:true}).click();
 await expect(page.getByRole('heading',{name:'Confirm your purchase'})).toBeVisible();
 await page.getByRole('button',{name:'Close dialog',exact:true}).click();
 await page.goto(base+'/orders/1');
 await expect(page.getByText('SYNTHETIC-PRIVATE-PASSWORD',{exact:true})).toHaveCount(0);
 await page.getByRole('button',{name:'Reveal private delivery details'}).click();
 await expect(page.getByText('SYNTHETIC-PRIVATE-PASSWORD',{exact:true})).toBeVisible();
 await expect(page.getByText('2FA: SYNTHETIC-PRIVATE-CODE',{exact:true})).toBeVisible();
 await expect(page.getByText('Private instructions alongside credentials',{exact:true})).toBeVisible();
 await page.setViewportSize({width:390,height:844});
 await page.getByRole('dialog').screenshot({path:browserArtifact('provider-account-delivery-mobile.png')});
 if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1))throw Error('Mobile delivery overflow');
 delivery={items:['<script>window.deliveryExecuted=true</script>'],message:'Code activation instructions',activation_url:'https://activate.example/test'};
 await page.getByRole('button',{name:'Reveal private delivery details'}).click();
 await expect(page.getByText(delivery.items[0],{exact:true})).toBeVisible();
 await expect(page.getByText(delivery.message,{exact:true})).toBeVisible();
 await expect(page.getByRole('link',{name:'Open activation website'})).toHaveAttribute('rel','noopener noreferrer');
 assert.equal(await page.evaluate(()=>Boolean(window.deliveryExecuted)),false);assert.deepEqual(errors,[]);
 console.log('Verified checkout account/invitation/upgrade/activation/code requirements, quantity and terms, refreshed checkout contract and renewed consent, explicit private reveal, credentials plus instructions, code plus instructions, escaped content and mobile delivery layout. All data were synthetic.');
}finally{await context.close();await browser.close()}
