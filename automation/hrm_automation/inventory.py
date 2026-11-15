"""Audit all catalogue stories against implemented checks, without calling them passed."""
from __future__ import annotations

import ast
from collections import Counter
import json
from pathlib import Path
import re
import subprocess

from .config import ROOT


def build_inventory():
    catalogue = []
    for line in (ROOT / 'docs/testing/feature-stories.md').read_text().splitlines():
        if re.match(r'^\| [A-Z]+-\d{3} \|', line):
            identifier, title, given, when, then = [s.strip() for s in line.strip('|').split('|')]
            catalogue.append(dict(story_id=identifier, title=title, given=given, when=when, then=then, checks=[]))
    stories = {r['story_id']: r for r in catalogue}
    def register(identifier, test):
        if identifier not in stories:
            raise ValueError('Unknown story ID: ' + identifier)
        stories[identifier]['checks'].append(test)
    mapping = json.loads((ROOT / 'automation/backend-story-map.json').read_text())
    for method, ids in mapping.items():
        for identifier in ids:
            register(identifier, method)
    raw = subprocess.check_output(['php', str(ROOT / 'automation/export_story_datasets.php')], cwd=ROOT, text=True)
    datasets = json.loads(raw)
    for method, cases in datasets.items():
        for name, identifier in cases.items():
            register(identifier, method + ' / ' + name)
    for source in (ROOT / 'automation/tests/browser').glob('test_*.py'):
        tree = ast.parse(source.read_text())
        for node in ast.walk(tree):
            if isinstance(node, ast.FunctionDef):
                for decorator in node.decorator_list:
                    if isinstance(decorator, ast.Call) and isinstance(decorator.func, ast.Attribute) and decorator.func.attr == 'story':
                        for arg in decorator.args:
                            if isinstance(arg, ast.Constant) and isinstance(arg.value, str):
                                register(arg.value, source.name + '::' + node.name)
            if isinstance(node, ast.Assign) and any(isinstance(t, ast.Name) and t.id == 'SCREENS' for t in node.targets):
                for case in ast.literal_eval(node.value):
                    register(case[0], source.name + '::test_feature_screen_and_api_contract / ' + case[2])
    for row in catalogue:
        row['automation'] = 'Partial automated checks' if row['checks'] else 'Not automated'
        row['execution'] = 'Consult a run report; inventory is not an execution result'
        if row['story_id'].startswith('FUT-'):
            row['automation'] = 'Requires product implementation'
    return catalogue


def main():
    rows = build_inventory()
    folder = ROOT / 'docs/testing'
    (folder / 'automation-inventory.json').write_text(json.dumps(rows, indent=2, ensure_ascii=False) + '\n')
    counts = Counter(r['automation'] for r in rows)
    text = ['# Automation coverage inventory\n\n',
            'Generated from checked-in test/story mappings, registered PHPUnit datasets and Selenium story markers. '
            'A mapped test represents partial coverage, not complete story acceptance. This is not a test execution report.\n\n',
            '| Classification | Stories |\n| --- | ---: |\n']
    text += [f'| {key} | {value} |\n' for key, value in counts.items()]
    text += ['\n## Scenarios needing additional implementation or prerequisites\n\n',
             'Unmapped scenarios below have no automated assertion yet. Some need absent product features, '
             'policy decisions, real PostgreSQL concurrency/failure injection, external infrastructure, or human usability review. '
             'They must not be counted as passing or silently skipped.\n\n',
             '| Story | Scenario | Classification |\n| --- | --- | --- |\n']
    text += [f'| {r["story_id"]} | {r["title"]} | {r["automation"]} |\n' for r in rows if not r['checks']]
    text += ['\nRegenerate from `automation/` with `.venv/bin/python -m hrm_automation.inventory`. '
             'The JSON file retains each story’s full Given/When/Then and implemented test references.\n']
    (folder / 'automation-inventory.md').write_text(''.join(text))
    print(json.dumps(dict(counts)))


if __name__ == '__main__':
    main()
