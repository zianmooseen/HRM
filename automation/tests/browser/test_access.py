import pytest

pytestmark = pytest.mark.browser


@pytest.mark.story('AUTH-001')
def test_login_every_level(level, account, signed_in):
    """Each configured level signs in through UI and receives its expected role/session type."""
    app, user = signed_in
    assert user['id'] > 0
    assert isinstance(user['permissions'], list)


@pytest.mark.story('SCOPE-005', 'AUTH-016')
def test_reviewed_access_contract(level, account, signed_in):
    """Reviewed allowed/denied read probes are enforced independently of frontend navigation."""
    app, _ = signed_in
    probes = account.get('probes', [])
    if not probes:
        pytest.skip('BLOCKED: configure reviewed allowed and denied endpoint probes for this level')
    for probe in probes:
        result = app.api(probe['path'])
        assert result['status'] == probe['status'], f"{probe['path']} expected HTTP {probe['status']}, received {result['status']}"
        if probe['status'] == 200:
            assert result['body']['success'] is True
        else:
            assert result['body']['success'] is False


@pytest.mark.story('SCOPE-002', 'SCOPE-003', 'SCOPE-004')
def test_configured_resource_scope(level, account, signed_in):
    """Fixture-backed positive and negative resource checks enforce branch, department or self scope."""
    app, _ = signed_in
    checks = account.get('scope_checks', [])
    if not checks:
        pytest.skip('BLOCKED: scope_checks require fixture-backed allowed and foreign resource IDs')
    assert any(c['status'] == 200 for c in checks), 'Scope contract must include a positive control'
    assert any(c['status'] in (403, 404) for c in checks), 'Scope contract must include an inaccessible resource'
    for check in checks:
        result = app.api(check['path'])
        assert result['status'] == check['status'], f"Scope failure for {check['path']}: HTTP {result['status']}"
        if 'ids_path' in check:
            data = result['body']
            for key in check['ids_path'].split('.'):
                data = data[key]
            assert sorted(r['id'] for r in data) == sorted(check['expected_ids']), 'Scoped resource IDs differ from fixture oracle'


@pytest.mark.story('AUTH-015', 'SCOPE-001')
def test_foreign_company_selector(level, account, signed_in):
    """Tenant users cannot widen scope by supplying another known company's selector."""
    app, user = signed_in
    if account.get('platform'):
        pytest.skip('N/A: platform support can select authorized client companies')
    foreign = account.get('foreign_company_id')
    if not foreign:
        pytest.skip('BLOCKED: configure an actual foreign_company_id')
    result = app.api(f'/employees?scope_company_id={foreign}')
    assert result['status'] in (403, 404), f"Foreign company selector returned HTTP {result['status']}"
    me = app.api('/me')
    assert me['body']['data']['user']['client_id'] == user['client_id'], 'Foreign selector changed session client'


@pytest.mark.story('AUTH-011')
def test_logout_invalidates_session(level, account, signed_in):
    """Sign out through the UI invalidates /me authorization for every account level."""
    app, _ = signed_in
    app.logout()
    app.wait.until(lambda d: d.current_url.rstrip('/').endswith('/login'))
    assert app.api('/me')['status'] == 401


@pytest.mark.story('AUTH-003')
def test_unknown_account(app):
    """Invalid synthetic credentials do not produce a session or organization chooser."""
    app.fill('login-identifier', 'qa.nonexistent.invalid')
    app.fill('login-password', 'invalid-qa-password')
    app.element('login-submit').click()
    assert app.element('login-error').text
    assert not app.driver.find_elements('css selector', '[data-testid="login-company"]')
    assert app.api('/me')['status'] == 401


@pytest.mark.parametrize('path', ['/me', '/employees', '/payroll-periods', '/audit-logs', '/platform/clients'])
def test_unauthenticated_protected_endpoints(app, path):
    """Protected APIs return 401 JSON to a fresh browser without authenticated cookies."""
    result = app.api(path)
    assert result['status'] == 401, f'{path} did not require authentication'
    assert result['body']['success'] is False


@pytest.mark.story('SCOPE-006')
def test_salary_field_privacy(level, account, signed_in):
    """Employee list salary keys match the reviewed fixture's visibility contract, including nested objects."""
    app, _ = signed_in
    expected = account.get('salary_fields_visible')
    if expected is None:
        pytest.skip('N/A: configure salary visibility only for accounts with employee-list access')
    response = app.api('/employees')
    assert response['status'] == 200, 'Salary visibility positive control requires employee-list access'
    employees = response['body']['data']['employees']
    if not employees:
        pytest.skip('BLOCKED: populate synthetic employees to verify salary field visibility')
    if expected:
        assert all('basic_salary' in e and 'monthly_salary' in e for e in employees), 'Authorized salary keys missing'
    else:
        private_keys = {'basic_salary', 'monthly_salary', 'bank_iban', 'bank_routing_code'}
        def inspect(value):
            if isinstance(value, dict):
                assert not private_keys.intersection(value), 'Salary/bank keys leaked to restricted account'
                for nested in value.values():
                    inspect(nested)
            elif isinstance(value, list):
                for nested in value:
                    inspect(nested)
        inspect(employees)


@pytest.mark.actor('company_admin')
@pytest.mark.story('AUTH-002')
def test_known_account_wrong_password(app, settings):
    """A known active account rejects a wrong password without offering company choices."""
    account = settings.accounts.get('company_admin', {})
    password = settings.password(account)
    if not account.get('login') or not password:
        pytest.skip('BLOCKED: configured company-admin credentials required for positive login control')
    app.login(account, password)
    app.logout()
    app.fill('login-identifier', account['login'])
    app.fill('login-password', password + '-invalid-automation-suffix')
    app.element('login-submit').click()
    assert app.element('login-error').text
    assert not app.driver.find_elements('css selector', '[data-testid="login-company"]')
    assert app.api('/me')['status'] == 401
