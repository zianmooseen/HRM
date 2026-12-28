import {test,expect,api,note,trackEmployee,budget} from '../support/fixtures.js';
import {randomUUID} from 'node:crypto';

async function ready(page:any,url:string) {
 await page.goto(url,{waitUntil:'domcontentloaded'});
 await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
}
async function fields(page:any,code:string,first='QA',last='Completion') {
 await page.getByTestId('employee-code').fill(code);
 await page.getByTestId('employee-first-name').fill(first);
 await page.getByTestId('employee-last-name').fill(last);
}
async function submit(page:any) {
 await page.getByTestId('employee-submit').click();
 await expect(page).toHaveURL(/\/employees\/\d+$/);
 return Number(new URL(page.url()).pathname.split('/').pop());
}
for(const [id,width,height] of [['UI-001',1440,900],['UI-002',390,844],['UI-003',768,1024]] as const) {
 test(`${id} @completion @regression authenticated navigation and form at ${width}px`,async({page},info)=>{
  await note(info,[`Set viewport ${width}x${height}`,'Use the authenticated navigation search to visit Employees, Branches and Payroll','Check main page headings, reachable create controls and no document-level horizontal overflow']);
  await page.setViewportSize({width,height});await ready(page,'/');
  for(const [label,url,heading] of [['Employees','/employees','Employees'],['Branches','/settings/branches','Branches'],['Payroll','/payroll','Payroll']] ) {
   if(!await page.getByLabel('Search navigation',{exact:true}).isVisible())await page.getByRole('button',{name:'Toggle navigation',exact:true}).click();
   await page.getByLabel('Search navigation',{exact:true}).fill(label);
   await page.locator('nav[aria-label="Main navigation"]').locator(`a[href="${url}"]`).click();
   await expect(page.getByRole('heading',{name:heading,exact:true}).first()).toBeVisible();
   expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'No unintended document-level horizontal overflow').toBeTruthy();
  }
 });
}
test('UI-005 @completion English core forms have left-to-right layout',async({page},info)=>{
 await note(info,['Open create employee in en-GB','Check computed direction for main content, labels and inputs']);
 await ready(page,'/employees/create');
 for(const loc of [page.locator('#main-content'),page.getByTestId('employee-code'),page.getByTestId('employee-first-name')])expect(await loc.evaluate(e=>getComputedStyle(e).direction)).toBe('ltr');
 await expect(page.getByRole('heading',{name:'Create employee',exact:true})).toBeVisible();
});
test('UI-006 @completion Arabic employee input survives save display and refresh',async({page,context},info)=>{
 await note(info,['Fill employee create form with Arabic first and last names','Save through UI','Check displayed name and API fields','Refresh and compare again']);
 const code='QA-AR-'+randomUUID().slice(0,8);let id:number|undefined;
 try{await ready(page,'/employees/create');await fields(page,code,'ليلى','اختبار');id=await submit(page);trackEmployee(context, 'A', id, code);
  await expect(page.getByRole('heading').filter({hasText:'ليلى اختبار'})).toBeVisible();
  const e=(await (await api(context,'A.admin','/employees/'+id)).json()).data.employee;expect(e.first_name).toBe('ليلى');expect(e.last_name).toBe('اختبار');
  await page.reload();await expect(page.getByRole('heading').filter({hasText:'ليلى اختبار'})).toBeVisible();
 }finally{if(id)trackEmployee(context, 'A', id, code);}
});
test('UI-007 @completion keyboard completes required employee fields and submits',async({page,context},info)=>{
 await note(info,['Open create employee','Focus code then use keyboard input and Tab through required fields','Check focus and visible focus style','Submit using Enter and verify saved record']);
 const code='QA-KEY-'+randomUUID().slice(0,8);let id:number|undefined;
 try{await ready(page,'/employees/create');await page.getByTestId('employee-code').focus();await page.keyboard.insertText(code);
  await page.keyboard.press('Tab');await expect(page.getByTestId('employee-first-name')).toBeFocused();
  expect(await page.getByTestId('employee-first-name').evaluate(e=>getComputedStyle(e).outlineStyle)).not.toBe('none');
  await page.keyboard.insertText('Keyboard');await page.keyboard.press('Tab');await expect(page.getByTestId('employee-last-name')).toBeFocused();await page.keyboard.insertText('Fixture');
  await page.keyboard.press('Enter');await expect(page).toHaveURL(/\/employees\/\d+$/);id=Number(new URL(page.url()).pathname.split('/').pop());trackEmployee(context, 'A', id, code);
  expect((await (await api(context,'A.admin','/employees/'+id)).json()).data.employee.employee_code).toBe(code);
 }finally{if(id)trackEmployee(context, 'A', id, code);}
});
test('UI-009 @completion server field error is associated with the duplicate code input',async({page},info)=>{
 await note(info,['Submit create employee using existing code QA-A-AR','Wait for visible server validation error','Require the invalid code input to expose aria-invalid and a referenced error message']);
 await ready(page,'/employees/create');await fields(page,'QA-A-AR');await page.getByTestId('employee-submit').click();
 await expect(page.locator('form .error')).toBeVisible();
 const code=page.getByTestId('employee-code');await expect(code).toHaveAttribute('aria-invalid','true');
 const refs=(await code.getAttribute('aria-describedby')||'').split(/\s+/).filter(Boolean);expect(refs.length).toBeGreaterThan(0);
 expect(await page.evaluate(ids=>ids.some(id=>Boolean(document.getElementById(id)?.textContent?.trim())),refs)).toBeTruthy();
});
test('UI-010 @completion pending save prevents duplicate submission and persists once',async({page,context},info)=>{
 await note(info,['Hold the normal POST /employees request at the browser network boundary','Submit valid form','Check Saving/disabled control and dispatch a second click','Release and check exactly one saved employee']);
 const code='QA-WAIT-'+randomUUID().slice(0,8);let id:number|undefined;let posts=0;let release!:()=>void;
 const gate=new Promise<void>(r=>release=r);
 await page.route(/\/api\/employees(?:\?.*)?$/,async route=>{if(route.request().method()==='POST'){posts++;await gate;}await route.continue();});
 try{await ready(page,'/employees/create');await fields(page,code);await page.getByTestId('employee-submit').click();await expect.poll(()=>posts,{timeout:10_000}).toBe(1);
  await expect(page.getByTestId('employee-submit')).toBeDisabled();await expect(page.getByTestId('employee-submit')).toHaveText('Saving...');
  await page.getByTestId('employee-submit').evaluate((e:HTMLButtonElement)=>e.click());expect(posts).toBe(1);release();
  await expect(page).toHaveURL(/\/employees\/\d+$/);id=Number(new URL(page.url()).pathname.split('/').pop());trackEmployee(context, 'A', id, code);
  expect((await (await api(context,'A.admin','/employees?search='+code)).json()).data.employees).toHaveLength(1);
 }finally{release();if(id)trackEmployee(context, 'A', id, code);}
});
test('UI-011 @completion filtered empty list has a meaningful message and create action',async({page},info)=>{
 await note(info,['Open employee list','Filter by an impossible code','Check meaningful empty message and reachable create action']);
 await ready(page,'/employees');await page.getByLabel('Filter employee code',{exact:true}).fill('QA-NO-MATCH-'+randomUUID());
 await expect(page.getByText('No employees match the selected filters.',{exact:true})).toBeVisible();
 await expect(page.getByRole('link',{name:'Create employee',exact:true})).toBeVisible();
});
test('UI-012 @completion failed mutation shows an error and supports a successful resubmission',async({page,context},info)=>{
 await note(info,['Abort the first POST /employees without contacting the server','Check error and absence of record','Restore network and resubmit','Check one persisted employee and no false success']);
 const code='QA-NET-'+randomUUID().slice(0,8);let id:number|undefined,aborted=false;
 await page.route(/\/api\/employees(?:\?.*)?$/,async route=>{if(route.request().method()==='POST'&&!aborted){aborted=true;await route.abort('failed');}else await route.continue();});
 try{await ready(page,'/employees/create');await fields(page,code);await page.getByTestId('employee-submit').click();
  await expect(page.locator('form .error')).toBeVisible();await expect(page.getByTestId('employee-submit')).toBeEnabled();
  expect((await (await api(context,'A.admin','/employees?search='+code)).json()).data.employees).toHaveLength(0);
  id=await submit(page);trackEmployee(context, 'A', id, code);expect((await (await api(context,'A.admin','/employees?search='+code)).json()).data.employees).toHaveLength(1);
 }finally{if(id)trackEmployee(context, 'A', id, code);}
});
test('UI-013 @completion refresh and back never repeat employee creation',async({page,context},info)=>{
 await note(info,['Create employee via form','Reload detail page','Navigate to list then browser Back','Check one record and unchanged ID']);
 const code='QA-HIST-'+randomUUID().slice(0,8);let id:number|undefined;
 try{await ready(page,'/employees/create');await fields(page,code);id=await submit(page);trackEmployee(context, 'A', id, code);await page.reload();
  await page.goto('/employees');await page.goBack();await expect(page).toHaveURL(new RegExp('/employees/'+id+'$'));
  const rows=(await (await api(context,'A.admin','/employees?search='+code)).json()).data.employees;expect(rows).toHaveLength(1);expect(rows[0].id).toBe(id);
 }finally{if(id)trackEmployee(context, 'A', id, code);}
});

