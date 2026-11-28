import assert from 'node:assert/strict';
import {mkdir} from 'node:fs/promises';
import {launchTestBrowser,expect,browserArtifact} from './browser-runtime.mjs';

const base=process.env.NEXA_BASE_URL??'http://127.0.0.1:8000';
const customer={id:999991,name:'Withdrawal customer',email:'customer@example.invalid',email_verified_at:'2026-11-28T18:30:00Z',role:'customer',status:'active',locale:'en',balance:100000,reserved:0};
const finance={...customer,id:999992,name:'Finance reviewer',role:'finance'};
let admin=false,rows=[],nextId=1,submitLost=true,reviewLost=true,listReads=0;
const submissions=[],decisions=[],savedRequests=new Map(),savedDecisions=new Map(),errors=[];
const browser=await launchTestBrowser(),context=await browser.newContext({viewport:{width:1440,height:1000},serviceWorkers:'block'}),page=await context.newPage();
page.on('pageerror',error=>errors.push(error.message));
try{
 await mkdir('artifacts',{recursive:true});
 await page.route('**/api/v1/**',async route=>{
  const request=route.request(),url=new URL(request.url()),endpoint=url.pathname.slice('/api/v1/'.length),method=request.method(),user=admin?finance:customer;
  if(endpoint==='bootstrap')return route.fulfill({json:{user,csrf:'synthetic',locale:'en',staff:admin,sections:admin?['withdrawals']:[],abilities:admin?['finance.read']:[],demo:true,google_enabled:false,google_connected:false,products:[],categories:[],payment_methods:[],store:{name:'Monelix',logo_url:'/favicon-32.png',financial_maintenance:false}}});
  if(endpoint==='account')return route.fulfill({json:{user,orders:[],topups:[],transactions:[],subscriptions:[],notifications:[]}});
  if(endpoint==='account/history')return route.fulfill({json:{data:[],total:0,current_page:1,last_page:1,per_page:25}});
  if(['withdrawals','admin/withdrawals'].includes(endpoint)&&method==='GET'){
   listReads++;
   const status=url.searchParams.get('status'),search=url.searchParams.get('search')??'';
   const data=rows.filter(row=>(!status||row.status===status)&&(!search||row.reference.includes(search)));
   return route.fulfill({json:{data,total:data.length,current_page:1,last_page:1,per_page:25}});
  }
  if(endpoint==='withdrawals'&&method==='POST'){
   const payload=request.postDataJSON();submissions.push(payload);
   if(!payload.account_number)return route.fulfill({status:422,json:{message:'Enter your payout account.',errors:{account_number:['Enter your payout account.']}}});
   if(savedRequests.has(payload.client_key))return route.fulfill({json:savedRequests.get(payload.client_key)});
   const row={id:nextId++,reference:'WD-SYNTHETIC-'+nextId,amount:payload.amount,destination:{provider:payload.provider,account_name:payload.account_name,account_number:payload.account_number},status:'pending',reason:null,reviewer_id:null,transfer_reference:null,created_at:'2026-11-28T18:30:00Z',customer_name:customer.name,customer_email:customer.email};
   rows.unshift(row);savedRequests.set(payload.client_key,row);customer.reserved+=row.amount;
   if(submitLost){submitLost=false;return route.abort('connectionreset')}
   return route.fulfill({status:201,json:row});
  }
  if(/^withdrawals\/\d+\/cancel$/.test(endpoint)){
   const row=rows.find(row=>row.id===Number(endpoint.split('/')[1]));row.status='canceled';customer.reserved-=row.amount;
   return route.fulfill({json:row});
  }
  if(/^admin\/withdrawals\/\d+\/review$/.test(endpoint)&&method==='POST'){
   const payload=request.postDataJSON();decisions.push(payload);
   const row=rows.find(row=>row.id===Number(endpoint.split('/')[2]));
   if(payload.password!=='synthetic-password')return route.fulfill({status:422,json:{message:'Enter your current password.',errors:{password:['Enter your current password.']}}});
   if(payload.status==='rejected'&&!payload.confirm_no_transfer)return route.fulfill({status:422,json:{message:'Confirm that no transfer was sent.'}});
   if(savedDecisions.has(payload.client_key))return route.fulfill({json:savedDecisions.get(payload.client_key)});
   row.status=payload.status;row.reason=payload.reason;row.reviewer_id=finance.id;row.transfer_reference=payload.transfer_reference;
   savedDecisions.set(payload.client_key,{...row});
   if(reviewLost){reviewLost=false;return route.abort('connectionreset')}
   return route.fulfill({json:row});
  }
  throw Error('Unexpected API request: '+method+' '+endpoint);
 });
 await page.goto(base+'/wallet');
 const assertWalletActions=async()=>{
  const buttons=page.locator('.wallet-actions button');
  await expect(buttons).toHaveCount(2);
  const first=await buttons.nth(0).boundingBox(),second=await buttons.nth(1).boundingBox();
  assert(Math.abs(first.y-second.y)<1,'Wallet actions must share a row');
  assert(first.x+first.width<=second.x+1,'Wallet actions must not overlap');
 };
 await assertWalletActions();
 await expect(page.locator('.withdrawals-panel').getByRole('button',{name:'Request withdrawal',exact:true})).toHaveCount(0);
 await expect(page.locator('.sidebar .wordmark img')).toHaveAttribute('src','/icon-192.png?v=monelix-frame-v2');
 await page.setViewportSize({width:320,height:844});
 await assertWalletActions();
 assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false);
 await page.getByRole('button',{name:'Open menu',exact:true}).click();
 const customerDrawer=page.getByRole('dialog',{name:'Main navigation',exact:true});
 await expect(customerDrawer.locator('.wordmark img')).toBeVisible();
 await expect(customerDrawer.locator('.wordmark img')).toHaveAttribute('src','/icon-192.png?v=monelix-frame-v2');
 await customerDrawer.screenshot({path:browserArtifact('customer-drawer-app-icon.png')});
 await customerDrawer.getByRole('button',{name:'Close menu',exact:true}).click();
 for(const [balance,reserved]of [[0,0],[100000,100000]]){
  customer.balance=balance;customer.reserved=reserved;await page.reload();
  await expect(page.getByRole('button',{name:'Top up wallet',exact:true})).toBeVisible();
  await expect(page.getByRole('button',{name:'Request withdrawal',exact:true})).toHaveCount(0);
 }
 customer.balance=100000;customer.reserved=0;await page.reload();
 await assertWalletActions();
 await page.screenshot({path:browserArtifact('wallet-actions-mobile.png'),fullPage:true});
 await page.setViewportSize({width:1440,height:1000});
 await page.getByRole('button',{name:'Request withdrawal',exact:true}).click();
 let dialog=page.getByRole('dialog',{name:'Request withdrawal',exact:true});
 await dialog.getByLabel('Withdrawal amount (MMK)',{exact:true}).fill('40000');
 await dialog.getByLabel('Bank / mobile wallet',{exact:true}).fill('Synthetic bank');
 await dialog.getByRole('button',{name:'Submit withdrawal request',exact:true}).click();
 await expect(dialog.getByText('Enter your payout account.',{exact:true})).toBeVisible();
 await dialog.getByLabel('Account number / phone',{exact:true}).fill('00123456789');
 await page.setViewportSize({width:390,height:844});
 await dialog.screenshot({path:browserArtifact('withdrawals-request-mobile.png')});
 await page.setViewportSize({width:1440,height:1000});
 await dialog.getByRole('button',{name:'Submit withdrawal request',exact:true}).click();
 await expect(dialog.getByRole('button',{name:'Retry withdrawal request',exact:true})).toBeEnabled();
 await expect(dialog.getByLabel('Account number / phone',{exact:true})).toBeDisabled();
 await dialog.getByRole('button',{name:'Close dialog'}).click();
 await page.getByRole('button',{name:'Resume withdrawal request',exact:true}).click();
 await dialog.getByRole('button',{name:'Retry withdrawal request',exact:true}).click();
 await expect(dialog).toHaveCount(0);
 assert.deepEqual(submissions[1],submissions[2]);assert.equal(rows.length,1);assert.equal(customer.reserved,40000);
 await expect(page.locator('.withdrawals-panel tbody tr')).toHaveCount(1);
 await page.getByRole('button',{name:'Cancel withdrawal',exact:true}).click();
 await expect(page.locator('.withdrawals-panel .badge')).toHaveText('canceled');
 assert.equal(customer.reserved,0);
 await page.getByRole('button',{name:'Request withdrawal',exact:true}).click();
 await dialog.getByLabel('Withdrawal amount (MMK)',{exact:true}).fill('30000');
 await dialog.getByLabel('Account number / phone',{exact:true}).fill('00123456789');
 await dialog.getByRole('button',{name:'Submit withdrawal request',exact:true}).click();
 await expect(dialog).toHaveCount(0);
 await page.setViewportSize({width:390,height:844});
 await page.screenshot({path:browserArtifact('withdrawals-customer-mobile.png'),fullPage:true});
 assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false);
 admin=true;await page.setViewportSize({width:1440,height:1000});await page.goto(base+'/admin/withdrawals');
 await expect(page.getByRole('heading',{name:'Withdrawals',exact:true})).toBeVisible();
 await expect(page.locator('.sidebar .wordmark img')).toHaveAttribute('src','/icon-192.png?v=monelix-frame-v2');
 await page.setViewportSize({width:390,height:844});
 await page.getByRole('button',{name:'Open menu',exact:true}).click();
 const adminDrawer=page.getByRole('dialog',{name:'Main navigation',exact:true});
 await expect(adminDrawer.locator('.wordmark img')).toBeVisible();
 await expect(adminDrawer.locator('.wordmark img')).toHaveAttribute('src','/icon-192.png?v=monelix-frame-v2');
 await adminDrawer.screenshot({path:browserArtifact('admin-drawer-app-icon.png')});
 await adminDrawer.getByRole('button',{name:'Close menu',exact:true}).click();
 await page.setViewportSize({width:1440,height:1000});
 await page.getByRole('button',{name:'Review withdrawal',exact:true}).click();
 dialog=page.getByRole('dialog',{name:'Review withdrawal',exact:true});
 await expect(dialog.getByLabel('Withdrawal action',{exact:true})).toHaveValue('processing');
 await dialog.getByLabel('Message to customer',{exact:true}).fill('Checking destination before transfer.');
 await dialog.getByLabel('Your admin password',{exact:true}).fill('wrong');
 await dialog.getByRole('button',{name:'Save withdrawal decision',exact:true}).click();
 await expect(dialog.getByText('Enter your current password.',{exact:true})).toBeVisible();
 await dialog.getByLabel('Your admin password',{exact:true}).fill('synthetic-password');
 await dialog.getByRole('button',{name:'Save withdrawal decision',exact:true}).click();
 await expect(dialog.getByRole('button',{name:'Retry withdrawal decision',exact:true})).toBeEnabled();
 await dialog.getByRole('button',{name:'Close dialog'}).click();
 await page.getByRole('button',{name:'Resume withdrawal decision',exact:true}).click();
 await expect(dialog.getByLabel('Your admin password',{exact:true})).toHaveValue('');
 await expect(dialog.getByLabel('Withdrawal action',{exact:true})).toBeDisabled();
 await dialog.getByLabel('Your admin password',{exact:true}).fill('synthetic-password');
 const readsBeforeRetry=listReads;
 await dialog.getByRole('button',{name:'Retry withdrawal decision',exact:true}).click();
 await expect(dialog).toHaveCount(0);
 assert.deepEqual(decisions[1],decisions[2]);assert.equal(listReads,readsBeforeRetry);
 await expect(page.locator('.withdrawals-panel tbody tr').first().locator('.badge')).toHaveText('processing');
 await page.getByRole('button',{name:'Review withdrawal',exact:true}).click();
 await expect(dialog.getByLabel('Withdrawal action',{exact:true})).toHaveValue('paid');
 await dialog.getByLabel('Payout transfer reference',{exact:true}).fill('SYNTHETIC-PAYOUT');
 await dialog.getByLabel('Message to customer',{exact:true}).fill('Transfer completed.');
 await dialog.getByLabel('Your admin password',{exact:true}).fill('synthetic-password');
 await page.setViewportSize({width:390,height:844});
 await dialog.screenshot({path:browserArtifact('withdrawals-admin-payment-mobile.png')});
 assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false);
 await dialog.getByRole('button',{name:'Save withdrawal decision',exact:true}).click();
 await expect(dialog).toHaveCount(0);
 await expect(page.locator('.withdrawals-panel tbody tr').first().locator('.badge')).toHaveText('paid');
 await page.setViewportSize({width:1440,height:1000});
 await page.screenshot({path:browserArtifact('withdrawals-admin-desktop.png'),fullPage:true});
 await page.getByRole('combobox',{name:'Status / type',exact:true}).selectOption('rejected');
 await page.getByRole('button',{name:'Apply',exact:true}).click();
 await expect(page.getByRole('heading',{name:'No withdrawal requests',exact:true})).toBeVisible();
 await page.getByRole('button',{name:'Reset filters',exact:true}).click();
 await expect(page.locator('.withdrawals-panel tbody tr')).toHaveCount(2);
 rows.unshift({...rows[0],id:nextId++,reference:'WD-SYNTHETIC-REJECT',status:'pending',reviewer_id:null,transfer_reference:null,reason:null});
 await page.locator('.withdrawals-panel').getByRole('button',{name:'Refresh',exact:true}).click();
 await page.getByRole('button',{name:'Review withdrawal',exact:true}).click();
 await dialog.getByLabel('Withdrawal action',{exact:true}).selectOption('rejected');
 await expect(dialog.getByLabel('Payout transfer reference',{exact:true})).toHaveCount(0);
 await dialog.getByLabel('Message to customer',{exact:true}).fill('Payout destination could not be verified.');
 await dialog.getByLabel('Your admin password',{exact:true}).fill('synthetic-password');
 await dialog.getByRole('checkbox',{name:'I verified that no transfer was sent for this withdrawal.'}).check();
 await dialog.getByRole('button',{name:'Save withdrawal decision',exact:true}).click();
 await expect(dialog).toHaveCount(0);
 await expect(page.locator('.withdrawals-panel tbody tr').first().locator('.badge')).toHaveText('rejected');
 assert.equal(errors.length,0,errors.join('\n'));
 console.log('Verified withdrawal request, inline validation, lost-response retries with original keys, cancellation, password clearing, processing and manual payout, row updates without list refresh, filters and desktop/mobile layouts. All data and transfers were synthetic.');
}finally{await context.close();await browser.close()}
