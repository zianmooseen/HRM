#!/usr/bin/env python3
"""Map catalogue rows to collected assertions or an explicit acceptance disposition."""
import argparse
import csv
import json
from pathlib import Path
import re
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
IDENTIFIERS = re.compile(r'\b(?:QA-[A-Z]+-\d{3}|QA-RBAC-[a-z_]+|[A-Z][A-Z0-9]*-\d{3})\b')


def specs(suites):
    for suite in suites:
        yield from suite.get('specs', [])
        yield from specs(suite.get('suites', []))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--playwright-list', type=Path, required=True)
    parser.add_argument('--postgres-junit', type=Path, required=True)
    parser.add_argument('--output', type=Path, default=ROOT / 'reports/qa/scenario-coverage-matrix.csv')
    options = parser.parse_args()
    catalogue = json.loads((ROOT/'qa/scenarios.expanded.json').read_text())
    policy = json.loads((ROOT/'qa/coverage-policy.json').read_text())
    mapping = json.loads((ROOT/'qa/backend-map.json').read_text())
    rows = {entry['id']: entry for entry in catalogue}
    if len(rows) != len(catalogue) or len(rows) != 443:
        raise ValueError('Expected the 443 unique catalogue scenarios for this release.')
    browser = {key: set() for key in rows}
    postgres = {key: set() for key in rows}
    for spec in specs(json.loads(options.playwright_list.read_text())['suites']):
        projects = ', '.join(sorted({variant['projectName'] for variant in spec['tests']}))
        for key in set(IDENTIFIERS.findall(spec['title'])) & rows.keys():
            browser[key].add(f"qa/tests/{spec['file']}:{spec['line']} {spec['title']} [{projects}]")

    for case in ET.parse(options.postgres_junit).iter('testcase'):
        title = case.get('classname', '')+'::'+case.get('name', '')
        ids = {key for pattern, keys in mapping.items() if pattern in title for key in keys}
        if 'QaIndependentCalculationTest' in title:
            ids.update(key.upper().replace('_', '-') for key in re.findall(r'QA_CALC_\d+|QA-CALC-\d+|[A-Z]{3}-\d{3}|(?:POL|EMI)_\d{3}', title, re.I))
        outcome = 'skipped' if case.find('skipped') is not None else 'failed' if any(case.find(tag) is not None for tag in ('error', 'failure')) else 'passed'
        for key in ids & rows.keys():
            postgres[key].add(f'{title} [{outcome}]')

    exceptions = {}
    for status, groups in policy.items():
        if status == 'required_projects':
            continue
        for keys, reason in groups.items():
            for key in keys.split():
                exceptions[key] = (status, reason)
    exceptions['SEC-013'] = ('NOT_APPLICABLE', 'Current application authentication uses Sanctum cookie sessions. No personal-access-token migration, issuance or revocation endpoint exists. AUTH-013 covers cookie-session expiry separately.')

    options.output.parent.mkdir(parents=True, exist_ok=True)
    with options.output.open('w', newline='', encoding='utf8') as handle:
        writer = csv.writer(handle, lineterminator='\n')
        writer.writerow(['id', 'module', 'scenario', 'expected', 'priority', 'disposition', 'playwright_assertions',
                         'postgres_assertions_and_outcomes', 'manual_procedure_or_exclusion', 'source_references'])
        for key, row in rows.items():
            if key in exceptions:
                disposition, reason = exceptions[key]
            elif browser[key] or postgres[key]:
                disposition, reason = 'AUTOMATED_MAPPING', ''
            else:
                disposition = 'MANUAL_REQUIRED'
                reason = (f"On a synthetic staging tenant with the roles and fixtures described in {key}, "
                          f"exercise {row['scenario']} under {row['module']}. Verify: {row['expected']} "
                          'Record role, inputs, persisted state and observed outcome. If any prerequisite is missing, keep the scenario blocked.')
            writer.writerow([key, row['module'], row['scenario'], row['expected'], row['priority'], disposition,
                             ' | '.join(sorted(browser[key])), ' | '.join(sorted(postgres[key])), reason,
                             ' | '.join(row.get('source_refs', []))])


if __name__ == '__main__':
    main()
