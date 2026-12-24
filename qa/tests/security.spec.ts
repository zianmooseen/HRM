import {test,expect,api,manifest,account,note,login,budget,state} from '../support/fixtures.js';
import {test as guest} from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import {execFileSync} from 'node:child_process';

for(const key of ['A.admin','B.admin']) test.describe(key,()=>{
 test.use({accountKey:key});
 test(`TEN-002 @critical @security employee list matches independently seeded ${key}`,async({context},info)=>{
  await note(info,['Sign in as '+key,'GET /api/employees','Compare all IDs and company IDs with private seed manifest']);
  const r=await api(context,key,'/employees');expect(r.status()).toBe(200);
  const rows=(await r.json()).data.employees;const company=manifest.companies[key[0]];
  expect(rows.map((e:any)=>e.id).sort((a:number,b:number)=>a-b)).toEqual(company.employee_ids);
  expect(rows.every((e:any)=>e.company_id===company.company_id)).toBeTruthy();
 });
 for(const [id,method] of [['TEN-003','GET'],['TEN-004','PUT'],['TEN-005','DELETE']]) {
  test(`${id} @critical @security foreign-only ID ${method} ${key}`,async({context,browser},info)=>{
   const other=key[0]==='A'?'B':'A';const foreign=manifest.companies[other].foreign_probe_id;
   await note(info,['Authenticate '+key,`${method} /api/employees/${foreign}`,'Verify 404','Authenticate foreign company and verify unchanged fixture']);
   const r=await api(context,key,'/employees/'+foreign,method,method==='PUT'?{employee_code:'ATTACK',first_name:'Wrong',last_name:'Tenant',status:'active'}:undefined);
   expect(r.status()).toBe(404);
   const check=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});const p=await check.newPage();
   try{await login(p,other+'.admin');const own=await api(check,other+'.admin','/employees/'+foreign);expect(own.status()).toBe(200);expect((await own.json()).data.employee.employee_code).toBe(`QA-${other}-AR`);}
   finally{await check.close();}
  });
 }
 test(`TEN-009 @security injected company scope denied ${key}`,async({context},info)=>{
  await note(info,['Authenticate '+key,'GET /api/employees?scope_company_id=<other company>','Expect 403']);
  const other=key[0]==='A'?'B':'A';expect((await api(context,key,'/employees?scope_company_id='+manifest.companies[other].company_id)).status()).toBe(403);
 });
});
for(const key of ['A.employee','A.hr_manager','A.department_manager','A.payroll_manager','A.branch_manager','A.qa_read_only']) test.describe(key,()=>{
 test.use({accountKey:key});
 test(`ADM-010 @security direct platform API forbidden ${key}`,async({context},info)=>{
  await note(info,['Authenticate '+key,'GET /api/platform/clients','Expect 403']);expect((await api(context,key,'/platform/clients')).status()).toBe(403);
 });
 test(`QA-RBAC-${key.split('.')[1]} @security employee scope and salary projection`,async({context},info)=>{
  await note(info,['Authenticate '+key,'GET /api/employees','Verify reviewed permission, fixture scope and salary-field projection']);
  const r=await api(context,key,'/employees');
  if(key==='A.employee'){expect(r.status()).toBe(403);return;}
  expect(r.status()).toBe(200);const rows=(await r.json()).data.employees;
  expect(rows.map((e:any)=>e.id).sort((a:number,b:number)=>a-b)).toEqual(account(key).expected_employee_ids);
  const canSalary=key==='A.payroll_manager';
  for(const e of rows) {expect('basic_salary' in e).toBe(canSalary);expect('bank_iban' in e).toBe(canSalary);}
 });
});
test.describe('employee writes',()=>{
 test.use({accountKey:'A.employee'});
 test('RBAC-004 @security employee cannot create HR records; no side effect',async({context,browser},info)=>{
  await note(info,['Authenticate A.employee','POST /api/employees with valid draft data','Expect 403','Use admin list to verify marker absent']);
  const r=await api(context,'A.employee','/employees','POST',{employee_code:'QA-DENIED',first_name:'Forbidden',last_name:'Record',status:'draft'});expect(r.status()).toBe(403);
  const c=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});try{await login(await c.newPage(),'A.admin');const rows=(await (await api(c,'A.admin','/employees?search=QA-DENIED')).json()).data.employees;expect(rows).toHaveLength(0);}finally{await c.close();}
 });
});
for(const [id,data] of [['AUTH-002',{login:'ten001.a',password:'definitely-wrong'}],['AUTH-003',{login:'qa.nonexistent',password:'definitely-wrong'}],['AUTH-004',{}]] as const) guest(`${id} @security invalid credentials never establish a session`,async({page,context},info)=>{
 await note(info,['GET /sanctum/csrf-cookie','POST /api/login with '+id+' payload','Expect 422 and /me 401']);
 await budget('login',1);await context.request.get('/sanctum/csrf-cookie');
 const r=await api(context,'anonymous','/login','POST',data);expect(r.status()).toBe(422);
 expect((await api(context,'anonymous','/me')).status()).toBe(401);
});
test('SEC-006 @security missing CSRF denies mutation with no record',async({context},info)=>{
 await note(info,['Authenticate A.admin','POST /api/employees without X-XSRF-TOKEN','Expect 419','Verify marker absent']);
 expect((await api(context,'A.admin','/employees','POST',{employee_code:'QA-CSRF',first_name:'No',last_name:'Token',status:'draft'},false)).status()).toBe(419);
 expect((await (await api(context,'A.admin','/employees?search=QA-CSRF')).json()).data.employees).toHaveLength(0);
});
test('E2E-009 @critical @security barrier proves simultaneous tenant operations',async({context,browser},info)=>{
 await note(info,['Sign in independent company A/B contexts','Coordinate GET and PUT for employee 7001 at real server query barrier','Use each tenant’s version from its GET in the following PUT','Verify distinct FPM PIDs and arrival < release < finish','Query independent PDO oracles after writes']);
 const b=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});await login(await b.newPage(),'B.admin');
 const run=manifest.central_database.slice('hrm_ten001_'.length);
 const peers = [{alias:'A', context}, {alias:'B', context:b}] as const;
 const versions = new Map<string, number>();
 try{for(let round=1;round<=3;round++)for(const method of ['GET','PUT'] as const){
  const token=`${run}-${method.toLowerCase()}-${String(round).padStart(3,'0')}`;
  await Promise.all(peers.map(({alias}) => budget(alias+'.admin')));
  const calls=peers.map(async({alias,context:c})=>{
   const xsrf=(await c.cookies()).find(x=>x.name==='XSRF-TOKEN');
   if (!xsrf) throw new Error(`Missing CSRF cookie for tenant ${alias}`);
   const f=manifest.companies[alias];const data=method==='PUT'?{employee_code:f.employee_code,first_name:f.first_name,last_name:f.last_name,status:'draft',phone:`TEN001-PHONE-${alias}-qa-${round}`,version:versions.get(alias)}:undefined;
   return c.request.fetch('/api/employees/7001',{method,data,headers:{Accept:'application/json',Origin:process.env.QA_BASE_URL!,'X-XSRF-TOKEN':decodeURIComponent(xsrf.value),'X-TEN001-Barrier':token,'X-TEN001-Company':alias}});
  });
  await expect.poll(()=>['A','B'].every(alias=>fs.existsSync(path.join(state,'barriers',token+'-'+alias+'.json'))),{timeout:15_000}).toBeTruthy();
  const release=Date.now()/1000;fs.writeFileSync(path.join(state,'barriers',token+'.release'),JSON.stringify({release}));
  const responses=await Promise.all(calls);
  for (const [i, {alias}] of peers.entries()) {
   const response = responses[i];
   expect(response.status(), `${alias} ${method}, round ${round}`).toBe(200);
   const employee = (await response.json()).data.employee;
   expect(employee.company_id).toBe(i+1);
   if (method === 'GET') {
    expect(Number.isInteger(employee.version)).toBe(true);
    expect(employee.version).toBeGreaterThan(0);
    versions.set(alias, employee.version);
   } else {
    expect(employee.version).toBe(versions.get(alias)! + 1);
   }
  }
  await expect.poll(()=>['A','B'].every(alias=>JSON.parse(fs.readFileSync(path.join(state,'barriers',token+'-'+alias+'.json'),'utf8')).finished)).toBeTruthy();
  const traces=['A','B'].map(alias=>JSON.parse(fs.readFileSync(path.join(state,'barriers',token+'-'+alias+'.json'),'utf8')));
  expect(traces[0].pid).not.toBe(traces[1].pid);
  for(let i=0;i<2;i++){const t=traces[i];expect(t.sapi).toBe('fpm-fcgi');expect(t.driver).toBe('pgsql');expect(t.database).toBe(manifest.companies[i?'B':'A'].database);expect(t.arrived).toBeLessThan(release);expect(t.finished).toBeGreaterThan(release);expect(t.restored_client_id).toBeNull();}
  await info.attach(token,{body:JSON.stringify({release,traces}),contentType:'application/json'});
 }
 const oracle=JSON.parse(execFileSync('php',['qa/fixture.php','inspect'],{cwd:path.resolve('..'),env:process.env}).toString());
 expect(oracle.tenants.A.employee.phone).toBe('TEN001-PHONE-A-qa-3');expect(oracle.tenants.B.employee.phone).toBe('TEN001-PHONE-B-qa-3');expect(oracle.central.marker_matches).toEqual([]);
 await info.attach('independent-pdo-oracle',{body:JSON.stringify(oracle),contentType:'application/json'});
 }finally{await b.close();}
});
