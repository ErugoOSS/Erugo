<script setup>
// The captcha an administrator chose: ALTCHA (self-hosted), Cloudflare
// Turnstile or Google reCAPTCHA v2. Only the chosen one is loaded.
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { useTolgee } from '@tolgee/vue'
import { getApiUrl } from '../utils'
import { domData } from '../domData'
import { loadCaptchaScript } from '../lib/captchaScript'

const provider = domData().captcha_provider
const siteKey = domData()[`${provider}_site_key`]

const tolgee = useTolgee(['language'])
const language = (tolgee.value.getLanguage() || 'en').slice(0, 2)

const container = ref(null)
const altcha = ref(null)
const altchaReady = ref(false)
const challengeUrl = `${getApiUrl()}/api/captcha/challenge`
// Erugo language -> ALTCHA translation
const altchaLanguage = { de: 'de', fr: 'fr-fr', it: 'it', nl: 'nl', pt: 'pt-pt' }[language] ?? 'en'

let token = null
let api = null
let widgetId = null
let waiting = []
let gone = false
let markAltchaReady
const altchaLoaded = new Promise((resolve) => (markAltchaReady = resolve))

const setToken = (value) => {
  token = value || null
  if (token) {
    waiting.forEach((resolve) => resolve(token))
    waiting = []
  }
}

const loadAltcha = async () => {
  // "external" build + stylesheet: nothing is injected into the page, so a
  // Content-Security-Policy can stay strict. It bundles no solver, so the SHA
  // worker has to be registered.
  await Promise.all([import('altcha/external'), import('altcha/altcha.css')])
  const { default: ShaWorker } = await import('altcha/workers/sha?worker')
  globalThis.$altcha.algorithms.set('SHA-256', () => new ShaWorker())
  await Promise.all([
    import('altcha/i18n/de'),
    import('altcha/i18n/fr-fr'),
    import('altcha/i18n/it'),
    import('altcha/i18n/nl'),
    import('altcha/i18n/pt-pt')
  ]).catch(() => {})
  altchaReady.value = true
}

const loadExternal = async () => {
  api = await loadCaptchaScript(provider, language)
  if (gone) return
  widgetId = api.render(container.value, {
    sitekey: siteKey,
    callback: setToken,
    'expired-callback': () => setToken(null),
    'error-callback': () => setToken(null),
    ...(provider === 'turnstile' ? { language } : {})
  })
}

onMounted(() => {
  const load = provider === 'altcha' ? loadAltcha : loadExternal
  load().catch((error) => {
    console.error('Failed to load the captcha', error)
    markAltchaReady() // nothing left to wait for
  })
})

onBeforeUnmount(() => {
  gone = true
  markAltchaReady()
  waiting.forEach((resolve) => resolve(null))
  waiting = []
  if (widgetId !== null) api.remove?.(widgetId)
})

const onAltchaState = (event) => {
  const { state, payload } = event.detail || {}
  setToken(state === 'verified' ? payload : null)
}

const onAltchaMounted = (element) => {
  altcha.value = element
  if (element) markAltchaReady()
}

// The answer to send with a form, or null if the check isn't done. ALTCHA
// needs no action from the user, so it is solved here if it hasn't been.
const getToken = async () => {
  if (token || provider !== 'altcha') return token
  // A form sent as soon as it shows can be quicker than the widget.
  await altchaLoaded
  if (gone || !altcha.value?.verify) return null
  const result = await altcha.value.verify()
  return result?.payload ?? null
}

// For requests the page makes by itself: wait for the check to be done.
const waitForToken = async () => {
  if (provider === 'altcha') return getToken()
  return token ?? new Promise((resolve) => waiting.push(resolve))
}

// An answer is accepted once: call after each submission.
const reset = () => {
  token = null
  if (provider === 'altcha') {
    altcha.value?.reset?.()
  } else if (widgetId !== null) {
    api.reset(widgetId)
  }
}

defineExpose({ getToken, waitForToken, reset })
</script>

<template>
  <div class="captcha-container">
    <altcha-widget
      v-if="provider === 'altcha' && altchaReady"
      :ref="onAltchaMounted"
      :challenge="challengeUrl"
      :language="altchaLanguage"
      type="checkbox"
      auto="onfocus"
      @statechange="onAltchaState"
    ></altcha-widget>
    <div v-else-if="provider !== 'altcha'" ref="container"></div>
  </div>
</template>

<style scoped>
.captcha-container {
  width: 100%;
  margin-top: 0.75rem;
}
</style>
