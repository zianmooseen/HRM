import csv
import json
from pathlib import Path
import subprocess
import sys

import pytest
from openpyxl import load_workbook

from hrm_automation.config import ROOT, LEVELS, Settings
from hrm_automation.reporting import coverage, import_junit, safe, write_report


def result(status='Pass', stories=None, **extra):
    return dict(test='sample', stories=stories or ['AUTH-001'], role='employee', scope='self',
                browser='chrome', layer='Selenium', status=status, seconds=1.25,
                expected='Allowed action', actual='Verified', evidence='', **extra)


def test_summary_coverage_and_formula_safety(tmp_path):
    evidence = tmp_path / 'screenshots/failure.png'
    evidence.parent.mkdir()
    evidence.write_bytes(b'synthetic evidence')
    rows = [result(), result('Fail')]
    rows[1].update(actual='=HYPERLINK("https://invalid","click")', evidence='screenshots/failure.png')
    output = write_report(tmp_path / 'report.xlsx', ROOT / 'docs/testing/execution-log.csv', rows,
                          {'run_id': 'unit', 'account_levels': ', '.join(LEVELS)}, [{'counts': {'Pass': 1, 'Fail': 1}}])
    wb = load_workbook(output)
    assert wb.sheetnames == ['Summary', 'Story coverage', 'Test results', 'Needs attention', 'User levels', 'Run history']
    metrics = dict(wb['Summary'].values)
    assert metrics['Pass'] == metrics['Fail'] == 1
    assert metrics['Executed pass rate'] == 0.5
    assert wb['Story coverage'].max_row == 327
    assert wb['Story coverage']['E2'].value == 'Failing checks'
    assert wb['Story coverage']['E3'].value == 'Not run (implemented)'
    assert wb['Test results']['J3'].data_type == 's'
    assert wb['Test results']['J3'].value.startswith("'=")
    assert wb['Test results']['K3'].hyperlink.target == 'screenshots/failure.png'
    assert wb['Test results'].freeze_panes == 'A2'
    assert wb['Test results'].auto_filter.ref == 'A1:K3'
    assert wb['Test results']['G3'].fill.fgColor.rgb.endswith('FADBD8')


def test_partial_is_never_full_pass():
    catalogue = [{'story_id': 'AUTH-001', 'feature': 'AUTH', 'scenario': 'Login', 'priority': 'P0'}]
    assert coverage(catalogue, [result()])[0][4] == 'Passing checks (partial)'
    assert coverage(catalogue, [result(), result('Blocked')])[0][4] == 'Blocked checks'
    assert coverage(catalogue, [result('Skipped')])[0][4] == 'Incomplete checks'


def test_empty_run_has_no_pass_rate(tmp_path):
    path = write_report(tmp_path / 'report.xlsx', ROOT / 'docs/testing/execution-log.csv', [], {})
    assert dict(load_workbook(path)['Summary'].values)['Executed pass rate'] is None


def test_unknown_mappings_rejected(tmp_path):
    with pytest.raises(ValueError, match='Unknown story'):
        write_report(tmp_path / 'report.xlsx', ROOT / 'docs/testing/execution-log.csv', [result(stories=['UNKNOWN-999'])], {})


def test_junit_import_outcomes_and_no_traceback_leak(tmp_path):
    file = tmp_path / 'junit.xml'
    file.write_text('''<testsuites><testsuite>
      <testcase classname="A" name="ok" time="0.5"/>
      <testcase classname="A" name="fail"><failure>secret payload</failure></testcase>
      <testcase classname="A" name="error"><error/></testcase>
      <testcase classname="A" name="skip"><skipped/></testcase>
    </testsuite></testsuites>''')
    rows = import_junit(file, {'A::ok': ['AUTH-001']})
    assert [r['status'] for r in rows] == ['Pass', 'Fail', 'Error', 'Skipped']
    assert rows[0]['stories'] == ['AUTH-001']
    assert rows[1]['stories'] == []
    assert 'secret payload' not in json.dumps(rows)


