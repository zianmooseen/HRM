import {test,expect,api,note,budget,trackEmployee} from '../support/fixtures.js';
import {randomUUID} from 'node:crypto';
test('UI-014 @completion @critical cross-engine employee create persisted detail and cancel',async({page,context},info)=>{
 await note(info,['Authenticate through the normal company-admin login fixture','Create unique draft through accessible employee form','Verify persisted API data and rendered detail','Navigate to create and cancel without mutation']);
 await budget('A.admin',20);
 const code='QA-ENGINE-'+randomUUID().slice(0,8);let id:number|undefined;
 try{await page.goto('/employees/create',{waitUntil:'domcontentloaded'});await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
  await page.getByTestId('employee-code').fill(code);await page.getByTestId('employee-first-name').fill('Engine');await page.getByTestId('employee-last-name').fill('Fixture');
  await page.getByTestId('employee-submit').click();await expect(page).toHaveURL(/\/employees\/\d+$/);id=Number(new URL(page.url()).pathname.split('/').pop());trackEmployee(context, 'A', id, code);
  expect((await (await api(context,'A.admin','/employees/'+id)).json()).data.employee.employee_code).toBe(code);
  await expect(page.getByRole('heading').filter({hasText:'Engine Fixture'})).toBeVisible();
  const employees=page.locator('nav[aria-label="Main navigation"]').getByRole('link',{name:'Employees',exact:true});
  if(!await employees.isVisible())await page.getByRole('button',{name:'Toggle navigation',exact:true}).click();
  await employees.click();await page.getByRole('link',{name:'Create employee',exact:true}).click();
  await page.getByRole('button',{name:'Cancel',exact:true}).first().click();await expect(page).toHaveURL(/\/employees$/);
  expect((await (await api(context,'A.admin','/employees?search='+code)).json()).data.employees).toHaveLength(1);
 }finally{if(id)trackEmployee(context, 'A', id, code);}
});
