// Frontend regression checks that need no browser: node tests/frontend/static-checks.mjs
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { checkTranslationKeys } from './translations.mjs'

let failed = 0
const fail = (msg) => { console.log('FAIL  ' + msg); failed++ }

// 1. A component that calls DOMPurify in its template must import it: in
//    <script setup>, a missing import is `undefined` at render time and the
//    whole page stops rendering ("Cannot read properties of undefined (reading 'sanitize')").
const walk = (dir) => readdirSync(dir).flatMap((f) => {
  const p = join(dir, f)
  return statSync(p).isDirectory() ? walk(p) : [p]
})
for (const file of walk('resources/js').filter((f) => f.endsWith('.vue') || f.endsWith('.js'))) {
  const src = readFileSync(file, 'utf8')
  checkTranslationKeys(file, src)
  if (/DOMPurify\./.test(src) && !/import\s+DOMPurify\s+from\s+['"]dompurify['"]/.test(src)) {
    fail(`${file} uses DOMPurify without importing it`)
  }
}

// 2. Incomplete themes (older versions, hand-edited) must not throw.
const set = []
globalThis.document = { querySelector: () => ({ style: { setProperty: (n, v) => set.push([n, v]) } }) }
const { default: injectThemeVariables } = await import('../../resources/js/lib/injectThemeVariables.js')
try {
  injectThemeVariables('body', { links: { default: '#123456' }, panel: { item: { hover: {} } }, buttons: {}, dimensions: {} })
  if (!set.some(([n, v]) => n === '--link-color' && v === '#123456')) fail('theme values are not applied')
  if (set.some(([, v]) => v === undefined)) fail('undefined theme values are applied')
} catch (e) {
  fail('incomplete theme throws: ' + e.message)
} finally {
  delete globalThis.document
}

// 3. Saving settings must not turn empty values into the text "null".
const { settingsToEntries } = await import('../../resources/js/lib/settingsPayload.js')
const entries = Object.fromEntries(settingsToEntries({
  empty: null,
  missing: undefined,
  text: 'hello',
  number: 25,
  flag: false,
  list: ['a', 'b'],
  obj: { a: 1 }
}).map(({ key, value }) => [key, value]))
const expected = { empty: '', missing: '', text: 'hello', number: '25', flag: 'false', list: 'a,b', obj: '{"a":1}' }
for (const [key, value] of Object.entries(expected)) {
  if (entries[key] !== value) fail(`settingsToEntries sends ${key} as ${JSON.stringify(entries[key])}, expected ${JSON.stringify(value)}`)
}

// 7. Translations carry no invisible zero-width characters, and a failed logo
//    upload has its own messages, not the favicon's "1MB" one (#296).
for (const file of readdirSync('resources/js/i18n').filter((f) => f.endsWith('.json'))) {
  const text = readFileSync(join('resources/js/i18n', file), 'utf8')
  const count = (text.match(/[\u200B-\u200D\u2060\uFEFF]/g) || []).length
  if (count) fail(`${file} contains ${count} zero-width character(s)`)
}
const en = JSON.parse(readFileSync('resources/js/i18n/en.json', 'utf8'))
for (const code of ['file_too_large', 'invalid_file_type', 'invalid_image']) {
  if (!en.settings?.branding?.errors?.logo?.[code]) fail(`en.json has no settings.branding.errors.logo.${code}`)
}
const { brandingErrorKey } = await import('../../resources/js/lib/brandingErrorKey.js')
for (const [error, key] of [
  [{ code: 'file_too_large', upload: 'logo' }, 'settings.branding.errors.logo.file_too_large'],
  [{ code: 'file_too_large' }, 'settings.branding.errors.file_too_large'],
  [{}, 'settings.branding.failed_to_save_settings']
]) {
  if (brandingErrorKey(error) !== key) fail(`brandingErrorKey(${JSON.stringify(error)}) is ${brandingErrorKey(error)}, expected ${key}`)
}

// 8. Background slideshow: random first image (#185), and 0 means off (#172).
const { randomIndex, slideshowDelayMs } = await import('../../resources/js/lib/backgroundSlideshow.js')
if (randomIndex(5, () => 0.99) !== 4 || randomIndex(5, () => 0) !== 0 || randomIndex(0) !== 0) fail('randomIndex picks outside the list')
for (const [value, expected] of [[0, null], ['0', null], ['', null], [null, null], [-5, null], [30, 30000], ['180', 180000], [2592000, 2147483647]]) {
  if (slideshowDelayMs(value) !== expected) fail(`slideshowDelayMs(${JSON.stringify(value)}) is ${slideshowDelayMs(value)}, expected ${expected}`)
}
const backgroundSrc = readFileSync('resources/js/components/layout/background.vue', 'utf8')
if (/setInterval\([^)]*\*\s*1000/.test(backgroundSrc)) fail('background.vue passes the raw setting to setInterval')
if (!/randomIndex\(data\.files\.length\)/.test(backgroundSrc)) fail('background.vue does not pick a random first background')

// 9. Permanent removal needs the exact phrase, even when submitted from
// the keyboard. A fresh dialog must never reuse a previous confirmation.
const { useConfirmDialog } = await import('../../resources/js/composables/useConfirmDialog.js')
const dialog = useConfirmDialog()
const typed = dialog.show({ requiredText: 'DELETE' })
for (const input of ['', 'delete', 'Delete', 'DELETE ', ' DELETE']) {
  dialog.enteredText.value = input
  dialog.confirm()
  if (dialog.canConfirm.value || !dialog.isActive.value) fail(`accepted invalid confirmation ${JSON.stringify(input)}`)
}
dialog.enteredText.value = 'DELETE'
dialog.confirm()
if ((await typed) !== 'DELETE') fail('did not return the typed confirmation')
const reopened = dialog.show({ requiredText: 'DELETE' })
if (dialog.enteredText.value || dialog.canConfirm.value) fail('reused a previous typed confirmation')
dialog.cancel()
if ((await reopened) !== false) fail('cancel did not reject the confirmation')
const ordinary = dialog.show()
dialog.confirm()
if ((await ordinary) !== true) fail('ordinary confirmation no longer returns true')

// 10. All three share views use the same search and availability rules.
const { matchingShareRows, shareStatus, shareTitle, shareLabel } = await import('../../resources/js/lib/shareList.js')
const share = {
  name: 'Trip', long_id: 'mountain-sunset', user_name: 'Sam', user_email: 'sam@example.org',
  files: [{ name: 'map.png', size: '40' }, { name: 'document.txt', original_name: 'Tickets.txt', size: 25 }],
  download_count: 9, download_limit: '10'
}
const [result] = matchingShareRows([share], '  TICKETS ')
if (result?.match !== 'Tickets.txt' || result?.size !== 65) fail('missing filename match or incorrect file total')
if (matchingShareRows([share], 'sunset')[0]?.match !== share.long_id) fail('hidden link match missing')
if (matchingShareRows([share], 'SAM').length || !matchingShareRows([share], 'example.org', true).length) fail('owner search is not scoped to All Shares')
if (!shareLabel(share).includes(share.user_email)) fail('owner missing from admin confirmation')
if (shareTitle({ ...share, name: '', files: [share.files[1]] }) !== 'Tickets.txt') fail('unnamed share lost its filename')
const reached = { ...share, download_count: 10 }
if (shareStatus(share) !== 'active' || shareStatus(reached) !== 'limit_reached') fail('incorrect download limit boundary')
if (shareStatus({ ...reached, download_limit: null }) !== 'active') fail('unlimited share blocked')
if (shareStatus({ ...reached, expired: true }) !== 'expired') fail('expiry should take precedence over download limits')
if (shareStatus({ ...reached, expired: true, deleted: true }) !== 'deleted') fail('deleted share counted as expired')

// 11. Filter the directory by the same roles that appear in each row. An edit
// must not alter the row before Save or send unrelated account flags back.
const { matchingUsers, normalizeUser, userDraft, userRole } = await import('../../resources/js/lib/userList.js')
const accounts = [
  { id: 1, name: 'Sam Lee', email: 'admin@example.org', admin: '1', active: 1 },
  { id: 10, name: 'Sam Grey', email: 'sam@example.org', admin: '0', active: '0', must_change_password: true },
  { id: 11, name: 'Alex', is_restricted: true },
  { id: 12, name: 'Robin', is_guest: 1 }
].map(normalizeUser)
if (accounts.map(userRole).join() !== 'admin,user,restricted,guest') fail('incorrect account type')
if (accounts[1].active || !accounts[0].active) fail('incorrect activation status')
if (matchingUsers(accounts, 'all', ' #1 ').length !== 1) fail('user ID search is not exact')
if (matchingUsers(accounts, 'user', ' SAM ')[0]?.id !== 10) fail('search ignored the account type')
if (matchingUsers(accounts, 'admin', 'admin@EXAMPLE')[0]?.id !== 1) fail('user email search is not case insensitive')
const draft = userDraft(accounts[1])
draft.name = 'Draft'
draft.admin = true
if (accounts[1].name !== 'Sam Grey' || accounts[1].admin) fail('editing mutated the displayed user')
if ('must_change_password' in draft || 'active' in draft) fail('edit includes unrelated account flags')
if (userDraft().admin) fail('new accounts should not default to admin')

// 12. Editing the proxy pills must keep the existing settings format and order.
const { listItems, updateList } = await import('../../resources/js/lib/settingsList.js')
const proxies = '127.0.0.1,::1,10.0.0.0/8'
if (listItems(null).length || listItems(' 127.0.0.1, ::1,,10.0.0.0/8, ').join(',') !== proxies) fail('proxy list parsing')
if (updateList(proxies, '::1, 2001:db8::/32\r\n192.0.2.1,192.0.2.1') !== proxies + ',2001:db8::/32,192.0.2.1') fail('pasted proxies were split or duplicated')
if (updateList(proxies, '::2', '::1') !== '127.0.0.1,::2,10.0.0.0/8') fail('editing a proxy changed the list order')
if (updateList(proxies, '', '::1') !== '127.0.0.1,10.0.0.0/8' || updateList('::1', '', '::1') !== '') fail('proxy removal')
if (updateList('', '*') !== '*') fail('existing wildcard format lost')

// 13. A folder called "files" and two files with the same name can coexist.
// Removing a standalone file must keep the other standalone file.
const { filesByDirectory, withoutFile } = await import('../../resources/js/lib/uploadBasket.js')
const loose = { name: 'map.png' }
const another = { name: 'tickets.txt' }
const nested = { name: 'map.png', path: 'files/trip', fullPath: 'files/trip/map.png' }
const basket = [loose, another, nested]
const tree = filesByDirectory(basket)
if (tree.files.length !== 2 || tree.directories.files?.directories.trip?.files[0] !== nested) fail('upload directory grouping')
const remaining = withoutFile(basket, tree.files[0])
if (remaining.length !== 2 || remaining[0] !== another || remaining[1] !== nested) fail('removing a file also removed other uploads')

// 14. Pages load no styles, fonts or scripts from other servers (issue #233):
// every visitor's IP would otherwise go to Google or the CDN.
{
  const external = /<link[^>]+href=["']https?:\/\/|<script[^>]+src=["']https?:\/\/|@import\s+url\(["']?https?:\/\//i
  const scan = (dir, exts) => {
    for (const name of readdirSync(dir)) {
      const path = join(dir, name)
      if (statSync(path).isDirectory()) { scan(path, exts); continue }
      if (!exts.some((e) => name.endsWith(e))) continue
      if (external.test(readFileSync(path, 'utf8'))) fail(`${path} loads an asset from another server`)
    }
  }
  scan('resources/views', ['.blade.php'])
  scan('resources/js', ['.scss', '.css', '.vue'])
  // The checkbox tick is a Material Icons ligature, so the font has to come
  // with the app now that it no longer comes from Google, and with
  // font-display: block like Google's, or a ticked box shows the word "check"
  // until the font has loaded.
  const iconFace = readFileSync('resources/js/style.scss', 'utf8')
    .match(/@font-face\s*\{[^}]*font-family:\s*["']Material Icons["'][^}]*\}/)
  if (!iconFace || !/url\(["']?@fontsource\/material-icons\//.test(iconFace[0])) {
    fail('style.scss does not bundle Material Icons, which the checkbox tick (styles/_inputs.scss) needs')
  } else if (!/font-display:\s*block/.test(iconFace[0])) {
    fail('Material Icons is not loaded with font-display: block (a ticked checkbox shows "check" while it loads)')
  }
}

console.log(failed ? `${failed} failure(s)` : 'all frontend static checks passed')
process.exit(failed ? 1 : 0)
