import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'
import { Tolgee } from '@tolgee/vue'
import { FormatIcu } from '@tolgee/format-icu'
import { emailTemplateKey, formatLocale, languageOptions, languages, localeFor } from '../../resources/js/lib/languages.js'
import { niceFileSize } from '../../resources/js/utils.js'

// Tolgee accepts nested objects and keys containing periods in the same file.
function messages(tree, prefix = '', entries = new Map()) {
  for (const [name, value] of Object.entries(tree)) {
    const key = prefix + name
    if (typeof value === 'string') {
      assert(!entries.has(key), `Duplicate translation: ${key}`)
      entries.set(key, value)
    } else {
      messages(value, key + '.', entries)
    }
  }
  return entries
}

// A plural branch such as "one {day}" contains text, not a parameter called
// "day". Keep nested parameters in the branch, e.g. "other {{value} days}".
function parameters(message) {
  const text = message.replace(/(?:\b(?:zero|one|two|few|many|other)|=\d+)\s*\{/g, '')
  return [...new Set([...text.matchAll(/\{(\w+)\s*[,}]/g)].map(match => match[1]))].sort()
}

const dir = 'resources/js/i18n'
const files = readdirSync(dir).filter(name => name.endsWith('.json'))
assert.deepEqual(files.sort(), languages.map(({ code }) => code + '.json').sort())
const catalogs = Object.fromEntries(languages.map(({ code }) => [
  code, JSON.parse(readFileSync(`${dir}/${code}.json`, 'utf8'))
]))
const english = messages(catalogs.en)
const expected = new Map([...english].map(([key, value]) => [key, parameters(value)]))

// These names are derived at runtime, outside literal calls to $t.
for (const { label } of languages) assert(english.has(`settings.system.languages.${label}`), label)
for (const file of readdirSync('resources/views/emails')) {
  if (!file.endsWith('.twig') || file === 'layout.twig') continue
  const key = emailTemplateKey(file.replace(/(?:V\d+)?\.twig$/, ''))
  assert(english.has(key), `Missing email template title: ${key}`)
}

// A share in Erugo is a file share, not a stock or an allocation.
for (const [key, text] of messages(catalogs.de)) {
  if (/share/i.test(key)) assert.doesNotMatch(text, /\b(?:Aktien?|Aufteilung(en)?)\b/i, key)
}
assert.match(catalogs.de.settings.title.myShares, /Freigaben/)

for (const { code } of languages) {
  // Test each catalogue in isolation so English fallback can't hide a gap.
  const translated = messages(catalogs[code])
  const i18n = Tolgee().use(FormatIcu()).init({
    language: code,
    staticData: { [code]: catalogs[code] },
    onFormatError: (error, { key }) => assert.fail(`${code}.${key}: ${error}`),
    onTranslationMissing: ({ key }) => assert.fail(`Missing ${code}.${key}`)
  })
  await i18n.run()
  for (const [key, args] of expected) {
    const message = translated.get(key)
    assert(message?.trim(), `Missing or empty ${code}.${key}`)
    assert.deepEqual(parameters(message), args, `Parameters differ for ${code}.${key}`)
    for (const n of args.length ? [0, 1, 2] : [0]) {
      const params = Object.fromEntries(args.map(arg => [arg, n]))
      const output = i18n.t(key, params)
      assert(output.trim() && !/[{}]/.test(output), `Unformatted ${code}.${key}: ${output}`)
    }
  }
  i18n.stop()
  for (const key of translated.keys()) assert(english.has(key), `Missing English source for ${code}.${key}`)
}

// Exercise the same fallback as the app with an intentionally incomplete locale.
const probe = Tolgee().use(FormatIcu()).init({
  ...languageOptions('de', 'fr'),
  staticData: { en: catalogs.en, de: async () => ({ settings: { cancel: 'Abbrechen' } }), fr: async () => ({}) }
})
await probe.run()
assert.equal(probe.t('settings.cancel'), 'Abbrechen')
assert.equal(probe.t('share.files.count', { value: 1 }), '1 file')
assert.equal(probe.t('share.files.count', { value: 2 }), '2 files')
await probe.changeLanguage('fr')
assert.equal(probe.t('settings.cancel'), 'Cancel')
probe.stop()
assert.equal(languageOptions('unknown', 'pt-BR').language, 'pt-BR')
assert.equal(languageOptions('unknown', null).language, 'en')
assert.equal(localeFor('pt', 'pt-BR'), 'pt-PT')
assert.equal(localeFor('pt-BR', 'pt-PT'), 'pt-BR')
formatLocale.value = localeFor('de', 'en-US')
assert.match(niceFileSize(1536), /^1,50/)
formatLocale.value = localeFor('en', 'en-GB')
assert.match(niceFileSize(1536), /^1\.50/)

export function checkTranslationKeys(file, source) {
  // Catch literal calls that cannot fall back because English has no such key.
  for (const match of source.matchAll(/\bt(?:\.value)?\(\s*(['"`])(\w[\w .()'-]*)\1\s*[,)]/g)) {
    assert(english.has(match[2]), `${file}: missing English translation for ${match[2]}`)
  }
  if (file.endsWith('/settings/system.vue')) {
    for (const [, helper, id] of source.matchAll(/\b(field|label)\(['"]([\w.]+)['"]\)/g)) {
      const key = 'settings.system.' + id
      assert(english.has(key), `Missing settings label: ${key}`)
      if (helper === 'field') assert(english.has(key + '_description'), `Missing settings help: ${key}`)
    }
  }
}

console.log(`Checked ${english.size} translations in ${languages.length} languages and English fallback`)
