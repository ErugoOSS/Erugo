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

// 8. Pages load no styles, fonts or scripts from other servers (issue #233):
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

// 5. Erugo's own dialogs use Bootstrap's .modal-header, .modal-body and
// .modal-footer inside a .modal-box, not a .modal. Bootstrap reads their
// padding and borders from --bs-modal-* variables that it only sets on .modal,
// so .modal-box has to set every one of them (needs npm ci for Bootstrap's CSS).
{
  const bootstrap = readFileSync('node_modules/bootstrap/dist/css/bootstrap.css', 'utf8')
  const needed = new Set()
  for (const [, selectors, body] of bootstrap.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
    if (!selectors.split(',').some((s) => /^\.modal-(header|body|footer)(\s*>\s*\*)?$/.test(s.trim()))) continue
    for (const [, name] of body.matchAll(/var\((--bs-modal-[\w-]+)\)/g)) needed.add(name)
  }
  const box = readFileSync('resources/js/style.scss', 'utf8').match(/\n\.modal-box\s*\{([^}]*)\}/)
  const missing = [...needed].filter((name) => !box || !new RegExp(`${name}\\s*:`).test(box[1]))
  if (!needed.size) fail('found no --bs-modal-* variables in Bootstrap\'s .modal-header/.modal-body/.modal-footer rules')
  else if (missing.length) fail(`.modal-box in style.scss does not set ${missing.join(', ')} (the Clone, Extend and Add files dialogs lose their padding and dividers)`)
}

console.log(failed ? `${failed} failure(s)` : 'all frontend static checks passed')
process.exit(failed ? 1 : 0)
