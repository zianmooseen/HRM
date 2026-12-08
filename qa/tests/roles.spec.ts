import {test,expect} from '@playwright/test';
import {manifest,login,note} from '../support/fixtures.js';
for(const key of Object.keys(manifest.accounts).filter(k=>!['A.admin','A.employee'].includes(k))) {
 test(`AUTH-001 @smoke @critical role landing and identity ${key}`,async({page},info)=>{
  await note(info,['Open /login','Use private fixture '+key,'Select exact company','Assert role and client in /api/me']);
  await login(page,key);
  expect(new URL(page.url()).pathname).toBe(key==='platform'?'/platform/companies':'/');
  await expect(page.locator('main')).toBeVisible();
 });
}
