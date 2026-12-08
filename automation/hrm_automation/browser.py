from __future__ import annotations

from urllib.parse import urlparse
from selenium import webdriver
from selenium.common.exceptions import TimeoutException
from selenium.webdriver.common.by import By
from selenium.webdriver.support import expected_conditions as EC
from selenium.webdriver.support.ui import Select, WebDriverWait


def make_driver(settings, extra_arguments=()):
    if settings.browser == 'firefox':
        options = webdriver.FirefoxOptions()
        if not settings.headed:
            options.add_argument('-headless')
        factory = webdriver.Firefox
    else:
        options = webdriver.ChromeOptions() if settings.browser == 'chrome' else webdriver.EdgeOptions()
        if not settings.headed:
            options.add_argument('--headless=new')
        options.add_argument('--window-size=1440,1000')
        for argument in extra_arguments:
            options.add_argument(argument)
        # Browser credential/breach prompts can consume native clicks after sign-in.
        # Automated profiles never save passwords or display credential-manager UI.
        options.add_experimental_option('prefs', {
            'credentials_enable_service': False,
            'profile.password_manager_enabled': False,
            'profile.password_manager_leak_detection': False,
        })
        factory = webdriver.Chrome if settings.browser == 'chrome' else webdriver.Edge
    driver = webdriver.Remote(command_executor=settings.remote, options=options) if settings.remote else factory(options=options)
    driver.set_page_load_timeout(settings.timeout)
    driver.set_script_timeout(settings.timeout)
    return driver


class App:
    def __init__(self, driver, settings):
        self.driver, self.settings = driver, settings
        self.wait = WebDriverWait(driver, settings.timeout)

    def visit(self, path):
        self.driver.get(self.settings.frontend + path)
        # Nuxt SSR fields are visible before Vue attaches event handlers.
        # Wait for hydration before typing; otherwise input/clicks can be lost.
        self.wait.until(lambda driver: driver.execute_script(
            "return Boolean(document.querySelector('#__nuxt')?.__vue_app__)"))

    def element(self, test_id):
        return self.wait.until(EC.visibility_of_element_located((By.CSS_SELECTOR, f'[data-testid="{test_id}"]')))

    def button(self, text):
        def visible_button(driver):
            return next((e for e in driver.find_elements(By.XPATH, f'//button[normalize-space()="{text}"]')
                         if e.is_displayed() and e.is_enabled()), False)
        return self.wait.until(visible_button)

    def logout(self):
        def account_logout(driver):
            summary = driver.find_element(By.CSS_SELECTOR, 'summary[aria-label="Account menu"]')
            details = summary.find_element(By.XPATH, '..')
            if details.get_attribute('open') is None:
                summary.click()
            button = details.find_element(By.CSS_SELECTOR, '.account-dropdown button')
            return button if button.is_displayed() and button.is_enabled() else False
        # Navigation can close the native details menu. Reopen it while waiting,
        # and never fall back to a different Sign out button elsewhere in the layout.
        self.wait.until(account_logout).click()
        try:
            self.wait.until(lambda d: urlparse(d.current_url).path == '/login')
        except TimeoutException:
            status = self.api('/me')['status']
            raise AssertionError(f'Sign out did not navigate to /login; current path {urlparse(self.driver.current_url).path}; /me HTTP {status}') from None

    def login(self, account, password):
        self.visit('/login')
        self.element('login-identifier').send_keys(account['login'])
        self.element('login-password').send_keys(password)
        self.element('login-submit').click()
        def resolved(driver):
            return urlparse(driver.current_url).path != '/login' or driver.find_elements(By.CSS_SELECTOR, '[data-testid="login-company"], [data-testid="login-error"]')
        self.wait.until(resolved)
        if urlparse(self.driver.current_url).path == '/login':
            choices = self.driver.find_elements(By.CSS_SELECTOR, '[data-testid="login-company"]')
            if choices:
                # Exact visible organization is configured, never choose the first tenant.
                Select(choices[0]).select_by_visible_text(account['company'])
                self.element('login-submit').click()
            else:
                raise AssertionError('UI rejected configured credentials')
        self.wait.until(lambda d: urlparse(d.current_url).path != '/login')
        me = self.api('/me')
        assert me['status'] == 200, f'Login did not establish an authenticated session: /me HTTP {me["status"]}'
        user = me['body']['data']['user']
        assert user['username'] == account['login'], 'Authenticated as unexpected account'
        assert account['role'] in user['roles'], 'Expected role missing from session'
        assert (user['client_id'] is None) == (account['role'] == 'super_admin' and account.get('platform', False)), 'Platform/client session mismatch'
        return user

    def api(self, path, method='GET', body=None, csrf=True):
        # Runs fetch in the real frontend origin, retaining Sanctum cookies and CSRF.
        assert path.startswith('/') and '://' not in path
        result = self.driver.execute_async_script('''
            const [url, method, body, includeCsrf, done] = arguments;
            const token = document.cookie.split('; ').find(x => x.startsWith('XSRF-TOKEN='));
            const headers = {Accept: 'application/json', 'Content-Type': 'application/json'};
            if (includeCsrf && token) headers['X-XSRF-TOKEN'] = decodeURIComponent(token.slice(11));
            fetch(url, {method, credentials: 'include', headers,
                ...(body === null ? {} : {body: JSON.stringify(body)})})
                .then(async r => {let payload; try {payload = await r.json()} catch {payload = null}
                    done({status: r.status, body: payload});})
                .catch(() => done({status: 0, body: null}));
        ''', self.settings.api + path, method, body, csrf)
        assert result['status'] != 0, 'Browser API request failed: check server availability, CORS and trusted origins'
        return result

    def fill(self, test_id, value):
        element = self.element(test_id)
        element.clear()
        element.send_keys(value)
