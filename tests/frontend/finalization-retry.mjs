import { readFileSync } from 'node:fs'
import { test } from 'node:test'
import assert from 'node:assert/strict'
import vm from 'node:vm'

const source = readFileSync('resources/js/api.js', 'utf8')
const helper = source.slice(source.indexOf('const fetchShareFinalization ='), source.indexOf('\nconst apiUrl = getApiUrl()\nconst toast ='))
const create = (results) => {
  const calls = []
  const store = { userId: 7, jwt: 'first', isLoggedIn: () => true }
  const context = vm.createContext({ store, Error, fetchWithAuth: async (url, opts) => { calls.push([url, opts]); return results.shift() } })
  const run = vm.runInContext(helper + '\nfetchShareFinalization', context)
  return { run, calls, store }
}
const reply = (status, data) => ({ status, ok: status < 300, json: async () => data, clone() { return this } })

test('retry uses exactly the completed upload IDs and current JWT without retransmission', async () => {
  const { run, calls, store } = create([reply(503, { code: 'ANTIVIRUS_PENDING', message: 'scan pending' }), reply(200, { data: { share: { id: 8 } } })])
  const payload = JSON.stringify({ uploadIds: ['completed-id'], name: 'share' })
  let retry, result
  try { await run('/finalize', { body: payload }, value => { result = value }) } catch (e) { retry = e.retryFinalization }
  assert.equal(typeof retry, 'function')
  store.jwt = 'refreshed'
  await retry()
  assert.equal(calls.length, 2)
  assert.equal(calls[0][1].body, calls[1][1].body)
  assert.equal(calls[1][1].headers.Authorization, 'Bearer refreshed')
  assert.equal(result.data.share.id, 8)
})

test('retry cannot replay a completed upload under a different account', async () => {
  const { run, calls, store } = create([reply(409, { code: 'UPLOAD_FINALIZATION_BUSY' })])
  let retry
  try { await run('/finalize', { body: '{}' }, () => {}) } catch (e) { retry = e.retryFinalization }
  store.userId = 99
  await assert.rejects(retry, /Session changed/)
  assert.equal(calls.length, 1)
})

test('ambiguous server failure is not automatically replayed', async () => {
  const { run, calls } = create([reply(500, { message: 'unknown failure' })])
  const response = await run('/finalize', { body: '{}' }, () => {})
  assert.equal(response.status, 500)
  assert.equal(calls.length, 1)
})
