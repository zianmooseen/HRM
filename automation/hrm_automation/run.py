"""Run from automation/: python -m hrm_automation.run --suite browser."""
from __future__ import annotations

import argparse
from collections import Counter
from datetime import datetime, timezone
import json
from pathlib import Path
import subprocess
import shutil
import sys
import uuid

from .config import ROOT, LEVELS
from .reporting import import_junit, write_report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--suite', choices=('browser', 'backend', 'all', 'report'), default='browser')
    parser.add_argument('--accounts', type=Path, default=ROOT / 'automation/accounts.example.json')
    parser.add_argument('--browser', choices=('chrome', 'firefox', 'edge'), default='chrome')
    parser.add_argument('--headed', action='store_true')
    parser.add_argument('--allow-writes', action='store_true')
    parser.add_argument('--screenshots', action='store_true')
    parser.add_argument('--remote', default='')
    parser.add_argument('--output', type=Path, default=ROOT / 'automation/artifacts')
    parser.add_argument('--backend-config', type=Path, help='Explicit PHPUnit configuration, e.g. backend/phpunit.postgres.xml')
    parser.add_argument('--environment', default='', help='Human-readable environment description recorded in the report')
    parser.add_argument('--backend-junit', type=Path)
    parser.add_argument('--mapping', type=Path, default=ROOT / 'automation/backend-story-map.json')
    parser.add_argument('--results', type=Path, help='Existing results.json for report-only mode')
    parser.add_argument('-k', default='', help='Select browser test names with pytest expression')
    args = parser.parse_args()
    now = datetime.now(timezone.utc)
    run_id = now.strftime('%Y%m%dT%H%M%SZ-') + uuid.uuid4().hex[:8]
    folder = args.output.resolve() / run_id
    folder.mkdir(parents=True)
    # 1. Collect browser and backend outcomes without changing application fixtures.
    results, codes = [], []
    if args.suite in ('browser', 'all'):
        command = [sys.executable, '-m', 'pytest', 'tests/browser', '-p', 'hrm_automation.plugin',
            '--accounts', str(args.accounts.resolve()), '--browser', args.browser, '--result-dir', str(folder),
            '--junitxml', str(folder / 'browser-junit.xml'), '--tb=short']
        for flag in ('headed', 'allow_writes', 'screenshots'):
            if getattr(args, flag):
                command.append('--' + flag.replace('_', '-'))
        if args.remote:
            command.extend(['--remote', args.remote])
        if args.k:
            command.extend(['-k', args.k])
        codes.append(subprocess.run(command, cwd=ROOT / 'automation').returncode)
        browser_json = folder / 'browser-results.json'
        if browser_json.exists():
            results.extend(json.loads(browser_json.read_text()))
        else:
            results.append(infrastructure_error('browser runner', 'Browser runner stopped before producing results'))
    junit = args.backend_junit
    if args.suite in ('backend', 'all') and not junit:
        junit = folder / 'backend-junit.xml'
        try:
            command = ['php', 'vendor/bin/phpunit', '--log-junit', str(junit), '--colors=never']
            if args.backend_config:
                command.extend(['-c', str(args.backend_config.resolve())])
            codes.append(subprocess.run(command, cwd=ROOT / 'backend').returncode)
        except OSError:
            codes.append(2)
    if junit:
        if junit.exists():
            saved_junit = folder / 'backend-junit.xml'
            if junit.resolve() != saved_junit.resolve():
                shutil.copy2(junit, saved_junit)
            mapping = json.loads(args.mapping.read_text()) if args.mapping.exists() else {}
            try:
                dataset_tests = json.loads((ROOT / 'automation/backend-dataset-tests.json').read_text())
                actors = json.loads((ROOT / 'automation/backend-test-actors.json').read_text())
                results.extend(import_junit(junit, mapping, dataset_tests, actors))
            except Exception as exc:
                # Preserve a visible error and a report when a producer writes malformed XML.
                results.append(infrastructure_error('backend import', f'Cannot parse JUnit: {type(exc).__name__}'))
                codes.append(2)
        else:
            results.append(infrastructure_error('backend runner', 'No backend JUnit file was produced'))
            codes.append(2)
    # 2. Import prior evidence when regenerating a report.
    if args.results:
        loaded = json.loads(args.results.read_text())
        imported = loaded['results'] if isinstance(loaded, dict) else loaded
        for entry in imported:
            evidence = entry.get('evidence', '')
            if evidence:
                source = (args.results.resolve().parent / evidence).resolve()
                if not source.is_relative_to(args.results.resolve().parent) or not source.is_file():
                    entry['evidence'] = ''
                else:
                    relative = 'imported-evidence/' + source.name
                    target = folder / relative
                    target.parent.mkdir(exist_ok=True)
                    shutil.copy2(source, target)
                    entry['evidence'] = relative
        results.extend(imported)
    try:
        commit = subprocess.check_output(['git', 'rev-parse', 'HEAD'], cwd=ROOT, text=True).strip()
        dirty = bool(subprocess.check_output(['git', 'status', '--porcelain'], cwd=ROOT, text=True).strip())
    except subprocess.CalledProcessError:
        commit, dirty = 'unknown', True
    metadata = dict(run_id=run_id, utc=now.isoformat(), commit=commit, working_tree_dirty=dirty,
        suite=args.suite, environment=args.environment, backend_config=str(args.backend_config or 'phpunit.xml (SQLite default)'), browser=args.browser if args.suite in ('browser', 'all') else 'N/A',
        account_levels=', '.join(LEVELS) + ', unauthenticated')
    if args.suite in ('browser', 'all'):
        from .config import Settings
        settings = Settings.load(args.accounts)
        metadata.update(frontend=settings.frontend, api=settings.api)
    # 3. Persist the run ledger before producing the human-readable workbook.
    (folder / 'results.json').write_text(json.dumps({'metadata': metadata, 'results': results}, indent=2))
    history_path = args.output.resolve() / 'history.jsonl'
    history = []
    if history_path.exists():
        history = [json.loads(line) for line in history_path.read_text().splitlines() if line]
    entry = {**metadata, 'counts': dict(Counter(r['status'] for r in results))}
    history.append(entry)
    write_report(folder / 'report.xlsx', ROOT / 'docs/testing/execution-log.csv', results, metadata, history)
    with history_path.open('a') as stream:
        stream.write(json.dumps(entry) + '\n')
    print(f'Excel report: {folder / "report.xlsx"}')
    print('Results: ' + json.dumps(entry['counts']))
    if any(r['status'] in ('Fail', 'Error') for r in results):
        return 1
    if any(c != 0 for c in codes) or any(r['status'] == 'Blocked' for r in results):
        return 2
    return 0


def infrastructure_error(name, message):
    return dict(test=name, stories=[], role='infrastructure', scope='', browser='N/A', layer='Runner',
                status='Error', seconds=0, expected='Runner produces valid results', actual=message, evidence='')


if __name__ == '__main__':
    raise SystemExit(main())
