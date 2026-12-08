#!/usr/bin/env python3
"""Build a latest-evidence view, retaining all original JUnit runs separately."""
from pathlib import Path
import json,xml.etree.ElementTree as E,copy
root=Path(__file__).resolve().parents[1];out=root/'reports/qa';cases={};runs=[]
for name in ['backend-full-first.xml','backend-calculations-recheck.xml','backend-wage-recheck.xml','backend-scope-workflows-first.xml','backend-scope-workflows.xml','backend-leave-concurrency.xml','backend-completion.xml','backend-completion-recheck.xml','backend-completion-security-concurrency.xml','backend-completion-final.xml','backend-completion-payroll-concurrency-recheck.xml']:
 p=out/'raw'/name
 if not p.exists() or not p.stat().st_size:continue
 document=E.parse(p).getroot(); items=list(document.iter('testcase'))
 runs.append({'file':str(p.relative_to(root)),'executions':len(items),'failures':sum(c.find('failure') is not None for c in items),'errors':sum(c.find('error') is not None for c in items),'time_seconds':sum(float(c.get('time',0)) for c in items)})
 for case in items:cases[(case.get('classname'),case.get('name'))]=copy.deepcopy(case)
result=E.Element('testsuites');suite=E.SubElement(result,'testsuite',name='Latest distinct backend QA evidence',tests=str(len(cases)),assertions=str(sum(int(c.get('assertions',0)) for c in cases.values())),failures=str(sum(c.find('failure') is not None for c in cases.values())),errors=str(sum(c.find('error') is not None for c in cases.values())),skipped=str(sum(c.find('skipped') is not None for c in cases.values())),time=str(sum(float(c.get('time',0)) for c in cases.values())))
for c in cases.values():suite.append(c)
E.ElementTree(result).write(out/'backend-junit.xml',encoding='utf-8',xml_declaration=True)
(out/'backend-runs.json').write_text(json.dumps({'runs':runs,'unique_cases':len(cases),'total_executions':sum(r['executions'] for r in runs),'merge_policy':'Latest result by exact classname/test name; earlier raw runs retained. Fixture corrections are recorded, not counted as flaky application passes.'},indent=2))
print(suite.attrib)
