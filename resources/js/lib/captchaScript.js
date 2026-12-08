// Loads the script of an external captcha once and resolves with its API
// object. Both providers have the same render/reset calls.
const PROVIDERS = {
  turnstile: {
    url: () => 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit',
    global: 'turnstile'
  },
  recaptcha: {
    url: (language) => `https://www.google.com/recaptcha/api.js?render=explicit&hl=${encodeURIComponent(language)}`,
    global: 'grecaptcha'
  }
}

const loading = {}

export const loadCaptchaScript = (provider, language) => {
  loading[provider] ??= new Promise((resolve, reject) => {
    const { url, global } = PROVIDERS[provider]
    const callback = `erugoCaptchaLoaded_${provider}`
    window[callback] = () => resolve(window[global])

    const script = document.createElement('script')
    script.src = `${url(language)}&onload=${callback}`
    script.async = true
    script.onerror = () => {
      delete loading[provider]
      script.remove()
      reject(new Error(`Could not load ${provider}`))
    }
    document.head.appendChild(script)
  })
  return loading[provider]
}
