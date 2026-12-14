import { ref } from 'vue'

// The visitor menu uses native names. Administrators see translated names.
export const languages = [
  { code: 'en', name: 'English', label: 'english', flag: 'gb' },
  { code: 'de', name: 'Deutsch', label: 'german', flag: 'de' },
  { code: 'fr', name: 'Français', label: 'french', flag: 'fr' },
  { code: 'it', name: 'Italiano', label: 'italian', flag: 'it' },
  { code: 'nl', name: 'Nederlands', label: 'dutch', flag: 'nl' },
  { code: 'pt', name: 'Português (Portugal)', label: 'portuguese', flag: 'pt' },
  { code: 'pt-BR', name: 'Português (Brasil)', label: 'portuguese_brazil', flag: 'br' },
  { code: 'es', name: 'Español', label: 'spanish', flag: 'es' },
  { code: 'eu', name: 'Euskara', label: 'basque', flag: 'es-pv' }
]

export function languageOptions(preferred, configured) {
  const supported = code => languages.some(language => language.code === code)
  return {
    language: [preferred, configured].find(supported) || 'en',
    fallbackLanguage: 'en'
  }
}

// Date and size formatters also follow in-page language changes. Intl uses
// Brazilian Portuguese for bare 'pt', which here means Portugal.
export const formatLocale = ref('en-GB')

export function localeFor(code, browserLocale) {
  if (code === 'pt') return 'pt-PT'
  if (browserLocale?.split('-')[0] === code) return browserLocale
  return code === 'en' ? 'en-GB' : code
}

// EmailTemplatesController returns the unversioned template name, e.g.
// reverseShareInviteMail, whose translation key is "Reverse Share Invite".
export function emailTemplateKey(name) {
  return name.replace(/mail$/i, '')
    .replace(/_/g, ' ')
    .replace(/([a-z])([A-Z])/g, '$1 $2')
    .replace(/\b\w/g, char => char.toUpperCase())
}
