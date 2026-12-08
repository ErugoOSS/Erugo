import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { createSessionRefresher, createTusSessionGuard } from '../../resources/js/lib/sessionRefresh.js'

// Exercise the actual uploader options without browser or npm dependencies.
// This models XHR's append-on-repeat setRequestHeader semantics, not a
// replacement-style header map (which would conceal the r2 regression).
const source = readFileSync(process.env.ERUGO_API_JS || new URL('../../resources/js/api.js', import.meta.url), 'utf8')
const extract = (start, end) => source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start)))
function session() {
  return {
    loggedIn: true, guest: true, userId: 7, jwt: 'guest-token', jwtExpires: new Date(Date.now() + 3600000),
    authSuccess(data) { Object.assign(this, data, {jwtExpires: new Date(data.jwtExpires * 1000)}) },
    setMultiple(data) { Object.assign(this, data) }
  }
}
const newAuth = (jwt = 'renewed-token', userId = 7) => ({ loggedIn: true, guest: true, userId, jwt, jwtExpires: Math.floor(Date.now()/1000) + 3600 })
class Request {
  constructor(method = 'POST') { this.method = method; this.wire = {}; this.headers = {} }
  setHeader(name, value) { this.wire[name] = this.wire[name] ? `${this.wire[name]}, ${value}` : value; this.headers[name] = value }
  getHeader(name) { return this.headers[name] }
  getMethod() { return this.method }
}
function uploader(store, refreshSession, size = 68, options = {}) {
  const tus = { Upload: class { constructor(file, opts) { this.options = opts } findPreviousUploads() { return Promise.resolve([]) } start() {} }, DefaultHttpStack: class {}, defaultOptions: { onShouldRetry: () => false } }
  const factory = new Function('store', 'refreshSession', 'createTusSessionGuard', 'tus', 'getTusdUrl', 'PARALLEL_UPLOAD_MIN_FILE_SIZE', 'MAX_UPLOAD_CONNECTIONS', 'uploadParallelConnections', 'window', 'refresh',
    extract('export const uploadFileWithTus =', '/**\n * Clear a stale tus fingerprint').replace('export const', 'const') + '\nreturn uploadFileWithTus;')
  const upload = factory(store, refreshSession, createTusSessionGuard, tus, () => 'http://erugo.test/files/', 256*1024*1024, 8, 4, {location:{protocol:'http:',host:'erugo.test'}}, async () => newAuth())
  return upload({name:'test.txt',size,type:'text/plain'}, () => {}, () => {}, () => {}, {}, options).options
}
async function request(opts, method = 'POST') {
  const req = new Request(method)
  for (const [k,v] of Object.entries(opts.headers || {})) req.setHeader(k,v)
  await opts.onBeforeRequest(req)
  return req
}
function rejection(req, status, body = '') { return {originalRequest:req, originalResponse:{getStatus:()=>status,getBody:()=>body}} }
test('exactly one Bearer header on 68-byte guest upload', async () => {
  const store = session()
  const opts = uploader(store, createSessionRefresher(store, async () => newAuth()))
  for (const method of ['POST','PATCH','HEAD','DELETE']) assert.equal((await request(opts, method)).wire.Authorization, 'Bearer guest-token')
})
test('expired token is refreshed once across concurrent requests', async () => {
  const store = session(); store.jwtExpires = new Date(0); let calls = 0
  const refresh = createSessionRefresher(store, async () => { calls++; return newAuth() })
  const opts = uploader(store, refresh, 300*1024*1024)
  assert.equal(opts.parallelUploads, 4)
  const requests = await Promise.all(Array.from({length:4},()=>request(opts)))
  assert.equal(calls,1); assert.equal(store.jwt,'renewed-token')
  for (const req of requests) assert.equal(req.wire.Authorization,'Bearer renewed-token')
})
test('legacy hook 500/401 is recovered with a fresh token, only once', async () => {
  const store = session(); let calls = 0
  const opts = uploader(store, createSessionRefresher(store,async()=>{calls++;return newAuth()}))
  const body = 'ERR_INTERNAL_SERVER_ERROR: unexpected response code from hook endpoint (401)'
  assert.equal(opts.onShouldRetry(rejection(await request(opts),500,body),0,opts),true)
  const replacement = await request(opts)
  assert.equal(replacement.wire.Authorization,'Bearer renewed-token')
  assert.equal(opts.onShouldRetry(rejection(replacement,500,body),1,opts),false)
  assert.equal(calls,1)
})
test('rate-limited reverse share remains single-connection', async () => {
  const store = session()
  const opts = uploader(store,createSessionRefresher(store,async()=>newAuth()),300*1024*1024,{uploadSpeedLimitKbps:5000})
  assert.equal(opts.parallelUploads,1); assert.equal(opts.chunkSize,156250)
  assert.equal((await request(opts,'PATCH')).wire.Authorization,'Bearer guest-token')
})
test('wrong account and failed refresh cannot send a stale or unrelated JWT', async () => {
  const store = session(); store.jwtExpires = new Date(0)
  for(const refresh of [async()=>newAuth('other',8),async()=>{throw new Error('cookie expired')}]) {
    const opts = uploader(store,createSessionRefresher(store,refresh)); const req = new Request()
    await assert.rejects(opts.onBeforeRequest(req)); assert.equal(req.wire.Authorization,undefined); assert.equal(store.jwt,'guest-token')
  }
  const opts = uploader(store,createSessionRefresher(store,async()=>newAuth())); store.userId = 8
  await assert.rejects(request(opts),/session changed/i)
})
test('permission/size errors are not retried as authentication errors', async () => {
  const store = session(); const opts = uploader(store, createSessionRefresher(store,async()=>newAuth())); const req = await request(opts)
  for(const [status,body] of [[403,'Forbidden'],[413,'Too large'],[500,'unexpected response code from hook endpoint (413)']]) assert.equal(opts.onShouldRetry(rejection(req,status,body),0,opts),false)
})
test('API 401 refresh persists new JWT for following tus requests', async () => {
  const store = session(); const refresh = createSessionRefresher(store,async()=>newAuth()); const sent=[]
  const fetch = async (url,options)=>{sent.push(options.headers.Authorization);return sent.length===1 ? {ok:false,status:401,clone:()=>({json:async()=>({message:'Unauthenticated'})})} : {ok:true,status:200}}
  const api = new Function('store','refreshSession','addAuthHeader','fetch',extract('const fetchWithAuth =','// Auth Methods')+'\nreturn fetchWithAuth;')(store,refresh,()=>({Authorization:`Bearer ${store.jwt}`}),fetch)
  assert.equal((await api('/api/users/me')).ok,true)
  assert.deepEqual(sent,['Bearer guest-token','Bearer renewed-token']); assert.equal(store.jwt,'renewed-token')
  assert.equal((await request(uploader(store,refresh))).wire.Authorization,'Bearer renewed-token')
})

