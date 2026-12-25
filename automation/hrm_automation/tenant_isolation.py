"""TEN-001: real PostgreSQL tenant isolation under Nginx/PHP-FPM and Selenium."""
from __future__ import annotations

import argparse
from collections import Counter
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timezone
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time
import uuid

from selenium.webdriver.common.by import By

from .browser import App, make_driver
from .config import ROOT, Settings
from .reporting import import_junit, write_report
from .tenancy_runtime import TenancyRuntime


def save(path, value):
    Path(path).write_text(json.dumps(value, indent=2))


def selected(response):
    employee = (response.get('body') or {}).get('data', {}).get('employee', {})
    return {'http_status': response.get('status'), **{key: employee.get(key)
        for key in ('id', 'company_id', 'employee_code', 'display_name', 'phone')}}


def matches(response, account, phone):
    return response == {'http_status': 200, 'id': 7001, 'company_id': account['company_id'],
        'employee_code': account['employee_code'], 'display_name': account['display_name'], 'phone': phone}


def paired_request(app, token, alias, method, body):
    return app.driver.execute_async_script('''
        const [url, token, alias, method, body, done] = arguments;
        const csrf = document.cookie.split('; ').find(x => x.startsWith('XSRF-TOKEN='));
        const headers = {Accept: 'application/json', 'Content-Type': 'application/json',
            'X-TEN001-Barrier': token, 'X-TEN001-Company': alias};
        if (csrf) headers['X-XSRF-TOKEN'] = decodeURIComponent(csrf.slice(11));
        fetch(url, {method, credentials: 'include', headers,
            ...(body === null ? {} : {body: JSON.stringify(body)})})
            .then(async response => {let payload; try {payload = await response.json()} catch {payload = null}
                done({status: response.status, body: payload});})
            .catch(() => done({status: 0, body: null}));
    ''', app.settings.api + '/employees/7001', token, alias, method, body)


def run_pair(runtime, apps, fixture, iteration, method, phones, run_id):
    token = f'{run_id}-{method.lower()}-{iteration:03}'
    paths = {alias: runtime.state / 'barriers' / f'{token}-{alias}.json' for alias in apps}
    with ThreadPoolExecutor(max_workers=2) as pool:
        futures = {}
        for alias, app in apps.items():
            account = fixture['companies'][alias]
            body = None if method == 'GET' else {key: account[key] for key in ('employee_code', 'first_name', 'last_name')}
            if body is not None:
                body.update(status='draft', phone=phones[alias])
            futures[alias] = pool.submit(paired_request, app, token, alias, method, body)
        deadline = time.monotonic() + 15
        while time.monotonic() < deadline and not all(path.exists() for path in paths.values()):
            if all(future.done() for future in futures.values()):
                break
            time.sleep(.01)
        release_time = time.time()
        save(runtime.state / 'barriers' / f'{token}.release', {'released_at': release_time})
        responses, transport_errors = {}, {}
        for alias, future in futures.items():
            try:
                responses[alias] = selected(future.result(timeout=60))
            except Exception as exc:
                transport_errors[alias] = type(exc).__name__
                responses[alias] = selected({'status': 0})
    deadline = time.monotonic() + 3
    traces = {}
    while time.monotonic() < deadline:
        traces = {alias: json.loads(path.read_text()) for alias, path in paths.items() if path.exists()}
        if len(traces) == 2 and all('finished' in trace for trace in traces.values()):
            break
        time.sleep(.01)
    overlap = len(traces) == 2 and len({trace['pid'] for trace in traces.values()}) == 2
    overlap = overlap and all(trace.get('arrived', float('inf')) < release_time < trace.get('finished', 0)
        and not trace.get('barrier_timed_out', True) and trace.get('sapi') == 'fpm-fcgi'
        and trace.get('driver') == 'pgsql' for trace in traces.values())
    identity_ok = len(traces) == 2 and all(trace.get('database') == fixture['companies'][alias]['database']
        and trace.get('client_id') == fixture['companies'][alias]['client_id']
        and trace.get('company_id') == fixture['companies'][alias]['company_id']
        and trace.get('restored_client_id') is None and trace.get('restored_connection') == 'pgsql'
        for alias, trace in traces.items())
    contracts = all(matches(responses[alias], fixture['companies'][alias], phones[alias]) for alias in apps)
    return {'attempt': iteration, 'method': method, 'barrier': token, 'release_time': release_time,
        'overlap_established': bool(overlap), 'server_identity_and_cleanup': identity_ok,
        'response_contracts': contracts, 'responses': responses, 'server_traces': traces,
        'transport_errors': transport_errors}


