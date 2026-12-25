#!/usr/bin/env python3
"""Check coverage accounting, evidence links and credential redaction after a run."""
import base64
import collections
import csv
import datetime
import hashlib
import io
import json
import os
from pathlib import Path
import platform
import re
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'reports/qa'
issues = []
counts = collections.Counter()
secrets = set()
temporary_root = Path(os.environ.get('HRM_QA_TMPDIR', '/tmp' if platform.system() == 'Darwin' else tempfile.gettempdir()))
private_manifests = list(temporary_root.glob('hrm-playwright-*/qa-fixture.json'))
for private in private_manifests:
    fixture = json.loads(private.read_text())
    for group in ['accounts', 'companies', 'disabled_accounts']:
        secrets.update(a['password'] for a in fixture.get(group, {}).values() if a.get('password'))

sensitive = {'cookie', 'set-cookie', 'authorization', 'x-xsrf-token', 'x-csrf-token'}


def inspect_object(value, label):
    if isinstance(value, list):
        for item in value:
            inspect_object(item, label)
    elif isinstance(value, dict):
        if str(value.get('name', '')).lower() in sensitive and value.get('value') not in [None, '', '[REDACTED]']:
            issues.append(label + ': unredacted auth header')
        for key, item in value.items():
            if key.lower() in {'password', 'access_token', 'refresh_token'} and isinstance(item, str) and item not in ['', '[REDACTED]']:
                issues.append(label + ': unredacted credential field')
            if key.lower() == 'cookies' and isinstance(item, list) and any(isinstance(c, dict) and c.get('value') not in [None, '', '[REDACTED]'] for c in item):
                issues.append(label + ': unredacted cookie')
            inspect_object(item, label)


def inspect_data(data, label):
    try:
        text = data.decode('utf8')
    except UnicodeDecodeError:
        return
    if any(secret in text for secret in secrets):
        issues.append(label + ': fixture password')
    try:
        inspect_object(json.loads(text), label)
    except (ValueError, TypeError):
        for line in text.splitlines():
            try:
                inspect_object(json.loads(line), label)
            except (ValueError, TypeError):
                pass
    for encoded in re.findall(rb'data:application/zip;base64,([A-Za-z0-9+/=]+)', data):
        inspect_archive(base64.b64decode(encoded), label + ' embedded report')
        counts['embedded_html_archives'] += 1


def inspect_archive(data, label):
    with zipfile.ZipFile(io.BytesIO(data)) as archive:
        for item in archive.infolist():
            inspect_data(archive.read(item), label + '/' + item.filename)
            counts['archive_entries'] += 1


for path in OUT.rglob('*'):
    if not path.is_file():
        continue
    if path.suffix == '.zip':
        inspect_archive(path.read_bytes(), str(path.relative_to(ROOT)))
        counts['zip_archives'] += 1
    elif path.suffix in ['.json', '.xml', '.log', '.txt', '.trace', '.network', '.md', '.csv', '.html', '.ts']:
        inspect_data(path.read_bytes(), str(path.relative_to(ROOT)))
        counts['text_files'] += 1

rows = json.loads((OUT / 'scenario-results.json').read_text())
baseline = json.loads((ROOT / 'qa/scenarios.json').read_text())
coverage = json.loads((OUT / 'coverage.json').read_text())
instances = json.loads((OUT / 'test-instances.json').read_text())
assert len(rows) == len({row['id'] for row in rows}) == coverage['expanded_total']
assert {r['id'] for r in baseline} == {r['id'] for r in rows if r['origin'] == 'baseline'}
assert len(baseline) == 352
assert collections.Counter(r['status'] for r in rows) == coverage['scenario_counts']
with (OUT / 'scenario-results.csv').open() as stream:
    assert len(list(csv.DictReader(stream))) == len(rows)
missing = []
for instance in instances:
    if not (ROOT / instance['evidence']).exists():
        missing.append(instance['evidence'])
    for attachment in instance.get('attachments', []):
        if attachment.get('path') and not Path(attachment['path']).exists():
            missing.append(attachment['path'])
assert not missing, missing
notes = json.loads((ROOT / 'qa/reporting-notes.json').read_text())
for exclusion in notes.get('accepted_harness_exclusions', []):
    assert hashlib.sha256((ROOT / exclusion['evidence']).read_bytes()).hexdigest() == exclusion['sha256']
environment = json.loads((OUT / 'environment.json').read_text())
for filename, digest in environment.get('test_source_sha256', {}).items():
    assert hashlib.sha256((ROOT / filename).read_bytes()).hexdigest() == digest, filename
assert not subprocess.check_output(['git', 'diff', '--', 'backend/app', 'frontend/app', 'backend/database', 'scripts/deploy-production.sh'], cwd=ROOT)
assert not issues, sorted(set(issues))
result = {
    'utc': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'result': 'PASS',
    'checks': dict(counts), 'private_fixture_manifests_available': len(private_manifests),
    'fixture_passwords_checked': len(secrets), 'unredacted_private_passwords_or_auth_values': 0,
    'catalogue_rows': len(rows), 'baseline_rows': len(baseline), 'missing_evidence_files': [],
    'not_run_scenarios': [r['id'] for r in rows if r['status'] == 'NOT_RUN'],
    'latest_executed_test_source_hashes_match': True, 'reviewed_harness_digests_match': True,
    'application_business_logic_diff_empty': True,
    'scope': 'Text, trace archive entries and embedded HTML report ZIPs checked. Binary screenshots/videos retained. If private fixture manifests are unavailable, their passwords cannot be independently rescanned; see manifest count.'
}
(OUT / 'evidence-audit.json').write_text(json.dumps(result, indent=2) + '\n')
print(json.dumps(result, indent=2))
