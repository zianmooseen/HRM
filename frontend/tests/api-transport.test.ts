import assert from 'node:assert/strict'
import test from 'node:test'
import { apiRequestHeaders, readApiResponse, readXsrfCookie } from '../app/utils/api-transport.ts'

test('readXsrfCookie decodes values containing equals signs and ignores invalid encoding', () => {
  assert.equal(readXsrfCookie('foo=bar; XSRF-TOKEN=abc%3D123%3D%3D; other=1'), 'abc=123==')
  assert.equal(readXsrfCookie('XSRF-TOKEN=%E0%A4%A'), null)
  assert.equal(readXsrfCookie('session=only'), null)
})

test('apiRequestHeaders merges Headers instances, tuples, and plain objects without dropping defaults', () => {
  const merged = apiRequestHeaders(
    { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': 'tok' },
    new Headers({ 'X-Custom': '1' }),
  )
  assert.equal(merged.get('accept'), 'application/json')
  assert.equal(merged.get('content-type'), 'application/json')
  assert.equal(merged.get('x-xsrf-token'), 'tok')
  assert.equal(merged.get('x-custom'), '1')

  const tupleMerged = apiRequestHeaders(
    { Accept: 'application/json' },
    [['X-Trace', 'abc']],
  )
  assert.equal(tupleMerged.get('accept'), 'application/json')
  assert.equal(tupleMerged.get('x-trace'), 'abc')
})

test('readApiResponse handles 204, valid JSON, malformed JSON, and HTML gateway errors', async () => {
  const noContent = await readApiResponse(new Response(null, { status: 204 }))
  assert.deepEqual(noContent, { success: true, message: '', data: undefined })

  const ok = await readApiResponse<{ id: number }>(new Response(
    JSON.stringify({ success: true, message: 'OK', data: { id: 7 } }),
    { status: 200, headers: { 'Content-Type': 'application/json; charset=utf-8' } },
  ))
  assert.equal(ok.success, true)
  if (ok.success) assert.equal(ok.data.id, 7)

  const truncated = await readApiResponse(new Response('{"success":true', {
    status: 502,
    headers: { 'Content-Type': 'application/json' },
  }))
  assert.equal(truncated.success, false)
  assert.equal(truncated.message, 'Unexpected response (502).')

  const html419 = await readApiResponse(new Response('<html>expired</html>', {
    status: 419,
    headers: { 'Content-Type': 'text/html' },
  }))
  assert.deepEqual(html419, { success: false, message: 'Your session expired. Refresh the page and try again.' })

  const rateLimited = await readApiResponse(new Response('', { status: 429 }))
  assert.deepEqual(rateLimited, { success: false, message: 'Too many requests. Try again shortly.' })
})
