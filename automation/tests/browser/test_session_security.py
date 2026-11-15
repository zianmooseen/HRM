import uuid

import pytest

pytestmark = [pytest.mark.browser, pytest.mark.actor('company_admin')]


def admin_account(settings):
    account = settings.accounts.get('company_admin', {})
    if not account.get('login') or not settings.password(account):
        pytest.skip('BLOCKED: company-admin credentials required')
    return account


@pytest.mark.story('AUTH-012')
def test_prelogin_session_cookie_cannot_replay_authenticated_identity(settings, app):
    """The original anonymous cookie must stay anonymous after the same browser logs in."""
    account = admin_account(settings)
    response = app.api('/../sanctum/csrf-cookie')
    assert response['status'] in (200, 204)
    old_sessions = [c for c in app.driver.get_cookies() if 'session' in c['name'].lower()]
    if not old_sessions:
        pytest.skip('BLOCKED: session cookie naming must identify the pre-login session for replay')
    app.login(account, settings.password(account))
    assert app.api('/me')['status'] == 200
    # Replay ciphertext, not a ciphertext comparison: encrypted cookies may change nonce without changing identity.
    for cookie in old_sessions:
        app.driver.delete_cookie(cookie['name'])
        app.driver.add_cookie(cookie)
    assert app.api('/me')['status'] == 401, 'Pre-login session cookie unexpectedly authenticated after login'


@pytest.mark.story('AUTH-013')
@pytest.mark.writes
def test_revoked_session_preserves_edit_form_and_cannot_save_employee(writable, settings, app):
    """Invalidating the server session while a form is open surfaces an error and persists no employee."""
    account = admin_account(settings)
    app.login(account, settings.password(account))
    app.visit('/employees/create')
    code = 'QA-EXPIRED-' + uuid.uuid4().hex[:10]
    app.fill('employee-code', code)
    app.fill('employee-first-name', 'Synthetic')
    app.fill('employee-last-name', 'Expired session')
    assert app.api('/logout', 'POST', {})['status'] == 200
    app.element('employee-submit').click()
    error = app.wait.until(lambda d: next((e for e in d.find_elements('css selector', 'main .error') if e.is_displayed() and e.text.strip()), False))
    assert error.text
    assert app.element('employee-code').get_attribute('value') == code
    app.login(account, settings.password(account))
    result = app.api('/employees?search=' + code)
    assert result['status'] == 200
    assert result['body']['data']['employees'] == [], 'Expired session persisted an employee'
