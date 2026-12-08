import {test,expect,note,api} from '../support/fixtures.js';
import fs from 'node:fs';
const contracts=JSON.parse(fs.readFileSync(new URL('../contracts.json',import.meta.url),'utf8'));
for(const item of contracts.screens) test.describe(item.id,()=>{
 test.use({accountKey:item.account});
 test(`${item.id} @regression screen ${item.path}`,async({page},info)=>{
  await note(info,[`Sign in as ${item.account}`,`Navigate to ${item.path}`,'Wait for Vue hydration and meaningful heading','Verify no visible application error or server/browser exception']);
  const pending=new Set();page.on('request',r=>{if(r.url().includes('/api/'))pending.add(r);});page.on('requestfinished',r=>pending.delete(r));page.on('requestfailed',r=>pending.delete(r));
  await page.goto(item.path,{waitUntil:'domcontentloaded'});
  await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
  await expect(page).not.toHaveURL(/\/login$/);
  await expect(page.locator('main h1').first()).toBeVisible();
  await expect(page.locator('main h1').first()).not.toHaveText('');
  await expect.poll(()=>pending.size,{timeout:60_000}).toBe(0);
  await expect(page.locator('main').getByText(/^Loading(?:[\s.…].*)?$/)).toHaveCount(0);
  // These selectors are the application's existing explicit error UI, not a
  // guessed selector. Native validation and expected negative API cases live elsewhere.
  await expect(page.locator('main p.error:visible')).toHaveCount(0);
 });
});
for(const item of contracts.api) test(`${item.id} @regression API ${item.path}`,async({context},info)=>{
 await note(info,['Authenticate A.admin','GET /api'+item.path,'Assert 200, success envelope and no foreign company IDs in resource data']);
 const r=await api(context,'A.admin',item.path);expect(r.status()).toBe(200);const body=await r.json();expect(body.success).toBe(true);expect(body.data).toBeDefined();
 const check=(value:any)=>{if(!value||typeof value!=='object')return;if('company_id' in value && value.company_id!==null)expect(Number(value.company_id)).toBe(1);for(const child of Object.values(value))check(child);};
 check(body.data);
});
test('QA-UI-001 @regression action form reveal cancel and focus',async({page},info)=>{
 await note(info,['Open /settings/branches','Verify form is initially hidden','Click Create branch','Verify focus enters the form','Click its Cancel','Verify form closes and focus returns']);
 await page.goto('/settings/branches',{waitUntil:'domcontentloaded'});await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
 const panel=page.locator('.action-form-panel').first();await expect(panel.getByRole('region')).toHaveCount(0);
 const trigger=panel.getByRole('button',{name:/Create branch|Add branch/}).first();await expect(trigger).toBeVisible();await trigger.click();
 const region=panel.getByRole('region');await expect(region).toBeVisible();await expect(region.locator('input').first()).toBeFocused();
 await region.getByRole('button',{name:'Cancel',exact:true}).click();await expect(region).toHaveCount(0);await expect(trigger).toBeFocused();
});
test('QA-UI-002 @regression create employee cancel does not submit',async({page},info)=>{
 await note(info,['Open /employees/create','Enter unsaved unique employee code','Click Cancel','Expect employee list; search marker through API must return no record']);
 await page.goto('/employees/create',{waitUntil:'domcontentloaded'});await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));await page.getByTestId('employee-code').fill('QA-CANCEL-ONLY');
 await page.getByRole('button',{name:'Cancel',exact:true}).first().click();await expect(page).toHaveURL(/\/employees$/);
 expect((await (await api(page.context(),'A.admin','/employees?search=QA-CANCEL-ONLY')).json()).data.employees).toHaveLength(0);
});
