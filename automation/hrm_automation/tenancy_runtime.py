"""Disposable local Nginx -> native PHP-FPM runtime for TEN-001 only."""
from __future__ import annotations

import base64
import json
import os
from pathlib import Path
import re
import shutil
import socket
import signal
import subprocess
import time
from urllib.request import urlopen

from .config import ROOT


class TenancyRuntime:
    def __init__(self, run_id, state, port=18085):
        self.state, self.port = Path(state), port
        self.state.mkdir(mode=0o700, parents=True, exist_ok=False)
        for name in ('app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'):
            (self.state / 'storage' / name).mkdir(parents=True)
        (self.state / 'barriers').mkdir()
        self.database = 'hrm_ten001_' + run_id
        self.container = 'hrm-ten001-nginx-' + run_id
        self.url = f'http://localhost:{port}'
        self.fpm_port, self.frontend_port = port + 1000, port + 1
        self.processes, self.handles = [], []
        self.container_started = False
        self.env = dict(os.environ, APP_ENV='local', APP_DEBUG='false', APP_NAME='TEN001 Synthetic QA',
            APP_KEY='base64:' + base64.b64encode(os.urandom(32)).decode(),
            DB_CONNECTION='pgsql', DB_HOST='127.0.0.1', DB_PORT='55433', DB_DATABASE=self.database,
            DB_USERNAME='hrm_qa', DB_PASSWORD='hrm_qa_local_only', DATABASE_URL='', BCRYPT_ROUNDS='4',
            TENANT_TEMPLATE_CONNECTION='pgsql', TENANT_PROVISIONING_CONNECTION='pgsql',
            APP_URL=self.url, FRONTEND_URL=self.url, SANCTUM_STATEFUL_DOMAINS=f'localhost:{port}',
            SESSION_DOMAIN='localhost', SESSION_COOKIE='ten001_' + run_id, SESSION_DRIVER='file',
            SESSION_SECURE_COOKIE='false', SESSION_SAME_SITE='lax', CACHE_DRIVER='file', MAIL_MAILER='array',
            QUEUE_CONNECTION='sync', FILESYSTEM_DISK='local', LOG_CHANNEL='single',
            LARAVEL_STORAGE_PATH=str(self.state / 'storage'), TEN001_STATE=str(self.state), TEN001_ENABLED='1',
            APP_CONFIG_CACHE=str(self.state / 'config.php'), APP_SERVICES_CACHE=str(self.state / 'services.php'),
            APP_PACKAGES_CACHE=str(self.state / 'packages.php'), APP_ROUTES_CACHE=str(self.state / 'routes.php'),
            APP_EVENTS_CACHE=str(self.state / 'events.php'),
            NUXT_PUBLIC_API_BASE_URL=self.url + '/api', HRM_QA_BUILD_DIR=str(self.state / 'nuxt'))
        self.env.update(NODE_ENV='production', PORT=str(self.frontend_port), HOST='127.0.0.1',
            NITRO_PORT=str(self.frontend_port), NITRO_HOST='127.0.0.1')

    def php(self, mode):
        return subprocess.run(['php', str(ROOT / 'automation/tenancy_fixture.php'), mode],
            cwd=ROOT / 'backend', env=self.env, text=True, capture_output=True, timeout=180, check=True).stdout

    def fixtures(self):
        self.php('setup')
        return json.loads((self.state / 'fixture.json').read_text())

    def inspect(self):
        return json.loads(self.php('inspect'))

    def spawn(self, command, name, cwd):
        handle = (self.state / name).open('w')
        self.handles.append(handle)
        process = subprocess.Popen(command, cwd=cwd, env=self.env, stdout=handle, stderr=subprocess.STDOUT, start_new_session=True)
        self.processes.append(process)
        return process

    def start(self):
        for port in (self.port, self.fpm_port, self.frontend_port):
            with socket.socket() as probe:
                probe.bind(('127.0.0.1', port))
        fpm = shutil.which('php-fpm') or next((str(path) for path in [
            Path('/usr/local/opt/php/sbin/php-fpm'), Path('/opt/homebrew/opt/php/sbin/php-fpm')
        ] if path.exists()), '')
        if not fpm:
            raise RuntimeError('PHP-FPM executable is unavailable; this suite does not fall back to artisan serve.')
        (self.state / 'fpm.conf').write_text(f'''[global]
pid = {self.state}/fpm.pid
error_log = {self.state}/fpm-error.log
daemonize = no
[ten001]
listen = 127.0.0.1:{self.fpm_port}
pm = static
pm.max_children = 4
clear_env = no
catch_workers_output = yes
php_admin_value[memory_limit] = 256M
php_admin_flag[log_errors] = on
php_admin_value[error_log] = {self.state}/php-error.log
''')
        self.spawn([fpm, '-F', '-y', str(self.state / 'fpm.conf')], 'fpm.log', ROOT / 'backend')
        # Build through the installed Nuxt API with output overrides only. The app's
        # checked-in config and any existing .output directory are left untouched.
        build = '''
            import {loadNuxt, buildNuxt} from '@nuxt/kit';
            const output = process.env.TEN001_STATE + '/output';
            const nuxt = await loadNuxt({cwd: process.cwd(), dev: false, dotenv: false,
                overrides: {nitro: {output: {dir: output, serverDir: output + '/server', publicDir: output + '/public'}}}});
            try { await buildNuxt(nuxt); } finally { await nuxt.close(); }
        '''
        with (self.state / 'nuxt-build.log').open('w') as log:
            subprocess.run(['node', '--input-type=module', '-e', build], cwd=ROOT / 'frontend',
                env=self.env, stdout=log, stderr=subprocess.STDOUT, timeout=240, check=True)
        self.spawn(['node', str(self.state / 'output/server/index.mjs')], 'nuxt.log', ROOT / 'frontend')
        (self.state / 'nginx.conf').write_text(f'''log_format ten001 '$msec $request_method $uri $status $request_time $upstream_response_time $http_x_ten001_barrier $http_x_ten001_company';
map $http_upgrade $ten001_connection {{ default upgrade; '' close; }}
server {{
    listen 8080;
    server_name localhost;
    client_max_body_size 2m;
    access_log /dev/stdout ten001;
    location ~ ^/(api/|sanctum/) {{
        include fastcgi_params;
        fastcgi_pass host.docker.internal:{self.fpm_port};
        fastcgi_read_timeout 65s;
        fastcgi_param SCRIPT_FILENAME {ROOT}/automation/tenancy_front_controller.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param SERVER_PORT {self.port};
        fastcgi_param HTTP_PROXY "";
    }}
    location / {{
        proxy_pass http://host.docker.internal:{self.frontend_port};
        proxy_set_header Host $http_host;
        proxy_set_header X-Forwarded-Proto http;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $ten001_connection;
        proxy_read_timeout 90s;
    }}
}}
''')
        subprocess.run(['docker', 'run', '-d', '--rm', '--pull=never', '--name', self.container,
            '-p', f'127.0.0.1:{self.port}:8080', '--mount',
            f'type=bind,src={self.state}/nginx.conf,dst=/etc/nginx/conf.d/default.conf,readonly',
            'nginx:1.28-alpine'], check=True, capture_output=True, text=True, timeout=60)
        self.container_started = True
        deadline = time.monotonic() + 180
        while time.monotonic() < deadline:
            if any(process.poll() is not None for process in self.processes):
                raise RuntimeError('PHP-FPM or Nuxt stopped during startup; inspect isolated runtime logs.')
            try:
                with urlopen(self.url + '/login', timeout=10) as response:
                    ready = response.status == 200
                with urlopen(self.url + '/sanctum/csrf-cookie', timeout=10) as response:
                    ready = ready and response.status == 204
                if ready:
                    return
            except OSError:
                pass
            time.sleep(1)  # HTTP readiness polling, not browser timing.
        raise RuntimeError('Nginx/PHP-FPM/Nuxt readiness timed out; inspect isolated runtime logs.')

    def versions(self):
        admin = subprocess.run(['docker', 'compose', '-f', str(ROOT / 'docker-compose.testing.yml'), '-p', 'hrm-qa',
            'exec', '-T', 'postgres', 'psql', '-U', 'hrm_qa', '-d', 'postgres', '-Atc', 'SHOW server_version'],
            check=True, capture_output=True, text=True, timeout=20).stdout.strip()
        nginx = subprocess.run(['docker', 'exec', self.container, 'nginx', '-v'],
            check=True, capture_output=True, text=True, timeout=20)
        return {'postgresql': admin, 'nginx': nginx.stderr.strip(), 'fpm_pool_workers': 4,
                'php': subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True),
                'runtime': 'Nginx container -> native PHP-FPM (fpm-fcgi), four static workers; isolated Nuxt production build'}

    def stop(self, cleanup=True):
        if self.container_started:
            logs = subprocess.run(['docker', 'logs', self.container], capture_output=True, text=True, timeout=20)
            (self.state / 'nginx.log').write_text(logs.stdout + logs.stderr)
            subprocess.run(['docker', 'stop', '-t', '3', self.container], capture_output=True, timeout=20)
        for process in reversed(self.processes):
            if process.poll() is None:
                os.killpg(process.pid, signal.SIGTERM)
                try:
                    process.wait(timeout=10)
                except subprocess.TimeoutExpired:
                    os.killpg(process.pid, signal.SIGKILL)
                    process.wait(timeout=5)
        for handle in self.handles:
            handle.close()
        if cleanup:
            self.php('cleanup')
