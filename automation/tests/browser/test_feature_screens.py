"""Real screen checks complement backend business-rule assertions; they are partial story coverage."""
import pytest
from selenium.webdriver.common.by import By
from selenium.webdriver.support import expected_conditions as EC

# Story, account, screen, heading, independent API read, expected data key.
SCREENS = [
    ('ORG-001', 'company_admin', '/settings/company', 'Company settings', '/company', 'company'),
    ('ORG-004', 'company_admin', '/settings/branches', 'Branches', '/branches', 'branches'),
    ('ORG-007', 'company_admin', '/settings/departments', 'Departments', '/departments', 'departments'),
    ('ORG-008', 'company_admin', '/settings/job-titles', 'Job titles', '/job-titles', 'job_titles'),
    ('EMP-010', 'company_admin', '/employees', 'Employees', '/employees', 'employees'),
    ('ATT-009', 'company_admin', '/attendance', 'Attendance', '/attendance-records', 'attendance_records'),
    ('ONB-003', 'company_admin', '/onboarding', 'Onboarding', '/onboarding-cases', 'onboarding_cases'),
    ('LEAVE-001', 'company_admin', '/leave', 'Leave', '/leave-requests', 'leave_requests'),
    ('PAY-004', 'company_admin', '/payroll', 'Payroll', '/payroll-periods', 'payroll_periods'),
    ('WPS-014', 'company_admin', '/payroll/wps', 'WPS salary transfers', '/wps-payroll-batches', 'wps_payroll_batches'),
    ('COMP-001', 'company_admin', '/settings/compliance', 'Compliance', '/compliance/legal-rules', 'legal_rule_set'),
    ('BAL-001', 'company_admin', '/settings/leave-policies', 'Leave Policies', '/leave-balances', 'leave_balances'),
    ('COMP-002', 'company_admin', '/settings/payroll-policies', 'Payroll Policies', '/compliance/settings', 'compliance_settings'),
    ('EMIR-001', 'company_admin', '/settings/emiratisation', 'Emiratisation', '/compliance/emiratisation', 'snapshot'),
    ('CAL-001', 'company_admin', '/settings/public-holidays', 'Public Holidays', '/public-holidays', 'public_holidays'),
    ('GOV-004', 'company_admin', '/settings/mohre-wps', 'MoHRE & WPS setup', '/mohre-establishments', 'mohre_establishments'),
    ('REPORT-005', 'company_admin', '/reports/compliance', 'Compliance Reports', '/compliance/reports', 'summary'),
    ('REPORT-010', 'company_admin', '/platform/audit-logs', 'Audit Logs', '/audit-logs', 'audit_logs'),
    ('TEMP-022', 'company_admin', '/temporary-workers', 'Temporary Workers', '/temporary-workers', 'workers'),
    ('TEN-001', 'platform_admin', '/platform/companies', 'Clients and companies', '/platform/clients', 'clients'),
    ('BILL-001', 'platform_admin', '/platform/billing', 'Platform Billing', '/platform/billing/plans', 'subscription_plans'),
    ('WPS-001', 'platform_admin', '/platform/wps', 'WPS providers & risk', '/platform/wps-providers', 'wps_providers'),
    ('SELF-003', 'employee', '/my/company', 'My Company', '/self/company', 'company'),
    ('SELF-004', 'employee', '/my/directory', 'Employee Directory', '/self/directory', 'employees'),
    ('SELF-001', 'employee', '/my/attendance', 'My attendance', '/attendance-records', 'attendance_records'),
    ('LEAVE-001', 'employee', '/my/leave', 'My leave', '/leave-requests', 'leave_requests'),
]


