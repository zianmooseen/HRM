import http from 'k6/http'
import { check, fail, group, sleep } from 'k6'
import { Rate } from 'k6/metrics'

const baseUrl = (__ENV.BASE_URL || '').replace(/\/$/, '')
const stateFile = __ENV.HRM_LOAD_RUNTIME_FILE || ''
if (!/^http:\/\/(127\.0\.0\.1|localhost):\d{1,5}$/.test(baseUrl)
  || !/[\\/]hrm-playwright-[a-f0-9]{16}[\\/]runtime\.json$/.test(stateFile)
  || JSON.parse(open(stateFile)).base_url !== baseUrl) {
  throw new Error('Use the runtime.json from the disposable QA fixture and its exact loopback origin.')
}

const profiles = {
  probe: { vus: 2, duration: '30s' },
  1: { vus: 20, duration: '2m' },
  2: { vus: 50, duration: '3m' },
  3: { vus: 100, duration: '5m' },
  4: { vus: 250, duration: '5m' },
}
const selected = profiles[__ENV.LEVEL || 'probe']
const accounts = JSON.parse(open(__ENV.HRM_LOAD_ACCOUNTS_FILE || ''))
if (!selected || !Array.isArray(accounts) || accounts.length < selected.vus
  || accounts.some(account => !account.login || !account.password || !account.client_code
    || !Number.isInteger(account.client_id) || !Number.isInteger(account.company_id))
  || new Set(accounts.map(account => `${account.client_code}:${account.login}`)).size !== accounts.length) {
  throw new Error('Supply a distinct synthetic login with an expected client and company ID for each virtual user.')
}

const wrongTenant = new Rate('tenant_scope_mismatch')
export const options = {
  ...selected,
  noCookiesReset: true,
  thresholds: { http_req_failed: ['rate<0.01'], http_req_duration: ['p(95)<500'], tenant_scope_mismatch: ['rate==0'] },
}
const headers = { Accept: 'application/json', Origin: baseUrl, Referer: `${baseUrl}/` }
let authenticated = false

function login(account) {
  const csrf = http.get(`${baseUrl}/sanctum/csrf-cookie`, { headers, redirects: 0 })
  const token = csrf.cookies['XSRF-TOKEN']?.[0]?.value
  if (!check(csrf, { 'csrf issued': response => response.status === 204 && Boolean(token) })) return false
  const response = http.post(`${baseUrl}/api/login`, JSON.stringify({
    login: account.login, password: account.password, client_code: account.client_code,
  }), { headers: { ...headers, 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(token) }, redirects: 0 })
  if (!check(response, { 'authenticated': value => value.status === 200 })) return false
  const clientId = response.json('data.user.client_id')
  wrongTenant.add(clientId !== account.client_id)
  if (clientId !== account.client_id) fail('Synthetic login selected the wrong client.')
  return true
}

export default function () {
  const account = accounts[__VU - 1]
  if (!authenticated) authenticated = login(account)
  if (!authenticated) return sleep(10)

  group('authenticated tenant reads', () => {
    const employees = http.get(`${baseUrl}/api/employees?per_page=50`, { headers, redirects: 0 })
    if (check(employees, { 'employee directory loaded': response => response.status === 200 })) {
      const rows = employees.json('data.employees')
      const correct = Array.isArray(rows) && rows.length > 0 && rows.every(row => row.company_id === account.company_id)
      wrongTenant.add(!correct)
      if (!correct) fail('Employee listing did not contain only the expected synthetic company.')
    } else if (employees.status === 401) {
      authenticated = false
    }
    for (const route of ['/attendance-records', '/leave-requests', '/payroll-periods']) {
      const response = http.get(`${baseUrl}/api${route}`, { headers, redirects: 0 })
      check(response, { [`${route} loaded`]: value => value.status === 200 })
    }
  })
  sleep(5)
}
