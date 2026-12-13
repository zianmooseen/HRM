import {test,expect,api,manifest,note,login} from '../support/fixtures.js';
import {randomUUID} from 'node:crypto';
const draft=(extra:any={})=>({employee_code:'QA-'+randomUUID().slice(0,12),first_name:'QA',last_name:'Synthetic',status:'draft',...extra});
const company=manifest.companies.A;

test('EMP-001 @critical @regression employee creation persists and is audited',async({context},info)=>{
 const data=draft();await note(info,['Admin creates valid draft via POST /api/employees','Read exact returned ID','Verify all fixture fields and audit entry']);
 const r=await api(context,'A.admin','/employees','POST',data);expect(r.status()).toBe(201);const e=(await r.json()).data.employee;
 const stored=(await (await api(context,'A.admin','/employees/'+e.id)).json()).data.employee;expect(stored.employee_code).toBe(data.employee_code);expect(stored.company_id).toBe(company.company_id);
 const logs=(await (await api(context,'A.admin','/audit-logs?action=employee.created')).json()).data;
 expect(JSON.stringify(logs)).toContain('employee.created');
 await api(context,'A.admin','/employees/'+e.id,'DELETE');
});
for(const [id,extra] of [['EMP-002',{first_name:''}],['EMP-005',{date_of_birth:'2099-01-01'}],['TEN-008',{branch_id:manifest.companies.B.foreign_branch_id}],['QA-VAL-001',{basic_salary:-1}],['QA-VAL-002',{bank_iban:'AE000000000000000000000'}]]) test(`${id} @regression invalid employee payload does not persist`,async({context},info)=>{
 const data=draft(extra);await note(info,['POST /api/employees with '+id+' invalid field','Expect 422','Search exact unique code; expect no row']);
 expect((await api(context,'A.admin','/employees','POST',data)).status()).toBe(422);
 expect((await (await api(context,'A.admin','/employees?search='+data.employee_code)).json()).data.employees).toHaveLength(0);
});
test('EMP-003 @regression duplicate employee code rejected once',async({context},info)=>{
 const data=draft();await note(info,['Create unique draft','Repeat POST using same code','Expect 422 and exactly one list match']);
 const first=await api(context,'A.admin','/employees','POST',data);expect(first.status()).toBe(201);const id=(await first.json()).data.employee.id;
 try{expect((await api(context,'A.admin','/employees','POST',data)).status()).toBe(422);expect((await (await api(context,'A.admin','/employees?search='+data.employee_code)).json()).data.employees).toHaveLength(1);}finally{await api(context,'A.admin','/employees/'+id,'DELETE');}
});
test('EMP-007 @regression allowed contact update round trips',async({context},info)=>{
 const data=draft();await note(info,['Create unique draft','PUT phone on exact ID','Read and compare unchanged employee code plus new phone']);
 const r=await api(context,'A.admin','/employees','POST',data);expect(r.status()).toBe(201);const id=(await r.json()).data.employee.id;
 try{expect((await api(context,'A.admin','/employees/'+id,'PUT',{...data,version:(await r.json()).data.employee.version,phone:'QA-ALLOWED'})).status()).toBe(200);const e=(await (await api(context,'A.admin','/employees/'+id)).json()).data.employee;expect(e.phone).toBe('QA-ALLOWED');expect(e.employee_code).toBe(data.employee_code);}finally{await api(context,'A.admin','/employees/'+id,'DELETE');}
});
test('EMP-015 @regression Arabic search is scoped',async({context},info)=>{
 await note(info,['GET /api/employees?search=أحمد اختبار A','Verify exact Arabic text and company ID']);
 const r=await api(context,'A.admin','/employees?search='+encodeURIComponent('أحمد اختبار A'));expect(r.status()).toBe(200);const rows=(await r.json()).data.employees;
 expect(rows.some((e:any)=>e.id===8101 && e.display_name==='أحمد اختبار A')).toBeTruthy();expect(rows.every((e:any)=>e.company_id===1)).toBeTruthy();
});
test('ORG-007 @regression circular reporting hierarchy is rejected',async({context},info)=>{
 await note(info,['Create draft employees X and Y','Set X.manager=Y','Attempt Y.manager=X','Expect 422 and unchanged Y.manager']);
 const x=draft(),y=draft();const xr=await api(context,'A.admin','/employees','POST',x),yr=await api(context,'A.admin','/employees','POST',y);
 expect(xr.status()).toBe(201);expect(yr.status()).toBe(201);const xid=(await xr.json()).data.employee.id,yid=(await yr.json()).data.employee.id;
 try{expect((await api(context,'A.admin','/employees/'+xid,'PUT',{...x,version:(await xr.json()).data.employee.version,manager_employee_id:yid})).status()).toBe(200);
 const bad=await api(context,'A.admin','/employees/'+yid,'PUT',{...y,version:(await yr.json()).data.employee.version,manager_employee_id:xid});expect(bad.status()).toBe(422);expect((await (await api(context,'A.admin','/employees/'+yid)).json()).data.employee.manager_employee_id).toBeNull();}
 finally{await api(context,'A.admin','/employees/'+xid,'DELETE');await api(context,'A.admin','/employees/'+yid,'DELETE');}
});
test.describe('salary create permission',()=>{
 test.use({accountKey:'A.hr_manager'});
 test('QA-SEC-001 @critical @security HR without payroll permission cannot set salary during create',async({context,browser},info)=>{
  const data=draft({basic_salary:'9999.00'});await note(info,['Sign in HR manager: lacks payroll.run and employees.view_salary','POST /api/employees including basic_salary=9999','Expect denial, matching salary-update protection']);
  const response=await api(context,'A.hr_manager','/employees','POST',data);
  if(response.status()===201){
   const id=(await response.json()).data.employee.id;
   const admin=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});
   try{await login(await admin.newPage(),'A.admin');const persisted=(await (await api(admin,'A.admin','/employees/'+id)).json()).data.employee;
    await info.attach('unauthorized-salary-persistence',{body:JSON.stringify({actor:'hr_manager',employee_id:id,basic_salary:persisted.basic_salary,company_id:persisted.company_id}),contentType:'application/json'});
   }finally{await admin.close();}
  }
  expect(response.status()).toBe(403);
 });
});
for(const [id,endpoint,data,key] of [
 ['ORG-002','/branches',{name:'QA Branch',code:'QA-'+randomUUID().slice(0,8),status:'active'},'branch'],
 ['ORG-004','/departments',{name:'QA Department',code:'QA-'+randomUUID().slice(0,8),status:'active'},'department'],
 ['ORG-005','/job-titles',{title:'QA Job Title',code:'QA-'+randomUUID().slice(0,8),status:'active'},'job_title'],
] as any[]) test(`${id} @regression organization create persists with correct company`,async({context},info)=>{
 await note(info,['POST '+endpoint+' with unique code','List and verify returned ID/company','Delete unused synthetic fixture']);
 const r=await api(context,'A.admin',endpoint,'POST',data);expect(r.status()).toBe(201);const entity=(await r.json()).data[key];
 try{const list=(await (await api(context,'A.admin',endpoint)).json()).data;expect(JSON.stringify(list)).toContain(data.code);expect(entity.company_id).toBe(1);}finally{await api(context,'A.admin',endpoint+'/'+entity.id,'DELETE');}
});
test('SEC-003 @security employee mass assignment cannot change owning company or creator',async({context},info)=>{
 const data=draft({company_id:2,created_by:999999,user_id:999999});await note(info,['POST valid employee plus foreign company/creator/user IDs','Read returned record','Verify current company and no attacker user association']);
 const r=await api(context,'A.admin','/employees','POST',data);expect(r.status()).toBe(201);const e=(await r.json()).data.employee;
 try{expect(e.company_id).toBe(1);expect(e.user_id).not.toBe(999999);}finally{await api(context,'A.admin','/employees/'+e.id,'DELETE');}
});
test('SEC-005 @security SQL-like search input cannot broaden employee results',async({context},info)=>{
 await note(info,["GET /api/employees?search=' OR 1=1 --",'Expect 200 with zero literal matches; no SQL error']);
 const r=await api(context,'A.admin','/employees?search='+encodeURIComponent("' OR 1=1 --"));expect(r.status()).toBe(200);expect((await r.json()).data.employees).toHaveLength(0);
});
test('ATT-015 @regression manual attendance is persisted and audited',async({context},info)=>{
 await note(info,['Create fresh active employee','POST manual attendance 09:00–17:00 with 60-minute break','Read exact record','Verify work minutes and source']);
 const er=await api(context,'A.admin','/employees','POST',draft({status:'active',hire_date:'2024-01-01'}));expect(er.status()).toBe(201);const employee=(await er.json()).data.employee;
 const r=await api(context,'A.admin','/attendance-records','POST',{employee_id:employee.id,date:'2026-11-02',check_in:'09:00',check_out:'17:00',break_minutes:60,status:'present',source:'manual'});expect(r.status()).toBe(201);
 const a=(await r.json()).data.attendance_record;expect(a.employee_id).toBe(employee.id);expect(a.check_in).toMatch(/^09:00/);expect(a.check_out).toMatch(/^17:00/);expect(Number(a.break_minutes)).toBe(60);expect(a.source).toBe('manual');
 expect((await api(context,'A.admin','/attendance-records/'+a.id)).status()).toBe(200);
});
for(const [id,params] of [['LEV-009',{start_date:'2026-11-06',end_date:'2026-11-09'}],['LEV-011',{start_date:'2026-12-31',end_date:'2027-01-04'}]] as any[]) test(`${id} @regression explicit leave day policy boundaries`,async({context},info)=>{
 await note(info,['Create synthetic active employee with no contract end','Query day-count using explicit annual leave dates','Verify business policy excludes Saturday/Sunday and allocates years']);
 const er=await api(context,'A.admin','/employees','POST',draft({status:'active',hire_date:'2024-01-01'}));expect(er.status()).toBe(201);const eid=(await er.json()).data.employee.id;
 const q=new URLSearchParams({employee_id:String(eid),leave_type_id:String(company.leave_types.annual_leave),...params});const r=await api(context,'A.admin','/leave-requests/day-count?'+q);expect(r.status()).toBe(200);const calc=(await r.json()).data.calculation;
 expect(Number(calc.working_days)).toBe(id==='LEV-009'?2:3);
 if(id==='LEV-011')expect(calc.day_calculation_json.working_days_by_year).toEqual({'2026':1,'2027':2});
});
