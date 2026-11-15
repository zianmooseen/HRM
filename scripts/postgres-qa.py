#!/usr/bin/env python3
"""Run the isolated local PostgreSQL browser environment; never reads app DB credentials."""
import base64
import os
from pathlib import Path
import subprocess
import sys
import time
from urllib.request import urlopen
from urllib.error import URLError

ROOT = Path(__file__).resolve().parents[1]
STATE = Path('/private/tmp/hrm-postgres-qa')
STATE.mkdir(exist_ok=True)
for directory in ('app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'):
    (STATE / 'storage' / directory).mkdir(parents=True, exist_ok=True)
key = STATE / 'app-key'
if not key.exists():
    key.write_text('base64:' + base64.b64encode(os.urandom(32)).decode())
    key.chmod(0o600)
env = dict(os.environ, APP_ENV='local', APP_DEBUG='true', APP_NAME='HRM PostgreSQL QA',
    APP_KEY=key.read_text(), DB_CONNECTION='pgsql', DB_HOST='127.0.0.1', DB_PORT='55433',
    DB_DATABASE='hrm_browser_test', DB_USERNAME='hrm_qa', DB_PASSWORD='hrm_qa_local_only', DATABASE_URL='',
    APP_URL='http://localhost:8002', FRONTEND_URL='http://localhost:3002',
    SANCTUM_STATEFUL_DOMAINS='localhost:3002', SESSION_DOMAIN='localhost', SESSION_COOKIE='hrm_postgres_qa_session',
    SESSION_DRIVER='file', CACHE_DRIVER='file', MAIL_MAILER='log', FILESYSTEM_DISK='local',
    LARAVEL_STORAGE_PATH=str(STATE / 'storage'), APP_CONFIG_CACHE=str(STATE / 'config.php'),
    TENANT_TEMPLATE_CONNECTION='pgsql', TENANT_PROVISIONING_CONNECTION='pgsql',
    NUXT_PUBLIC_API_BASE_URL='http://localhost:8002/api', HRM_QA_BUILD_DIR=str(STATE / 'nuxt'))
mode = sys.argv[1] if len(sys.argv) > 1 else ''
commands = {
    'setup': (['php', str(ROOT / 'scripts/prepare-postgres-qa.php'), *sys.argv[2:]], ROOT / 'backend'),
    'api': (['php', 'artisan', 'serve', '--host=localhost', '--port=8002', '--no-reload'], ROOT / 'backend'),
    'frontend': (['npm', 'run', 'dev', '--', '--port', '3002'], ROOT / 'frontend'),
    'browser': ([str(ROOT / 'automation/.venv/bin/python'), '-m', 'hrm_automation.run', '--accounts',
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
            with urlopen('http://localhost:3002/login', timeout=15) as response:
                if response.status == 200:
                    break
        except (URLError, TimeoutError, OSError):
            if attempt == 5:
                raise SystemExit('QA frontend did not become ready; start api and frontend first.')
            time.sleep(2)
command, cwd = commands[mode]
raise SystemExit(subprocess.run(command, cwd=cwd, env=env).returncode)
