"""Disposable local Nginx -> native PHP-FPM runtime for TEN-001 only."""
from __future__ import annotations

import base64
import json
import os
from pathlib import Path
import shlex
import shutil
import socket
import signal
import subprocess
import time
from urllib.request import urlopen

from .config import ROOT

QA_PROFILE = json.loads((ROOT / 'qa/runtime.json').read_text())


def database_environment(database):
    port = int(os.environ.get('HRM_QA_PG_PORT', QA_PROFILE['postgres_port']))
    if not 1024 <= port <= 65535 or port in (5432, 5433):
        raise ValueError('Use a dedicated loopback QA PostgreSQL port outside the application ports.')
    return dict(DB_CONNECTION='pgsql', DB_HOST=QA_PROFILE['postgres_host'], DB_PORT=str(port), DB_DATABASE=database,
                DB_USERNAME=QA_PROFILE['postgres_user'], DB_PASSWORD=os.environ.get('HRM_QA_PG_PASSWORD') or QA_PROFILE['postgres_password'],
                DATABASE_URL='', DB_URL='')


class TenancyRuntime:
    front_controller = ROOT / 'automation/tenancy_front_controller.php'
    upload_limit = '2m'
    serve_nuxt_assets = False

    def __init__(self, run_id, state, port=18085):
        self.state, self.port = Path(state), port
        self.state.mkdir(mode=0o700, parents=True, exist_ok=False)
        for name in ('app', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs'):
            (self.state / 'storage' / name).mkdir(parents=True)
        (self.state / 'barriers').mkdir()
        self.database = 'hrm_ten001_' + run_id
        self.url = f'http://localhost:{port}'
        self.fpm_port = int(os.environ.get('HRM_QA_FPM_PORT', port + 1000))
        self.frontend_port = int(os.environ.get('HRM_QA_NUXT_PORT', port + 1))
        self.processes, self.handles = [], []
        self.env = dict(os.environ, APP_ENV='local', APP_DEBUG='false', APP_NAME='TEN001 Synthetic QA',
            APP_KEY='base64:' + base64.b64encode(os.urandom(32)).decode(),
            **database_environment(self.database), BCRYPT_ROUNDS='4',
            TENANT_TEMPLATE_CONNECTION='pgsql', TENANT_PROVISIONING_CONNECTION='pgsql',
            APP_URL=self.url, FRONTEND_URL=self.url, SANCTUM_STATEFUL_DOMAINS=f'localhost:{port}',
            # Loopback QA uses one origin. Linux WebKit rejects the rotated session
            # when the Set-Cookie Domain attribute explicitly names localhost.
            SESSION_DOMAIN='null', SESSION_COOKIE='ten001_' + run_id, SESSION_DRIVER='file',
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

    def preflight(self):
        for tool in ('php', 'composer', 'node', 'npm'):
            if not shutil.which(tool):
                raise RuntimeError(f'Install {tool} and add it to PATH before running isolated QA.')
        if not (ROOT / 'backend/vendor/autoload.php').is_file():
            raise RuntimeError('Install backend packages with composer install --working-dir=backend.')
        if not (ROOT / 'frontend/node_modules/@nuxt/kit/package.json').is_file():
            raise RuntimeError('Install frontend packages with npm ci --prefix frontend.')
        node = subprocess.check_output(['node', '--version'], text=True, timeout=10).strip()
        if tuple(map(int, node.removeprefix('v').split('.')[:2])) < (22, 12):
            raise RuntimeError('Install Node 22.12 or newer before running isolated QA.')
        database = subprocess.run(['php', str(ROOT / 'qa/runtime-check.php')], capture_output=True, text=True, timeout=15)
        if database.returncode:
            raise RuntimeError(database.stderr.strip() or 'QA PostgreSQL preflight failed.')
        self.postgres_version = database.stdout.strip()
        self.nginx = os.environ.get('HRM_QA_NGINX') or shutil.which('nginx')
        if not self.nginx:
            raise RuntimeError('Native Nginx is required for the loopback-only QA runtime.')
        nginx_build = subprocess.run([self.nginx, '-V'], capture_output=True, text=True, check=True, timeout=10).stderr
        configure = nginx_build.partition('configure arguments:')[2]
        conf_path = next((arg.split('=', 1)[1] for arg in shlex.split(configure) if arg.startswith('--conf-path=')), '')
        self.fastcgi_parameters = Path(conf_path).with_name('fastcgi_params') if conf_path else Path('/usr/local/nginx/conf/fastcgi_params')
        if not self.fastcgi_parameters.is_file() or not self.fastcgi_parameters.with_name('mime.types').is_file():
            raise RuntimeError('The native Nginx installation lacks packaged fastcgi_params or mime.types.')
        ports = (self.port, self.fpm_port, self.frontend_port)
        if len(set(ports)) != 3 or any(not 1024 <= port <= 65535 for port in ports):
            raise RuntimeError('Configure distinct unprivileged QA ports for Nginx, Nuxt and PHP-FPM.')
        for port in ports:
            with socket.socket() as probe:
                try:
                    # Match the server's restart behavior while still rejecting a live listener.
                    probe.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
                    probe.bind(('127.0.0.1', port))
                    probe.listen(1)
                except OSError as exc:
                    raise RuntimeError(f'QA port {port} is unavailable. Stop its owner or set an alternate HRM_QA_*_PORT.') from exc
        php_prefix = Path(shutil.which('php') or '/usr/bin/php').resolve().parent.parent
        self.fpm = os.environ.get('HRM_QA_PHP_FPM') or shutil.which('php-fpm') or next((str(path) for path in [
            php_prefix / 'sbin/php-fpm', *sorted(Path('/usr/sbin').glob('php-fpm8.*'), reverse=True),
        ] if path.is_file()), '')
        if not self.fpm or not shutil.which(self.fpm):
            raise RuntimeError('PHP-FPM executable is unavailable; this suite does not fall back to artisan serve.')

    def start(self):
        if not hasattr(self, 'postgres_version'):
            self.preflight()
        parameters = self.fastcgi_parameters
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
access.log = {self.state}/fpm-access.log
access.format = "%{{HTTP_X_HRM_QA_REQUEST_ID}}e %p %m %s %{{milliseconds}}d"
php_admin_value[memory_limit] = 256M
php_admin_flag[log_errors] = on
php_admin_value[error_log] = {self.state}/php-error.log
''')
        self.spawn([self.fpm, '-F', '-y', str(self.state / 'fpm.conf')], 'fpm.log', ROOT / 'backend')
        # Build through the installed Nuxt API with output overrides only. The app's
        # checked-in config and any existing .output directory are left untouched.
        build = '''
            import {loadNuxt, buildNuxt} from '@nuxt/kit';
            const output = process.env.TEN001_STATE + '/output';
            const nuxt = await loadNuxt({cwd: process.cwd(), dev: false, dotenv: false,
                overrides: {nitro: {plugins: [process.env.HRM_QA_NUXT_TIMINGS], output: {dir: output, serverDir: output + '/server', publicDir: output + '/public'}}}});
            try { await buildNuxt(nuxt); } finally { await nuxt.close(); }
        '''
        self.env['HRM_QA_NUXT_TIMINGS'] = str(ROOT / 'qa/nuxt-timings.ts')
        with (self.state / 'nuxt-build.log').open('w') as log:
            subprocess.run(['node', '--input-type=module', '-e', build], cwd=ROOT / 'frontend',
                env=self.env, stdout=log, stderr=subprocess.STDOUT, timeout=240, check=True)
        self.spawn(['node', str(self.state / 'output/server/index.mjs')], 'nuxt.log', ROOT / 'frontend')
        for name in ('client_body', 'proxy', 'fastcgi', 'uwsgi', 'scgi'):
            (self.state / name).mkdir()
        assets = f'''location /_nuxt/ {{
        root "{self.state}/output/public";
        try_files $uri =404;
    }}''' if self.serve_nuxt_assets else ''
        config = self.state / 'nginx.conf'
        config.write_text(f'''daemon off;
worker_processes 1;
pid "{self.state}/nginx.pid";
error_log "{self.state}/nginx-error.log";
events {{ worker_connections 1024; }}
http {{
include "{parameters.with_name('mime.types')}";
client_body_temp_path "{self.state}/client_body";
proxy_temp_path "{self.state}/proxy";
fastcgi_temp_path "{self.state}/fastcgi";
uwsgi_temp_path "{self.state}/uwsgi";
scgi_temp_path "{self.state}/scgi";
log_format ten001 '$msec $request_method $uri $status $request_time $upstream_response_time $http_x_ten001_barrier $http_x_ten001_company $request_id $upstream_connect_time $upstream_header_time $upstream_status';
map $http_upgrade $ten001_connection {{ default upgrade; '' close; }}
server {{
    listen 127.0.0.1:{self.port};
    server_name localhost;
    client_max_body_size {self.upload_limit};
    access_log "{self.state}/nginx.log" ten001;
    add_header X-HRM-QA-Request-ID $request_id always;
    location ~ ^/(api/|sanctum/) {{
        include "{parameters}";
        fastcgi_pass 127.0.0.1:{self.fpm_port};
        fastcgi_param HTTP_X_HRM_QA_REQUEST_ID $request_id;
        fastcgi_read_timeout 65s;
        fastcgi_param SCRIPT_FILENAME "{self.front_controller}";
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param SERVER_PORT {self.port};
        fastcgi_param HTTP_PROXY "";
    }}
    {assets}
    location / {{
        proxy_pass http://127.0.0.1:{self.frontend_port};
        proxy_set_header X-HRM-QA-Request-ID $request_id;
        proxy_set_header Host $http_host;
        proxy_set_header X-Forwarded-Proto http;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $ten001_connection;
        proxy_read_timeout 90s;
    }}
}}
}}
''')
        self.spawn([self.nginx, '-c', str(config), '-p', str(self.state)], 'nginx-startup.log', ROOT)
        deadline = time.monotonic() + 180
        while time.monotonic() < deadline:
            if any(process.poll() is not None for process in self.processes):
                raise RuntimeError('Nginx, PHP-FPM or Nuxt stopped during startup; inspect isolated runtime logs.')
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
        nginx = subprocess.run([self.nginx, '-v'],
            check=True, capture_output=True, text=True, timeout=20)
        return {'postgresql': self.postgres_version, 'nginx': nginx.stderr.strip(), 'fpm_pool_workers': 4,
                'php': subprocess.check_output(['php', '-r', 'echo PHP_VERSION;'], text=True),
                'runtime': 'Native Nginx -> loopback PHP-FPM (fpm-fcgi), four static workers; isolated Nuxt production build'}

    def stop(self, cleanup=True):
        errors = []
        try:
            for process in reversed(self.processes):
                try:
                    if process.poll() is None:
                        os.killpg(process.pid, signal.SIGTERM)
                        try:
                            process.wait(timeout=10)
                        except subprocess.TimeoutExpired:
                            os.killpg(process.pid, signal.SIGKILL)
                            process.wait(timeout=5)
                except ProcessLookupError:
                    continue
                except (OSError, subprocess.TimeoutExpired) as exc:
                    errors.append(type(exc).__name__)
        finally:
            for handle in self.handles:
                handle.close()
            if cleanup:
                self.php('cleanup')
        if errors:
            raise RuntimeError('One or more QA processes did not stop: ' + ', '.join(errors))