test('Interface language switches the account menu, navigation and forms, and persists after reload', async ({ page, accountKey }) => {
 await ready(page, '/employees/create');
 const html = page.locator('html');
 const account = page.locator('summary[aria-label="Account menu"]');
 await expect(html).toHaveAttribute('lang', 'en');
 await account.click();
 await page.getByLabel('Language', { exact: true }).selectOption('ar');
 await expect(html).toHaveAttribute('lang', 'ar');
 await expect(html).toHaveAttribute('dir', 'rtl');
 await expect(page.getByRole('heading', { name: 'إنشاء ملف موظف', exact: true })).toBeVisible();
 await expect(page.getByLabel('الاسم الأول', { exact: true })).toBeVisible();

 const arabicAccount = page.locator('summary[aria-label="قائمة الحساب"]');
 await expect(page.locator('.account-dropdown')).toBeHidden();
 await expect(arabicAccount).toBeFocused();
 expect(await arabicAccount.evaluate(element => element.getBoundingClientRect().x > innerWidth / 2)).toBeTruthy();
 // Reserve room for the payroll page's parallel API calls and the separate SSR reload.
 await budget(accountKey, 8);
 await page.getByLabel('البحث في التنقل', { exact: true }).fill('الرواتب');
 await page.locator('nav a[href="/payroll"]').click();
 await expect(page.getByRole('heading', { name: 'الرواتب', exact: true })).toBeVisible();
 await budget(accountKey, 8);
 await page.reload();
 await expect(html).toHaveAttribute('dir', 'rtl');
 await expect(page.getByRole('heading', { name: 'الرواتب', exact: true })).toBeVisible();

 await arabicAccount.click();
 await page.getByLabel('اللغة', { exact: true }).selectOption('en');
 await expect(html).toHaveAttribute('lang', 'en');
 await expect(html).toHaveAttribute('dir', 'ltr');
 await expect(page.getByRole('heading', { name: 'Payroll', exact: true })).toBeVisible();
 await expect(page.locator('.account-dropdown')).toBeHidden();
 await expect(account).toBeFocused();
});
