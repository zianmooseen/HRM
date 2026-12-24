# Defect register

Historical QA evidence. For current fixed, partial, in-progress and planned statuses, use the [maintained defect tracker](../../docs/defects/README.md).

21 observed roots. Missing/unimplemented capabilities and specification blockers are tracked in scenario-results.csv rather than disguised as executed failures.

## QA-DEF-001 — S2
Scenarios: ORG-008. Module: Company and organization.
Tenant/role: Company A company admin; Chromium, authenticated normal UI session.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Reject deletion of an employee's assigned branch with 409/422 until reassignment, keeping the branch available.
Observed result: DELETE returned success while the synthetic employee still referenced the branch. The branch was soft-deleted without reassignment.
Assertion evidence:
```text
Error: [2mexpect([22m[31mreceived[39m[2m).[22mtoContain[2m([22m[32mexpected[39m[2m) // indexOf[22m

Expected value: [32m200[39m
Received array: [31m[409, 422][39m

  36 |  const br=await api(context,'A.admin','/branches','POST',{name:'QA referenced',code:'QA-'+randomUUID().slice(0,8),status:'active'});expect(br.status()).toBe(201);const branch=(await br.json()).data.branch;
  37 |  const er=await api(context,'A.admin','/employees','POST',{employee_code:'QA-'+randomUUID().slice(0,10),first_name:'QA',last_name:'Branch',status:'draft',branch_id:branch.id});expect(er.status()).toBe(201);
> 38 |  const del=await api(context,'A.admin','/branches/'+branch.id,'DELETE');expect([409,422]).toContain(del.status());
     |                                                                                           ^
  39 | });
  40 | test('SEC-004 @security stored script-like employee name is rendered inertly',async({page,context},info)=>{
  41 |  await note(info,['Create draft with script-like display_name','Open its detail screen','Verify exact inert heading and no script execution']);
    at /Users/zianm/Desktop/code/HRM/qa/tests/edge.spec.ts:38:91
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/BranchController.php: destroy soft-deletes a referenced branch without requiring employee reassignment.
Proposed fix (review only): Validate active employee references before branch deletion and require an explicit reassignment workflow. Apply the check atomically. No application fix applied.
Reproduction and evidence:
- `ORG-008 @regression referenced branch cannot be silently deleted` / chromium; source `edge.spec.ts:34`; raw evidence `reports/qa/raw/modules.json`.
  1. Create unique branch and an employee assigned to it
  2. DELETE branch without reassignment
  3. Expect 422/409 rather than silent dangling assignment
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/edge-ORG-008-regression-re-2e9c8--cannot-be-silently-deleted-chromium/attachments/API-failure-screenshot-4b14b5247c0169d7daf2cd86e738bab6e412d2a7.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/edge-ORG-008-regression-re-2e9c8--cannot-be-silently-deleted-chromium/video.webm`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/edge-ORG-008-regression-re-2e9c8--cannot-be-silently-deleted-chromium/test-failed-1.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/edge-ORG-008-regression-re-2e9c8--cannot-be-silently-deleted-chromium/error-context.md`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/edge-ORG-008-regression-re-2e9c8--cannot-be-silently-deleted-chromium/trace.zip`

## QA-DEF-002 — S2
Scenarios: ORG-007. Module: Company and organization.
Tenant/role: Company A company admin; Chromium, authenticated normal UI session.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: After X reports to Y, reject Y reporting to X with 422 and preserve Y's previous manager.
Observed result: The second manager update returned 200, accepting a two-employee reporting cycle.
Assertion evidence:
```text
Error: [2mexpect([22m[31mreceived[39m[2m).[22mtoBe[2m([22m[32mexpected[39m[2m) // Object.is equality[22m

Expected: [32m422[39m
Received: [31m200[39m

  37 |  expect(xr.status()).toBe(201);expect(yr.status()).toBe(201);const xid=(await xr.json()).data.employee.id,yid=(await yr.json()).data.employee.id;
  38 |  try{expect((await api(context,'A.admin','/employees/'+xid,'PUT',{...x,manager_employee_id:yid})).status()).toBe(200);
> 39 |  const bad=await api(context,'A.admin','/employees/'+yid,'PUT',{...y,manager_employee_id:xid});expect(bad.status()).toBe(422);expect((await (await api(context,'A.admin','/employees/'+yid)).json()).data.employee.manager_employee_id).toBeNull();}
     |                                                                                                                     ^
  40 |  finally{await api(context,'A.admin','/employees/'+xid,'DELETE');await api(context,'A.admin','/employees/'+yid,'DELETE');}
  41 | });
  42 | test.describe('salary create permission',()=>{
    at /Users/zianm/Desktop/code/HRM/qa/tests/modules.spec.ts:39:117
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/EmployeeController.php: only direct self-reporting is checked; ancestor cycles are not checked.
Proposed fix (review only): Check the proposed manager's ancestor chain within the tenant and reject cycles, including longer chains. No application fix applied.
Reproduction and evidence:
- `ORG-007 @regression circular reporting hierarchy is rejected` / chromium; source `modules.spec.ts:34`; raw evidence `reports/qa/raw/modules.json`.
  1. Create draft employees X and Y
  2. Set X.manager=Y
  3. Attempt Y.manager=X
  4. Expect 422 and unchanged Y.manager
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-ORG-007-regression-4444d-rting-hierarchy-is-rejected-chromium/attachments/API-failure-screenshot-c8d92eae6e4588b57151c0ec4768992aa6b7897c.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-ORG-007-regression-4444d-rting-hierarchy-is-rejected-chromium/video.webm`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-ORG-007-regression-4444d-rting-hierarchy-is-rejected-chromium/test-failed-1.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-ORG-007-regression-4444d-rting-hierarchy-is-rejected-chromium/error-context.md`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-ORG-007-regression-4444d-rting-hierarchy-is-rejected-chromium/trace.zip`

