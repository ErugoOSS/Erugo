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

// 8. The upload list shows whole file names and leaves cutting them to CSS (as #345 did for the download view, #247).
const directoryItemSrc = readFileSync('resources/js/components/directory-item.vue', 'utf8')
if (/niceFileName\(file\.name\)/.test(directoryItemSrc)) fail('directory-item.vue cuts file names to 15 characters')
if (!/\.name-head\s*\{[^}]*text-overflow:\s*ellipsis/.test(directoryItemSrc)) fail('directory-item.vue has no ellipsis for long names')
const { fileNameParts } = await import('../../resources/js/lib/fileNameParts.js')
const long = 'Concert - Magagnoli Brothers Live - 05 - Song Title Number 5.mp4'
const parts = fileNameParts(long)
// The space at the cut is kept as a no-break space; a plain one would vanish at the box edge.
if (parts.head !== 'Concert - Magagnoli Brothers Live - 05 - Song Title' || parts.tail !== ' Number 5.mp4') fail(`fileNameParts splits "${long}" into ${JSON.stringify(parts)}`)
const cut = 'Angebot_Kunde_Mustermann_2026-12-07_final_v3.pdf'
if (fileNameParts(cut).head + fileNameParts(cut).tail !== cut) fail(`fileNameParts loses characters of "${cut}"`)
if (fileNameParts('short.txt').tail !== '') fail('fileNameParts splits short names')
const emoji = '\u{1F600}'.repeat(30) + 'a.txt'
const emojiParts = fileNameParts(emoji)
if (emojiParts.head + emojiParts.tail !== emoji || /^[\uDC00-\uDFFF]/.test(emojiParts.tail)) fail('fileNameParts splits a character outside the BMP in half')
// Emoji sequences and combining accents stay whole: the cut would otherwise
// fall inside the family emoji and between "u" and its U+0308.
const family = '\u{1F468}‍\u{1F469}‍\u{1F467}'
const familyName = 'Familienfoto_Urlaub_Sommer_2026_' + family + 'abcdefghij'
if (!fileNameParts(familyName).tail.includes(family)) fail('fileNameParts cuts an emoji sequence apart')
const decomposed = 'Ueberweisungsbestaetigung_final_Büroabcdefghi'
if (/^̈/.test(fileNameParts(decomposed).tail)) fail('fileNameParts cuts a combining accent off its letter')
// Right-to-left names aren't split: two boxes would show the halves in the wrong order.
if (fileNameParts('דוח שנתי של החברה לשנת 2026 גרסה סופית.pdf').tail !== '') fail('fileNameParts splits a right-to-left name')

console.log(failed ? `${failed} failure(s)` : 'all frontend static checks passed')
process.exit(failed ? 1 : 0)
