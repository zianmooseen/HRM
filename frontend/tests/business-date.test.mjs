import assert from 'node:assert/strict'
import test from 'node:test'
import { businessDate } from '../app/utils/business-date.ts'

for (const [instant, timezone, expected] of [
  ['2026-12-31T19:59:59Z', 'Asia/Dubai', '2026-12-31'],
  ['2026-12-31T20:00:00Z', 'Asia/Dubai', '2027-01-01'],
  ['2028-02-28T20:00:00Z', 'Asia/Dubai', '2028-02-29'],
  ['2028-02-29T20:00:00Z', 'Asia/Dubai', '2028-03-01'],
  ['2026-07-01T02:00:00Z', 'America/New_York', '2026-06-30'],
  ['2026-03-08T07:00:00Z', 'America/New_York', '2026-03-08'],
  ['2026-12-31T20:30:00Z', 'UTC', '2026-12-31'],
  ['2026-12-31T20:30:00Z', undefined, '2027-01-01'],
  ['2026-12-31T20:30:00Z', null, '2027-01-01'],
  ['2026-12-31T20:30:00Z', 'Not/A_Timezone', '2027-01-01'],
]) {
  test(`${instant} in ${timezone ?? 'missing timezone'} produces ${expected}`, () => {
    assert.equal(businessDate(new Date(instant), timezone), expected)
  })
}
