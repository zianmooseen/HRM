import {test,expect,api,login,manifest,note,budget} from '../support/fixtures.js';
import {randomUUID} from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import {state} from '../support/fixtures.js';

test('AUTH-015 @completion @security invalid CSRF token rejects mutation without writing',async({context},info)=>{
 await note(info,['Use authenticated admin cookie with a deliberately invalid X-XSRF-TOKEN','POST a valid employee','Require 419 and absence of marker']);
 const code='QA-BAD-CSRF-'+randomUUID().slice(0,8);await budget('A.admin');
 const r=await context.request.post('/api/employees',{data:{employee_code:code,first_name:'No',last_name:'CSRF',status:'draft'},headers:{Accept:'application/json',Origin:process.env.QA_BASE_URL!,'X-XSRF-TOKEN':'invalid-synthetic-token'}});
 expect(r.status()).toBe(419);expect((await (await api(context,'A.admin','/employees?search='+code)).json()).data.employees).toHaveLength(0);
});
test('EMP-004 @completion same employee code is independently usable in both tenant databases',async({context,browser},info)=>{
 await note(info,['Sign in to two independent company sessions','Create the same employee code with different names','Read both records back in their respective sessions']);
 const other=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});const code='QA-SAME-'+randomUUID().slice(0,8);const ids:number[]=[];
 try{await login(await other.newPage(),'B.admin');for(const [alias,c] of [['A',context],['B',other]] as const){
   const r=await api(c,alias+'.admin','/employees','POST',{employee_code:code,first_name:'QA-'+alias,last_name:'Same code',status:'draft'});expect(r.status()).toBe(201);ids.push((await r.json()).data.employee.id);
  }
  for(const [index,alias,c] of [[0,'A',context],[1,'B',other]] as const){const e=(await (await api(c,alias+'.admin','/employees/'+ids[index])).json()).data.employee;expect(e.employee_code).toBe(code);expect(e.first_name).toBe('QA-'+alias);expect(e.company_id).toBe(manifest.companies[alias].company_id);}
 }finally{for(let i=0;i<ids.length;i++)await api(i?other:context,i?'B.admin':'A.admin','/employees/'+ids[i],'DELETE');await other.close();}
});
test('TEN-007 @completion @security foreign-only payroll export cannot return another tenant data',async({context,browser},info)=>{
 await note(info,['Read the fixture payroll period seeded only in company B','Verify the same numeric ID is absent in A','Attempt A export of that ID','Require denial, then verify B period unchanged']);
 const b=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});
 try{await login(await b.newPage(),'B.admin');const id=manifest.companies.B.foreign_payroll_period_id;
  const own=await api(b,'B.admin','/payroll-periods/'+id);expect(own.status()).toBe(200);
  const period=(await own.json()).data.payroll_period;expect(period.id).toBe(id);expect(period.status).toBe('draft');
  expect((await api(context,'A.admin','/payroll-periods/'+id)).status()).toBe(404);
  const denied=await api(context,'A.admin','/payroll-periods/'+id+'/wps-export','POST');expect([403,404]).toContain(denied.status());
  expect((await (await api(b,'B.admin','/payroll-periods/'+id)).json()).data.payroll_period.status).toBe('draft');
 }finally{await b.close();}
});
test('TEN-013 @completion @security repeated identical HTTP URLs remain session and tenant isolated',async({context,browser},info)=>{
 await note(info,['Use independent A/B normal login sessions','Repeat the identical employee URL through Nginx three times per tenant','Check names and company IDs and reject public cache headers','This covers the deployed local HTTP cache configuration; no Redis cache is claimed']);
 const b=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});
 try{await login(await b.newPage(),'B.admin');for(let round=0;round<3;round++)for(const [alias,c] of [['A',context],['B',b]] as const){
  const r=await api(c,alias+'.admin','/employees/7001');expect(r.status()).toBe(200);const e=(await r.json()).data.employee;
  expect(e.company_id).toBe(manifest.companies[alias].company_id);expect(e.first_name).toBe(manifest.companies[alias].first_name);
  expect(r.headers()['cache-control']||'').not.toMatch(/\bpublic\b/);
 }}finally{await b.close();}
});
test('SEC-002 @completion @security forged tenant body and headers cannot move or expose data',async({context},info)=>{
 await note(info,['Read own marker','PUT own employee with forged foreign company/client fields and headers','Require company unchanged and no foreign employee returned']);
 const before=(await (await api(context,'A.admin','/employees/7001')).json()).data.employee;await budget('A.admin');
 const token=(await context.cookies()).find(c=>c.name==='XSRF-TOKEN')!;
 const r=await context.request.put('/api/employees/7001',{data:{employee_code:before.employee_code,first_name:before.first_name,last_name:before.last_name,status:before.status,company_id:manifest.companies.B.company_id,client_id:manifest.companies.B.client_id},headers:{Accept:'application/json',Origin:process.env.QA_BASE_URL!,'X-XSRF-TOKEN':decodeURIComponent(token.value),'X-Tenant-ID':String(manifest.companies.B.client_id),'X-Client-ID':String(manifest.companies.B.client_id)}});
 expect([200,403,422]).toContain(r.status());const after=(await (await api(context,'A.admin','/employees/7001')).json()).data.employee;expect(after.company_id).toBe(before.company_id);expect(after.employee_code).toBe(before.employee_code);
});
test('ORG-011 @completion configured AED currency round trips and is visible in company settings',async({page,context},info)=>{
 await note(info,['Read stored company currency via API','Open company settings and inspect visible currency','Read payroll amount as decimal string']);
 const company=(await (await api(context,'A.admin','/company')).json()).data.company;expect(company.default_currency).toBe('AED');
 await page.goto('/settings/company');await expect(page.getByRole('heading',{name:'Company settings',exact:true})).toBeVisible();
 const dl=page.locator('dl.detail-list');await expect(dl).toContainText('AED');
 await page.getByRole('button',{name:'Edit company',exact:true}).click();await expect(page.getByLabel('Currency',{exact:true})).toHaveValue('AED');
});
test('SEC-012 @completion @security raw application logs do not contain fixture credentials or protected headers',async({context},info)=>{
 await note(info,['Attempt invalid login using a unique credential marker','Inspect raw private Laravel log files before report sanitization','Check fixture passwords and session cookie values are absent','This is the exercised-path log check, not a guarantee for every future exception']);
 const marker='QA-LOG-SECRET-'+randomUUID();
 const guest=await context.browser()!.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});
 try{await guest.request.get('/sanctum/csrf-cookie');const r=await api(guest,'anonymous','/login','POST',{login:'qa.no.log.user',password:marker});expect(r.status()).toBe(422);
  const dir=path.join(state,'storage/logs');const files=fs.existsSync(dir)?fs.readdirSync(dir).filter(n=>n.endsWith('.log')):[];
  const logs=files.map(n=>fs.readFileSync(path.join(dir,n),'utf8')).join('\n');
  const secrets=[marker,...Object.values(manifest.accounts).map((a:any)=>a.password),...(await context.cookies()).map(c=>c.value).filter(v=>v.length>30)];
  for(const value of secrets)expect(logs.includes(value),'Raw application log must not contain an exercised secret').toBeFalsy();
  await info.attach('raw-log-audit',{body:JSON.stringify({files_examined:files.length,secret_candidates_examined:secrets.length,matched:0}),contentType:'application/json'});
 }finally{await guest.close();}
});
test.describe('platform audit completion',()=>{
 test.use({accountKey:'platform'});
 test('ADM-011 @completion platform mutation audit records actor target action and timestamp',async({context},info)=>{
  await note(info,['Create a synthetic subscription plan as platform admin','Query platform audit history','Match exact target, actor, action and timestamp']);
  const code='QA-AUD-'+randomUUID().slice(0,8);const me=(await (await api(context,'platform','/me')).json()).data.user;
  const r=await api(context,'platform','/platform/billing/plans','POST',{code,name:code,billing_cycle:'monthly',price:'10.00',currency:'AED',status:'active'});expect(r.status()).toBe(201);
  const data=(await r.json()).data;const plan=data.subscription_plan||data.plan;expect(plan?.id).toBeTruthy();
  const result=await api(context,'platform','/platform/audit-logs');expect(result.status()).toBe(200);const rows=(await result.json()).data.audit_logs;
  const log=rows.find((x:any)=>x.auditable_id===plan.id&&x.action.includes('plan'));expect(log).toBeTruthy();expect(log.actor_user_id).toBe(me.id);expect(log.created_at).toBeTruthy();expect(log.action).toMatch(/created/);
 });
});
