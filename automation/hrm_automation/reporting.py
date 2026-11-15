from __future__ import annotations

import csv
import json
from collections import Counter
import math
import re
from pathlib import Path
import xml.etree.ElementTree as ET

from openpyxl import Workbook
from openpyxl.styles import Alignment, Border, Font, PatternFill, Side
from openpyxl.utils import get_column_letter

STATUSES = ('Pass', 'Fail', 'Error', 'Blocked', 'Skipped', 'Not run')
COLORS = {'Pass': 'DDF3E4', 'Fail': 'FADBD8', 'Error': 'FADBD8', 'Blocked': 'FFF0C2', 'Skipped': 'E8EDF2', 'Not run': 'E8EDF2'}


def safe(value):
    """Prevent spreadsheet formula injection from test names or failure text."""
    if isinstance(value, str):
        value = ''.join(c for c in value if ord(c) >= 32 or c in '\n\t')[:32000]
        if value.lstrip().startswith(('=', '+', '-', '@')):
            return "'" + value
    return value


def import_junit(path, mapping=None, dataset_tests=(), actors=None):
    """Unmapped backend tests remain visible, without claiming story coverage."""
    mapping = mapping or {}
    tree = ET.parse(path)
    results = []
    for case in tree.iter('testcase'):
        name = case.get('name', '')
        key = case.get('classname', '').replace('.', '\\') + '::' + name
        failure, error, skipped = case.find('failure'), case.find('error'), case.find('skipped')
        status = 'Fail' if failure is not None else 'Error' if error is not None else 'Skipped' if skipped is not None else 'Pass'
        base_key = key.split(' with data set ')[0]
        stories = mapping.get(key, [])
        if not stories and base_key in dataset_tests:
            match = re.search(r' with data set "([A-Z]+-\d{3})(?: |")', name)
            if match:
                stories = [match.group(1)]
        # Avoid copying arbitrary backend stack traces/fixture secrets into report.
        diagnostic = 'Assertions passed' if status == 'Pass' else 'See backend-junit.xml for diagnostics'
        if failure is not None:
            # Extract only numeric HTTP/identity mismatch summaries, never arbitrary fixture text or traces.
            match = re.search(r'Expected response status code \[([0-9]+)\] but received ([0-9]+)', failure.text or '')
            if match:
                diagnostic = f'Expected HTTP {match.group(1)}; received HTTP {match.group(2)}. See backend-junit.xml.'
        actor_contract = actors or {}
        class_default = base_key.split('::')[0] + '::*'
        actor = actor_contract.get(base_key, actor_contract.get(class_default, 'backend'))
        if base_key.endswith('RoleAccessStoryTest::test_each_user_level_has_only_reviewed_module_access') and base_key in dataset_tests:
            actor_match = re.search(r'SCOPE-005 (\w+) /', name)
            if actor_match:
                actor = 'platform_admin' if actor_match.group(1) == 'super_admin' else actor_match.group(1)
        results.append(dict(test=key, stories=stories, role=actor, scope='isolated test database',
                            browser='N/A', status=status, seconds=float(case.get('time', 0)),
                            expected='PHPUnit assertions succeed', actual=diagnostic, evidence='backend-junit.xml' if status != 'Pass' else '', layer='Laravel'))
    return results


def coverage(catalogue, results, automated_ids=()):
    rows = []
    for story in catalogue:
        matched = [r for r in results if story['story_id'] in r.get('stories', [])]
        statuses = {r['status'] for r in matched}
        if not matched:
            state = 'Not run (implemented)' if story['story_id'] in automated_ids else 'Not automated'
        elif 'Fail' in statuses or 'Error' in statuses:
            state = 'Failing checks'
        elif 'Blocked' in statuses:
            state = 'Blocked checks'
        elif statuses == {'Pass'}:
            state = 'Passing checks (partial)'
        else:
            state = 'Incomplete checks'
        rows.append([story['story_id'], story['feature'], story['scenario'], story['priority'], state,
                     len(matched), ', '.join(sorted({r['role'] for r in matched})),
                     'Mapped checks do not certify all story variants.'])
    return rows


