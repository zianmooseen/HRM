"""Regression tests for truthful aggregation, not for application behavior."""
import importlib.util,json,pathlib,tempfile,unittest,contextlib,io,csv
SPEC=importlib.util.spec_from_file_location('qa_report',pathlib.Path(__file__).with_name('report.py'))
report=importlib.util.module_from_spec(SPEC);SPEC.loader.exec_module(report)

class ReportingContract(unittest.TestCase):
 def setUp(self):
  self.temp=tempfile.TemporaryDirectory(prefix='hrm-qa-report-',dir='/private/tmp');self.root=pathlib.Path(self.temp.name)
  report.ROOT=self.root;report.OUT=self.root/'reports/qa';report.OUT.mkdir(parents=True);(self.root/'qa').mkdir();(report.OUT/'raw').mkdir()
  rows=[dict(id=f'AUTH-{i:03}',module='Authentication',scenario='fixture',expected='contract',priority='P0',origin='baseline',required=True,status='NOT_RUN',source_refs=[]) for i in range(1,5)]
  rows.append(dict(id='TEN-012',module='Tenancy',scenario='queue',expected='N/A',priority='P0',origin='baseline',required=True,status='NOT_RUN',source_refs=[]))
  (self.root/'qa/scenarios.expanded.json').write_text(json.dumps(rows))
  (self.root/'qa/coverage-policy.json').write_text(json.dumps({'NOT_APPLICABLE':{'TEN-012':'No jobs exist.'},'required_projects':{'AUTH-001':['chromium','firefox','webkit'],'AUTH-002':['chromium','firefox','webkit']}}))
 def tearDown(self):self.temp.cleanup()
 def execute(self,tests):
  specs=[{'title':ident+' fixture','file':'fixture.ts','line':1,'tests':[{'projectName':project,'results':[{'status':status,'duration':1,'errors':[],'attachments':[]}]}]} for ident,project,status in tests]
  (report.OUT/'raw/test.json').write_text(json.dumps({'suites':[{'specs':specs}]}))
  # A legacy test name containing the same ID must not count without an explicit semantic mapping.
  (report.OUT/'backend-junit.xml').write_text('<testsuites><testsuite><testcase classname="LegacyTest" name="test_AUTH_004" time="0" /></testsuite></testsuites>')
  with contextlib.redirect_stdout(io.StringIO()):report.main()
  return {r['id']:r for r in json.loads((report.OUT/'scenario-results.json').read_text())}
 def test_failure_wins_and_missing_variants_do_not_pass(self):
  rows=self.execute([('AUTH-001','chromium','passed'),('AUTH-001','firefox','failed'),('AUTH-002','chromium','passed'),('AUTH-003','chromium','skipped')])
  self.assertEqual('FAIL',rows['AUTH-001']['status']);self.assertEqual('NOT_RUN',rows['AUTH-002']['status']);self.assertEqual('BLOCKED',rows['AUTH-003']['status'])
  self.assertEqual('NOT_RUN',rows['AUTH-004']['status']);self.assertEqual('NOT_APPLICABLE',rows['TEN-012']['status'])
  with (report.OUT/'scenario-results.csv').open() as f:csvrows=list(csv.DictReader(f))
  self.assertEqual(5,len(csvrows));self.assertEqual(5,len({r['id'] for r in csvrows}))
 def test_complete_required_variants_pass(self):
  rows=self.execute([('AUTH-001',p,'passed') for p in ['chromium','firefox','webkit']])
  self.assertEqual('PASS',rows['AUTH-001']['status'])
 def test_retry_pass_is_flaky(self):
  p=report.OUT/'raw/test.json';p.write_text(json.dumps({'suites':[{'specs':[{'title':'AUTH-003 fixture','tests':[{'projectName':'chromium','results':[{'status':'failed'},{'status':'passed'}]}]}]}]}))
  with contextlib.redirect_stdout(io.StringIO()):report.main()
  rows={r['id']:r for r in json.loads((report.OUT/'scenario-results.json').read_text())};self.assertEqual('FLAKY',rows['AUTH-003']['status'])
 def test_digit_bearing_scenario_ids_are_preserved(self):
  path=self.root/'qa/scenarios.expanded.json';rows=json.loads(path.read_text())
  rows.append(dict(rows[0],id='E2E-001'));path.write_text(json.dumps(rows))
  result=self.execute([('E2E-001','chromium','passed')])
  self.assertEqual('PASS',result['E2E-001']['status'])
  self.assertEqual(['E2E-001'],result['E2E-001']['instances'][0]['ids'])
 def test_unreviewed_selector_failure_is_not_suppressed(self):
  path=self.root/'qa/scenarios.expanded.json';rows=json.loads(path.read_text())
  rows.append(dict(rows[0],id='E2E-001'));path.write_text(json.dumps(rows))
  payload={'suites':[{'specs':[{'title':'E2E-001 fixture','tests':[{'projectName':'chromium','results':[{'status':'failed','errors':[{'message':'strict mode violation'}]}]}]}]}]}
  (report.OUT/'raw/test.json').write_text(json.dumps(payload))
  with contextlib.redirect_stdout(io.StringIO()):report.main()
  result={r['id']:r for r in json.loads((report.OUT/'scenario-results.json').read_text())}
  self.assertEqual('FAIL',result['E2E-001']['status'])

if __name__=='__main__':unittest.main()