## QA-DEF-003 — S1
Scenarios: QA-SEC-001. Module: Discovered regression.
Tenant/role: Company A HR manager without payroll.run or employees.view_salary; independently read back as company admin.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Reject creation with a supplied salary when the actor lacks the same salary-write permission required for updates.
Observed result: HR created the employee with HTTP 201 and basic_salary=9999. An independent company-admin context confirmed the salary persisted. HR's redacted response did not prevent the unauthorized write.
Assertion evidence:
```text
Error: [2mexpect([22m[31mreceived[39m[2m).[22mtoBe[2m([22m[32mexpected[39m[2m) // Object.is equality[22m

Expected: [32m403[39m
Received: [31m201[39m

  52 |    }finally{await admin.close();}
  53 |   }
> 54 |   expect(response.status()).toBe(403);
     |                             ^
  55 |  });
  56 | });
  57 | for(const [id,endpoint,data,key] of [
    at /Users/zianm/Desktop/code/HRM/qa/tests/modules.spec.ts:54:29
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/EmployeeController.php: store lacks the payroll.run salary check present in update.
Proposed fix (review only): Apply salary-write authorization consistently on employee creation and update, and test all salary entry paths. No application fix applied.
Reproduction and evidence:
- `QA-SEC-001 @critical @security HR without payroll permission cannot set salary during create` / chromium; source `modules.spec.ts:44`; raw evidence `reports/qa/raw/modules.json`.
  1. Sign in HR manager: lacks payroll.run and employees.view_salary
  2. POST /api/employees including basic_salary=9999
  3. Expect denial, matching salary-update protection
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-salary-create-perm-6e5b7-ot-set-salary-during-create-chromium/attachments/API-failure-screenshot-4d07b0d8bbc8dc67299872cf2a9b984a025232cf.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-salary-create-perm-6e5b7-ot-set-salary-during-create-chromium/video.webm`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-salary-create-perm-6e5b7-ot-set-salary-during-create-chromium/test-failed-1.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-salary-create-perm-6e5b7-ot-set-salary-during-create-chromium/test-failed-2.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-salary-create-perm-6e5b7-ot-set-salary-during-create-chromium/error-context.md`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/modules/modules-salary-create-perm-6e5b7-ot-set-salary-during-create-chromium/trace.zip`

## QA-DEF-004 — S2
Scenarios: ATT-013. Module: Attendance.
Tenant/role: Company A HR manager; Chromium browser timezone Asia/Dubai.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: At 2026-12-31 20:30 UTC, the new attendance date should default to 2027-01-01 in Asia/Dubai.
Observed result: The visible date input defaulted to 2026-12-31. This read-only test submitted no attendance record.
Assertion evidence:
```text
Error: [2mexpect([22m[31mlocator[39m[2m).[22mtoHaveValue[2m([22m[32mexpected[39m[2m)[22m failed

Locator:  locator('.action-form-panel').first().getByLabel('Date', { exact: true })
Expected: [32m"202[7m7-01-0[27m1"[39m
Received: [31m"202[7m6-12-3[27m1"[39m
Timeout:  15000ms

Call log:
[2m  - Expect "toHaveValue" locator('.action-form-panel').first().getByLabel('Date', { exact: true }) with timeout 15000ms[22m
[2m  - waiting for locator('.action-form-panel').first().getByLabel('Date', { exact: true })[22m
[2m    33 × locator resolved to <input type="date" required="" data-v-68bee741=""/>[22m
[2m       - unexpected value "2026-12-31"[22m


   9 |  await page.waitForFunction(()=>Boolean((document.querySelector('#__nuxt') as any)?.__vue_app__));
  10 |  await page.getByRole('button',{name:'New attendance record',exact:true}).click();
> 11 |  await expect(page.locator('.action-form-panel').first().getByLabel('Date',{exact:true})).toHaveValue('2027-01-01');
     |                                                                                           ^
  12 | });
  13 |
    at /Users/zianm/Desktop/code/HRM/qa/tests/timezone.spec.ts:11:91
```
Probable location (**hypothesis**): frontend/app/pages/attendance/index.vue: resetForm uses toISOString(), selecting the UTC date instead of the Asia/Dubai business date.
Proposed fix (review only): Derive the date from the configured business timezone instead of truncating a UTC ISO timestamp. No application fix applied.
Reproduction and evidence:
- `ATT-013 @regression Dubai midnight defaults attendance to the local business date` / chromium; source `timezone.spec.ts:4`; raw evidence `reports/qa/raw/timezone.json`.
  1. Sign in as A.hr_manager in an independent context
  2. Fix browser time to 2026-12-31 20:30 UTC = 2027-01-01 00:30 Asia/Dubai
  3. Open Attendance and wait for hydration
  4. Open New attendance record
  5. Expect Date = 2027-01-01; no mutation is submitted
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/timezone/timezone-ATT-013-regressio-ae346--to-the-local-business-date-chromium/test-failed-1.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/timezone/timezone-ATT-013-regressio-ae346--to-the-local-business-date-chromium/video.webm`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/timezone/timezone-ATT-013-regressio-ae346--to-the-local-business-date-chromium/error-context.md`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/timezone/timezone-ATT-013-regressio-ae346--to-the-local-business-date-chromium/trace.zip`

## QA-DEF-005 — S1
Scenarios: PAY-003, PAY-004, QA-CALC-002. Module: Payroll.
Tenant/role: Synthetic StoryTestCase company; direct backend payroll service with PostgreSQL central fixture.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Under the explicit calendar_30 April policy, AED 9000 basic salary yields AED 4500 for an April 16 hire, and zero for a January 2027 hire outside the April 2026 pay period. An April 15 termination under the same calendar_30 policy must include AED 4500 earned salary.
Observed result: Both employees received AED 9000. The full-month control passed. These are independent employment-window fixtures, not a universal claim about all payroll divisors. The termination fixture returned AED 0 instead of AED 4500 earned salary.
Assertion evidence:
```text
Tests\Feature\QaIndependentCalculationTest::test_independent_calendar_30_payroll with data set "PAY-003"
Independent calendar_30 employment-window fixture differs.
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'4500.00'
+'9000.00'

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:83
```
Probable location (**hypothesis**): backend/app/Services/Payroll/PayrollCalculator.php: basic salary is not intersected with employment dates; terminated employees lose earned period salary.
Proposed fix (review only): Intersect employment dates with the pay period before applying the configured divisor to salary and recurring components; cover termination dates and non-30-day periods. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaIndependentCalculationTest::test_independent_calendar_30_payroll with data set "PAY-003"` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:73`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create an active employee with AED 9000 basic salary and calendar_30 policy.
  2. Calculate April 1–30, 2026 payroll for hire dates April 16, 2026 and January 1, 2027.
  3. Compare the service output with the independent AED 4500 and AED 0 fixtures.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_independent_calendar_30_payroll --colors=never
- `Tests.Feature.QaIndependentCalculationTest::test_independent_calendar_30_payroll with data set "QA-CALC-002"` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:73`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create an active employee with AED 9000 basic salary and calendar_30 policy.
  2. Calculate April 1–30, 2026 payroll for hire dates April 16, 2026 and January 1, 2027.
  3. Compare the service output with the independent AED 4500 and AED 0 fixtures.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_independent_calendar_30_payroll --colors=never
