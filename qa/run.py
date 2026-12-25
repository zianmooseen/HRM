#!/usr/bin/env python3
"""Own only uniquely allocated synthetic databases and local runtime processes."""
import argparse, hashlib, json, os, pathlib, platform, shutil, subprocess, sys, tempfile, time, uuid
ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'automation'))
from hrm_automation.tenancy_runtime import QA_PROFILE, TenancyRuntime

class Runtime(TenancyRuntime):
    def __init__(self, run_id):
        # Docker Desktop shares /tmp. The user's macOS-specific TMPDIR may be outside its share list.
        default_root = '/tmp' if platform.system() == 'Darwin' else tempfile.gettempdir()
        temporary_root = pathlib.Path(os.environ.get('HRM_QA_TMPDIR', default_root)).resolve()
        super().__init__(run_id, temporary_root / ('hrm-playwright-' + run_id), int(os.environ.get('HRM_QA_HTTP_PORT', QA_PROFILE['browser_port'])))
        self.env.update(QA_BROWSER_RUN='1', APP_DEBUG='false')
        (self.state/'runtime.json').write_text(json.dumps({'base_url': self.url}))
    def php(self, mode):
        return subprocess.run(['php', str(ROOT/'qa/fixture.php'), mode], cwd=ROOT/'backend', env=self.env,
            capture_output=True, text=True, timeout=300, check=True).stdout
    def fixtures(self):
        self.php('setup')
        return json.loads((self.state/'qa-fixture.json').read_text())
    def start(self):
        super().start()
        config = self.state/'nginx.conf'
        subprocess.run(['docker','cp',str(self.state/'output/public')+'/.',self.container+':/usr/share/nginx/html'],check=True,capture_output=True)
        text=config.read_text().replace(str(ROOT/'automation/tenancy_front_controller.php'),str(ROOT/'qa/front-controller.php'))
        text=text.replace('client_max_body_size 2m','client_max_body_size 25m')
        text=text.replace('    location / {','    location /_nuxt/ { root /usr/share/nginx/html; try_files $uri =404; }\n    location / {')
        config.write_text(text)
        subprocess.run(['docker','exec',self.container,'nginx','-s','reload'],check=True,capture_output=True)

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--keep-fixtures',action='store_true')
    parser.add_argument('--grep')
    parser.add_argument('--project')
    parser.add_argument('--smoke-only',action='store_true')
    parser.add_argument('--evidence-dir',type=pathlib.Path,help='Fresh directory for run-specific evidence, without historical aggregation')
    parser.add_argument('--stage',default='focused',choices=['focused','completion','completion-recheck','completion-engines'])
    a=parser.parse_args()
    folder=a.evidence_dir.resolve() if a.evidence_dir else ROOT/'reports/qa'
    folder.mkdir(parents=True,exist_ok=not a.evidence_dir)
    runtime=Runtime(uuid.uuid4().hex[:16]); started=time.monotonic()
    metadata={'commit':subprocess.check_output(['git','rev-parse','HEAD'],cwd=ROOT,text=True).strip(),
      'dirty':bool(subprocess.check_output(['git','status','--porcelain'],cwd=ROOT,text=True).strip()),
      'utc':time.strftime('%Y-%m-%dT%H:%M:%SZ',time.gmtime()),'state':str(runtime.state),
      'environment':'Synthetic local PostgreSQL, Nginx/native PHP-FPM; isolated Nuxt production build',
      'security_clock':'Live HTTP clock: preserves real session/throttle expiry; fixed calculation and seed dates',
      'domain_clock':'2026-12-06 12:00 Asia/Dubai; explicit date inputs in financial oracles',
      'integrations':{'storage':'private isolated local disk, not an S3 sandbox','mail':'array sink; no delivery claim','billing':'manual local ledger; no live provider calls','queues':'sync; no tenant-aware jobs implemented'}}
    env=dict(runtime.env,QA_STATE=str(runtime.state),QA_BASE_URL=runtime.url,QA_REPORT_DIR=str(folder))
    codes=[]
    try:
        fixture=runtime.fixtures(); metadata['fixture_version']=fixture['version']
        runtime.start(); metadata.update(runtime.versions())
        (folder/'environment.json').write_text(json.dumps(metadata,indent=2))
        if not a.evidence_dir:
            subprocess.run([sys.executable,str(ROOT/'qa/inventory.py')],cwd=ROOT,env=env,check=True)
        listed=subprocess.run(['npx','playwright','test','--list','--reporter=json'],cwd=ROOT/'qa',env=dict(env,QA_STAGE='discovery'),capture_output=True,text=True,check=True)
        (folder/'required-tests.json').write_text(listed.stdout)
        source_files=[p for base in ['qa/tests','qa/support','qa/fixtures'] for p in (ROOT/base).rglob('*') if p.is_file()]
        source_files += [ROOT/'qa/playwright.config.ts',ROOT/'qa/fixture.php',ROOT/'qa/front-controller.php',ROOT/'qa/package-lock.json']
        metadata['test_source_sha256']={str(p.relative_to(ROOT)):hashlib.sha256(p.read_bytes()).hexdigest() for p in source_files}
        def public(value):
            if isinstance(value,dict): return {k:public(v) for k,v in value.items() if k!='password'}
            if isinstance(value,list): return [public(v) for v in value]
            return value
        (folder/'fixtures.json').write_text(json.dumps(public(fixture),indent=2))
        (folder/'environment.json').write_text(json.dumps(metadata,indent=2))
        stages=[('smoke',['--grep','@smoke'])]
        if not a.smoke_only: stages.append(('modules',['--grep-invert','@smoke']))
        if a.grep: stages=[(a.stage,['--grep',a.grep])]
        for stage,extra in stages:
            command=['npx','playwright','test',*extra]
            if a.project: command+=['--project',a.project]
            print('Running',stage,flush=True)
            with (folder/(stage+'.log')).open('w') as log:
                result=subprocess.run(command,cwd=ROOT/'qa',env=dict(env,QA_STAGE=stage),stdout=log,stderr=subprocess.STDOUT)
            codes.append({'stage':stage,'code':result.returncode,'command':' '.join(command)})
    except Exception as exc:
        metadata['runtime_blocker']=type(exc).__name__
        if isinstance(exc,subprocess.CalledProcessError):
            # Only controlled harness diagnostics, never the private fixture manifest.
            print('Runtime command failed; inspect private runtime logs.',file=sys.stderr)
        else: print(type(exc).__name__,str(exc)[:150],file=sys.stderr)
    finally:
        try:
            runtime.stop(cleanup=not a.keep_fixtures)
            metadata['cleanup']='retained' if a.keep_fixtures else 'owned databases and processes removed'
        except Exception as exc: metadata['cleanup']='BLOCKED: '+type(exc).__name__
        metadata.update(runtime_seconds=round(time.monotonic()-started,3),stages=codes)
        if (runtime.state/'browser-versions.json').exists(): metadata['browser_versions']=json.loads((runtime.state/'browser-versions.json').read_text())
        for name in ['nginx.log','fpm-access.log','nuxt-timings.jsonl','laravel-timings.jsonl']:
            if (runtime.state/name).exists():shutil.copy2(runtime.state/name,folder/name)
        (folder/'environment.json').write_text(json.dumps(metadata,indent=2))
        # Sanitizes browser traces before producing shareable reports.
        subprocess.run([sys.executable,str(ROOT/'qa/sanitize.py')],env=env,cwd=ROOT)
        if not a.evidence_dir:
            subprocess.run([sys.executable,str(ROOT/'qa/report.py')],cwd=ROOT)
    return 1 if any(c['code'] for c in codes) or 'runtime_blocker' in metadata or metadata['cleanup'].startswith('BLOCKED') else 0
if __name__=='__main__': raise SystemExit(main())