def database_ok(oracle, fixture, phones):
    return all(oracle['tenants'][alias]['driver'] == 'pgsql'
        and oracle['tenants'][alias]['database'] == account['database']
        and oracle['tenants'][alias]['employee']['id'] == 7001
        and oracle['tenants'][alias]['employee']['company_id'] == account['company_id']
        and oracle['tenants'][alias]['employee']['display_name'] == account['display_name']
        and oracle['tenants'][alias]['employee']['phone'] == phones[alias]
        and oracle['tenants'][alias]['foreign_markers'] == 0
        for alias, account in fixture['companies'].items())


def ui_snapshot(app, account, phone, output, alias, revisit=False):
    if revisit:
        # Use the normal Nuxt links to leave and reopen the record. This also
        # forces a fresh employee read instead of inspecting the pre-update DOM.
        app.wait.until(lambda driver: driver.find_element(By.CSS_SELECTOR, 'a[href="/employees"]')).click()
        app.wait.until(lambda driver: driver.find_element(By.CSS_SELECTOR, 'a[href="/employees/7001"]')).click()
    else:
        app.visit('/employees/7001')
    # Read the rendered record atomically after navigation and loading finish.
    # Separate element reads can otherwise sample the old list heading, then the
    # new detail page's loading placeholder, then its completed phone field.
    rendered = app.wait.until(lambda driver: driver.execute_script('''
        const heading = document.querySelector('main h1')?.innerText;
        const phone = [...document.querySelectorAll('main dt')]
            .find(node => node.textContent.trim() === 'Phone')?.nextElementSibling?.innerText;
        const company = document.querySelector('.organization-filter select option:checked')?.textContent;
        if (location.pathname.replace(/\\/$/, '') !== '/employees/7001'
            || !heading || heading === 'Employee' || phone === undefined || !company) return null;
        return {heading, phone, company};
    '''))
    me = app.api('/me')
    current = app.api('/company')
    actual = {**rendered, 'me_status': me['status'],
        'client_id': (me.get('body') or {}).get('data', {}).get('user', {}).get('client_id'),
        'company_status': current['status'], 'company_id': (current.get('body') or {}).get('data', {}).get('company', {}).get('id')}
    app.driver.save_screenshot(str(output / f'company-{alias}.png'))
    ok = actual == {'heading': account['display_name'], 'phone': phone, 'company': account['company'],
        'me_status': 200, 'client_id': account['client_id'], 'company_status': 200, 'company_id': account['company_id']}
    return {'matches_fixture_and_database': ok, **actual}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--attempts', type=int, default=10)
    parser.add_argument('--interval', type=float, default=6, help='Minimum round cadence for unchanged API rate limits')
    parser.add_argument('--port', type=int, default=18085)
    parser.add_argument('--backend-junit', type=Path, required=True)
    parser.add_argument('--output', type=Path, default=ROOT / 'automation/artifacts')
    parser.add_argument('--keep-fixtures', action='store_true', help='Retain only this run’s disposable databases for manual review')
    parser.add_argument('--prior-run', type=Path, action='append', default=[], help='Retain an earlier attempt separately in the Rechecks sheet')
    args = parser.parse_args()
    if not 1 <= args.attempts <= 50 or args.interval < 0:
        parser.error('attempts must be 1..50 and interval must be nonnegative')
    start = time.monotonic()
    now, run_id = datetime.now(timezone.utc), uuid.uuid4().hex[:16]
    folder = args.output.resolve() / ('ten001-' + now.strftime('%Y%m%dT%H%M%SZ-') + run_id[:8])
    folder.mkdir(parents=True)
    default_root = '/tmp' if sys.platform == 'darwin' else tempfile.gettempdir()
    temporary_root = Path(os.environ.get('HRM_QA_TMPDIR', default_root)).resolve()
    runtime = TenancyRuntime(run_id, temporary_root / ('hrm-ten001-' + run_id), args.port)
    metadata = {'task': 'TEN-001 requested database-per-company regression', 'run_id': folder.name,
        'utc': now.isoformat(), 'commit': subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip(),
        'working_tree_dirty': bool(subprocess.check_output(['git', 'status', '--porcelain'], cwd=ROOT, text=True).strip()),
        'attempts_requested': args.attempts, 'round_interval_seconds': args.interval, 'frontend': runtime.url,
        'account_levels': 'company_admin', 'runtime_state': str(runtime.state),
        'scope_limit': 'PHP-FPM evidence covers this PHP-FPM setup only; same-process cleanup is reported separately.'}
    results, pairs, oracles, snapshots, apps = [], [], [], {}, {}
    fixture = None

    def row(name, status, actual, evidence='browser-evidence.json', stories=('TEN-007',)):
        results.append(dict(test='TEN001::' + name, stories=list(stories), role='company_admin',
            scope='two disposable PostgreSQL companies; employee ID 7001 in both', browser='Chrome',
            layer='PHP-FPM + Selenium', status=status, seconds=0,
            expected=name.replace('_', ' '), actual=actual, evidence=evidence))

    try:
        fixture = runtime.fixtures()
        public_fixture = {**fixture, 'companies': {alias: {key: value for key, value in account.items() if key != 'password'}
            for alias, account in fixture['companies'].items()}}
        save(folder / 'fixtures.json', public_fixture)
        oracle = runtime.inspect()
        initial = {alias: account['phone'] for alias, account in fixture['companies'].items()}
        assert database_ok(oracle, fixture, initial), 'Initial independent PostgreSQL fixture oracle did not match.'
        row('ready_companies_have_distinct_postgres_databases_and_overlapping_employee_ids', 'Pass',
            'Both drivers are pgsql; distinct physical databases; employee ID 7001 exists in both.', 'fixtures.json', ('TEN-001', 'TEN-007'))
        runtime.start()
        metadata.update(runtime.versions())
        settings = Settings(frontend=runtime.url, api=runtime.url + '/api', accounts={}, timeout=45)
        browser_arguments = ('--disable-background-timer-throttling', '--disable-backgrounding-occluded-windows', '--disable-renderer-backgrounding')
        metadata['browser_extra_arguments'] = list(browser_arguments)
        session_hashes = []
        for alias, account in fixture['companies'].items():
            driver = make_driver(settings, extra_arguments=browser_arguments)
            app = apps[alias] = App(driver, settings)
            user = app.login(account, account['password'])
            assert user['client_id'] == account['client_id'], 'Browser authenticated into the wrong client.'
            metadata['browser_version'] = driver.capabilities.get('browserVersion')
            session_hashes.append(hashlib.sha256(driver.session_id.encode()).hexdigest()[:12])
            snapshots['initial_' + alias] = ui_snapshot(app, account, initial[alias], folder, alias)
        assert len(set(session_hashes)) == 2, 'Browser sessions are not isolated.'
        assert all(value['matches_fixture_and_database'] for value in snapshots.values()), 'Initial browser company/employee mismatch.'
        metadata['isolated_browser_session_hashes'] = session_hashes
        row('normal_ui_login_establishes_each_company_session', 'Pass', 'Two isolated Chrome sessions logged in through the normal form; company, client and employee identities match.')
        phones = initial
        for iteration in range(1, args.attempts + 1):
            round_start = time.monotonic()
            pairs.append(run_pair(runtime, apps, fixture, iteration, 'GET', phones, run_id))
            phones = {alias: f'TEN001-PHONE-{alias}-round-{iteration:03}' for alias in apps}
            pairs.append(run_pair(runtime, apps, fixture, iteration, 'PUT', phones, run_id))
            oracle = runtime.inspect()
            oracles.append({'attempt': iteration, 'persisted_data_correct': database_ok(oracle, fixture, phones), **oracle})
            save(folder / 'browser-evidence.json', {'pairs': pairs, 'database_oracles': oracles, 'ui': snapshots})
            print(f'Round {iteration}/{args.attempts}: overlap {sum(pair["overlap_established"] for pair in pairs[-2:])}/2; persistence {oracles[-1]["persisted_data_correct"]}', flush=True)
            if iteration < args.attempts:
                time.sleep(max(0, args.interval - (time.monotonic() - round_start)))
        all_overlap = all(pair['overlap_established'] for pair in pairs)
        count = sum(pair['overlap_established'] for pair in pairs)
        row('server_side_overlap_is_established_at_the_employee_query_barrier', 'Pass' if all_overlap else 'Blocked',
            f'{count}/{len(pairs)} request pairs overlapped in distinct PHP-FPM PIDs with both PostgreSQL queries inside the barrier.')
        for method in ('GET', 'PUT'):
            group = [pair for pair in pairs if pair['method'] == method]
            correct = all(pair['response_contracts'] and pair['server_identity_and_cleanup'] for pair in group)
            transport_blocked = any(pair['transport_errors'] for pair in group)
            row('overlapping_' + method.lower() + '_responses_match_company_and_employee',
                'Blocked' if transport_blocked else 'Fail' if not correct else 'Pass' if all_overlap else 'Blocked',
                f'{sum(pair["response_contracts"] and pair["server_identity_and_cleanup"] for pair in group)}/{len(group)} pairs returned the correct company/employee/phone and restored central context. Overlap prerequisite: {all_overlap}.')
        persistence = all(oracle['persisted_data_correct'] for oracle in oracles)
        row('updates_persist_only_in_the_intended_postgres_database', 'Pass' if persistence else 'Blocked' if any(pair['transport_errors'] for pair in pairs) else 'Fail',
            f'Independent PDO verification after every round: {sum(oracle["persisted_data_correct"] for oracle in oracles)}/{len(oracles)} correct; foreign markers checked.')
        central_ok = all(not oracle['central']['employees_table'] and not oracle['central']['marker_matches'] for oracle in oracles)
        row('central_platform_database_contains_no_employee_update_markers', 'Pass' if central_ok else 'Fail',
            'All central public-table rows scanned via row_to_json for the test phone marker; central employees table checked absent.')
        # Record completed HTTP/database assertions before the independent UI
        # check, so a browser navigation timeout cannot erase valid evidence.
        for alias, account in fixture['companies'].items():
            snapshots['final_' + alias] = ui_snapshot(apps[alias], account, phones[alias], folder, alias, revisit=True)
        ui_ok = all(snapshot['matches_fixture_and_database'] for snapshot in snapshots.values())
        row('both_sessions_keep_the_correct_company_and_show_persisted_values', 'Pass' if ui_ok else 'Fail',
            'Initial/final UI heading, phone, company selector, /me client and /company ID compared with independent database oracles.')
        if not all_overlap:
            row('sequential_checks_reported_separately_when_overlap_unproven', 'Pass' if persistence and ui_ok else 'Fail',
                f'{len(pairs) - count} pairs did not establish overlap. Sequential response/persistence evidence is retained without a PHP-FPM concurrency pass.')
    except Exception as exc:
        # Never dump credentials, cookies, headers, page HTML, or full payloads into the report.
        diagnostic = f'{type(exc).__name__}: {str(exc)[:180]}'
        if fixture:
            for account in fixture['companies'].values():
                diagnostic = diagnostic.replace(account['password'], '[REDACTED]')
        row('browser_runtime_or_execution', 'Fail' if isinstance(exc, AssertionError) else 'Blocked', diagnostic, stories=())
        for name in ('normal_ui_login_establishes_each_company_session', 'server_side_overlap_is_established_at_the_employee_query_barrier',
            'overlapping_get_responses_match_company_and_employee', 'overlapping_put_responses_match_company_and_employee',
            'updates_persist_only_in_the_intended_postgres_database', 'central_platform_database_contains_no_employee_update_markers',
            'both_sessions_keep_the_correct_company_and_show_persisted_values'):
            if not any(result['test'].endswith('::' + name) for result in results):
                row(name, 'Blocked', 'Execution prerequisite was not completed; see browser_runtime_or_execution.')
    finally:
        save(folder / 'browser-evidence.json', {'pairs': pairs, 'database_oracles': oracles, 'ui': snapshots})
        for app in apps.values():
            app.driver.quit()
        try:
            runtime.stop(cleanup=not args.keep_fixtures)
            metadata['disposable_database_cleanup'] = 'retained for review' if args.keep_fixtures else 'completed'
        except Exception as exc:
            row('disposable_database_cleanup', 'Blocked', type(exc).__name__, stories=())
        for name in ('fpm.log', 'fpm-error.log', 'php-error.log', 'nuxt.log', 'nuxt-build.log'):
            source = runtime.state / name
            if source.exists():
                # Framework logs remain local restricted artifacts.
                metadata[name.replace('.', '_')] = str(source)
        nginx_log = runtime.state / 'nginx.log'
        if nginx_log.exists():
            shutil.copy2(nginx_log, folder / 'nginx.log')
    jobs = list((ROOT / 'backend/app').rglob('*.php'))
    queue_files = [str(path.relative_to(ROOT)) for path in jobs if 'ShouldQueue' in path.read_text()]
    row('tenant_aware_queue_worker_cleanup', 'Skipped' if not queue_files else 'Blocked',
        'NOT APPLICABLE: no tenant-aware queue jobs exist in backend/app.' if not queue_files else 'Queue jobs found; worker coverage requires review.', stories=())
    metadata['queue_job_files'] = queue_files
    mapping = json.loads((ROOT / 'automation/backend-story-map.json').read_text())
    actors = json.loads((ROOT / 'automation/backend-test-actors.json').read_text())
    actors['Tests\\Feature\\PostgresClientTenancyTest::*'] = 'backend'
    shutil.copy2(args.backend_junit, folder / 'backend-junit.xml')
    imported = import_junit(folder / 'backend-junit.xml', mapping, (), actors)
    for result in imported:
        if 'PostgresClientTenancyTest::' in result['test']:
            result.update(layer='Laravel/PostgreSQL same process', scope='two actual PostgreSQL tenant connections')
        elif 'ClientTenancyTest::' in result['test']:
            result.update(layer='Laravel existing regression', scope='PostgreSQL central; SQLite tenant fixtures')
        else:
            result['layer'] = 'Laravel existing regression'
    results.extend(imported)
    metadata.update(runtime_seconds=round(time.monotonic() - start, 3),
        pairs_attempted=len(pairs), pairs_with_proven_overlap=sum(pair['overlap_established'] for pair in pairs),
        pairs_with_bad_response=sum(not pair['response_contracts'] for pair in pairs),
        rounds_with_bad_persistence=sum(not oracle['persisted_data_correct'] for oracle in oracles),
        browser_database_discrepancies=sum(not snapshot['matches_fixture_and_database'] for snapshot in snapshots.values()))
    metadata['transport_error_count'] = sum(len(pair['transport_errors']) for pair in pairs)
    metadata['observed_fpm_versions'] = sorted({trace['php_version'] for pair in pairs for trace in pair['server_traces'].values()})
    metadata['observed_sapis'] = sorted({trace['sapi'] for pair in pairs for trace in pair['server_traces'].values()})
    confirmed_cross_company = False
    if fixture:
        for pair in pairs:
            for alias, response in pair['responses'].items():
                foreign = fixture['companies']['B' if alias == 'A' else 'A']
                confirmed_cross_company |= (response.get('company_id') == foreign['company_id']
                    or response.get('display_name') == foreign['display_name']
                    or str(response.get('phone', '')).startswith('TEN001-PHONE-' + foreign['alias'] + '-'))
                trace = pair['server_traces'].get(alias, {})
                confirmed_cross_company |= trace.get('database') == foreign['database']
        for oracle in oracles:
            confirmed_cross_company |= bool(oracle['central']['marker_matches'])
            confirmed_cross_company |= any(tenant['foreign_markers'] > 0 for tenant in oracle['tenants'].values())
        for name, snapshot in snapshots.items():
            foreign = fixture['companies']['B' if name.endswith('_A') else 'A']
            confirmed_cross_company |= (snapshot.get('heading') == foreign['display_name']
                or snapshot.get('client_id') == foreign['client_id'] or snapshot.get('company_id') == foreign['company_id'])
    metadata['release_blocker'] = bool(confirmed_cross_company)
    source_files = ['automation/tenancy_front_controller.php', 'automation/tenancy_fixture.php',
        'automation/hrm_automation/tenant_isolation.py', 'automation/hrm_automation/tenancy_runtime.py',
        'automation/hrm_automation/browser.py', 'backend/app/Services/Tenancy/TenantDatabaseManager.php',
        'backend/tests/Support/PostgresTenancyFixture.php', 'backend/tests/Feature/PostgresClientTenancyTest.php']
    metadata['test_source_sha256'] = {name: hashlib.sha256((ROOT / name).read_bytes()).hexdigest() for name in source_files}
    metadata['aggregate_assertion_timing'] = 'Browser aggregate rows are not individually timed; request timestamps are in browser-evidence.json and total runtime is recorded separately.'
    save(folder / 'results.json', {'metadata': metadata, 'results': results})
    save(folder / 'defects.json', {'release_blocker': metadata['release_blocker'],
        'findings': [result for result in results if result['status'] in ('Fail', 'Error')],
        'proposed_fixes': [], 'application_behavior_modified': False})
    rechecks = []
    metadata['prior_attempts'] = []
    for prior in args.prior_run:
        earlier = json.loads((prior / 'results.json').read_text())
        copied = folder / 'prior-attempts' / prior.name
        copied.mkdir(parents=True)
        for name in ('summary.md', 'results.json', 'browser-evidence.json', 'fixtures.json', 'incomplete-attempt.json', 'nginx.log'):
            if (prior / name).is_file():
                shutil.copy2(prior / name, copied / name)
        checks = [dict(result) for result in earlier['results'] if result['layer'] == 'PHP-FPM + Selenium']
        for check in checks:
            check['actual'] = '[' + prior.name + '] ' + check['actual']
            check['evidence'] = str((copied / 'results.json').relative_to(folder))
        rechecks.extend(checks)
        metadata['prior_attempts'].append({'run_id': prior.name, 'counts': dict(Counter(check['status'] for check in checks)),
            'completed_pairs': earlier['metadata']['pairs_attempted'], 'proven_pairs': earlier['metadata']['pairs_with_proven_overlap'],
            'incomplete_invocation_recorded': (prior / 'incomplete-attempt.json').exists()})
    save(folder / 'results.json', {'metadata': metadata, 'results': results})
    write_report(folder / 'report.xlsx', ROOT / 'docs/testing/execution-log.csv', results, metadata, rechecks=rechecks)
    import csv
    with (folder / 'execution-log.csv').open('w', newline='') as stream:
        writer = csv.DictWriter(stream, fieldnames=['test', 'status', 'layer', 'scope', 'expected', 'actual', 'evidence'])
        writer.writeheader()
        writer.writerows({key: result.get(key, '') for key in writer.fieldnames} for result in results)
    counts = Counter(result['status'] for result in results)
    summary = ['# TEN-001 tenant-isolation regression', '', f'Commit: `{metadata["commit"]}` (test additions uncommitted: {metadata["working_tree_dirty"]}).',
        '', 'PHP-FPM results apply only to the recorded PHP-FPM runtime. Same-process PostgreSQL cleanup is a separate result.',
        '', '| Check | Result | Evidence |', '| --- | --- | --- |']
    for result in results:
        status = 'NOT APPLICABLE' if 'tenant_aware_queue' in result['test'] and result['status'] == 'Skipped' else result['status'].upper()
        summary.append(f'| {result["test"]} | {status} | {result["actual"]} |')
    summary += ['', f'Counts: {dict(counts)}. Runtime: {metadata["runtime_seconds"]} seconds.',
        f'Overlap: {metadata["pairs_with_proven_overlap"]}/{metadata["pairs_attempted"]} pairs. Response failures: {metadata["pairs_with_bad_response"]}.',
        f'Persistence failures: {metadata["rounds_with_bad_persistence"]}. Browser/database discrepancies: {metadata["browser_database_discrepancies"]}.',
        f'Release blocker: {metadata["release_blocker"]}.', '', 'See `results.json`, `fixtures.json`, `browser-evidence.json`, `backend-junit.xml`, `defects.json`, and `report.xlsx`.']
    if metadata['prior_attempts']:
        summary += ['', 'Prior blocked attempts are retained in prior-attempts/ and the workbook Rechecks sheet; they are not added to final-run totals.']
    (folder / 'summary.md').write_text('\n'.join(summary) + '\n')
    print('Report: ' + str(folder), flush=True)
    print(json.dumps(dict(counts)), flush=True)
    return 1 if counts['Fail'] or counts['Error'] else 2 if counts['Blocked'] else 0


if __name__ == '__main__':
    raise SystemExit(main())
