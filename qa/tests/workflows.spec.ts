import {test,expect,api,manifest,note,login,budget} from '../support/fixtures.js';
import {randomUUID} from 'node:crypto';

test.describe('new client first payroll',()=>{
 test.use({accountKey:'platform'});
 test('E2E-001 @critical platform client setup onboarding and first payroll reconcile',async({page,browser,context},info)=>{
  await note(info,['Sign in platform admin and open Add client','Create a unique synthetic company/admin through UI','Sign in the new admin in an empty context','Create draft employee with AED 9000 full-April salary','Complete required onboarding task','Run first payroll and verify one AED 9000 slip','Approve, deny rerun, verify immutable totals','Record under-one-year termination and verify zero gratuity plus retained service history']);
  info.setTimeout(240_000);
  const unique=randomUUID().slice(0,8);const company='QA Workflow '+unique;const username='qa.workflow.'+unique;
  await page.goto('/platform/companies',{waitUntil:'domcontentloaded'});
  await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
  await page.getByRole('button',{name:'Add client',exact:true}).click();
  await page.getByLabel('Company name',{exact:true}).fill(company);
  await page.getByLabel('Admin name',{exact:true}).fill('QA Workflow Admin');
  await page.getByLabel('Admin email',{exact:true}).fill(username+'@example.test');
  await page.getByLabel('Admin username',{exact:true}).fill(username);
  const password=manifest.accounts.platform.password;
  await page.getByLabel('Initial password',{exact:false}).fill(password);
  await page.getByRole('button',{name:'Create client',exact:true}).click();
  await expect(page.getByRole('table',{name:'Client setup',exact:true}).getByRole('cell',{name:company,exact:true})).toBeVisible({timeout:45_000});
  const clients=(await (await api(context,'platform','/platform/clients')).json()).data.clients;
  const client=clients.find((c:any)=>c.company_name===company);expect(client.provisioning_status).toBe('ready');
  manifest.accounts['C.workflow']={login:username,password,role:'company_admin',company,company_id:client.company_id,client_id:client.id};
  const c=await browser.newContext({baseURL:process.env.QA_BASE_URL,storageState:{cookies:[],origins:[]}});
  try{
   await login(await c.newPage(),'C.workflow');
   const employeeResponse=await api(c,'C.workflow','/employees','POST',{employee_code:'QA-WORKFLOW',first_name:'QA',last_name:'Workflow',status:'draft',hire_date:'2026-04-01',contract_start_date:'2026-04-01',basic_salary:'9000.00'});expect(employeeResponse.status()).toBe(201);const employee=(await employeeResponse.json()).data.employee;
   const templateResponse=await api(c,'C.workflow','/onboarding-templates','POST',{name:'QA Required Review',status:'active',tasks:[{title:'HR review',task_type:'hr_review',required:true,sort_order:0}]});expect(templateResponse.status()).toBe(201);const template=(await templateResponse.json()).data.onboarding_template;
   const start=await api(c,'C.workflow',`/employees/${employee.id}/onboarding/start`,'POST',{onboarding_template_id:template.id});expect(start.status()).toBe(201);const onboard=(await start.json()).data.onboarding_case;
   expect((await api(c,'C.workflow',`/onboarding-cases/${onboard.id}/complete`,'POST')).status()).toBe(422);
   for(const task of onboard.tasks){expect((await api(c,'C.workflow','/onboarding-tasks/'+task.id,'POST',{status:'completed'})).status()).toBe(200);}
   expect((await api(c,'C.workflow',`/onboarding-cases/${onboard.id}/complete`,'POST')).status()).toBe(200);
   expect((await (await api(c,'C.workflow','/employees/'+employee.id)).json()).data.employee.status).toBe('active');
   const periodResponse=await api(c,'C.workflow','/payroll-periods','POST',{period_start:'2026-04-01',period_end:'2026-04-30',pay_date:'2026-05-01'});expect(periodResponse.status()).toBe(201);const period=(await periodResponse.json()).data.payroll_period;
   expect((await api(c,'C.workflow',`/payroll-periods/${period.id}/run`,'POST')).status()).toBe(200);
   const data=(await (await api(c,'C.workflow','/payroll-periods/'+period.id)).json()).data;
   expect(data.payslips).toHaveLength(1);expect(data.payslips[0].gross_pay).toBe('9000.00');expect(data.payslips[0].total_deductions).toBe('0.00');expect(data.payslips[0].net_pay).toBe('9000.00');
   expect((await api(c,'C.workflow',`/payroll-periods/${period.id}/approve`,'POST')).status()).toBe(200);
   expect((await api(c,'C.workflow',`/payroll-periods/${period.id}/run`,'POST')).status()).toBe(422);
   const approved=(await (await api(c,'C.workflow','/payroll-periods/'+period.id)).json()).data;expect(approved.payroll_period.status).toBe('approved');expect(approved.payslips[0].net_pay).toBe('9000.00');
   const terminated=await api(c,'C.workflow',`/employees/${employee.id}/termination`,'POST',{termination_date:'2026-04-30',last_working_date:'2026-04-30',termination_type:'mutual',termination_reason:'Synthetic completed short contract'});expect(terminated.status()).toBe(201);const settlement=(await terminated.json()).data.employee_termination;expect(settlement.gratuity_amount).toBe('0.00');expect(settlement.final_settlement_amount).toBe('0.00');
   const history=await api(c,'C.workflow',`/employees/${employee.id}/service-periods`);expect(history.status()).toBe(200);await info.attach('workflow-persisted-results',{body:JSON.stringify({client,approved,settlement,history:await history.json()}),contentType:'application/json'});
  }finally{await c.close();}
 });
});
