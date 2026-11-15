from __future__ import annotations

import hashlib
import json
import time
from pathlib import Path
from urllib.error import URLError
from urllib.request import urlopen

import pytest
from selenium.common.exceptions import WebDriverException
from .browser import App, make_driver
from .config import LEVELS, Settings


def pytest_addoption(parser):
    parser.addoption('--accounts', default='accounts.example.json')
    parser.addoption('--browser', choices=('chrome', 'firefox', 'edge'), default='chrome')
    parser.addoption('--headed', action='store_true')
    parser.addoption('--allow-writes', action='store_true')
    parser.addoption('--remote', default='')
    parser.addoption('--result-dir', default='artifacts/latest')
    parser.addoption('--screenshots', action='store_true', help='Save failure screenshots; use synthetic data only')


def pytest_configure(config):
    config.hrm_results = {}
    config.hrm_settings = Settings.load(Path(config.getoption('--accounts')),
        browser=config.getoption('--browser'), headed=config.getoption('--headed'),
        allow_writes=config.getoption('--allow-writes'), remote=config.getoption('--remote'))
    config.hrm_output = Path(config.getoption('--result-dir'))
    config.hrm_output.mkdir(parents=True, exist_ok=True)


def pytest_generate_tests(metafunc):
    if 'level' in metafunc.fixturenames:
        metafunc.parametrize('level', LEVELS)


@pytest.fixture
def settings(pytestconfig):
    return pytestconfig.hrm_settings


@pytest.fixture
def account(level, settings):
    value = settings.accounts.get(level)
    if not value or not value.get('login') or not settings.password(value):
        pytest.skip(f'BLOCKED: configure {level} login and password environment variable')
    return value


@pytest.fixture(scope='session')
def frontend_ready(pytestconfig):
    url = pytestconfig.hrm_settings.frontend + '/login'
    try:
        with urlopen(url, timeout=3) as response:
            if response.status != 200:
                pytest.skip('BLOCKED: frontend login page is unavailable')
    except (URLError, TimeoutError, OSError):
        pytest.skip('BLOCKED: start the frontend at the configured URL')


@pytest.fixture
def app(settings, request, frontend_ready):
    # Respect the application's 60-request/minute API budget across rapid UI cases.
    previous = getattr(request.config, 'hrm_last_browser_start', 0)
    remaining = settings.min_case_interval - (time.monotonic() - previous)
    if remaining > 0:
        time.sleep(remaining)
    request.config.hrm_last_browser_start = time.monotonic()
    try:
        driver = make_driver(settings)
    except WebDriverException:
        pytest.skip('BLOCKED: browser/driver unavailable; see Selenium Manager or configure --remote')
    page = App(driver, settings)
    request.node.hrm_app = page
    try:
        try:
            page.visit('/login')
        except WebDriverException:
            pytest.skip('BLOCKED: frontend is unavailable at the configured URL')
        yield page
    finally:
        driver.quit()


@pytest.fixture
def signed_in(account, app, settings):
    # Setup failures after prerequisites are available are real errors, not skips.
    user = app.login(account, settings.password(account))
    return app, user


@pytest.fixture
def writable(settings):
    if not settings.allow_writes:
        pytest.skip('BLOCKED: enable --allow-writes against a disposable synthetic environment')


def redact(text, settings):
    for account in settings.accounts.values():
        secret = settings.password(account)
        if secret:
            text = text.replace(secret, '[REDACTED]')
    return text[:3000]


@pytest.hookimpl(hookwrapper=True)
def pytest_runtest_makereport(item, call):
    outcome = yield
    rep = outcome.get_result()
    config = item.config
    entry = config.hrm_results.setdefault(item.nodeid, dict(
        test=item.nodeid, stories=[s for m in item.iter_markers('story') for s in m.args],
        role=getattr(item, 'callspec', None).params.get('level', 'unauthenticated') if hasattr(item, 'callspec') else 'unauthenticated',
        scope='configured account scope', browser=config.getoption('--browser'), layer='Selenium',
        status='Not run', seconds=0, expected=(item.obj.__doc__ or 'Assertions succeed').strip(), actual='', evidence=''))
    actor = item.get_closest_marker('actor')
    entry['role'] = getattr(item, 'hrm_role', actor.args[0] if actor else entry['role'])
    configured = config.hrm_settings.accounts.get(entry['role'], {})
    entry['scope'] = configured.get('scope_label', entry['scope'])
    entry['seconds'] += rep.duration
    if rep.failed:
        entry['status'] = 'Fail' if rep.when == 'call' else 'Error'
        # Exception text only; no traceback with local variables or payload dumps.
        entry['actual'] = redact(str(call.excinfo.value), config.hrm_settings) if call.excinfo else 'Test failed'
        page = getattr(item, 'hrm_app', None)
        # Login screenshots may expose typed identifiers; never capture those.
        if page and config.getoption('--screenshots'):
            try:
                if '/login' not in page.driver.current_url:
                    relative = 'screenshots/' + hashlib.sha256(item.nodeid.encode()).hexdigest()[:16] + '.png'
                    target = config.hrm_output / relative
                    target.parent.mkdir(exist_ok=True)
                    if page.driver.save_screenshot(str(target)):
                        entry['evidence'] = relative
            except WebDriverException:
                pass
    elif rep.skipped and entry['status'] not in ('Fail', 'Error'):
        reason = str(rep.longrepr[-1]) if isinstance(rep.longrepr, tuple) else str(rep.longrepr)
        entry['status'] = 'Blocked' if 'BLOCKED:' in reason else 'Skipped'
        entry['actual'] = redact(reason, config.hrm_settings)
    elif rep.when == 'call' and rep.passed and entry['status'] not in ('Fail', 'Error'):
        entry['status'], entry['actual'] = 'Pass', 'Assertions passed'


def pytest_sessionfinish(session, exitstatus):
    results = list(session.config.hrm_results.values())
    (session.config.hrm_output / 'browser-results.json').write_text(json.dumps(results, indent=2))
    # A green exit must never hide missing required account levels.
    if exitstatus == 0 and any(r['status'] == 'Blocked' for r in results):
        session.exitstatus = 2
