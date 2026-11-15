import uuid
from urllib.parse import urlencode, urlparse

import pytest
from selenium.webdriver.common.by import By
from selenium.webdriver.support.ui import Select

pytestmark = [pytest.mark.browser, pytest.mark.writes]


@pytest.fixture
def company_admin(settings):
    account = settings.accounts.get('company_admin', {})
    if not account.get('login') or not settings.password(account):
        pytest.skip('BLOCKED: company-admin credentials required')
    return account


@pytest.mark.actor('company_admin')
@pytest.mark.story('EMP-001')
def test_create_draft_employee(writable, company_admin, app, settings, request):
    """UI creates a uniquely named draft without a login and API read confirms persisted values."""
    request.node.hrm_role = 'company_admin'
    app.login(company_admin, settings.password(company_admin))
    code = 'QA-' + uuid.uuid4().hex[:12]
    app.visit('/employees/create')
    app.fill('employee-code', code)
    app.fill('employee-first-name', 'Automation')
    app.fill('employee-last-name', code)
    app.element('employee-submit').click()
    app.wait.until(lambda d: urlparse(d.current_url).path.startswith('/employees/') and not d.current_url.endswith('/create'))
    identifier = urlparse(app.driver.current_url).path.rstrip('/').split('/')[-1]
    assert identifier.isdigit(), 'Create did not navigate to employee detail'
    result = app.api('/employees/' + identifier)
    assert result['status'] == 200
    employee = result['body']['data']['employee']
    assert employee['employee_code'] == code
    assert employee['status'] == 'draft'
    assert employee['user_id'] is None
    # Retain identifiable synthetic record and its audit as evidence; never bulk reset.


@pytest.mark.actor('employee -> company_admin')
@pytest.mark.story('LEAVE-001', 'LEAVE-005')
def test_request_and_approve_leave(writable, company_admin, app, settings, request):
    """Configured synthetic employee submits leave in UI; admin approves that exact request and API confirms."""
    request.node.hrm_role = 'employee -> company_admin'
    employee = settings.accounts.get('employee', {})
    fixture = employee.get('leave_fixture', {})
    if not settings.password(employee) or not all(fixture.get(k) for k in ('type_id', 'start_date', 'end_date')):
        pytest.skip('BLOCKED: employee credentials and unused leave_fixture dates/type_id required')
    app.login(employee, settings.password(employee))
    profile = app.api('/self/profile')
    assert profile['status'] == 200
    query = urlencode({'employee_id': profile['body']['data']['employee']['id'],
                       'leave_type_id': fixture['type_id'], 'start_date': fixture['start_date'], 'end_date': fixture['end_date']})
    preview = app.api('/leave-requests/day-count?' + query)
    assert preview['status'] == 200, 'Leave fixture is not eligible for the signed-in employee'
    if float(preview['body']['data']['calculation']['working_days']) <= 0:
        pytest.skip('BLOCKED: leave fixture must include a chargeable working day, not only weekends/holidays')
    app.visit('/my/leave')
    app.button('New leave request').click()
    Select(app.element('self-leave-type')).select_by_value(str(fixture['type_id']))
    # Date input text entry differs by browser locale; set native value and dispatch input.
    for test_id, value in [('self-leave-start', fixture['start_date']), ('self-leave-end', fixture['end_date'])]:
        app.driver.execute_script("arguments[0].value=arguments[1]; arguments[0].dispatchEvent(new Event('input',{bubbles:true}));", app.element(test_id), value)
    token = 'QA-LEAVE-' + uuid.uuid4().hex[:12]
    app.fill('self-leave-reason', token)
    app.element('self-leave-submit').click()
    app.wait.until(lambda d: not d.find_elements(By.CSS_SELECTOR, '[data-testid="self-leave-submit"]'))
    rows = app.api('/leave-requests')['body']['data']['leave_requests']
    matches = [r for r in rows if r.get('reason') == token]
    assert len(matches) == 1, 'Submitted request must be identifiable exactly once'
    leave = matches[0]
    assert leave['status'] == 'pending'
    app.logout()
    app.wait.until(lambda d: d.current_url.rstrip('/').endswith('/login'))
    app.login(company_admin, settings.password(company_admin))
    app.visit('/leave')
    button = app.wait.until(lambda d: d.find_element(By.CSS_SELECTOR, f'[data-testid="leave-approve-{leave["id"]}"]'))
    button.click()
    alert = app.wait.until(lambda d: d.switch_to.alert)
    alert.send_keys('Synthetic automation approval')
    alert.accept()
    app.wait.until(lambda d: app.api(f'/leave-requests/{leave["id"]}')['body']['data']['leave_request']['status'] == 'approved')
    confirmed = app.api(f'/leave-requests/{leave["id"]}')['body']['data']['leave_request']
    assert confirmed['approved_at'] is not None
    assert confirmed['approval_note'] == 'Synthetic automation approval'