- `Tests.Feature.QaCompletionTest::test_pay_004_mid_month_termination_salary_is_prorated` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:130`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create an active employee with AED 9000 basic salary and calendar_30 policy.
  2. Calculate April 1–30, 2026 payroll for hire dates April 16, 2026 and January 1, 2027.
  3. Compare the service output with the independent AED 4500 and AED 0 fixtures.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_pay_004_mid_month_termination_salary_is_prorated --colors=never

## QA-DEF-006 — S2
Scenarios: EMI-013, QA-CALC-003. Module: Emiratisation.
Tenant/role: Synthetic non-exempt large_50_plus company; 100 active skilled workers and two skilled UAE citizens, explicit year-end 2026 clock.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: The reviewed year-end 2026 fixture requires 10 skilled UAE citizens (eight missing). The annual per-missing-citizen rate fixture is AED 120000 (10000 monthly × 12).
Observed result: The default calculation required two citizens; the seeded annual contribution rate was AED 96000. Both independently authored tests failed. Applicability and legal-source limits are in qa/legal-review.md.
Assertion evidence:
```text
Tests\Feature\QaIndependentCalculationTest::test_em_i_013_2026_year_end_target_is_ten_percent_not_two_percent
2026 default calculation understates cumulative skilled-worker target.
Failed asserting that 2 is identical to 10.

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:101
```
Probable location (**hypothesis**): backend/database/seeders/LegalRuleSeeder.php and EmiratisationComplianceService.php: annual-growth delta/default contribution used as current cumulative target/rate.
Proposed fix (review only): Version cumulative targets and contribution amounts by effective period, distinguish annual growth from cumulative target, and select rules by calculation date. Validate applicability before showing compliance guidance. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaIndependentCalculationTest::test_em_i_013_2026_year_end_target_is_ten_percent_not_two_percent` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:93`; raw evidence `reports/qa/backend-junit.xml`.
  1. Use the seeded large_50_plus rule with an explicit December 31, 2026 business date.
  2. Calculate requirements for 100 skilled workers and two skilled UAE citizens.
  3. Inspect the seeded annual contribution amount separately; compare with the effective-dated reviewed fixture.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_em_i_013_2026_year_end_target_is_ten_percent_not_two_percent --colors=never
- `Tests.Feature.QaIndependentCalculationTest::test_q_a_cal_c_003_2026_contribution_rate_is_current` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:105`; raw evidence `reports/qa/backend-junit.xml`.
  1. Use the seeded large_50_plus rule with an explicit December 31, 2026 business date.
  2. Calculate requirements for 100 skilled workers and two skilled UAE citizens.
  3. Inspect the seeded annual contribution amount separately; compare with the effective-dated reviewed fixture.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_q_a_cal_c_003_2026_contribution_rate_is_current --colors=never

