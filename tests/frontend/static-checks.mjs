// Frontend regression checks that need no browser: node tests/frontend/static-checks.mjs
import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'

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

// 8. Share links start with the admin's share link address when one is set (#212).
const { shareLinkBase, setShareLinkBase, isValidShareLinkBase } = await import('../../resources/js/lib/shareLinkBase.js')
if (shareLinkBase('http://192.0.2.10:9998') !== 'http://192.0.2.10:9998') fail('share links change with no share link address set')
setShareLinkBase('https://files.example.com/')
if (shareLinkBase('http://192.0.2.10:9998') !== 'https://files.example.com') fail('share links ignore the share link address')
setShareLinkBase('')
if (shareLinkBase('http://192.0.2.10:9998') !== 'http://192.0.2.10:9998') fail('an emptied share link address is still used')
for (const ok of ['', 'https://files.example.com', 'https://files.example.com/', 'http://192.0.2.10:8080/', 'http://[2001:db8::1]:8080']) {
  if (!isValidShareLinkBase(ok)) fail(`share link address ${JSON.stringify(ok)} is rejected`)
}
for (const bad of ['files.example.com', 'ftp://example.com', 'javascript:alert(1)', 'https://example.com/?a=1', 'https://example.com/#x', 'https://user:pw@example.com', 'https://exa mple.com', 'https://bücher.example', 'https://files_box.lan', 'https://' + 'a.'.repeat(124) + 'example.com', 'https://example.com/files', 'https://example.com/files/', 'https://files.example.com//', 'https://files.example.com/.', 'https://example.com\\files', 'https://files$.example.com', 'https://a..b.example.com', 'https://@files.example.com', 'https://-files.example.com', 'http://192.0.2.10:99999']) {
  if (isValidShareLinkBase(bad)) fail(`share link address ${JSON.stringify(bad)} is accepted`)
}
for (const file of ['resources/js/components/settings/myShares.vue', 'resources/js/components/settings/allShares.vue', 'resources/js/components/layout/sideShares.vue']) {
  if (/window\.location\.origin\}\/shares\//.test(readFileSync(file, 'utf8'))) fail(`${file} builds share links without the share link address`)
}
if (!/[sS]hareLinkBase\(/.test(readFileSync('resources/js/components/uploader.vue', 'utf8'))) fail('uploader.vue ignores the share link address')
for (const file of ['resources/js/components/settings/myShares.vue', 'resources/js/components/settings/allShares.vue']) {
  if (/:href="`\/shares\//.test(readFileSync(file, 'utf8'))) fail(`${file} links to a share without the share link address`)
}

console.log(failed ? `${failed} failure(s)` : 'all frontend static checks passed')
process.exit(failed ? 1 : 0)
