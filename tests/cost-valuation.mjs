import {chromium} from '@playwright/test';

const browser=await chromium.launch({executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',headless:true}),page=await browser.newPage({viewport:{width:1440,height:1000}}),errors=[];
page.setDefaultTimeout(15000);page.on('pageerror',error=>errors.push(error.message));
const request=(path,method='GET',body)=>page.evaluate(async({path,method,body})=>{
 const bootstrap=await(await fetch('/api/v1/bootstrap')).json();if(!bootstrap.demo)throw Error('Cost browser checks require the explicit development sandbox.');
 const response=await fetch('/api/v1/'+path,{method,headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':bootstrap.csrf},body:body===undefined?undefined:JSON.stringify(body)});const value=await response.json();if(!response.ok)throw Error(value.message||'Sandbox request failed');return value;
},{path,method,body});
let original,changed=false;
try{
 await page.goto('http://127.0.0.1:8000/login');await page.getByLabel('Email address',{exact:true}).fill('admin@nexa.test');await page.getByLabel('Password',{exact:true}).fill('NexaAdmin!2026');await page.getByRole('button',{name:'Sign in',exact:true}).click();await page.getByRole('heading',{name:'Find your next essential'}).waitFor();
 const records=await request('admin/data?section=orders&per_page=100');original=records.orders.find(order=>order.provider_code?.startsWith('DEMO-')&&order.payment_status==='captured'&&order.fulfillment_status==='delivered'&&order.native_cost==='50000'&&order.cost_mmk===9000&&order.cost_revision===0);
 if(!original)throw Error('A fulfilled sandbox order with an untouched 9,000 MMK cost is required.');
 await page.goto('http://127.0.0.1:8000/admin/orders?search='+original.reference);await page.getByRole('row').filter({hasText:original.reference}).getByRole('button',{name:'Manage',exact:true}).click();await page.getByRole('button',{name:'Review supplier cost',exact:true}).click();
 await page.getByLabel('MMK per native unit',{exact:true}).fill('0.24');await page.getByLabel('Cost evidence reference',{exact:true}).fill('SANDBOX-CONVERSION-TEST');await page.getByLabel('Reason for valuation',{exact:true}).fill('Sandbox browser valuation review; no supplier transfer.');
 const post=page.getByRole('button',{name:'Post cost valuation',exact:true});if(!await post.isDisabled())throw Error('Cost posting was enabled without a reviewed amount');
 await page.getByRole('button',{name:'Preview MMK valuation',exact:true}).click();await page.getByText('Reviewed valuation: 12,000 MMK',{exact:true}).waitFor();
 const posted=page.waitForResponse(response=>response.url().endsWith('/cost-valuations')&&response.request().method()==='POST');await post.click();const response=await posted;if(!response.ok())throw Error(await response.text());changed=true;
 await page.getByText('Cost valuation posted with immutable evidence.',{exact:true}).waitFor();await page.locator('.cost-valuation tbody tr').filter({hasText:'SANDBOX-CONVERSION-TEST'}).waitFor();
 await page.setViewportSize({width:360,height:1000});if(await page.evaluate(()=>document.documentElement.scrollWidth)>360)throw Error('Cost review mobile overflow');await page.locator('.cost-valuation').scrollIntoViewIfNeeded();await page.screenshot({path:'artifacts/cost-valuation-mobile.png',animations:'disabled'});
 await page.getByRole('button',{name:'Close dialog',exact:true}).click();
 const report=await request('admin/reports?search='+original.reference+'&from=2026-11-01&to=2026-11-30');if(report.totals.cost!==12000)throw Error('Report did not include posted cost correction');
 const checks=await request('admin/reconciliation');if(checks.supplier_cost_mismatches.count||checks.unbalanced_journals.count)throw Error('Cost correction failed ledger reconciliation');
 if(errors.length)throw Error(errors.join('\n'));
 console.log('Verified cost review/preview/posting, immutable history, mobile editor, report totals and ledger reconciliation.');
}catch(error){await page.screenshot({path:'artifacts/cost-valuation-failure.png',fullPage:true,animations:'disabled'});throw error}finally{
 try{
  if(changed){const state=(await request('admin/orders/'+original.id+'/cost-valuations')).order;await request('admin/orders/'+original.id+'/cost-valuations','POST',{client_key:crypto.randomUUID(),expected_revision:state.cost_revision,reviewed_amount_mmk:original.cost_mmk,native_amount:original.valued_native_amount??original.native_cost,currency:original.valued_currency??original.native_currency,fx_rate:original.valuation_rate??original.fx_rate,status:original.cost_status==='unvalued'?'estimated':original.cost_status,evidence_reference:'SANDBOX-RESTORE-'+original.reference,reason:'Restore the original sandbox valuation after browser verification.'})}
 }finally{await browser.close()}
}
