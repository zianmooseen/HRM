#!/usr/bin/env python3
"""Conservative scenario aggregation. Existing legacy IDs are never imported by ID."""
import collections,csv,hashlib,html,json,pathlib,re,shlex,xml.etree.ElementTree as ET
ROOT=pathlib.Path(__file__).resolve().parents[1];OUT=ROOT/'reports/qa'
def load(p,default):return json.loads(p.read_text()) if p.exists() else default
def dump(name,value):(OUT/name).write_text(json.dumps(value,indent=2,ensure_ascii=False)+'\n')
def walk(suites):
 for suite in suites:
  yield from suite.get('specs',[])
  yield from walk(suite.get('suites',[]))

def main():
 OUT.mkdir(parents=True,exist_ok=True)
 catalogue=load(ROOT/'qa/scenarios.expanded.json',[]); rows={r['id']:dict(r,instances=[],reason='No complete executable assertion currently maps to this scenario.') for r in catalogue}
 policy=load(ROOT/'qa/coverage-policy.json',{}); notes=load(ROOT/'qa/reporting-notes.json',{}); instances=[]; variants=[]
 for p in sorted((OUT/'raw').glob('*.json')):
  report=load(p,{})
  for spec in walk(report.get('suites',[])):
   ids=re.findall(r'\b(?:QA-[A-Z]+-\d{3}|QA-RBAC-[a-z_]+|[A-Z][A-Z0-9]*-\d{3})\b',spec['title'])
   for test in spec.get('tests',[]):
    results=test.get('results',[]);statuses=[r.get('status') for r in results]
    status='BLOCKED' if not statuses or statuses[-1]=='skipped' else 'FLAKY' if 'passed' in statuses and any(s!='passed' for s in statuses) else 'PASS' if statuses[-1]=='passed' else 'FAIL'
    error='\n'.join(e.get('message','') for r in results for e in r.get('errors',[]))
    if status=='FAIL' and any(x in error for x in ["browserType.launch:","Executable doesn't exist","Host system is missing dependencies"]):status='BLOCKED'
    item={'title':spec['title'],'ids':sorted(set(ids)),'project':test.get('projectName'),'status':status,'layer':'Playwright','source':f"{spec.get('file')}:{spec.get('line')}",'evidence':str(p.relative_to(ROOT)),'errors':error,'duration_ms':sum(r.get('duration',0) for r in results),'attachments':[a for r in results for a in r.get('attachments',[])],'steps':[]}
    for a in item['attachments']:
     if a.get('name')=='reproduction' and 'body' in a:
      import base64
      try:item['steps']=base64.b64decode(a['body']).decode().splitlines()
      except Exception:pass
    rule=next((rule for rule in notes.get('accepted_harness_exclusions',[]) if rule['id'] in item['ids'] and rule['evidence']==item['evidence'] and rule['error_contains'] in error and (not rule.get('project') or rule['project']==item['project']) and rule['sha256']==hashlib.sha256(p.read_bytes()).hexdigest()),None)
    if status=='FAIL' and rule:
     item.update(native_status='FAIL',status='BLOCKED',acceptance_excluded=True,triage=rule.get('reason','Reviewed harness failure; original source and native evidence retained. Corrected focused rerun determines acceptance.'))
    instances.append(item)
    for ident in item['ids']:
     if ident in rows:rows[ident]['instances'].append(item)
    variants.append({'scenario_ids':item['ids'],'project':item['project'],'status':status})
 backend=[]
 p=OUT/'backend-junit.xml'
 if p.exists() and p.stat().st_size:
  for case in ET.parse(p).getroot().iter('testcase'):
   status='FAIL' if case.find('failure') is not None or case.find('error') is not None else 'BLOCKED' if case.find('skipped') is not None else 'PASS'
   error='\n'.join(x.text or x.get('message','') for tag in ['failure','error','skipped'] for x in case.findall(tag))
   item={'title':case.get('classname','')+'::'+case.get('name',''),'ids':[],'project':'PHPUnit/PostgreSQL','status':status,'layer':'PHPUnit','source':case.get('file','')+':'+case.get('line',''),'evidence':str(p.relative_to(ROOT)),'errors':error,'duration_ms':float(case.get('time',0))*1000,'attachments':[],'steps':['Run the PHPUnit command in README with --filter and this exact test name.']}
   # The 352 pack uses different IDs from the legacy catalogue. Only reviewed
   # explicit mappings/new independently authored tests count toward baseline.
   if 'QaIndependentCalculationTest' in item['title']:
    ids=re.findall(r'QA_CALC_\d+|QA-CALC-\d+|[A-Z]{3}-\d{3}|(?:POL|EMI)_\d{3}',item['title'],re.I)
    item['ids']=[x.upper().replace('_','-') for x in ids]
   explicit=load(ROOT/'qa/backend-map.json',{})
   for pattern,identifiers in explicit.items():
    if pattern in item['title']:item['ids']+=identifiers
   backend.append(item)
   for ident in set(item['ids']):
    if ident in rows:rows[ident]['instances'].append(item)
 for status,groups in policy.items():
  if status=='required_projects':continue
  for ids,reason in groups.items():
   for ident in ids.split():
    if ident in rows:rows[ident].update(status=status,reason=reason)
 required={}
 for spec in walk(load(OUT/'required-tests.json',{}).get('suites',[])):
  ids=re.findall(r'\b(?:QA-[A-Z]+-\d{3}|QA-RBAC-[a-z_]+|[A-Z][A-Z0-9]*-\d{3})\b',spec['title'])
  for variant in spec.get('tests',[]):
   for ident in set(ids):required.setdefault(ident,set()).add((variant.get('projectName'),spec['title']))
 for row in rows.values():
  checks=[x for x in row['instances'] if not x.get('acceptance_excluded')]; statuses={x['status'] for x in checks}
  if 'FAIL' in statuses:row.update(status='FAIL',reason='At least one required executed variant/assertion failed.')
  elif row['status'] in ['NEEDS_SPECIFICATION','NOT_IMPLEMENTED','NOT_APPLICABLE','BLOCKED']:
   if checks:row['reason']+=' Partial execution evidence is retained without upgrading scenario acceptance.'
  elif 'BLOCKED' in statuses:row.update(status='BLOCKED',reason='A required test prerequisite or browser runtime was unavailable.')
  elif 'FLAKY' in statuses:row.update(status='FLAKY',reason='Passed only after a failed attempt; not a clean pass.')
  elif checks:
   missing=set(policy.get('required_projects',{}).get(row['id'],[]))-{x['project'] for x in checks}
   missing_cases=required.get(row['id'],set())-{(x['project'],x['title']) for x in checks if x['layer']=='Playwright'}
   if missing_cases:missing.add(str(len(missing_cases))+' required test instances')
   row.update(status='NOT_RUN' if missing else 'PASS',reason='Required browser variants not run: '+', '.join(sorted(missing)) if missing else 'All explicitly mapped assertions and required variants passed; see assertion scope in test sources.')
  else:row.setdefault('status','NOT_RUN')
 for ident in notes.get('retain_as_flaky_if_current_passes',[]):
  if ident in rows and rows[ident]['status']=='PASS':
   rows[ident].update(status='FLAKY',reason=notes['flaky_reason'],prior_evidence=notes['prior_run']+'/raw/smoke.json')
 defects=[]
 failures=[x for x in instances+backend if x['status']=='FAIL']
 for failure in failures:
  ids=failure['ids']; text=failure['title'];source=failure['source'];severity='S2'
  if any(i in ['PAY-003','PAY-004','PAY-007','PAY-013','POL-020','QA-CALC-002','QA-SEC-001','LEV-014','LEV-015','QA-SCOPE-001'] for i in ids):severity='S1'
  if any(i in ['UI-002','UI-009'] for i in ids):severity='S3'
  if any(i.startswith('QA-SCREEN-') or i.startswith('QA-UI-') or i=='ORG-007' for i in ids):severity='S2' if 'ORG-007' in ids else 'S3'
  hypothesis='See executed test source and implementation inventory; root cause requires review.'
  if any(i in ['PAY-003','PAY-004','QA-CALC-002'] for i in ids):hypothesis='backend/app/Services/Payroll/PayrollCalculator.php: basic salary is not intersected with employment dates; terminated employees lose earned period salary.'
  elif 'QA-SEC-001' in ids:hypothesis='backend/app/Http/Controllers/Api/EmployeeController.php: store lacks the payroll.run salary check present in update.'
  elif 'PAY-007' in ids:hypothesis='backend/app/Services/Leave/SickLeavePayService.php: uses basic_salary rather than the fixture guaranteed full wage in sick-pay daily wage.'
  elif 'LEV-014' in ids or 'QA-SCOPE-001' in ids:hypothesis='backend/app/Http/Controllers/Api/LeaveRequestController.php: list/approval check company ownership but omit department/branch role scope.'
  elif 'LEV-015' in ids:hypothesis='backend/app/Http/Controllers/Api/LeaveRequestController.php and LeaveBalanceService.php: state is checked before the transaction, without locking the request/balance before transition.'
  elif 'LEV-006' in ids:hypothesis='backend/app/Http/Controllers/Api/LeaveRequestController.php: create does not reject intersecting pending/approved date ranges for the employee before reserving balance.'
  elif 'COR-005' in ids:hypothesis='backend/app/Http/Controllers/Api/AttendanceCorrectionRequestController.php: store creates another pending request without checking employee/date conflicts.'
  elif 'COR-006' in ids:hypothesis='backend/app/Http/Controllers/Api/AttendanceCorrectionRequestController.php: attendanceRecordForRequest validates ownership but does not match the linked record date to the correction date.'
  elif 'COR-008' in ids:hypothesis='backend/app/Http/Controllers/Api/AttendanceCorrectionRequestController.php: pending state check and approval mutation are not atomic or locked.'
  elif 'DOC-012' in ids:hypothesis='backend/app/Http/Controllers/Api/DocumentController.php: file is stored before metadata creation; persistence failures have no compensating deletion or cleanup ledger.'
  elif 'POL-020' in ids:hypothesis='backend/app/Services/Payroll/PayrollCalculator.php: approved unpaid leave does not generate a payroll deduction; only stored sick-leave deductions are consumed.'
  elif 'PAY-013' in ids:hypothesis='backend/app/Services/Payroll/PayrollCalculator.php: active non-recurring earning assignments are discarded by the is_recurring check.'
  elif 'PAY-026' in ids:hypothesis='backend/app/Services/Payroll/PayrollRunService.php: concurrent regeneration lacks period locking/conflict handling; unique payslip protection raises an unhandled server error.'
  elif 'INT-006' in ids:hypothesis='backend/app/Http/Controllers/Api/EmployeeController.php: stale same-field updates are both accepted without version checking; last writer overwrites the earlier acknowledged value.'
  elif 'ADM-011' in ids:hypothesis='backend/app/Http/Controllers/Api/PlatformBillingController.php: storePlan omits audit logging; AuditLogController exposes company-scoped rather than global platform history.'
  elif 'UI-002' in ids:hypothesis='frontend/app/pages/payroll/index.vue and application layout styles: the initial payroll screen expands document width beyond the mobile viewport.'
  elif 'UI-009' in ids:hypothesis='frontend/app/pages/employees/create.vue: server validation uses a general error paragraph without aria-invalid or input-linked error text.'
  elif 'ATT-013' in ids:hypothesis='frontend/app/pages/attendance/index.vue: resetForm uses toISOString(), selecting the UTC date instead of the Asia/Dubai business date.'
  elif 'ORG-008' in ids:hypothesis='backend/app/Http/Controllers/Api/BranchController.php: destroy soft-deletes a referenced branch without requiring employee reassignment.'
  elif 'ORG-007' in ids:hypothesis='backend/app/Http/Controllers/Api/EmployeeController.php: only direct self-reporting is checked; ancestor cycles are not checked.'
  elif any(i in ['EMI-013','QA-CALC-003'] for i in ids):hypothesis='backend/database/seeders/LegalRuleSeeder.php and EmiratisationComplianceService.php: annual-growth delta/default contribution used as current cumulative target/rate.'
  key=hypothesis if 'requires review' not in hypothesis else re.sub(r'QA-SCREEN-\d+','QA-SCREEN',text)
  existing=next((d for d in defects if d['root_key']==key),None)
  occurrence={'test':text,'project':failure['project'],'error':failure['errors'],'evidence':failure['evidence'],'attachments':failure['attachments'],'source':source,'steps':failure.get('steps',[])}
  if existing:existing['scenario_ids']=sorted(set(existing['scenario_ids']+ids));existing['occurrences'].append(occurrence)
  else:defects.append({'id':f'QA-DEF-{len(defects)+1:03}','root_key':key,'scenario_ids':ids,'module':rows.get(ids[0],{}).get('module','Existing backend regression') if ids else 'Existing backend regression','severity':severity,'tenant_role':'Synthetic fixture company/account and browser project shown in test title; backend fixtures only','prerequisites':'Guarded QA PostgreSQL, fixture version and runtime from environment.json; see README','expected':'All assertions in the referenced test pass without changing application behavior.','actual':failure['errors'],'probable_code_location_hypothesis':hypothesis,'proposed_fix_for_review':'Address the missing validation/calculation/workflow at the hypothesized location; preserve regression expectations. No application fix applied.','occurrences':[occurrence]})
 registry=load(ROOT/'qa/defect-ids.json',{})
 next_id=max([int(x.split('-')[-1]) for x in registry.values()]+[0])+1
 for defect in defects:
  if defect['root_key'] not in registry:
   registry[defect['root_key']]=f'QA-DEF-{next_id:03}';next_id+=1
  defect['id']=registry[defect['root_key']]
 defects.sort(key=lambda x:x['id'])
 (ROOT/'qa/defect-ids.json').write_text(json.dumps(registry,indent=2)+'\n')
 details=load(ROOT/'qa/defect-details.json',{})
 for defect in defects:
  detail=next((details[i] for i in defect['scenario_ids'] if i in details),{})
  defect.update(detail)
  for occurrence in defect['occurrences']:
   if occurrence['project']=='PHPUnit/PostgreSQL':
    method=occurrence['test'].split('::')[-1].split(' with data set ')[0]
    occurrence['steps']=detail.get('reproduction_steps',[])+['From backend/: php vendor/bin/phpunit -c phpunit.postgres.xml --filter '+shlex.quote(method)+' --colors=never']
 counts=collections.Counter(r['status'] for r in rows.values());baseline=[r for r in rows.values() if r['origin']=='baseline'];basecounts=collections.Counter(r['status'] for r in baseline)
 executed={'PASS','FAIL','FLAKY'};exec_count=sum(r['status'] in executed for r in baseline);passed=sum(r['status']=='PASS' for r in baseline)
 critical=[r for r in rows.values() if r.get('required') and (r.get('priority')=='P0' or any('@critical' in i['title'] for i in r['instances'])) and r['status']!='PASS' and r['status']!='NOT_APPLICABLE']
 recommendation='NO-GO' if any(d['severity'] in ['S1','S2'] for d in defects) else 'INCONCLUSIVE' if critical else 'GO'
 env=load(OUT/'environment.json',{}); primary=load(OUT/'runs/primary/environment.json',{})
 browser_versions={**primary.get('browser_versions',{}),**env.get('browser_versions',{})}
 coverage={'baseline_total':len(baseline),'expanded_total':len(rows),'scenario_counts':dict(counts),'baseline_counts':dict(basecounts),'baseline_execution_coverage':f'{exec_count}/{len(baseline)}','baseline_execution_percent':round(100*exec_count/len(baseline),2),'pass_rate_among_executed_baseline':round(100*passed/exec_count,2) if exec_count else None,'requirement_acceptance_percent':round(100*passed/len(baseline),2),'critical_unresolved':[r['id'] for r in critical],'browser_test_instances':len(instances),'browser_instance_counts':dict(collections.Counter(i['status'] for i in instances)),'backend_test_instances':len(backend),'backend_counts':dict(collections.Counter(i['status'] for i in backend)),'readiness':recommendation,'policy':'Only explicit reviewed mappings count. Source candidates and passing unrelated legacy IDs do not imply acceptance. NOT_RUN, missing features, blocked integrations and specification gaps remain visible.','by_module':{m:dict(collections.Counter(r['status'] for r in rows.values() if r['module']==m)) for m in sorted({r['module'] for r in rows.values()})}}
 coverage.update(browser_unique_test_variants=len({(i['project'],i['title']) for i in instances}),
  confirmed_harness_failures_excluded_from_acceptance=sum(bool(i.get('acceptance_excluded')) for i in instances),
  prior_browser_attempt={'instances':notes.get('prior_browser_instances'),'failures':notes.get('prior_browser_failures'),'evidence':notes.get('prior_run')},
  backend_execution_history=load(OUT/'backend-runs.json',{}))
 dump('coverage.json',coverage);dump('scenario-results.json',list(rows.values()));dump('test-instances.json',instances+backend);dump('defects.json',defects)
 with (OUT/'scenario-results.csv').open('w',newline='') as stream:
  writer=csv.DictWriter(stream,fieldnames=['id','module','scenario','expected','priority','origin','status','reason','source_refs','evidence'])
  writer.writeheader()
  for r in rows.values():writer.writerow({k:('; '.join(r.get(k,[])) if k=='source_refs' else '; '.join(sorted({i['evidence'] for i in r['instances']})) if k=='evidence' else r.get(k,'')) for k in writer.fieldnames})
 summary=['# HRM quality assurance report','',f'Production recommendation: **{recommendation}**.',f'Commit: `{env.get("commit","unavailable")}`; uncommitted QA additions: {env.get("dirty","unknown")}.',f'UTC run: {env.get("utc","unavailable")}; environment: {env.get("environment","unavailable")}.',f'Primary full browser runtime including setup/cleanup: {primary.get("runtime_seconds",env.get("runtime_seconds","unavailable"))} seconds; latest follow-up phase: {env.get("runtime_seconds","unavailable")} seconds. Phase manifests and commands are retained under runs/.',f'PHP/FPM {env.get("php")}, PostgreSQL {env.get("postgresql")}, {env.get("nginx")}; browser versions {browser_versions}.', '', '## Counts and denominators','',f'Baseline: {len(baseline)}. Expanded catalogue: {len(rows)}. Baseline statuses: {dict(basecounts)}.',f'Baseline execution coverage: {exec_count}/{len(baseline)} ({coverage["baseline_execution_percent"]}%). Pass rate among executed baseline scenarios: {coverage["pass_rate_among_executed_baseline"]}%.',f'Requirement acceptance: {passed}/{len(baseline)} ({coverage["requirement_acceptance_percent"]}%).',f'Playwright instances: {len(instances)} {coverage["browser_instance_counts"]}. Distinct backend cases: {len(backend)} {coverage["backend_counts"]}. Backend execution/recheck counts are in backend-runs.json; these are not scenario counts.','', '## Readiness and limits','',f'{len(critical)} required critical scenarios are not clean passes. {len(defects)} observed defect roots are recorded separately from absent features and unavailable prerequisites.','No business logic was modified to make tests pass. Missing features and critical unknowns prevent release acceptance even when related legacy regressions pass.','Actual PHP-FPM/browser evidence does not certify Octane or persistent queue workers. The synchronized same-tenant leave, correction, payroll and employee-update races use two independent PHP CLI Laravel application processes and actual PostgreSQL tenants, separately from PHP-FPM. Local storage/mail sinks are not real S3/email/payment integrations.','Calculation jurisdiction, effective rules, independent decimal fixtures and unresolved conventions are in qa/fixtures/calculations.json and qa/legal-review.md.','Browser failure screenshots, traces, videos and reproduction attachments are linked from raw reports/HTML. Backend failures have exact PHPUnit rerun names and JUnit assertion output; no browser screenshot is fabricated for a pure backend calculation.','', '## Per-module coverage','', '| Module | Results |','| --- | --- |']
 summary += [f'| {m} | {c} |' for m,c in coverage['by_module'].items()]
 summary += ['', '## Prior attempts and harness triage', '',
  f'The first complete browser attempt executed {notes.get("prior_browser_instances")} instances with {notes.get("prior_browser_failures")} native failures. Reports, source snapshots and evidence remain in {notes.get("prior_run")}.',
  f'{coverage["confirmed_harness_failures_excluded_from_acceptance"]} reviewed harness instances remain BLOCKED in history and are excluded from scenario acceptance. These include the original workflow selector, fault-interception matcher, and cross-engine request-budget issues. Corrections and exact digest-pinned reasons are in qa/reporting-notes.json; native raw results are unchanged.',
  'Contract/readiness/session-fixture corrections are documented in qa/reporting-notes.json. AUTH-007 and AUTH-013 remain FLAKY after their final passes because prior navigation timeouts occurred without an application fix. Critical flaky results do not qualify for release.',
  'Backend fixture corrections and every raw execution/recheck are retained in backend-runs.json. Primary fixture definitions and environment are retained in runs/primary/; each saved phase manifest identifies its fixtures and source hashes, and root environment.json describes the latest phase.']
 summary += ['', '## Concurrency and persisted-data evidence', '', 'PHP-FPM 8.5.7: six synchronized A/B request pairs (three reads, three updates; 12 requests), distinct worker PIDs, actual PDO PostgreSQL drivers, expected physical databases, successful responses and restored central contexts. Independent PDO reads confirmed each final marker only in its intended tenant; the central platform had no employee table or test markers. No cross-company leak was observed in these attempts.', 'Same-process cleanup: the dedicated PostgresClientTenancyTest cases passed in the backend run, including repeated A/B/A, exception then B, and identity mismatch without callback execution. Existing SQLite-tenant tests are separate evidence. Queue workers are NOT APPLICABLE because tenant-aware jobs are absent.', 'A separate same-tenant race failed: two PHP CLI Laravel processes approved the same one-day leave, each returned 200, and persisted used_days=2 with two approval events. This is not a PHP-FPM race result. See concurrency-evidence.json for barrier times, database checks and runtime labels.', 'The Dubai midnight UI default date differed from the expected business date; no mutation was submitted. Other persisted-data defects are described in defects.md; screen-load passes do not establish financial correctness.']
 summary += ['', '## Evidence and rerun','', 'See qa/README.md for full, module and one-ID commands. Raw Playwright reports are under raw/, HTML under playwright-html/, and failure attachments under test-results/. Full outcomes: scenario-results.csv / scenario-results.json; inventory: implementation-inventory.json; backend-junit.xml; environment.json; defects.md.','Every catalogue scenario has exactly one aggregate status. No skipped instance is counted as a pass. Required browser variants aggregate conservatively.']
 plan=load(ROOT/'qa/completion-plan.json',[])
 closure=[{'id':x['id'],'previous_status':x['previous_status'],'status':rows[x['id']]['status'],'reason':rows[x['id']]['reason'],'evidence':sorted({i['evidence'] for i in rows[x['id']]['instances']})} for x in plan]
 dump('completion-closure.json',closure)
 if closure:
  summary += ['', '## Remaining-scenario follow-up', '', f"The {len(closure)} previously NOT_RUN scenarios are now classified as {dict(collections.Counter(x['status'] for x in closure))}. See completion-closure.json for each ID and its evidence. Zero NOT_RUN means every gap has been executed or explicitly classified; it does not mean absent functionality or blocked integrations passed.", 'The personal-access-token probes explicitly report absent token storage/issuance; real cookie-session expiry remains covered separately. Additional source review confirmed absent notice/encashment workflows, reminder delivery and effective-dated workforce classification. These are reported as NOT_IMPLEMENTED, not passing tests.', 'Follow-up browser screenshots/traces, original throttle/fault-matcher failures and corrected focused results are retained separately. Test-only fixture mistakes and assertion-strengthening rechecks remain in backend-runs.json.']
 (OUT/'summary.md').write_text('\n'.join(summary)+'\n')
 links=[('summary.md','QA summary'),('defects.md','Defect register'),('scenario-results.csv','Scenario CSV'),('scenario-results.json','Scenario JSON'),('coverage.json','Coverage'),('completion-closure.json','Previously unrun cases'),('backend-junit.xml','Backend JUnit'),('concurrency-evidence.json','Concurrency evidence')]
 links += [(str(x.relative_to(OUT)), 'Playwright HTML: '+x.parent.name) for x in sorted((OUT/'playwright-html').glob('*/index.html'))]
 body=''.join('<li><a href="'+html.escape(href)+'">'+html.escape(label)+'</a></li>' for href,label in links)
 (OUT/'index.html').write_text('<!doctype html><html lang="en"><meta charset="utf-8"><title>HRM QA results</title><style>body{font:16px system-ui;max-width:1000px;margin:3rem auto;padding:1rem;line-height:1.6}a{color:#075ea8}strong{color:#a21b25}</style><h1>HRM QA results</h1><p>Recommendation: <strong>'+recommendation+'</strong></p><p>Commit: '+html.escape(env.get('commit','unavailable'))+'</p><p>'+str(len(baseline))+' baseline / '+str(len(rows))+' total scenarios. Baseline statuses: '+html.escape(str(dict(basecounts)))+'.</p><p>Missing features, explicit skips, unavailable prerequisites and reviewed harness failures are not counted as passing requirements.</p><ul>'+body+'</ul></html>')
 lines=['# Defect register','',f'{len(defects)} observed roots. Missing/unimplemented capabilities and specification blockers are tracked in scenario-results.csv rather than disguised as executed failures.','']
 for d in defects:
  lines += [f'## {d["id"]} — {d["severity"]}',f'Scenarios: {", ".join(d["scenario_ids"]) or "Existing regression; see exact test"}. Module: {d["module"]}.',f'Tenant/role: {d["tenant_role"]}.',f'Prerequisites: {d["prerequisites"]}.',f'Expected: {d["expected"]}',f'Observed result: {d.get("observed_result","See assertion output below.")}',f'Assertion evidence:\n```text\n{d["actual"][:4000]}\n```',f'Probable location (**hypothesis**): {d["probable_code_location_hypothesis"]}',f'Proposed fix (review only): {d["proposed_fix_for_review"]}','Reproduction and evidence:']
  for o in d['occurrences']:
   lines += [f'- `{o["test"]}` / {o["project"]}; source `{o["source"]}`; raw evidence `{o["evidence"]}`.']
   lines += [f'  {i+1}. {step}' for i,step in enumerate(o.get('steps') or ['Run the exact test using the ID or test name, as described in qa/README.md.'])]
   lines += [f'  - Attachment: `{a.get("path",a.get("name",""))}`' for a in o['attachments'] if a.get('path')]
  lines+=['']
 (OUT/'defects.md').write_text('\n'.join(lines)+'\n')
 print(recommendation,dict(counts),'browser instances',len(instances),'backend cases',len(backend))
if __name__=='__main__':main()
