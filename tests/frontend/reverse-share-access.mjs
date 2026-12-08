import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const source = readFileSync(new URL('../../resources/js/components/downloader.vue', import.meta.url), 'utf8')
const api = readFileSync(new URL('../../resources/js/api.js', import.meta.url), 'utf8')
const app = readFileSync(new URL('../../resources/js/App.vue', import.meta.url), 'utf8')
const slice = (s, a, b) => s.slice(s.indexOf(a), s.indexOf(b, s.indexOf(a)))
const flush = () => new Promise(resolve => setImmediate(resolve))
const found = {name: 'Reverse share', files: [{name:'guest.txt'}]}
const missing = () => { throw new Error('Share not found') }

// Evaluate the actual downloader's lookup, unlock and session watcher using
// lightweight ref/watch fixtures. This does not substitute for browser E2E.
function view(getShare, initial = {}) {
  const store = { authPending: false, loggedIn: false, userId: null, ...initial }
  const ref = value => ({value})
  const doc = {title: 'Erugo – Download Share'}
  const props = {downloadShareCode: 'test-share'}
  const refs = {share:ref(null),shareExpired:ref(false),downloadLimitReached:ref(false),shareNotFound:ref(false),shareLoadError:ref(false),currentPath:ref(''),selectedIds:ref(new Set()),previewFile:ref(null),previewLoading:ref(false),failedThumbs:ref(new Set())}
  let notify
  const watch = (getter, handler, options) => { notify = () => handler(getter()); if (options.immediate) notify() }
  const bindings = {ref, store, document:doc, props, getShare, watch, onUnmounted:()=>{}, t:{value:x=>x}, toast:{error:()=>{}}, ...refs}
  const module = new Function(...Object.keys(bindings), 'let shareRequestId = 0;\n' +
    slice(source,'const showShare =','const splitFullName') + slice(source,"const password = ref('')",'// ── Downloading') +
    slice(source,'const resetShareView =','onUnmounted(() => window.removeEventListener') + '\nreturn {fetchShare, unlockShare, password, error, unlocking};')(...Object.values(bindings))
  return { ...refs, ...module, store, doc, change(next) {Object.assign(store,next);notify()} }
}

test('new private share tab waits for pending session restoration', async () => {
  let calls = 0
  const v = view(async () => {calls++;return found}, {authPending:true})
  await flush(); assert.equal(calls,0)
  v.change({authPending:false,loggedIn:true,userId:7});await flush()
  assert.equal(calls,1);assert.equal(v.share.value,found);assert.equal(v.shareNotFound.value,false)
})
test('a stale or absent cookie yields a retryable 404, then sign-in reopens the same share', async () => {
  let cookie = false
  const v = view(async () => cookie ? found : missing())
  await flush();assert.equal(v.shareNotFound.value,true)
  cookie = true;v.change({loggedIn:true,userId:7});await flush()
  assert.equal(v.shareNotFound.value,false);assert.equal(v.share.value,found)
})
test('an old 404 arriving after restored login cannot hide the successfully loaded share', async () => {
  let rejectOld;let calls=0
  const v = view(() => ++calls===1 ? new Promise((_,reject)=>{rejectOld=reject}) : Promise.resolve(found))
  v.change({loggedIn:true,userId:7});await flush()
  rejectOld(new Error('Share not found'));await flush()
  assert.equal(v.shareNotFound.value,false);assert.equal(v.share.value,found)
})
test('a delayed response after logout cannot reveal the old private share', async () => {
  let completeOld;let calls=0
  const v = view(async () => ++calls===1 ? new Promise(resolve=>{completeOld=resolve}) : missing(),{loggedIn:true,userId:7})
  v.change({loggedIn:false});await flush();completeOld(found);await flush()
  assert.equal(v.share.value,null);assert.equal(v.shareNotFound.value,true)
})
test('logout clears already loaded private details, password, title and preview', async () => {
  let logged=true
  const v=view(async()=>logged?found:missing(),{loggedIn:true,userId:7})
  await flush();v.password.value='secret';v.previewFile.value=found.files[0];v.selectedIds.value=new Set([1]);v.currentPath.value='folder'
  logged=false;v.change({loggedIn:false});await flush()
  assert.equal(v.share.value,null);assert.equal(v.password.value,'');assert.equal(v.previewFile.value,null)
  assert.equal(v.doc.title,'Erugo – Download Share');assert.equal(v.selectedIds.value.size,0);assert.equal(v.currentPath.value,'')
})
test('public shares remain accessible without authentication; expired shares keep their own message', async () => {
  const publicView=view(async()=>found);await flush();assert.equal(publicView.share.value,found)
  const expiredView=view(async()=>{throw new Error('Share expired')});await flush();assert.equal(expiredView.shareExpired.value,true)
})
test('wrong share password stays separate from account sign-in', async () => {
  const locked={locked:true};const v=view(async(id,password)=>password==='correct'?found:password?(()=>{throw new Error('Invalid password')})():locked)
  await flush();assert.equal(v.share.value,locked);v.password.value='wrong';await v.unlockShare()
  assert.equal(v.error.value,'share.download.invalid_password');assert.equal(v.share.value,locked)
  v.password.value='correct';await v.unlockShare();assert.equal(v.share.value,found)
})
test('failed lookup can be retried and uses same-origin cookies without a cached 404', async () => {
  let fail=true;const v=view(async()=>{if(fail)throw new Error('network');return found});await flush();assert.equal(v.shareLoadError.value,true)
  fail=false;await v.fetchShare();assert.equal(v.shareLoadError.value,false);assert.equal(v.share.value,found)
  let options;const getShare=new Function('apiUrl','addJsonHeader','fetch',slice(api,'export const getShare =','// Theme Methods').replace('export const','const')+'\nreturn getShare;')('',()=>({}),async(url,opts)=>{options=opts;return {ok:true,json:async()=>({data:{share:found}})}})
  assert.equal(await getShare('test','password'),found);assert.equal(options.credentials,'same-origin');assert.equal(options.cache,'no-store');assert.equal(options.headers['X-Share-Password'],'password')
})
test('not-found screen offers sign-in on the same share URL',()=>{
  assert.match(source,/emit\('sign-in'\)/);assert.match(app,/@sign-in="requestDownloadSignIn"/);assert.match(app,/v-show="!showingDownloadSignIn"/)
})
