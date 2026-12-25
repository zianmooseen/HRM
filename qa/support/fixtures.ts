import {test as base,expect, BrowserContext, Page, APIResponse, Response, TestInfo} from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';
const created = new WeakMap<BrowserContext,Array<{alias:string,id:number,code:string}>>();
export function trackEmployee(context:BrowserContext,alias:string,id:number,code:string) {
  if(!['A','B'].includes(alias) || !Number.isInteger(id) || id<=0 || typeof code!=='string' || !code) {
    throw new Error('Employee cleanup requires a known tenant, record ID and exact fixture code.');
  }
  const entries=created.get(context)||[];
  if(!entries.some(entry=>entry.alias===alias && entry.id===id)) {
    entries.push({alias,id,code});
    created.set(context,entries);
  }
}
export function cleanupEmployees(context:BrowserContext) {
  const entries=created.get(context)||[];
  if(entries.length) {
    execFileSync('php',['qa/fixture.php','cleanup-records',JSON.stringify(entries)],{cwd:path.resolve('..'),env:process.env});
    created.delete(context);
  }
}
export const state=process.env.QA_STATE!;
export const manifest=JSON.parse(fs.readFileSync(path.join(state,'qa-fixture.json'),'utf8'));
export const account=(key:string)=>manifest.accounts[key];
// Shared ledger survives worker restarts. It paces tests against the unchanged
// API limit; a condition-based wait is not a retry of a failed request.
export async function budget(key:string,reserve=1) {
  if(key==='login'||key==='anonymous')key='platform-anonymous';
  const file=path.join(state,'budget.json');
  for (;;) {
    const all=fs.existsSync(file)?JSON.parse(fs.readFileSync(file,'utf8')):{};
    const now=Date.now(); const recent=(all[key]||[]).filter((t:number)=>t>now-61_000);
    if(recent.length+reserve<=48) {
      all[key]=[...recent,...Array(reserve).fill(now)]; fs.writeFileSync(file,JSON.stringify(all));return;
    }
    await new Promise(resolve=>setTimeout(resolve,Math.max(100,recent[0]+61_050-now)));
  }
}
export async function login(page:Page,key:string) {
  const browser=page.context().browser();
  if(browser){const file=path.join(state,'browser-versions.json');const versions=fs.existsSync(file)?JSON.parse(fs.readFileSync(file,'utf8')):{};versions[browser.browserType().name()]=browser.version();fs.writeFileSync(file,JSON.stringify(versions));}
  const user=account(key); if(!user) throw new Error('Missing isolated role fixture '+key);
  await budget('login',2);
  await budget(key,8);
  await page.goto('/login',{waitUntil:'domcontentloaded'});
  await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
  await page.getByTestId('login-identifier').fill(user.login);
  await page.getByTestId('login-password').fill(user.password);
  await page.getByTestId('login-submit').click();
  await expect.poll(async()=>new URL(page.url()).pathname!='/login' || await page.getByTestId('login-company').isVisible()).toBeTruthy();
  if(new URL(page.url()).pathname==='/login') {
    await page.getByTestId('login-company').selectOption({label:user.company});
    await page.getByTestId('login-submit').click();
  }
  await expect(page).not.toHaveURL(/\/login$/);
  const me=await page.request.get('/api/me',{headers:{Accept:'application/json',Origin:process.env.QA_BASE_URL!}});
  expect(me.status()).toBe(200);
  const current=(await me.json()).data.user;
  expect(current.client_id).toBe(user.client_id);expect(current.roles).toContain(user.role);
  return current;
}
export async function api(context:BrowserContext,key:string,url:string,method='GET',data?:unknown,csrf=true):Promise<APIResponse> {
  await budget(key);
  const cookies=await context.cookies();const xsrf=cookies.find(c=>c.name==='XSRF-TOKEN');
  const response=await context.request.fetch('/api'+url,{method,data,headers:{Accept:'application/json',Origin:process.env.QA_BASE_URL!,Referer:process.env.QA_BASE_URL!+'/',...(csrf&&xsrf?{'X-XSRF-TOKEN':decodeURIComponent(xsrf.value)}:{})}});
  if(url==='/employees' && method==='POST' && response.status()===201 && /^[AB]\./.test(key)) {
    const employee=(await response.json()).data.employee;
    trackEmployee(context,key[0],employee.id,employee.employee_code);
  }
  return response;
}
type Options={accountKey:string;failureEvidence:void};
export const test=base.extend<Options>({
 accountKey:['A.admin',{option:true}],
 storageState:async({browser,accountKey},use,testInfo)=>{
   const file=path.join(state,`${testInfo.project.name}-${accountKey}.json`);
   if(!fs.existsSync(file)) {
     const context=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});const page=await context.newPage();
     await context.tracing.start({screenshots:true,snapshots:true});
     try{await login(page,accountKey);await context.storageState({path:file});fs.chmodSync(file,0o600);}
     catch(e){await page.screenshot({path:testInfo.outputPath('auth-failure.png')});await context.tracing.stop({path:testInfo.outputPath('auth-trace.zip')});throw e;}
     finally{await context.close();}
   }
   await use(file);
 },
 page:async({page,accountKey},use,testInfo)=>{
   const errors:string[]=[];const failures:string[]=[];
   page.on('pageerror',e=>errors.push(e.message));
   page.on('response',r=>{if(r.status()>=500)failures.push(`${r.status()} ${new URL(r.url()).pathname}`);});
   await budget(accountKey,10);
   await page.clock.setFixedTime(new Date('2026-12-06T08:00:00Z'));
   await use(page);
   await testInfo.attach('browser-diagnostics',{body:JSON.stringify({errors,unexpected_server_errors:failures}),contentType:'application/json'});
   expect(errors,'Unhandled browser errors').toEqual([]); expect(failures,'Unexpected server failures').toEqual([]);
 },
 failureEvidence:[async({context,accountKey},use,info)=>{
   const pending:Promise<unknown>[]=[];
   const onResponse=(response:Response)=>{
     if(!/^[AB]\./.test(accountKey) || response.status()!==201 || response.request().method()!=='POST'
       || new URL(response.url()).pathname!=='/api/employees') return;
     const capture=response.json().then(({data})=>trackEmployee(context,accountKey[0],data.employee.id,data.employee.employee_code));
     // Settlement is checked at teardown, including when a test assertion throws.
     capture.catch(()=>{});
     pending.push(capture);
   };
   context.on('response',onResponse);
   try {
     await use();
     if(info.status!==info.expectedStatus && !context.pages().length) {
       const p=await context.newPage();await p.setContent('<h1>API regression failure</h1><p></p>');
       await p.locator('p').evaluate((e,title)=>e.textContent=title,info.title);
       const file=info.outputPath('api-failure.png');await p.screenshot({path:file});
       await info.attach('API failure screenshot',{path:file,contentType:'image/png'});
     }
   } finally {
     context.off('response',onResponse);
     const results=await Promise.allSettled(pending);
     cleanupEmployees(context);
     expect(results.filter(result=>result.status==='rejected'),'Register all successful UI employee creations').toHaveLength(0);
   }
 },{auto:true}],
});
export {expect};
export async function note(info:TestInfo,steps:string[]) {
  await info.attach('reproduction',{body:steps.join('\n'),contentType:'text/plain'});
}