@pytest.mark.parametrize('text', ['=1+1', ' +123', '-1+2', '@SUM(A1)', '\t=cmd'])
def test_untrusted_cells_are_text(text):
    assert safe(text).startswith("'")


def test_account_contract_and_story_map():
    settings = Settings.load(ROOT / 'automation/accounts.example.json')
    assert set(settings.accounts) == set(LEVELS)
    mapping = json.loads((ROOT / 'automation/backend-story-map.json').read_text())
    with (ROOT / 'docs/testing/execution-log.csv').open() as stream:
        valid = {r['story_id'] for r in csv.DictReader(stream)}
    for name, ids in mapping.items():
        assert set(ids) <= valid
        classname, method = name.split('::')
        method = method.split(' with data set ')[0]
        source = ROOT / 'backend/tests' / (classname.removeprefix('Tests\\').replace('\\', '/') + '.php')
        assert source.exists(), source
        assert f'function {method}(' in source.read_text(), name


def test_report_only_round_trip(tmp_path):
    source = tmp_path / 'source.json'
    source.write_text(json.dumps({'metadata': {}, 'results': [result('Fail')]}))
    command = [sys.executable, '-m', 'hrm_automation.run', '--suite', 'report', '--results', str(source), '--output', str(tmp_path / 'runs')]
    run = subprocess.run(command, cwd=ROOT / 'automation', capture_output=True, text=True)
    assert run.returncode == 1, run.stdout + run.stderr
    reports = list((tmp_path / 'runs').glob('*/report.xlsx'))
    assert len(reports) == 1
    assert dict(load_workbook(reports[0])['Summary'].values)['Fail'] == 1


def test_plugin_reports_missing_accounts_as_blocked(tmp_path):
    source = tmp_path / 'test_fixture.py'
    source.write_text('def test_account(level, account):\n    assert account\n')
    config = tmp_path / 'accounts.json'
    config.write_text(json.dumps({'frontend': 'http://localhost:3000', 'api': 'http://localhost:8000/api', 'accounts': {}}))
    out = tmp_path / 'results'
    run = subprocess.run([sys.executable, '-m', 'pytest', str(source), '-p', 'hrm_automation.plugin',
        '--accounts', str(config), '--result-dir', str(out), '-q'], cwd=ROOT / 'automation', capture_output=True, text=True)
    assert run.returncode == 2, run.stdout + run.stderr
    rows = json.loads((out / 'browser-results.json').read_text())
    assert len(rows) == len(LEVELS)
    assert {r['status'] for r in rows} == {'Blocked'}
    assert {r['role'] for r in rows} == set(LEVELS)


def test_plugin_preserves_teardown_errors_and_redacts_secrets(tmp_path, monkeypatch):
    source = tmp_path / 'test_phases.py'
    source.write_text('''import pytest
@pytest.fixture
def teardown_error():
    yield
    raise RuntimeError('teardown broke')
def test_teardown(teardown_error):
    pass
def test_failure():
    raise AssertionError('synthetic-private-password')
''')
    config = tmp_path / 'accounts.json'
    config.write_text(json.dumps({'frontend': 'http://localhost:3000', 'api': 'http://localhost:8000/api',
                                  'accounts': {'employee': {'password_env': 'QA_TEST_SECRET'}}}))
    monkeypatch.setenv('QA_TEST_SECRET', 'synthetic-private-password')
    out = tmp_path / 'results'
    run = subprocess.run([sys.executable, '-m', 'pytest', str(source), '-p', 'hrm_automation.plugin',
        '--accounts', str(config), '--result-dir', str(out), '-q'], cwd=ROOT / 'automation', capture_output=True, text=True)
    assert run.returncode == 1
    rows = json.loads((out / 'browser-results.json').read_text())
    assert {r['status'] for r in rows} == {'Error', 'Fail'}
    assert 'synthetic-private-password' not in json.dumps(rows)
    assert '[REDACTED]' in json.dumps(rows)