## QA-DEF-007 — S2
Scenarios: LEV-006. Module: Leave requests.
Tenant/role: Synthetic company administrator using standard authenticated Laravel test requests.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Reject a second identical pending leave request with 422 and retain one request/reservation.
Observed result: The duplicate request returned 201. The test stopped at the denial assertion; subsequent balance-count assertions were not reached and are not claimed as observed evidence.
Assertion evidence:
```text
Tests\Feature\QaIndependentCalculationTest::test_leave_overlap_is_rejected_without_another_balance_reservation
Expected response status code [422] but received 201.
Failed asserting that 201 is identical to 422.

/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/TestResponseAssert.php:45
/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/TestResponse.php:176
/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/Concerns/AssertsStatusCodes.php:221
/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:115
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/LeaveRequestController.php: create does not reject intersecting pending/approved date ranges for the employee before reserving balance.
Proposed fix (review only): Reject intersecting non-cancelled employee leave ranges before reservation, with transaction/locking protection against simultaneous duplicate submissions. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaIndependentCalculationTest::test_leave_overlap_is_rejected_without_another_balance_reservation` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:111`; raw evidence `reports/qa/backend-junit.xml`.
  1. Submit a valid annual-leave request for the synthetic employee.
  2. Immediately submit the identical employee, leave type and date range again.
  3. Expect rejection before any second reservation; observe that the second response is 201.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_leave_overlap_is_rejected_without_another_balance_reservation --colors=never

## QA-DEF-008 — S1
Scenarios: PAY-007. Module: Payroll.
Tenant/role: Synthetic mainland full-time employee with AED 9000 basic and AED 3000 guaranteed fixed allowance, past probation and with medical documentation.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: After 15 previously approved sick days, one half-pay day has an AED 200 deduction under the explicit guaranteed-wage fixture: 12000 ÷ 30 × 50%.
Observed result: The sick-pay service returned an AED 150 deduction using basic salary only. The pure tier-splitting fixtures passed; the wage-basis integration failed. Allowance continuation and jurisdiction must be reviewed before applying the finding to other contracts.
Assertion evidence:
```text
Tests\Feature\QaIndependentCalculationTest::test_sick_pay_uses_guaranteed_full_wage_for_half_pay_deduction
Guaranteed wage 12000 / 30 x 50% = AED 200; basic-only wage is insufficient.
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'200.00'
+'150.00'

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:134
```
Probable location (**hypothesis**): backend/app/Services/Leave/SickLeavePayService.php: uses basic_salary rather than the fixture guaranteed full wage in sick-pay daily wage.
Proposed fix (review only): Define the statutory full-wage basis and allowance treatment explicitly, then snapshot and apply that basis consistently to sick-pay amounts and payroll deductions. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaIndependentCalculationTest::test_sick_pay_uses_guaranteed_full_wage_for_half_pay_deduction` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaIndependentCalculationTest.php:119`; raw evidence `reports/qa/backend-junit.xml`.
  1. Set basic_salary=9000 and monthly_salary=12000 for a guaranteed fixed-wage synthetic employee.
  2. Create 15 previously approved sick days in the same year and a medically documented one-day request after them.
  3. Call SickLeavePayService and compare the deduction with the independently computed AED 200 fixture.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_sick_pay_uses_guaranteed_full_wage_for_half_pay_deduction --colors=never

## QA-DEF-009 — S1
Scenarios: LEV-014, QA-SCOPE-001. Module: Leave requests.
Tenant/role: Department-scoped manager in the same synthetic company, with no role over the target employee's department.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Return 403/404 for approval, preserve pending status, and exclude unrelated employees' leave reasons from the manager list.
Observed result: The approval returned 200 and persisted status=approved. A separate list test returned the unrelated employee's private fixture leave. This is a within-company scope bypass, not a confirmed cross-company leak.
Assertion evidence:
```text
Tests\Feature\QaAuthorizationWorkflowTest::test_department_manager_cannot_approve_unrelated_employees_leave
Outside-scope leave approval persisted state: approved
Failed asserting that an array contains 200.

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaAuthorizationWorkflowTest.php:44
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/LeaveRequestController.php: list/approval check company ownership but omit department/branch role scope.
Proposed fix (review only): Apply the shared employee access scope to leave list, show and transition actions, including related-resource projections, before any mutation. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaAuthorizationWorkflowTest::test_department_manager_cannot_approve_unrelated_employees_leave` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaAuthorizationWorkflowTest.php:37`; raw evidence `reports/qa/backend-junit.xml`.
  1. As company admin, create pending leave for an employee outside department D.
  2. Authenticate a department_manager role scoped only to D.
  3. List leave requests and attempt approval of the outside-scope request.
  4. Verify the manager sees the unrelated request and approval persists, contrary to the required scope.
  5. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_department_manager_cannot_approve_unrelated_employees_leave --colors=never
- `Tests.Feature.QaAuthorizationWorkflowTest::test_department_manager_leave_list_excludes_unrelated_employees` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaAuthorizationWorkflowTest.php:48`; raw evidence `reports/qa/backend-junit.xml`.
  1. As company admin, create pending leave for an employee outside department D.
  2. Authenticate a department_manager role scoped only to D.
  3. List leave requests and attempt approval of the outside-scope request.
  4. Verify the manager sees the unrelated request and approval persists, contrary to the required scope.
  5. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_department_manager_leave_list_excludes_unrelated_employees --colors=never

## QA-DEF-010 — S1
Scenarios: LEV-015. Module: Leave requests.
Tenant/role: Two independent PHP CLI Laravel processes with company-admin fixtures in the same real PostgreSQL tenant.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: One approval returns 200 and the competing transition returns 422; persist used_days=1, pending_days=0, closing_balance=29 and one approval event.
Observed result: Both returned 200. Independent PDO reads found used_days=2, pending_days=0, closing_balance=28 and two approval events. Distinct PIDs and query-barrier arrival/release times prove overlap. Both processes restored the central connection afterward.
Assertion evidence:
```text
Tests\Feature\PostgresLeaveConcurrencyTest::test_two_concurrent_approvals_debit_one_day_exactly_once
One approval must win; the second must reject. Persisted balance: {"used_days":"2.00","pending_days":"0.00","closing_balance":"28.00"}
Failed asserting that two arrays are identical.
--- Expected
+++ Actual
@@ @@
 Array &0 [
     0 => 200,
-    1 => 422,
+    1 => 200,
 ]

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresLeaveConcurrencyTest.php:95
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/LeaveRequestController.php and LeaveBalanceService.php: state is checked before the transaction, without locking the request/balance before transition.
Proposed fix (review only): Lock and recheck the leave request inside the transition transaction, protect the balance update and make the transition/event effect idempotent. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.PostgresLeaveConcurrencyTest::test_two_concurrent_approvals_debit_one_day_exactly_once` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresLeaveConcurrencyTest.php:21`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create one pending one-day request with accrued=30, pending=1 and used=0 in a disposable PostgreSQL tenant.
  2. Start two separate Laravel application processes, each issuing the ordinary approve action with a standard Sanctum test principal.
  3. Hold both after the actual pending-request SELECT, then release the barrier together.
  4. Read the final balance and approval-event count using an independent PDO connection; see concurrency-evidence.json.
  5. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_two_concurrent_approvals_debit_one_day_exactly_once --colors=never

