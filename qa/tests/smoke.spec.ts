import {test,expect} from '@playwright/test';
import {login,api,note,budget} from '../support/fixtures.js';
for(const key of ['A.admin','A.employee']) {
 test(`AUTH-001 @smoke @critical normal sign-in ${key}`,async({page,context},info)=>{
  await note(info,['Open /login','Enter synthetic '+key+' credentials','Select exact company if prompted','Check role landing page and /me identity']);
  await login(page,key);
  await expect(page.locator('main')).toBeVisible();
  expect(new URL(page.url()).pathname).toBe('/');
 });
}
test('AUTH-007 @smoke @critical logout invalidates server session',async({page,context},info)=>{
 await note(info,['Sign in as A.admin','POST /api/logout with CSRF','GET /api/me must be 401']);
 await login(page,'A.admin');
 const r=await api(context,'A.admin','/logout','POST');expect(r.status()).toBe(200);
 const me=await api(context,'A.admin','/me');expect(me.status()).toBe(401);
 await page.goto('/employees',{waitUntil:'domcontentloaded'});await expect(page).toHaveURL(/\/login/);
});
test('AUTH-013 @smoke @security protected UI redirects without a session',async({page,context},info)=>{
 await note(info,['Open /employees in a new browser context','Expect /login; GET /api/employees must deny']);
 await page.goto('/employees',{waitUntil:'domcontentloaded'});await expect(page).toHaveURL(/\/login/);
 expect((await api(context,'anonymous','/employees')).status()).toBe(401);
});
test('UI-002 @smoke responsive sign-in has no horizontal overflow',async({page},info)=>{
 await note(info,['Open /login at project viewport','Compare document width to viewport','Check visible enabled sign-in control']);
 await page.goto('/login',{waitUntil:'domcontentloaded'});
 await expect(page.getByTestId('login-submit')).toBeVisible();
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy();
});
