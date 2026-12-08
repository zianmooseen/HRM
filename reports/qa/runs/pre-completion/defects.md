# Defect register

10 observed roots. Missing/unimplemented capabilities and specification blockers are tracked in scenario-results.csv rather than disguised as executed failures.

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
Scenarios: PAY-003, QA-CALC-002. Module: Payroll.
Tenant/role: Synthetic StoryTestCase company; direct backend payroll service with PostgreSQL central fixture.
Prerequisites: Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README.
Expected: Under the explicit calendar_30 April policy, AED 9000 basic salary yields AED 4500 for an April 16 hire, and zero for a January 2027 hire outside the April 2026 pay period.
Observed result: Both employees received AED 9000. The full-month control passed. These are independent employment-window fixtures, not a universal claim about all payroll divisors.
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
Probable location (**hypothesis**): backend/app/Services/Payroll/PayrollCalculator.php: full basic salary is added without intersecting the pay period with hire date.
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