@pytest.mark.browser
@pytest.mark.parametrize('case', [pytest.param(c, id=c[0] + ':' + c[2], marks=[pytest.mark.story(c[0]), pytest.mark.actor(c[1])]) for c in SCREENS])
def test_feature_screen_and_api_contract(case, settings, app):
    """Authorized screen has the reviewed heading, no visible API error and an independently valid API envelope."""
    story, actor, route, heading, endpoint, data_key = case
    account = settings.accounts.get(actor, {})
    password = settings.password(account)
    if not account.get('login') or not password:
        pytest.skip('BLOCKED: configure ' + actor + ' credentials')
    app.login(account, password)
    app.visit(route)
    app.wait.until(EC.text_to_be_present_in_element((By.CSS_SELECTOR, 'h1'), heading))
    response = app.api(endpoint)
    assert response['status'] == 200, endpoint + ' did not authorize the expected screen data'
    assert response['body']['success'] is True
    assert data_key in response['body']['data'], 'Missing reviewed data key: ' + data_key
    # Wait for asynchronous screen loaders before checking the visible failure state.
    app.wait.until(lambda d: not any(e.is_displayed() and e.text.strip().lower().startswith('loading') for e in d.find_elements(By.CSS_SELECTOR, 'main [role="status"]')))
    errors = [e.text for e in app.driver.find_elements(By.CSS_SELECTOR, 'main .error') if e.is_displayed() and e.text.strip()]
    assert not errors, 'Screen displays an error: ' + '; '.join(errors)


@pytest.mark.browser
@pytest.mark.story('ORG-010')
@pytest.mark.actor('company_admin')
@pytest.mark.parametrize('route,button,field', [('/settings/branches', 'Add branch', 'Name'), ('/settings/departments', 'Add department', 'Name'), ('/settings/job-titles', 'Add job title', 'Title')])
def test_cancel_setting_editor_never_persists_unsaved_values(route, button, field, settings, app):
    """Cancel closes an edited inline form and its unsaved synthetic text is absent on reopening."""
    account = settings.accounts.get('company_admin', {})
    if not settings.password(account):
        pytest.skip('BLOCKED: company-admin credentials required')
    app.login(account, settings.password(account))
    app.visit(route)
    app.button(button).click()
    locator = (By.XPATH, '//form//label[contains(normalize-space(), "' + field + '")]/input')
    editor = app.wait.until(EC.visibility_of_element_located(locator))
    editor.send_keys('QA-UNSAVED-CANCEL')
    app.button('Cancel').click()
    app.wait.until(EC.invisibility_of_element_located(locator))
    app.button(button).click()
    assert app.wait.until(EC.visibility_of_element_located(locator)).get_attribute('value') == ''


@pytest.mark.browser
@pytest.mark.story('DOC-013')
@pytest.mark.actor('employee')
def test_identification_view_excludes_other_document_types(settings, app):
    """Identification menu offers only identity types and document API stays tied to the signed-in employee."""
    account = settings.accounts.get('employee', {})
    if not settings.password(account):
        pytest.skip('BLOCKED: employee credentials required')
    app.login(account, settings.password(account))
    own = app.api('/self/profile')['body']['data']['employee']['id']
    app.visit('/my/identification')
    app.wait.until(EC.text_to_be_present_in_element((By.CSS_SELECTOR, 'h1'), 'Identification Documents'))
    app.button('Upload document').click()
    select = app.wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, 'form select')))
    values = {option.get_attribute('value') for option in select.find_elements(By.TAG_NAME, 'option')}
    assert values == {'passport', 'visa', 'labor_card', 'emirates_id'}
    response = app.api('/documents?document_type=passport')
    assert response['status'] == 200
    if not response['body']['data']['documents']:
        pytest.skip('BLOCKED: own passport fixture required to verify populated identification filtering')
    assert all(r['employee_id'] == own and r['document_type'] == 'passport' for r in response['body']['data']['documents'])


@pytest.mark.browser
@pytest.mark.story('SELF-013')
@pytest.mark.actor('employee')
def test_employee_navigation_has_no_unimplemented_module_links(settings, app):
    """Employee navigation contains no links for unimplemented skills/reviews/goals/career modules."""
    account = settings.accounts.get('employee', {})
    if not settings.password(account):
        pytest.skip('BLOCKED: employee credentials required')
    app.login(account, settings.password(account))
    links = [element.get_attribute('href') or '' for element in app.driver.find_elements(By.CSS_SELECTOR, 'nav a')]
    assert not any('/' + module in href for href in links for module in ['skills', 'reviews', 'goals', 'awards', 'education', 'opportunities', 'career'])
