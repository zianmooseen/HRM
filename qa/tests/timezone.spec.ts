import {test,expect} from '@playwright/test';
import {login,note} from '../support/fixtures.js';

test('ATT-013 @regression Dubai midnight defaults attendance to the local business date',async({page},info)=>{
 await note(info,['Sign in as A.hr_manager in an independent context','Fix browser time to 2026-12-31 20:30 UTC = 2027-01-01 00:30 Asia/Dubai','Open Attendance and wait for hydration','Open New attendance record','Expect Date = 2027-01-01; no mutation is submitted']);
 await login(page,'A.hr_manager');
 await page.clock.setFixedTime(new Date('2026-12-31T20:30:00Z'));
 await page.goto('/attendance',{waitUntil:'domcontentloaded'});
 await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
 await page.getByRole('button',{name:'New attendance record',exact:true}).click();
 await expect(page.locator('.action-form-panel').first().getByLabel('Date',{exact:true})).toHaveValue('2027-01-01');
});
