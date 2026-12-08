#!/usr/bin/env python3
"""Source inventory and explicit catalogue reconciliation; never equate old/new IDs."""
import hashlib,json,os,pathlib,re
ROOT=pathlib.Path(__file__).resolve().parents[1]
def read(p): return p.read_text(errors='replace')
def dump(p,value): p.write_text(json.dumps(value,indent=2,ensure_ascii=False)+'\n')
def main():
 out=ROOT/'reports/qa';out.mkdir(parents=True,exist_ok=True)
 files=[]
 for base in ['backend/app','backend/routes','backend/database','backend/tests','backend/config','frontend/app','shared','scripts','docs']:
  for p in sorted((ROOT/base).rglob('*')):
   if not p.is_file() or p.suffix not in ['.php','.vue','.ts','.md','.py','.sh']:continue
   text=read(p)
   files.append({'path':str(p.relative_to(ROOT)),'lines':len(text.splitlines()),'sha256':hashlib.sha256(p.read_bytes()).hexdigest(),
    'functions':re.findall(r'(?:function|function\*)\s+(\w+)\s*\(',text),
    'permissions':sorted(set(re.findall(r"['\"]([a-z_]+\.(?:view|create|update|delete|approve|reject|run|export|upload|manage|pay|view_salary|generate|submit|update_status|upload_proof|verify_proof|manual_override))['\"]",text))),
    'tables':re.findall(r"Schema::create\(['\"]([^'\"]+)",text),
    'schema_fields':re.findall(r"\$table->(\w+)\(['\"]([^'\"]+)",text),
    'state_rules':[line.strip() for line in text.splitlines() if ('in:' in line or "'status'" in line or 'whereIn' in line or '->transaction' in line or 'lockForUpdate' in line)][:100],
    'integration_calls':re.findall(r'(?:Mail|Notification|Http|Storage|Queue|DB)::\w+',text)})
 state=os.environ.get('QA_STATE'); routes=[]
 if state and (pathlib.Path(state)/'qa-fixture.json').exists():routes=json.loads((pathlib.Path(state)/'qa-fixture.json').read_text()).get('routes',[])
 pages=[]
 for p in sorted((ROOT/'frontend/app/pages').rglob('*.vue')):
  relative=str(p.relative_to(ROOT/'frontend/app/pages')).removesuffix('.vue')
  url='/'+relative.removesuffix('/index'); url='/' if url=='/index' else url
  variants=[url]
  if '[section]' in url: variants=[url.replace('[section]',s) for s in (['contact','key-dates','job'] if '/personal/' in url else ['current','history','ytd','direct-deposit','compensation'])]
  if '[id]' in url: variants=[url.replace('[id]','7001')] if '/employees/' in url else []
  for variant in variants:
   if variant=='/login':continue
   pages.append({'id':f'QA-SCREEN-{len(pages)+1:03}','path':variant,'account':'platform' if variant.startswith('/platform/') else 'A.employee' if variant.startswith('/my/') else 'A.admin','source':str(p.relative_to(ROOT))})
 # These actual GET routes have reviewed list/resource contracts; this is availability
 # coverage in addition to scenario-specific business assertions, not acceptance.
 endpoints=['/dashboard','/organization-scope','/company','/employees','/branches','/departments','/job-titles','/onboarding-templates','/onboarding-cases','/documents','/attendance-records','/attendance-correction-requests','/leave-types','/leave-balances','/leave-calendar?month=2026-12','/leave-requests','/salary-components','/employee-salary-components','/payroll-periods','/wps-payroll-batches','/mohre-establishments','/wps-settings','/wps-compliance','/compliance/legal-rules','/compliance/settings','/compliance/emiratisation','/compliance/reports','/public-holidays','/audit-logs','/employee-terminations','/temporary-workers','/billing/current']
 api=[{'id':f'QA-API-{i+1:03}','path':p,'account':'A.admin','source':'backend/routes/api.php'} for i,p in enumerate(endpoints)]
 dump(ROOT/'qa/contracts.json',{'screens':pages,'api':api})
 baseline=json.loads((ROOT/'qa/scenarios.json').read_text()); catalogue=[]
 for row in baseline:
  prefix=row['id'].split('-')[0]
  keywords={'AUTH':['Auth','login','auth.ts'],'TEN':['Tenancy','Scope','tenant'],'ADM':['Platform','platform/'],'SUB':['Billing','Subscription'],'ORG':['Company','Branch','Department','JobTitle'],'RBAC':['CompanyAccess','Role','Permission'],'EMP':['Employee','employees/'],'ONB':['Onboarding','onboarding'],'DOC':['Document','filesystems'],'ATT':['Attendance'],'COR':['AttendanceCorrection'],'SHF':['Attendance','Company'],'LEV':['Leave'],'POL':['Leave','LegalRule','Compliance'],'PAY':['Payroll','Salary','Payslip'],'WPS':['Wps','Sif','Mohre'],'EMI':['Emiratisation','LegalRule'],'EOS':['Termination','Gratuity','ServicePeriod'],'ESS':['SelfService','EmployeePay','my/'],'NOT':['Console','Event','Notification'],'REP':['Report','Dashboard','Export'],'SEC':['Auth','Access','Middleware','Document'],'UI':['frontend/app'],'INT':['config/','Console','Tenancy'],'E2E':['Services/','Controller']}[prefix]
  refs=[f['path'] for f in files if any(k.lower() in f['path'].lower() for k in keywords)]
  catalogue.append({**row,'origin':'baseline','required':True,'source_refs':refs,'reference_scope':'candidate implementation references; execution coverage is reconciled separately'})
 for item in pages+api:
  catalogue.append({'id':item['id'],'module':'Discovered screen' if item in pages else 'Discovered API','scenario':item['path'],'expected':'Authorized screen renders without unhandled errors' if item in pages else 'Actual GET endpoint returns a successful scoped response','priority':'P1','required':True,'origin':'discovered','status':'NOT_RUN','source_refs':[item['source']]})
 for ident,title,priority,source in [
  ('QA-CALC-001','Ninety sick days reconcile gross and deduction','P0','backend/app/Services/Leave/SickLeaveCalculator.php'),
  ('QA-CALC-002','Payroll excludes employees hired after the pay period','P0','backend/app/Services/Payroll/PayrollCalculator.php'),
  ('QA-CALC-003','2026 Emiratisation contribution rate is current','P0','backend/database/seeders/LegalRuleSeeder.php'),
  ('QA-SEC-001','HR cannot bypass salary permission during creation','P0','backend/app/Http/Controllers/Api/EmployeeController.php'),
  ('QA-SCOPE-001','Department-scoped managers cannot list unrelated leave','P0','backend/app/Http/Controllers/Api/LeaveRequestController.php'),
  ('QA-UI-001','Action panel appears on request and returns focus on cancel','P1','frontend/app/components/ActionFormPanel.vue'),
  ('QA-UI-002','Create employee cancel causes no mutation','P1','frontend/app/pages/employees/create.vue'),
  ('QA-VAL-001','Negative salary is rejected','P0','backend/app/Http/Requests/Employee/StoreEmployeeRequest.php'),
  ('QA-VAL-002','Invalid UAE IBAN is rejected','P0','backend/app/Rules/UaeIban.php')]:
  catalogue.append({'id':ident,'module':'Discovered regression','scenario':title,'expected':title,'priority':priority,'required':True,'origin':'discovered','status':'NOT_RUN','source_refs':[source]})
 for slug in ['hr_manager','payroll_manager','department_manager','branch_manager','qa_read_only','employee']:
  catalogue.append({'id':'QA-RBAC-'+slug,'module':'Discovered role projection','scenario':slug+' scope and salary fields','expected':'Only independently seeded scope; salary projection follows reviewed role contract','priority':'P0','origin':'discovered','required':True,'status':'NOT_RUN','source_refs':['backend/app/Services/Auth/CompanyAccess.php','backend/app/Http/Resources/EmployeeResource.php']})
 assert len({r['id'] for r in catalogue})==len(catalogue)
 policy=json.loads((ROOT/'qa/coverage-policy.json').read_text())
 for row in catalogue:
  row['implementation']='CANDIDATE'
  for status,groups in policy.items():
   if status=='required_projects':continue
   for ids,reason in groups.items():
    if row['id'] in ids.split():row.update(implementation=status,discovery_reason=reason)
 dump(ROOT/'qa/scenarios.expanded.json',catalogue)
 dump(out/'implementation-inventory.json',{'files':files,'routes':routes,'screens':pages,'permissions':sorted({p for f in files for p in f['permissions']}),'inspection':'Every listed source file read and indexed; semantic assertions and manual findings are separately identified. Indexing is not proof of scenario acceptance.','jobs':[f['path'] for f in files if '/Jobs/' in f['path']]})
 print(f'Inventoried {len(files)} files, {len(routes)} routes, {len(pages)} screen variants; catalogue {len(catalogue)} including {len(baseline)} baseline scenarios.')
if __name__=='__main__': main()