## QA-DEF-011 — S2
Scenarios: ADM-011. Module: Platform administration.
Tenant/role: Platform super admin; synthetic subscription plan.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Persist an audit event with platform actor, target, action and timestamp, and make it reviewable to authorized platform administrators.
Observed result: Plan creation succeeded but the backend oracle found no audit event. The normal browser platform audit request returned 422 because it requires company scope.
Assertion evidence:
```text
Error: [2mexpect([22m[31mreceived[39m[2m).[22mtoBe[2m([22m[32mexpected[39m[2m) // Object.is equality[22m

Expected: [32m200[39m
Received: [31m422[39m

  71 |   const r=await api(context,'platform','/platform/billing/plans','POST',{code,name:code,billing_cycle:'monthly',price:'10.00',currency:'AED',status:'active'});expect(r.status()).toBe(201);
  72 |   const data=(await r.json()).data;const plan=data.subscription_plan||data.plan;expect(plan?.id).toBeTruthy();
> 73 |   const result=await api(context,'platform','/audit-logs');expect(result.status()).toBe(200);const rows=(await result.json()).data.audit_logs;
     |                                                                                    ^
  74 |   const log=rows.find((x:any)=>x.auditable_id===plan.id&&x.action.includes('plan'));expect(log).toBeTruthy();expect(log.actor_user_id).toBe(me.id);expect(log.created_at).toBeTruthy();expect(log.action).toMatch(/created/);
  75 |  });
  76 | });
    at /Users/zianm/Desktop/code/HRM/qa/tests/completion-security.spec.ts:73:84
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/PlatformBillingController.php: storePlan omits audit logging; AuditLogController exposes company-scoped rather than global platform history.
Proposed fix (review only): Audit platform plan writes and provide an authorized platform-wide audit view. No application fix applied.
Reproduction and evidence:
- `ADM-011 @completion platform mutation audit records actor target action and timestamp` / chromium; source `completion-security.spec.ts:68`; raw evidence `reports/qa/raw/completion.json`.
  1. Create a synthetic subscription plan as platform admin
  2. Query platform audit history
  3. Match exact target, actor, action and timestamp
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-security-platfo-11a4d-target-action-and-timestamp-chromium/attachments/API-failure-screenshot-c0ea60a413178b1f84cf1f8abd89167443d35c60.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-security-platfo-11a4d-target-action-and-timestamp-chromium/video.webm`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-security-platfo-11a4d-target-action-and-timestamp-chromium/test-failed-1.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-security-platfo-11a4d-target-action-and-timestamp-chromium/error-context.md`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-security-platfo-11a4d-target-action-and-timestamp-chromium/trace.zip`
- `Tests.Feature.QaCompletionTest::test_adm_011_platform_plan_creation_has_an_actor_target_action_timestamp_audit` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:397`; raw evidence `reports/qa/backend-junit.xml`.
  1. Sign in as platform super admin.
  2. Create a synthetic subscription plan.
  3. Query its audit event by exact model and ID and inspect the platform audit API.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_adm_011_platform_plan_creation_has_an_actor_target_action_timestamp_audit --colors=never

## QA-DEF-012 — S3
Scenarios: UI-002. Module: UI accessibility and localization.
Tenant/role: Company admin; Chromium at 390×844 viewport.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Core navigation and payroll should fit the mobile document width without unintended horizontal scrolling, including the loading state.
Observed result: The test reached Payroll after Employees and Branches, then measured document width greater than the 390-pixel viewport. The failure screenshot shows the initial payroll loading state extending beyond the viewport; loaded-state overflow is not separately claimed. Desktop and tablet navigation checks passed.
Assertion evidence:
```text
Error: No unintended document-level horizontal overflow