test('guest invitation bootstrap does not refresh the previous account', async () => {
  const auth = readFileSync(new URL('../../resources/js/components/auth.vue',import.meta.url),'utf8')
  const mount = auth.slice(auth.indexOf('onMounted(async () => {'),auth.indexOf('const attemptLogin ='))
  const calls = []; let mounted
  const store = session(); store.loggedIn = false; store.authPending = true
  store.finishAuthCheck = () => { store.authPending = false; calls.push('finished') }
  const accept = async token => { assert.equal(token,'invitation'); calls.push('accept'); assert.equal(store.loggedIn,false); return newAuth() }
  const deps = {onMounted: fn=>{mounted=fn}, domData:()=>({}), window:{location:{search:'?invite_token=invitation',pathname:'/'},history:{replaceState:()=>calls.push('url-cleared')}}, document:{title:'Erugo'}, sessionStorage:{removeItem:()=>{},getItem:()=>null,setItem:()=>{}}, reverseShareToken:{value:''}, pendingInviteId:{},hasInviteIdPending:{},store, acceptReverseShareInvite:accept, attemptRefresh:()=>calls.push('old-refresh'), stopPasskeyAutofill:()=>{},startPasskeyAutofill:()=>calls.push('autofill'),toast:{success:()=>{},error:()=>assert.fail('unexpected guest auth error')},t:{value:s=>s},getAvailableAuthProviders:async()=>[],authProviders:{},authProvidersLoaded:{},getRegistrationSettings:async()=>({}),selfRegistrationEnabled:{}}
  new Function(...Object.keys(deps),mount)(...Object.values(deps))
  await mounted()
  assert.deepEqual(calls,['accept','url-cleared','finished','autofill'])
  assert.equal(store.jwt,'renewed-token'); assert.equal(store.guest,true); assert.equal(store.authPending,false)
})

test('a refresh returning the already rejected token cannot resend it', async () => {
  const store = session()
  const opts = uploader(store,createSessionRefresher(store,async()=>newAuth('guest-token')))
  assert.equal(opts.onShouldRetry(rejection(await request(opts),401),0,opts),true)
  const req = new Request()
  await assert.rejects(opts.onBeforeRequest(req),/could not be renewed/)
  assert.equal(req.wire.Authorization,undefined)
})
