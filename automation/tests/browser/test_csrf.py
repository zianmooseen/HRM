import pytest

pytestmark = pytest.mark.browser


@pytest.mark.story('AUTH-014')
@pytest.mark.parametrize('actor,path', [
    pytest.param('company_admin', '/employees', marks=pytest.mark.actor('company_admin')),
    pytest.param('hr_manager', '/attendance-records', marks=pytest.mark.actor('hr_manager')),
    pytest.param('employee', '/leave-requests', marks=pytest.mark.actor('employee')),
])
def test_stateful_write_requires_csrf_even_for_authorized_users(actor, path, settings, app):
    """Missing CSRF returns 419; valid CSRF reaches field validation without persisting an invalid write."""
    account = settings.accounts.get(actor, {})
    password = settings.password(account)
    if not password or not account.get('login'):
        pytest.skip('BLOCKED: configure ' + actor + ' credentials')
    app.login(account, password)
    denied = app.api(path, 'POST', {}, csrf=False)
    assert denied['status'] == 419, f'Missing CSRF expected HTTP 419; received {denied["status"]}'
    assert app.api('/me')['status'] == 200, 'Rejected CSRF write must not authenticate or replace the existing session'
    validated = app.api(path, 'POST', {})
    assert validated['status'] == 422, f'Valid CSRF expected field validation 422; received {validated["status"]}'
    assert validated['body']['success'] is False
    assert validated['body']['errors'], 'Empty payload must reach backend required-field validation'
