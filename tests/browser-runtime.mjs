import assert from 'node:assert/strict';
import {existsSync} from 'node:fs';
import {writeFile} from 'node:fs/promises';
import {createRequire} from 'node:module';
import path from 'node:path';

const projectRequire=createRequire(import.meta.url);
export const expect=projectRequire('@playwright/test').expect;
export const testBrowserName=process.env.NEXA_BROWSER??'edge';
assert(['edge','chrome','firefox','webkit'].includes(testBrowserName),'NEXA_BROWSER must be edge, chrome, firefox or webkit.');
const runtimeRequire=process.env.NEXA_PLAYWRIGHT_ROOT?createRequire(path.join(path.resolve(process.env.NEXA_PLAYWRIGHT_ROOT),'package.json')):projectRequire;
const runtime=runtimeRequire('playwright-core'),version=runtimeRequire('playwright-core/package.json').version;
const engine=runtime[testBrowserName==='edge'||testBrowserName==='chrome'?'chromium':testBrowserName];
if(['firefox','webkit'].includes(testBrowserName))assert(existsSync(engine.executablePath()),'The selected runtime has no matching installed browser binary. Use an already installed matching Playwright core package with NEXA_PLAYWRIGHT_ROOT.');

export async function launchTestBrowser(){
 const options=testBrowserName==='edge'?{executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'}:testBrowserName==='chrome'?{channel:'chrome'}:{};
 const browser=await engine.launch({...options,headless:true});
 console.log('Browser '+testBrowserName+' '+browser.version()+'; Playwright core '+version);
 return browser;
}
export const browserArtifact=name=>path.join('artifacts',testBrowserName+'-'+name);
export const browserToken=()=>String(Date.now())+String(process.pid);

export async function observeBrowserErrors(page,label){
 const pageErrors=[],domErrors=[];
 page.on('pageerror',error=>pageErrors.push({name:error.name,message:error.message,stack:error.stack}));
 await page.exposeFunction('__nexaObserveTestError',event=>domErrors.push(event));
 await page.addInitScript(()=>{
  const report=(kind,message)=>{if(typeof window.__nexaObserveTestError==='function')Promise.resolve(window.__nexaObserveTestError({kind,message:String(message).slice(0,1000),path:location.pathname,timeOrigin:performance.timeOrigin})).catch(()=>{})};
  addEventListener('error',event=>{if(event instanceof ErrorEvent)report('window.error',event.message)});
  addEventListener('unhandledrejection',event=>report('unhandledrejection',event.reason instanceof Error?event.reason.message:event.reason));
 });
 const save=async()=>writeFile(browserArtifact(label+'-diagnostics.json'),JSON.stringify({browser:testBrowserName,playwright_core:version,pageErrors,domErrors,strictGatePassed:pageErrors.length===0&&domErrors.length===0},null,2)+'\n');
 save.domErrors=domErrors;
 return save;
}