def test_rechecks_keep_original_failures_and_counts(tmp_path):
    path = write_report(tmp_path / 'report.xlsx', ROOT / 'docs/testing/execution-log.csv',
                        [result('Fail')], {}, rechecks=[result('Pass')])
    wb = load_workbook(path)
    metrics = dict(wb['Summary'].values)
    assert metrics['Fail'] == 1 and metrics['Pass'] == 0
    assert wb['Rechecks']['G2'].value == 'Pass'
    assert wb['Story coverage']['E2'].value == 'Failing checks'


def test_phpunit_dotted_classnames_match_php_namespace_story_mapping(tmp_path):
    source = tmp_path / 'junit.xml'
    source.write_text('<testsuite><testcase classname="Tests.Feature.Example" name="test_case"/></testsuite>')
    rows = import_junit(source, {'Tests\\Feature\\Example::test_case': ['AUTH-001']})
    assert rows[0]['stories'] == ['AUTH-001']


def test_dataset_story_mapping_requires_registered_method(tmp_path):
    source = tmp_path / 'junit.xml'
    source.write_text("""<testsuite><testcase classname='Tests.Unit.Story' name='test_case with data set "SICK-006 used 14"'/></testsuite>""")
    key = 'Tests\\Unit\\Story::test_case'
    assert import_junit(source)[0]['stories'] == []
    assert import_junit(source, {}, [key])[0]['stories'] == ['SICK-006']


def test_registered_dataset_methods_exist_and_are_unique():
    registered = json.loads((ROOT / 'automation/backend-dataset-tests.json').read_text())
    assert len(registered) == len(set(registered))
    for key in registered:
        classname, method = key.split('::')
        source = ROOT / 'backend/tests' / (classname.removeprefix('Tests\\').replace('\\', '/') + '.php')
        assert source.exists()
        assert 'function ' + method + '(' in source.read_text()


def test_http_failure_diagnostic_does_not_copy_backend_stack_or_payload(tmp_path):
    source = tmp_path / 'junit.xml'
    source.write_text('<testsuite><testcase classname="A" name="case"><failure>Expected response status code [403] but received 200.\nsecret fixture payload</failure></testcase></testsuite>')
    row = import_junit(source)[0]
    assert 'Expected HTTP 403; received HTTP 200' in row['actual']
    assert 'secret fixture' not in row['actual']


def test_inventory_retains_every_catalogue_story_and_real_provider_cases():
    from hrm_automation.inventory import build_inventory
    rows = build_inventory()
    assert len(rows) == 326
    assert len({r['story_id'] for r in rows}) == 326
    sick = next(r for r in rows if r['story_id'] == 'SICK-006')
    assert any('used 14' in check for check in sick['checks'])
    assert all(r['automation'] == 'Requires product implementation' for r in rows if r['story_id'].startswith('FUT-'))


def test_explicit_backend_actor_overrides_class_default(tmp_path):
    source = tmp_path / 'junit.xml'
    source.write_text('<testsuite><testcase classname="Tests.Feature.Story" name="test_branch"><failure/></testcase></testsuite>')
    actors = {'Tests\\Feature\\Story::*': 'company_admin', 'Tests\\Feature\\Story::test_branch': 'branch_manager'}
    row = import_junit(source, {}, (), actors)[0]
    assert row['role'] == 'branch_manager'
    assert row['status'] == 'Fail'


def test_backend_actor_contract_references_known_roles_and_real_methods():
    actors = json.loads((ROOT / 'automation/backend-test-actors.json').read_text())
    for key, actor in actors.items():
        assert actor in LEVELS
        classname, method = key.split('::')
        source = ROOT / 'backend/tests' / (classname.removeprefix('Tests\\').replace('\\', '/') + '.php')
        assert source.exists()
        if method != '*':
            assert 'function ' + method + '(' in source.read_text()


def test_implemented_but_unselected_story_is_not_mislabeled_unautomated():
    catalogue = [{'story_id': 'AUTH-001', 'feature': 'AUTH', 'scenario': 'Login', 'priority': 'P0'}]
    assert coverage(catalogue, [], {'AUTH-001'})[0][4] == 'Not run (implemented)'
    assert coverage(catalogue, [])[0][4] == 'Not automated'
