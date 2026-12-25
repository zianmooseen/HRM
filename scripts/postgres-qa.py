#!/usr/bin/env python3
"""Run the isolated local PostgreSQL browser environment; never reads app DB credentials."""
import base64
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time
from urllib.request import urlopen
from urllib.error import URLError

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'automation'))
from hrm_automation.tenancy_runtime import database_environment

STATE = Path(os.environ.get('HRM_QA_SELENIUM_STATE', Path(tempfile.gettempdir()) / 'hrm-postgres-qa')).resolve()
STATE.mkdir(mode=0o700, exist_ok=True)
database = os.environ.get('HRM_QA_SELENIUM_DATABASE', 'hrm_browser_test')
if not re.fullmatch(r'hrm_browser_test(?:_[a-f0-9]{16})?', database):
    raise SystemExit('Selenium requires an isolated hrm_browser_test database name.')
api_port = int(os.environ.get('HRM_QA_SELENIUM_API_PORT', 8002))
frontend_port = int(os.environ.get('HRM_QA_SELENIUM_FRONTEND_PORT', 3002))
api_url, frontend_url = f'http://localhost:{api_port}', f'http://localhost:{frontend_port}'
for directory in ('app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'):
    (STATE / 'storage' / directory).mkdir(parents=True, exist_ok=True)
key = STATE / 'app-key'
if not key.exists():
    key.write_text('base64:' + base64.b64encode(os.urandom(32)).decode())
    key.chmod(0o600)
env = dict(os.environ, APP_ENV='local', APP_DEBUG='true', APP_NAME='HRM PostgreSQL QA',
    APP_KEY=key.read_text(), **database_environment(database), QA_SELENIUM_STATE=str(STATE),
    APP_URL=api_url, FRONTEND_URL=frontend_url,
    SANCTUM_STATEFUL_DOMAINS=f'localhost:{frontend_port}', SESSION_DOMAIN='localhost', SESSION_COOKIE='hrm_postgres_qa_session',
    SESSION_DRIVER='file', CACHE_DRIVER='file', MAIL_MAILER='log', FILESYSTEM_DISK='local',
    LARAVEL_STORAGE_PATH=str(STATE / 'storage'), APP_CONFIG_CACHE=str(STATE / 'config.php'),
    TENANT_TEMPLATE_CONNECTION='pgsql', TENANT_PROVISIONING_CONNECTION='pgsql',
    NUXT_PUBLIC_API_BASE_URL=api_url+'/api', HRM_QA_BUILD_DIR=str(STATE / 'nuxt'))
mode = sys.argv[1] if len(sys.argv) > 1 else ''
commands = {
    'setup': (['php', str(ROOT / 'scripts/prepare-postgres-qa.php'), *sys.argv[2:]], ROOT / 'backend'),
    'api': (['php', 'artisan', 'serve', '--host=localhost', f'--port={api_port}', '--no-reload'], ROOT / 'backend'),
    'frontend': (['npm', 'run', 'dev', '--', '--port', str(frontend_port)], ROOT / 'frontend'),
    'browser': ([os.environ.get('HRM_QA_PYTHON', str(ROOT / 'automation/.venv/bin/python')), '-m', 'hrm_automation.run', '--accounts',
        str(STATE / 'accounts.json'), '--allow-writes', '--screenshots', *sys.argv[2:]], ROOT / 'automation'),
}
for level, password in {'platform_admin':'sys.admin', 'company_admin':'com.admin', 'hr_manager':'hr.manager',
    'payroll_manager':'payroll.manager', 'department_manager':'department.manager', 'employee':'employee.demo',
    'branch_manager':'qa.branch', 'custom_role':'qa.custom', 'unlinked_employee':'qa.unlinked'}.items():
    env['HRM_QA_' + level.upper() + '_PASSWORD'] = password
if mode not in commands:
    raise SystemExit('Usage: scripts/postgres-qa.py setup|api|frontend|browser [runner options]')
if mode == 'browser':
    for attempt in range(6):
        try:
            with urlopen(frontend_url+'/login', timeout=15) as response:
                if response.status == 200:
                    break
        except (URLError, TimeoutError, OSError):
            if attempt == 5:
                raise SystemExit('QA frontend did not become ready; start api and frontend first.')
            time.sleep(2)
command, cwd = commands[mode]
raise SystemExit(subprocess.run(command, cwd=cwd, env=env).returncode)