[2mexpect([22m[31mreceived[39m[2m).[22mtoBeTruthy[2m()[22m

Received: [31mfalse[39m

  25 |    await page.locator('nav[aria-label="Main navigation"]').locator(`a[href="${url}"]`).click();
  26 |    await expect(page.getByRole('heading',{name:heading,exact:true}).first()).toBeVisible();
> 27 |    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth+1),'No unintended document-level horizontal overflow').toBeTruthy();
     |                                                                                                                                                  ^
  28 |   }
  29 |  });
  30 | }
    at /Users/zianm/Desktop/code/HRM/qa/tests/completion-ui.spec.ts:27:146
```
Probable location (**hypothesis**): frontend/app/pages/payroll/index.vue and application layout styles: the initial payroll screen expands document width beyond the mobile viewport.
Proposed fix (review only): Contain wide tables in local scroll regions and keep the surrounding layout within the viewport. No application fix applied.
Reproduction and evidence:
- `UI-002 @completion @regression authenticated navigation and form at 390px` / chromium; source `completion-ui.spec.ts:19`; raw evidence `reports/qa/raw/completion.json`.
  1. Set viewport 390x844
  2. Use the authenticated navigation search to visit Employees, Branches and Payroll
  3. Check main page headings, reachable create controls and no document-level horizontal overflow
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-002-compl-b1218-avigation-and-form-at-390px-chromium/test-failed-1.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-002-compl-b1218-avigation-and-form-at-390px-chromium/video.webm`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-002-compl-b1218-avigation-and-form-at-390px-chromium/error-context.md`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-002-compl-b1218-avigation-and-form-at-390px-chromium/trace.zip`

## QA-DEF-013 — S3
Scenarios: UI-009. Module: UI accessibility and localization.
Tenant/role: Company admin; duplicate employee-code server validation.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Associate the server error with the invalid code input using aria-invalid and linked error text.
Observed result: The general error paragraph appeared, but the employee-code input had no aria-invalid or linked field error.
Assertion evidence:
```text
Error: [2mexpect([22m[31mlocator[39m[2m).[22mtoHaveAttribute[2m([22m[32mexpected[39m[2m)[22m failed

Locator:  getByTestId('employee-code')
Expected: [32m"true"[39m
Received: [31m""[39m
Timeout:  15000ms

Call log:
[2m  - Expect "toHaveAttribute" getByTestId('employee-code') with timeout 15000ms[22m
[2m  - waiting for getByTestId('employee-code')[22m
[2m    34 × locator resolved to <input value="" required="" data-testid="employee-code"/>[22m
[2m       - unexpected value "null"[22m


  59 |  await ready(page,'/employees/create');await fields(page,'QA-A-AR');await page.getByTestId('employee-submit').click();
  60 |  await expect(page.locator('form .error')).toBeVisible();
> 61 |  const code=page.getByTestId('employee-code');await expect(code).toHaveAttribute('aria-invalid','true');
     |                                                                  ^
  62 |  const refs=(await code.getAttribute('aria-describedby')||'').split(/\s+/).filter(Boolean);expect(refs.length).toBeGreaterThan(0);
  63 |  expect(await page.evaluate(ids=>ids.some(id=>Boolean(document.getElementById(id)?.textContent?.trim())),refs)).toBeTruthy();
  64 | });
    at /Users/zianm/Desktop/code/HRM/qa/tests/completion-ui.spec.ts:61:66
```
Probable location (**hypothesis**): frontend/app/pages/employees/create.vue: server validation uses a general error paragraph without aria-invalid or input-linked error text.
Proposed fix (review only): Render field-level validation and accessible input associations while retaining a summary. No application fix applied.
Reproduction and evidence:
- `UI-009 @completion server field error is associated with the duplicate code input` / chromium; source `completion-ui.spec.ts:57`; raw evidence `reports/qa/raw/completion.json`.
  1. Submit create employee using existing code QA-A-AR
  2. Wait for visible server validation error
  3. Require the invalid code input to expose aria-invalid and a referenced error message
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-009-compl-49c97-th-the-duplicate-code-input-chromium/test-failed-1.png`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-009-compl-49c97-th-the-duplicate-code-input-chromium/video.webm`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-009-compl-49c97-th-the-duplicate-code-input-chromium/error-context.md`
  - Attachment: `/Users/zianm/Desktop/code/HRM/reports/qa/test-results/completion/completion-ui-UI-009-compl-49c97-th-the-duplicate-code-input-chromium/trace.zip`

## QA-DEF-014 — S2
Scenarios: COR-005. Module: Attendance corrections.
Tenant/role: Company admin, synthetic correction fixture.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Reject a second pending correction for the same employee/date without a second record.
Observed result: Two identical submissions returned 201. The second pending correction was accepted.
Assertion evidence:
```text
Tests\Feature\QaCompletionTest::test_cor_005_duplicate_pending_correction_is_rejected
Expected response status code [422] but received 201.
Failed asserting that 201 is identical to 422.

/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/TestResponseAssert.php:45
/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/TestResponse.php:176
/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/Concerns/AssertsStatusCodes.php:221
/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:50
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/AttendanceCorrectionRequestController.php: store creates another pending request without checking employee/date conflicts.
Proposed fix (review only): Check employee/date pending conflicts atomically before creating the request. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaCompletionTest::test_cor_005_duplicate_pending_correction_is_rejected` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:47`; raw evidence `reports/qa/backend-junit.xml`.
  1. Submit one valid pending daily correction.
  2. Submit the identical correction again and expect 422.
  3. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_cor_005_duplicate_pending_correction_is_rejected --colors=never

## QA-DEF-015 — S2
Scenarios: COR-006. Module: Attendance corrections.
Tenant/role: Company admin, synthetic daily attendance fixture.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Reject a correction dated November 10 that links to a November 9 attendance record.
Observed result: The inconsistent date/record request returned 201. Approval could target a different day than the request states; the test asserts creation-time rejection.
Assertion evidence:
```text
Tests\Feature\QaCompletionTest::test_cor_006_correction_cannot_target_a_different_record_date
Expected response status code [422] but received 201.
Failed asserting that 201 is identical to 422.

/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/TestResponseAssert.php:45
/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/TestResponse.php:176
/Users/zianm/Desktop/code/HRM/backend/vendor/laravel/framework/src/Illuminate/Testing/Concerns/AssertsStatusCodes.php:221
/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:58
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/AttendanceCorrectionRequestController.php: attendanceRecordForRequest validates ownership but does not match the linked record date to the correction date.
Proposed fix (review only): Validate linked record date as well as company/employee ownership. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaCompletionTest::test_cor_006_correction_cannot_target_a_different_record_date` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:54`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create a November 9 attendance row.
  2. Submit a November 10 correction with the November 9 row ID.
  3. Expect 422 and no correction row.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_cor_006_correction_cannot_target_a_different_record_date --colors=never

## QA-DEF-016 — S2
Scenarios: DOC-012. Module: Documents and S3.
Tenant/role: Company admin; fake private local storage with controlled metadata persistence failure.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: After a controlled metadata write failure, remove the uploaded bytes or record an explicit cleanup task.
Observed result: The response was 500 and there was no document row, but the uploaded PDF remained in private storage without a cleanup record.
Assertion evidence:
```text
Tests\Feature\QaCompletionTest::test_doc_012_persistence_failure_after_upload_leaves_no_untracked_orphan
File persisted before failed metadata write, without a cleanup record.
Failed asserting that two arrays are identical.
--- Expected
+++ Actual
@@ @@
-Array &0 []
+Array &0 [
+    0 => 'employee-documents/4/4/834fbb1a-b3d1-495c-8274-0ee054a5a4ca.pdf',
+]

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:86
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/DocumentController.php: file is stored before metadata creation; persistence failures have no compensating deletion or cleanup ledger.
Proposed fix (review only): Add compensating storage cleanup on metadata/audit failures or an auditable orphan-cleanup ledger. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaCompletionTest::test_doc_012_persistence_failure_after_upload_leaves_no_untracked_orphan` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:74`; raw evidence `reports/qa/backend-junit.xml`.
  1. Inject an exception at Document creation after normal storage succeeds.
  2. Submit a valid PDF through the normal upload action.
  3. Inspect metadata and private storage independently.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_doc_012_persistence_failure_after_upload_leaves_no_untracked_orphan --colors=never

## QA-DEF-017 — S1
Scenarios: POL-020. Module: Leave rules and balances.
Tenant/role: Company admin; AED 9000 salary and one approved unpaid November day.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Deduct AED 300 under the explicit calendar_30 fixture, producing AED 8700.
Observed result: Payroll returned AED 9000 after the ordinary unpaid-leave approval succeeded.
Assertion evidence:
```text
Tests\Feature\QaCompletionTest::test_pol_020_approved_unpaid_leave_is_deducted_from_payroll
9000 minus one calendar_30 unpaid day (300).
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'8700.00'
+'9000.00'

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:127
```
Probable location (**hypothesis**): backend/app/Services/Payroll/PayrollCalculator.php: approved unpaid leave does not generate a payroll deduction; only stored sick-leave deductions are consumed.
Proposed fix (review only): Generate and snapshot approved unpaid-leave deductions, then consume them exactly once. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaCompletionTest::test_pol_020_approved_unpaid_leave_is_deducted_from_payroll` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:120`; raw evidence `reports/qa/backend-junit.xml`.
  1. Approve one unpaid working day for the synthetic employee.
  2. Calculate that November period and compare with 9000 minus 9000/30.
  3. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_pol_020_approved_unpaid_leave_is_deducted_from_payroll --colors=never

## QA-DEF-018 — S1
Scenarios: PAY-013. Module: Payroll.
Tenant/role: Company admin; active non-recurring salary-component assignment.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Include the assigned AED 500 one-off earning in its November period: AED 9500 total.
Observed result: The service returned AED 9000; the active non-recurring earning was ignored.
Assertion evidence:
```text
Tests\Feature\QaCompletionTest::test_pay_013_approved_nonrecurring_bonus_is_included_only_in_its_period
Active company-admin approved assignment of AED 500.
Failed asserting that two strings are identical.
--- Expected
+++ Actual
@@ @@
-'9500.00'
+'9000.00'

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:156
```
Probable location (**hypothesis**): backend/app/Services/Payroll/PayrollCalculator.php: active non-recurring earning assignments are discarded by the is_recurring check.
Proposed fix (review only): Define the one-off earning inclusion and approval contract, then include its assigned amount only in the intended period. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.QaCompletionTest::test_pay_013_approved_nonrecurring_bonus_is_included_only_in_its_period` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/QaCompletionTest.php:149`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create an active non-recurring earning component.
  2. Assign AED 500 with November start/end dates.
  3. Calculate November and verify the literal AED 9500 expected total.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_pay_013_approved_nonrecurring_bonus_is_included_only_in_its_period --colors=never

## QA-DEF-019 — S2
Scenarios: COR-008. Module: Attendance corrections.
Tenant/role: Two PHP CLI Laravel processes; same real PostgreSQL tenant.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: One approval wins and one is rejected; persist exactly one correction approval event.
Observed result: Both overlapping requests returned 200 and two approval events persisted.
Assertion evidence:
```text
Tests\Feature\PostgresWorkflowConcurrencyTest::test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss with data set "COR-008"
Correction must transition once: {"runtime":"Two PHP CLI Laravel processes with real PostgreSQL tenant; not PHP-FPM or queue","mode":"correction","release":1796697385.698714,"traces":[{"mode":"correction","pid":29838,"driver":"pgsql","database":"hrm_client_8a0fc75f99504fd2918ffe3b8e1a5b8e","arrived":1796697385.692069},{"mode":"correction","pid":29839,"driver":"pgsql","database":"hrm_client_8a0fc75f99504fd2918ffe3b8e1a5b8e","arrived":1796697385.693816}],"responses":[{"status":200,"finished":1796697385.830552,"central_restored":true},{"status":200,"finished":1796697385.830549,"central_restored":true}],"persisted":{"slips":[],"correction_events":2,"phone":"TEN001-PHONE-A-initial"}}
Failed asserting that 2 is identical to 1.

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresWorkflowConcurrencyTest.php:104
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/AttendanceCorrectionRequestController.php: pending state check and approval mutation are not atomic or locked.
Proposed fix (review only): Lock and recheck correction state in one transaction before applying attendance and emitting its event. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.PostgresWorkflowConcurrencyTest::test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss with data set "COR-008"` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresWorkflowConcurrencyTest.php:23`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create one pending correction.
  2. Hold two requests after the actual correction SELECT.
  3. Release together and independently count approval audit events.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss --colors=never

## QA-DEF-020 — S2
Scenarios: PAY-026. Module: Payroll.
Tenant/role: Two PHP CLI Laravel processes; same real PostgreSQL tenant.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Produce one payslip per employee and handle a competing run with a controlled response rather than HTTP 500.
Observed result: The unique constraint preserved one payslip, but one concurrent run returned 500 while the other returned 200. This is a conflict-handling failure, not observed duplicate finalized payroll.
Assertion evidence:
```text
Tests\Feature\PostgresWorkflowConcurrencyTest::test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss with data set "PAY-026"
A concurrent payroll request returned an unhandled server error: {"runtime":"Two PHP CLI Laravel processes with real PostgreSQL tenant; not PHP-FPM or queue","mode":"payroll","release":1796697668.503645,"traces":[{"mode":"payroll","pid":30810,"driver":"pgsql","database":"hrm_client_64d2d03a938e4ebfb3183539f981a2ba","arrived":1796697668.491969},{"mode":"payroll","pid":30811,"driver":"pgsql","database":"hrm_client_64d2d03a938e4ebfb3183539f981a2ba","arrived":1796697668.491711}],"responses":[{"status":200,"finished":1796697668.60128,"central_restored":true},{"status":500,"finished":1796697668.600955,"central_restored":true}],"persisted":{"slips":[{"employee_id":7001,"count":1}],"correction_events":0,"phone":"TEN001-PHONE-A-initial"}}
Failed asserting that an array contains 500.

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresWorkflowConcurrencyTest.php:104
```
Probable location (**hypothesis**): backend/app/Services/Payroll/PayrollRunService.php: concurrent regeneration lacks period locking/conflict handling; unique payslip protection raises an unhandled server error.
Proposed fix (review only): Serialize payroll-period regeneration or handle its unique conflict explicitly and atomically. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.PostgresWorkflowConcurrencyTest::test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss with data set "PAY-026"` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresWorkflowConcurrencyTest.php:23`; raw evidence `reports/qa/backend-junit.xml`.
  1. Create a draft payroll period and active employee.
  2. Hold two runs at the real employee query after deletion.
  3. Release together; inspect both statuses and unique slip counts.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss --colors=never

## QA-DEF-021 — S2
Scenarios: INT-006. Module: Integration and resilience.
Tenant/role: Two PHP CLI Laravel processes; same real PostgreSQL tenant.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Reject a stale same-field update with a defined conflict response instead of acknowledging both different values.
Observed result: Both stale phone writes returned 200. Only one distinct value remained in the independent database read.
Assertion evidence:
```text
Tests\Feature\PostgresWorkflowConcurrencyTest::test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss with data set "INT-006"
Both stale same-field writes were acknowledged; one was silently overwritten: {"runtime":"Two PHP CLI Laravel processes with real PostgreSQL tenant; not PHP-FPM or queue","mode":"employee","release":1796697407.907568,"traces":[{"mode":"employee","pid":29900,"driver":"pgsql","database":"hrm_client_839f8fac98dd4bab9c0e764337feb47f","arrived":1796697407.906007},{"mode":"employee","pid":29901,"driver":"pgsql","database":"hrm_client_839f8fac98dd4bab9c0e764337feb47f","arrived":1796697407.906011}],"responses":[{"status":200,"finished":1796697408.028916,"central_restored":true},{"status":200,"finished":1796697408.028994,"central_restored":true}],"persisted":{"slips":[],"correction_events":0,"phone":"QA-RACE-0"}}
Failed asserting that false is true.

/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresWorkflowConcurrencyTest.php:108
```
Probable location (**hypothesis**): backend/app/Http/Controllers/Api/EmployeeController.php: stale same-field updates are both accepted without version checking; last writer overwrites the earlier acknowledged value.
Proposed fix (review only): Define and enforce optimistic version checks or another explicit conflict protocol for employee updates. No application fix applied.
Reproduction and evidence:
- `Tests.Feature.PostgresWorkflowConcurrencyTest::test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss with data set "INT-006"` / PHPUnit/PostgreSQL; source `/Users/zianm/Desktop/code/HRM/backend/tests/Feature/PostgresWorkflowConcurrencyTest.php:23`; raw evidence `reports/qa/backend-junit.xml`.
  1. Read the same employee version in two processes.
  2. Hold both normal PUT requests after row lookup.
  3. Write different phone values with the same original version and inspect both responses and persisted value.
  4. From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter test_synchronized_workflow_has_no_duplicate_transition_or_silent_loss --colors=never
