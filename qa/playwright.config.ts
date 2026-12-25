import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';
import fs from 'node:fs';
const stage=process.env.QA_STAGE || 'manual';
const state=process.env.QA_STATE;
const reportDir=process.env.QA_REPORT_DIR || path.resolve('../reports/qa');
const baseURL=process.env.QA_BASE_URL;
if (!state || !path.isAbsolute(state) || !/^hrm-playwright-[a-f0-9]{16}$/.test(path.basename(state))
  || !/^http:\/\/localhost:\d{1,5}$/.test(baseURL || '')
  || JSON.parse(fs.readFileSync(path.join(state,'runtime.json'),'utf8')).base_url !== baseURL) {
  throw new Error('Use npm run qa: the Playwright suite requires its guarded, isolated local runtime.');
}
export default defineConfig({
  testDir:'./tests', timeout:120_000, expect:{timeout:15_000}, workers:1,
  fullyParallel:false, retries:0, forbidOnly:true,
  outputDir:path.join(reportDir,'test-results',stage),
  reporter:[['list'],['html',{outputFolder:path.join(reportDir,'playwright-html',stage),open:'never'}],
    ['json',{outputFile:path.join(reportDir,'raw',`${stage}.json`)}],['junit',{outputFile:path.join(reportDir,`${stage}-junit.xml`)}]],
  use:{baseURL:process.env.QA_BASE_URL, timezoneId:'Asia/Dubai', locale:'en-GB',
    screenshot:'only-on-failure',trace:'retain-on-failure',video:'retain-on-failure',
    actionTimeout:15_000,navigationTimeout:30_000},
  projects:[
    {name:'chromium',use:{...devices['Desktop Chrome']}},
    {name:'firefox',testMatch:/(smoke|completion-engines).spec.ts/,use:{...devices['Desktop Firefox']}},
    {name:'webkit',testMatch:/(smoke|completion-engines).spec.ts/,use:{...devices['Desktop Safari']}},
    {name:'mobile-chromium',testMatch:/(smoke|completion-engines).spec.ts/,use:{...devices['Pixel 7']}},
  ],
});
