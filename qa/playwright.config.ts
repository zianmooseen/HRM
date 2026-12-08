import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';
const stage=process.env.QA_STAGE || 'manual';
const state=process.env.QA_STATE;
if (!state?.startsWith('/private/tmp/hrm-playwright-') || process.env.QA_BASE_URL !== 'http://localhost:18185') {
  throw new Error('Use npm run qa: the Playwright suite requires its guarded, isolated local runtime.');
}
export default defineConfig({
  testDir:'./tests', timeout:120_000, expect:{timeout:15_000}, workers:1,
  fullyParallel:false, retries:0, forbidOnly:true,
  outputDir:`../reports/qa/test-results/${stage}`,
  reporter:[['list'],['html',{outputFolder:`../reports/qa/playwright-html/${stage}`,open:'never'}],
    ['json',{outputFile:`../reports/qa/raw/${stage}.json`}],['junit',{outputFile:`../reports/qa/${stage}-junit.xml`}]],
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