def write_report(output, catalogue_path, results, metadata, history=None, rechecks=None):
    output = Path(output)
    output.parent.mkdir(parents=True, exist_ok=True)
    with Path(catalogue_path).open(newline='') as stream:
        catalogue = list(csv.DictReader(stream))
    known = {s['story_id'] for s in catalogue}
    inventory_path = Path(catalogue_path).parent / 'automation-inventory.json'
    automated_ids = set()
    if inventory_path.exists():
        automated_ids = {row['story_id'] for row in json.loads(inventory_path.read_text()) if row.get('checks')}
    for result in results:
        if result['status'] not in STATUSES:
            raise ValueError('Unknown result status')
        unknown = set(result.get('stories', [])) - known
        if unknown:
            raise ValueError(f'Unknown story mapping: {sorted(unknown)}')
    wb = Workbook()
    wb.remove(wb.active)

    def sheet(name, headers, rows, widths):
        ws = wb.create_sheet(name)
        ws.append(headers)
        for row in rows:
            ws.append([safe(v) for v in row])
        ws.sheet_view.showGridLines = False
        ws.sheet_view.zoomScale = 85
        ws.sheet_properties.pageSetUpPr.fitToPage = True
        ws.page_setup.orientation = 'landscape'
        ws.page_setup.paperSize = ws.PAPERSIZE_A3
        ws.page_setup.fitToWidth = 1
        ws.page_setup.fitToHeight = 0
        ws.print_title_rows = '1:1'
        ws.freeze_panes = 'A2'
        ws.auto_filter.ref = ws.dimensions
        ws.row_dimensions[1].height = 32
        for c in ws[1]:
            c.font = Font(color='FFFFFF', bold=True)
            c.fill = PatternFill('solid', fgColor='17324D')
            c.alignment = Alignment(wrap_text=True, vertical='center')
        for index, width in enumerate(widths, 1):
            ws.column_dimensions[get_column_letter(index)].width = width
        for row in ws.iter_rows(min_row=2):
            lines = max((sum(max(1, math.ceil(len(part) / max(8, widths[cell.column - 1] - 2)))
                                 for part in str(cell.value or '').split('\n')) for cell in row), default=1)
            ws.row_dimensions[row[0].row].height = min(409, max(48, lines * 16 + 8))
            for cell in row:
                cell.font = Font(name='Calibri', size=11, color='243746')
                cell.fill = PatternFill('solid', fgColor='F2F6FA' if cell.row % 2 == 0 else 'FFFFFF')
                cell.border = Border(bottom=Side(style='hair', color='DCE4EC'))
                cell.alignment = Alignment(wrap_text=True, vertical='top')
                if isinstance(cell.value, (int, float)):
                    cell.alignment = Alignment(horizontal='center', vertical='center')
                if isinstance(cell.value, str) and cell.value in COLORS:
                    cell.fill = PatternFill('solid', fgColor=COLORS[cell.value])
                    cell.font = Font(name='Calibri', size=11, bold=True, color='243746')
        return ws

    counts = Counter(r['status'] for r in results)
    denominator = counts['Pass'] + counts['Fail'] + counts['Error']
    summary = [['Result rows', len(results)], ['Catalogue stories', len(catalogue)]]
    summary += [[s, counts[s]] for s in STATUSES]
    summary += [['Executed pass rate', counts['Pass'] / denominator if denominator else None],
                ['Pass-rate denominator', 'Pass + Fail + Error only; blocked/skipped excluded'],
                ['Coverage meaning', 'Passing mapped checks are partial coverage, not full story sign-off.'],
                ['Sources', 'execution-log.csv plus this run’s results.json; backend-junit.xml when imported']]
    for layer in sorted({r.get('layer', 'Selenium') for r in results}):
        layer_counts = Counter(r['status'] for r in results if r.get('layer', 'Selenium') == layer)
        summary.append([layer + ' results', '; '.join(f'{s}: {layer_counts[s]}' for s in STATUSES if layer_counts[s])])
    if rechecks:
        summary.append(['Rechecks', f'{len(rechecks)} attempt records are shown separately; original source diagnostics are retained.'])
    summary += [['Run details', 'Recorded environment and source revision']]
    summary += [[key.replace('_', ' ').capitalize(), str(value)] for key, value in metadata.items()]
    ws = sheet('Summary', ['Metric', 'Value'], summary, [30, 100])
    for row in ws.iter_rows(min_row=2):
        if row[0].value == 'Executed pass rate':
            row[1].number_format = '0.0%'
    sheet('Story coverage', ['Story', 'Feature', 'Scenario', 'Priority', 'Coverage', 'Checks', 'Roles exercised', 'Limit'], coverage(catalogue, results, automated_ids), [16, 14, 36, 12, 28, 12, 35, 58])
    headers = ['Test', 'Stories', 'Role', 'Scope', 'Browser', 'Layer', 'Result', 'Seconds', 'Expected', 'Actual', 'Evidence']
    def detail(r):
        raw_name = r['test']
        method = raw_name.split('::')[-1].split('[')[0].removeprefix('test_')
        readable = method.replace('_', ' ').capitalize()
        return [readable + '\n' + raw_name, ', '.join(r.get('stories', [])), r['role'], r.get('scope', ''), r.get('browser', ''), r.get('layer', 'Selenium'), r['status'], round(r.get('seconds', 0), 3), r.get('expected', ''), r.get('actual', ''), r.get('evidence', '')]
    sheet('Test results', headers, [detail(r) for r in results], [54, 25, 23, 28, 14, 14, 14, 12, 55, 65, 55])
    sheet('Needs attention', headers, [detail(r) for r in sorted(results, key=lambda r: {'Fail': 0, 'Error': 1, 'Blocked': 2, 'Skipped': 3, 'Not run': 4, 'Pass': 5}[r['status']]) if r['status'] != 'Pass'], [54, 25, 23, 28, 14, 14, 14, 12, 55, 65, 55])
    if rechecks:
        sheet('Rechecks', headers, [detail(r) for r in rechecks], [54, 25, 23, 28, 14, 14, 14, 12, 55, 65, 55])
    roles = sorted(set(metadata.get('account_levels', '').split(', ')) | {r['role'] for r in results})
    sheet('User levels', ['User level', 'Pass', 'Fail', 'Error', 'Blocked', 'Skipped', 'Coverage note'],
          [[role] + [sum(r['role'] == role and r['status'] == state for r in results) for state in STATUSES[:5]] + ['Only the listed checks; no result means not exercised.'] for role in roles if role], [25, 12, 12, 12, 12, 12, 70])
    sheet('Run history', ['Run', 'UTC time', 'Commit', 'Pass', 'Fail', 'Error', 'Blocked', 'Skipped'],
          [[h.get('run_id', ''), h.get('utc', ''), h.get('commit', ''), *[h.get('counts', {}).get(s, 0) for s in STATUSES[:5]]] for h in (history or [])], [32, 28, 44, 12, 12, 12, 12, 12])
    for name in ('Test results', 'Needs attention') + (('Rechecks',) if rechecks else ()):
        for row in wb[name].iter_rows(min_row=2):
            cell = row[10]
            if cell.value:
                # Only link artifacts inside the run folder, never arbitrary URLs.
                target = (output.parent / cell.value).resolve()
                if target.is_relative_to(output.parent.resolve()) and target.is_file():
                    cell.hyperlink = cell.value
                    cell.font = Font(name='Calibri', size=11, color='0563C1', underline='single')
    wb.save(output)
    return output
