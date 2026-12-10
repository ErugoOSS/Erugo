<script setup>
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue'
import { sanitizeSvg } from '../lib/sanitize'
import { getApiUrl } from '../utils'
import { useToast } from 'vue-toastification'
import { domData } from '../domData'
import { KeyRound, Fingerprint, UserPlus, Mail, ArrowLeft } from 'lucide-vue-next'
import { store } from '../store'
import TwoFactorChallenge from './TwoFactorChallenge.vue'
import TwoFactorSetup from './TwoFactorSetup.vue'
import CaptchaWidget from './CaptchaWidget.vue'
import { useCaptcha } from '../composables/useCaptcha'
import { passkeysSupported, passkeyAutofillSupported, getPasskeyAssertion } from '../webauthn'
import {
  login,
  refresh,
  logout,
  forgotPassword,
  resetPassword,
  getAvailableAuthProviders,
  acceptReverseShareInvite,
  acceptReverseShareInviteById,
  getRegistrationSettings,
  registerUser,
  verifyEmail,
  resendVerificationCode,
  passkeyLoginOptions,
  passkeyLogin
} from '../api'

import { useTranslate } from '@tolgee/vue'

const { t } = useTranslate()

const apiUrl = getApiUrl()
const toast = useToast()
const email = ref('')
const name = ref('')
const password = ref('')
const password_confirmation = ref('')
const verificationCode = ref('')
const passwordInput = ref(null)
const loginMessage = domData().login_message
const forgotPasswordMode = ref(false)
const haveResetToken = ref(false)
const resetToken = ref('')
const waitingForRedirect = ref(false)
const authProviders = ref([])
const authProvidersLoaded = ref(false)
const reverseShareToken = ref('')
const emailInput = ref(null)

// Reverse share invite by ID (for existing users)
const pendingInviteId = ref(null)
const hasInviteIdPending = ref(false)

// Registration state
const registrationMode = ref(false)
const verificationMode = ref(false)
const selfRegistrationEnabled = ref(false)
const registrationEmail = ref('')
const isRegistering = ref(false)
const isVerifying = ref(false)
const isResending = ref(false)

// Captcha on the sign-in, registration and password reset forms.
const { captcha, captchaEnabled, take: takeCaptcha, reset: resetCaptcha } = useCaptcha()
// This component stays on the page once someone is signed in: no captcha then.
const showCaptcha = computed(
  () =>
    captchaEnabled &&
    !store.isLoggedIn() &&
    !store.authPending &&
    (store.mode === 'upload' || store.mode === 'liveshare')
)

// Set when the password was right but the account has two-factor
// authentication: { two_factor_token, methods, expires_in }
const twoFactorChallenge = ref(null)
// Set when the admin requires two-factor and the account has none yet:
// { setup_token, expires_in }
const twoFactorSetup = ref(null)
// The challenge or setup came from a password reset rather than the login form.
const twoFactorAfterReset = ref(false)

// Signing in with just a passkey, when the admin has turned it on.
const passkeyLoginEnabled = domData().passkey_login_enabled === true && passkeysSupported()
const passkeyBusy = ref(false)
// The background request that offers passkeys in the email field's autofill.
let autofillAbort = null
let autofillTimer = null
// Times in a row the request failed before anyone picked a passkey.
let autofillFailures = 0
const autofillSupported = passkeyLoginEnabled ? passkeyAutofillSupported() : Promise.resolve(false)

// Which ways to sign in the page shows (System › Auth › Login page):
// - all: the email form, then the provider and passkey buttons
// - providers_only: only the provider and passkey buttons
// - providers_first: the buttons, and "Use email" brings up the email form
// Thanks to @xxiten for the idea (https://github.com/ErugoOSS/Erugo/issues/328).
const loginPageMode = ['providers_only', 'providers_first'].includes(domData().login_page_mode)
  ? domData().login_page_mode
  : 'all'

// "Use email" was pressed, or the link has ?login=email. The link is how an
// admin still gets the email form on providers_only when a provider is broken.
const emailFormRequested = ref(new URLSearchParams(window.location.search).get('login') === 'email')

const showEmailForm = computed(() => {
  if (loginPageMode === 'all' || emailFormRequested.value) return true
  if (passkeyLoginEnabled) return false
  // Nothing to show until we know which providers there are. With none,
  // the email form is the only way in, so show it whatever the setting says.
  return authProvidersLoaded.value && authProviders.value.length === 0
})

const requestEmailForm = async () => {
  emailFormRequested.value = true
  await nextTick()
  emailInput.value?.focus()
}

onUnmounted(() => stopPasskeyAutofill())

onMounted(async () => {
  const token = domData().token
  if (token) {
    haveResetToken.value = true
    resetToken.value = token
  }

  // Parse URL parameters FIRST (before any async operations)
  // This ensures invite_id is set before attemptRefresh() completes
  const urlParams = new URLSearchParams(window.location.search)
  
  // Check for invite_id (for existing users who need to log in)
  const inviteId = urlParams.get('invite_id')
  if (inviteId) {
    pendingInviteId.value = inviteId
    hasInviteIdPending.value = true
    // Remove the invite_id from the URL but keep it stored
    window.history.replaceState({}, document.title, window.location.pathname)
  }

  // Now try to refresh (if user is already logged in, this will accept the pending invite)
  attemptRefresh()

  startPasskeyAutofill()

  getAvailableAuthProviders()
    .then((data) => {
      authProviders.value = data
    })
    .catch(() => {})
    .finally(() => {
      authProvidersLoaded.value = true
    })

  // Check if self-registration is enabled
  try {
    const settings = await getRegistrationSettings()
    selfRegistrationEnabled.value = settings.self_registration_enabled
  } catch (error) {
    // Self-registration not available
    selfRegistrationEnabled.value = false
  }

  // Grab reverse share token from url (for guest users)
  reverseShareToken.value = urlParams.get('invite_token')
  if (reverseShareToken.value) {
    try {
      await acceptReverseShareInvite(reverseShareToken.value)
      toast.success(t.value('auth.invite_accepted'))
      //remove the invite token from the url
      window.history.replaceState({}, document.title, window.location.pathname)
      attemptRefresh()
    } catch (error) {
      //remove the invite token from the url
      window.history.replaceState({}, document.title, window.location.pathname)
      toast.error(t.value('auth.failed_to_accept_invite'))
    }
  }
})

const attemptLogin = async () => {
  if (email.value === '' || password.value === '') {
    toast.error(t.value('auth.please_enter_email_and_password'))
    return
  }

  const token = await takeCaptcha()
  if (token === false) return

  try {
    await finishLogin(await login(email.value, password.value, token))
  } catch (error) {
    if (error.code === 'CAPTCHA_FAILED') {
      toast.error(t.value('auth.captcha_failed'))
      return
    }
    if (error.code === 'TWO_FACTOR_REQUIRED') {
      twoFactorChallenge.value = error.data
      return
    }
    if (error.code === 'TWO_FACTOR_SETUP_REQUIRED') {
      twoFactorSetup.value = error.data
      return
    }
    if (error.code === 'EMAIL_NOT_VERIFIED') {
      // Right password, but the email was never verified. Older versions
      // let these accounts log in anyway.
      showEmailVerification(email.value)
      return
    }
    toast.error(t.value('auth.invalid_email_or_password'))
  } finally {
    resetCaptcha()
  }
}

// Send a fresh code and show the code screen.
const showEmailVerification = (address) => {
  registrationEmail.value = address
  verificationMode.value = true
  toast.info(t.value('auth.email_not_verified'))
  attemptResendCode({ quiet: true })
}

// ----- signing in with just a passkey -----

const attemptPasskeyLogin = async () => {
  // Only one passkey request can be open at a time.
  stopPasskeyAutofill()
  passkeyBusy.value = true
  try {
    const { token, options } = await passkeyLoginOptions()
    await finishLogin(await passkeyLogin(token, await getPasskeyAssertion(options)))
  } catch (error) {
    onPasskeyLoginError(error)
    startPasskeyAutofill()
  } finally {
    passkeyBusy.value = false
  }
}

// Offer the browser's saved passkeys in the email field's autofill. Picking
// one signs straight in. The request waits in the background until then.
const startPasskeyAutofill = async () => {
  stopPasskeyAutofill()
  if (!passkeyLoginEnabled || !loginFormShown.value) return

  // Set before anything is awaited, so a second call cancels this one.
  const controller = new AbortController()
  autofillAbort = controller
  if (!(await autofillSupported) || controller.signal.aborted) return

  // The server forgets the options after five minutes, so get new ones first.
  autofillTimer = setTimeout(startPasskeyAutofill, 4 * 60 * 1000)

  let picked = false
  try {
    const { token, options } = await passkeyLoginOptions()
    if (controller.signal.aborted) return
    const credential = await getPasskeyAssertion(options, { mediation: 'conditional', signal: controller.signal })
    // A passkey was picked. Stop renewing, but don't abort: that would hide
    // an error from the sign-in below.
    clearTimeout(autofillTimer)
    autofillTimer = null
    autofillAbort = null
    autofillFailures = 0
    picked = true
    await finishLogin(await passkeyLogin(token, credential))
  } catch (error) {
    if (controller.signal.aborted) return
    // Only say something if the user picked a passkey. Otherwise the page
    // just loaded and nobody asked for anything.
    if (picked) onPasskeyLoginError(error)
    // Try again, unless it keeps failing on its own (too many requests, or
    // a browser that turns the request down). The button still works then.
    if (++autofillFailures < 3) {
      startPasskeyAutofill()
    } else {
      stopPasskeyAutofill()
    }
  }
}

const stopPasskeyAutofill = () => {
  clearTimeout(autofillTimer)
  autofillTimer = null
  autofillAbort?.abort()
  autofillAbort = null
}

const onPasskeyLoginError = (error) => {
  // Cancelled, or no passkey picked: nothing went wrong.
  if (error.name === 'NotAllowedError' || error.name === 'AbortError') return
  if (error.code === 'EMAIL_NOT_VERIFIED') {
    showEmailVerification(error.data.email)
    return
  }
  if (error.code === 'ACCOUNT_NOT_ACTIVE') {
    toast.error(t.value('auth.passkey_login.not_active'))
    return
  }
  toast.error(t.value('auth.passkey_login.failed'))
}

// Only offer passkeys in autofill while the sign-in form is on screen. This
// component stays on the page, hidden, once someone is signed in and on pages
// that don't show it (App.vue decides), and a browser handles one passkey
// request at a time: a request left waiting here makes adding a passkey in
// settings, or using one on the app's passkey page, fail.
const loginFormShown = computed(
  () =>
    !store.isLoggedIn() &&
    !store.authPending &&
    (store.mode === 'upload' || store.mode === 'liveshare') &&
    showEmailForm.value &&
    !twoFactorChallenge.value &&
    !twoFactorSetup.value &&
    !verificationMode.value &&
    !forgotPasswordMode.value &&
    !registrationMode.value &&
    !haveResetToken.value &&
    !waitingForRedirect.value
)

watch(loginFormShown, async (shown) => {
  if (!shown) {
    stopPasskeyAutofill()
    return
  }
  // Wait for the email field to be on the page.
  await nextTick()
  startPasskeyAutofill()
})

const finishLogin = async (data) => {
  store.authSuccess(data)
  toast.success(t.value('auth.login_successful'))

  // If there's a pending invite, accept it after successful login
  if (hasInviteIdPending.value && pendingInviteId.value) {
    try {
      await acceptReverseShareInviteById(pendingInviteId.value)
      toast.success(t.value('auth.invite_accepted'))
    } catch (inviteError) {
      toast.error(t.value('auth.failed_to_accept_invite'))
    } finally {
      hasInviteIdPending.value = false
      pendingInviteId.value = null
    }
  }
}

const onTwoFactorSuccess = async (data) => {
  twoFactorChallenge.value = null
  twoFactorSetup.value = null
  password.value = ''
  if (twoFactorAfterReset.value) {
    // Leave the reset link's page, the same as a reset without 2FA does.
    store.authSuccess(data)
    window.location.href = '/'
    return
  }
  await finishLogin(data)
}

const onTwoFactorCancel = () => {
  twoFactorChallenge.value = null
  twoFactorSetup.value = null
  twoFactorAfterReset.value = false
  haveResetToken.value = false
  password.value = ''
  password_confirmation.value = ''
}

const attemptRefresh = async () => {
  try {
    const data = await refresh()
    store.authSuccess(data)

    // If there's a pending invite and user is now logged in, accept it
    if (hasInviteIdPending.value && pendingInviteId.value) {
      try {
        await acceptReverseShareInviteById(pendingInviteId.value)
        toast.success(t.value('auth.invite_accepted'))
      } catch (inviteError) {
        toast.error(t.value('auth.failed_to_accept_invite'))
      } finally {
        hasInviteIdPending.value = false
        pendingInviteId.value = null
      }
    }
  } catch (error) {
    // The session started before the admin required two-factor. Say why
    // they have to sign in again.
    if (error.code === 'TWO_FACTOR_SETUP_REQUIRED') {
      toast.info(t.value('auth.two_factor_setup.signed_out'))
    }
  } finally {
    store.finishAuthCheck()
  }
}

const attemptLogout = async () => {
  await logout()
}

const moveToPassword = () => {
  passwordInput.value.focus()
}

const attemptForgotPassword = async () => {
  if (email.value === '') {
    toast.error(t.value('auth.please_enter_email'))
    return
  }
  const token = await takeCaptcha()
  if (token === false) return
  try {
    await forgotPassword(email.value, token)
    toast.success(t.value('auth.password_reset_email_sent'))
    forgotPasswordMode.value = false
  } catch (error) {
    toast.error(
      error.code === 'CAPTCHA_FAILED'
        ? t.value('auth.captcha_failed')
        : t.value('auth.failed_to_send_password_reset_email')
    )
  } finally {
    resetCaptcha()
  }
}

const attemptResetPassword = async () => {
  if (password.value === '' || password_confirmation.value === '') {
    toast.error(t.value('auth.please_enter_password_and_confirm_password'))
    return
  }
  if (password.value.length < 8) {
    toast.error(t.value('settings.users.password_min_length', { length: 8 }))
    return
  }
  if (password.value !== password_confirmation.value) {
    toast.error(t.value('auth.passwords_do_not_match'))
    return
  }
  try {
    await resetPassword(resetToken.value, email.value, password.value, password_confirmation.value)
    toast.success(t.value('auth.password_reset_successfully'))
    haveResetToken.value = false
    waitingForRedirect.value = true
    setTimeout(() => {
      window.location.href = '/'
    }, 3000)
  } catch (error) {
    if (error.code === 'TWO_FACTOR_REQUIRED') {
      // The password is changed. Signing in still needs the second factor.
      toast.success(t.value('auth.password_reset_successfully'))
      twoFactorAfterReset.value = true
      twoFactorChallenge.value = error.data
      return
    }
    if (error.code === 'TWO_FACTOR_SETUP_REQUIRED') {
      // The password is changed. Signing in needs a second factor set up.
      toast.success(t.value('auth.password_reset_successfully'))
      twoFactorAfterReset.value = true
      twoFactorSetup.value = error.data
      return
    }
    toast.error(t.value('auth.failed_to_reset_password'))
  }
}

const attemptAuthProviderLogin = (providerId) => {
  const newLocation = `/auth/provider/${providerId}/login`
  window.location.href = newLocation
}

// Registration methods
const attemptRegister = async () => {
  if (name.value === '' || email.value === '' || password.value === '' || password_confirmation.value === '') {
    toast.error(t.value('auth.please_fill_all_fields'))
    return
  }
  if (password.value !== password_confirmation.value) {
    toast.error(t.value('auth.passwords_do_not_match'))
    return
  }

  const token = await takeCaptcha()
  if (token === false) return

  isRegistering.value = true
  try {
    const result = await registerUser(name.value, email.value, password.value, password_confirmation.value, token)
    toast.success(t.value('auth.registration_successful'))
    registrationEmail.value = email.value
    registrationMode.value = false
    verificationMode.value = true
    // Clear form
    name.value = ''
    password.value = ''
    password_confirmation.value = ''
  } catch (error) {
    toast.error(
      error.code === 'CAPTCHA_FAILED' ? t.value('auth.captcha_failed') : error.message || t.value('auth.registration_failed')
    )
  } finally {
    resetCaptcha()
    isRegistering.value = false
  }
}

const attemptVerifyEmail = async () => {
  if (verificationCode.value === '' || verificationCode.value.length !== 6) {
    toast.error(t.value('auth.please_enter_verification_code'))
    return
  }

  isVerifying.value = true
  try {
    await verifyEmail(registrationEmail.value, verificationCode.value)
    toast.success(t.value('auth.email_verified_successfully'))
    verificationMode.value = false
    verificationCode.value = ''
    email.value = registrationEmail.value
    registrationEmail.value = ''
  } catch (error) {
    toast.error(error.message || t.value('auth.verification_failed'))
  } finally {
    isVerifying.value = false
  }
}

const attemptResendCode = async ({ quiet = false } = {}) => {
  // An answer is accepted once: don't send it twice.
  if (isResending.value) return

  let token = null
  if (quiet && captchaEnabled) {
    // The page asks for this code by itself: send it once the check is done.
    await nextTick()
    token = await captcha.value?.waitForToken()
    if (!token) return
  } else {
    token = await takeCaptcha()
    if (token === false) return
  }

  isResending.value = true
  try {
    await resendVerificationCode(registrationEmail.value, token)
    if (!quiet) {
      toast.success(t.value('auth.verification_code_resent'))
    }
  } catch (error) {
    toast.error(
      error.code === 'CAPTCHA_FAILED' ? t.value('auth.captcha_failed') : error.message || t.value('auth.failed_to_resend_code')
    )
  } finally {
    resetCaptcha()
    isResending.value = false
  }
}

const switchToRegistration = () => {
  registrationMode.value = true
  forgotPasswordMode.value = false
}

const switchToLogin = () => {
  registrationMode.value = false
  verificationMode.value = false
  forgotPasswordMode.value = false
}
</script>

<template>
  <!-- Second factor, after a correct password -->
  <TwoFactorChallenge
    v-if="twoFactorChallenge"
    :challenge="twoFactorChallenge"
    @success="onTwoFactorSuccess"
    @cancel="onTwoFactorCancel"
  />

  <!-- First-time setup, when the admin requires two-factor -->
  <TwoFactorSetup
    v-else-if="twoFactorSetup"
    :setup="twoFactorSetup"
    @success="onTwoFactorSuccess"
    @cancel="onTwoFactorCancel"
  />

  <!-- Verification Code Screen -->
  <div class="auth-container" v-else-if="verificationMode">
    <div class="auth-container-inner">
      <h1>{{ $t('auth.verify_email') }}</h1>
      <p>{{ $t('auth.verification_code_sent', { email: registrationEmail }) }}</p>
      <div class="input-container">
        <label for="verification_code">{{ $t('auth.verification_code') }}</label>
        <input
          type="text"
          v-model="verificationCode"
          :placeholder="$t('auth.enter_6_digit_code')"
          @keyup.enter="attemptVerifyEmail"
          maxlength="6"
          class="verification-code-input"
        />
      </div>
      <CaptchaWidget v-if="showCaptcha" ref="captcha" />
      <div class="row mt-3 align-items-center w-100">
        <div class="col-12 ps-0 pe-0 mb-2">
          <button class="block" @click="attemptVerifyEmail" :disabled="isVerifying">
            <Mail />
            {{ isVerifying ? $t('auth.verifying') : $t('auth.verify_email') }}
          </button>
        </div>
      </div>
      <div class="row mt-2 align-items-center w-100">
        <div class="col-6 ps-0">
          <a href="" @click.prevent="attemptResendCode" :class="{ disabled: isResending }">
            {{ isResending ? $t('auth.sending') : $t('auth.resend_code') }}
          </a>
        </div>
        <div class="col-6 pe-0 text-end">
          <a href="" @click.prevent="switchToLogin">
            <ArrowLeft style="width: 14px; height: 14px; margin-top: -2px;" />
            {{ $t('auth.back_to_login') }}
          </a>
        </div>
      </div>
    </div>
  </div>

  <!-- Main Auth Container -->
  <div class="auth-container" v-else-if="!haveResetToken && !waitingForRedirect">
    <div class="auth-container-inner">
      <!-- Login Mode -->
      <template v-if="!forgotPasswordMode && !registrationMode">
        <h1>{{ $t('auth.welcome') }}</h1>
        <p v-if="hasInviteIdPending">{{ $t('auth.login_to_accept_invite') }}</p>
        <p v-else>{{ loginMessage }}</p>

        <!-- Provider and passkey buttons first, when the admin chose that -->
        <template v-if="!showEmailForm">
          <div class="row mt-3 w-100" v-for="provider in authProviders" :key="provider.id">
            <div class="col ps-0 pe-0">
              <button class="block secondary provider-button" @click="attemptAuthProviderLogin(provider.id)">
                <Fingerprint v-if="!provider.icon" />
                <svg v-else v-html="sanitizeSvg(provider.icon)" class="custom"></svg>
                {{ $t('auth.sign_in_with_provider', { name: provider.name }) }}
              </button>
            </div>
          </div>
          <div class="row mt-3 w-100" v-if="passkeyLoginEnabled">
            <div class="col ps-0 pe-0">
              <button class="block secondary" @click="attemptPasskeyLogin" :disabled="passkeyBusy">
                <Fingerprint />
                {{ $t('auth.passkey_login.button') }}
              </button>
            </div>
          </div>
          <template v-if="loginPageMode === 'providers_first'">
            <div class="row w-100 mt-4 mb-0 align-items-center">
              <div class="col">
                <hr />
              </div>
              <div class="col-auto text-center pt-0 pb-0">
                <p class="m-0" style="font-size: 0.7rem; line-height: 0.8rem">{{ $t('auth.or') }}</p>
              </div>
              <div class="col">
                <hr />
              </div>
            </div>
            <div class="row mt-3 w-100">
              <div class="col ps-0 pe-0">
                <button class="block secondary" @click="requestEmailForm">
                  <Mail />
                  {{ $t('auth.use_email') }}
                </button>
              </div>
            </div>
          </template>
        </template>

        <template v-else>
          <div class="input-container">
            <label for="email">{{ $t('auth.email') }}</label>
            <input
              type="text"
              v-model="email"
              ref="emailInput"
              :placeholder="$t('auth.email')"
              :autocomplete="passkeyLoginEnabled ? 'username webauthn' : 'username'"
              @keyup.enter="moveToPassword"
            />
          </div>
          <div class="input-container">
            <label for="password">{{ $t('auth.password') }}</label>
            <input
              type="password"
              v-model="password"
              :placeholder="$t('auth.password')"
              @keyup.enter="attemptLogin"
              ref="passwordInput"
            />
          </div>
          <CaptchaWidget v-if="showCaptcha" ref="captcha" />
          <div class="row mt-3 align-items-center w-100">
            <div class="col-6 ps-0">
              <button class="block" @click="attemptLogin">
                <KeyRound />
                {{ $t('auth.login') }}
              </button>
            </div>
            <div class="col-6 pe-0">
              <a href="" @click.prevent="forgotPasswordMode = true">{{ $t('auth.forgot_password') }}</a>
            </div>
          </div>
          <div class="row mt-3 w-100" v-if="passkeyLoginEnabled">
            <div class="col ps-0 pe-0">
              <button class="block secondary" @click="attemptPasskeyLogin" :disabled="passkeyBusy">
                <Fingerprint />
                {{ $t('auth.passkey_login.button') }}
              </button>
            </div>
          </div>

          <!-- Create Account Link -->
          <template v-if="selfRegistrationEnabled">
            <div class="row w-100 mt-4 mb-0 align-items-center">
              <div class="col">
                <hr />
              </div>
              <div class="col text-center pt-0 pb-0">
                <p class="m-0" style="font-size: 0.7rem; line-height: 0.8rem">{{ $t('auth.no_account') }}</p>
              </div>
              <div class="col">
                <hr />
              </div>
            </div>
            <div class="row mt-3 w-100">
              <div class="col ps-0 pe-0">
                <button class="block secondary" @click="switchToRegistration">
                  <UserPlus />
                  {{ $t('auth.create_account') }}
                </button>
              </div>
            </div>
          </template>
        </template>
      </template>

      <!-- Forgot Password Mode -->
      <template v-else-if="forgotPasswordMode">
        <h1>{{ $t('auth.forgot_password') }}</h1>
        <p>{{ $t('auth.please_enter_email_to_reset_password') }}</p>
        <div class="input-container">
          <label for="email">{{ $t('auth.email') }}</label>
          <input type="text" v-model="email" :placeholder="$t('auth.email')" @keyup.enter="attemptForgotPassword" />
        </div>
        <CaptchaWidget v-if="showCaptcha" ref="captcha" />
        <div class="row mt-3 align-items-center w-100">
          <div class="col-6 ps-0">
            <button class="block" @click="attemptForgotPassword">
              <KeyRound />
              {{ $t('auth.request_reset') }}
            </button>
          </div>
          <div class="col-6 pe-0">
            <a href="" @click.prevent="switchToLogin">{{ $t('auth.back_to_login') }}</a>
          </div>
        </div>
      </template>

      <!-- Registration Mode -->
      <template v-else-if="registrationMode">
        <h1>{{ $t('auth.create_account') }}</h1>
        <p>{{ $t('auth.create_account_description') }}</p>
        <div class="input-container">
          <label for="name">{{ $t('auth.name') }}</label>
          <input type="text" v-model="name" :placeholder="$t('auth.name')" />
        </div>
        <div class="input-container">
          <label for="email">{{ $t('auth.email') }}</label>
          <input type="email" v-model="email" :placeholder="$t('auth.email')" />
        </div>
        <div class="input-container">
          <label for="password">{{ $t('auth.password') }}</label>
          <input type="password" v-model="password" :placeholder="$t('auth.password')" />
        </div>
        <div class="input-container">
          <label for="password_confirmation">{{ $t('auth.confirm_password') }}</label>
          <input
            type="password"
            v-model="password_confirmation"
            :placeholder="$t('auth.confirm_password')"
            @keyup.enter="attemptRegister"
          />
        </div>
        <CaptchaWidget v-if="showCaptcha" ref="captcha" />
        <div class="row mt-3 align-items-center w-100">
          <div class="col-6 ps-0">
            <button class="block" @click="attemptRegister" :disabled="isRegistering">
              <UserPlus />
              {{ isRegistering ? $t('auth.registering') : $t('auth.register') }}
            </button>
          </div>
          <div class="col-6 pe-0">
            <a href="" @click.prevent="switchToLogin">{{ $t('auth.back_to_login') }}</a>
          </div>
        </div>
      </template>

      <!-- Auth Providers -->
      <template
        v-if="authProviders.length > 0 && showEmailForm && !waitingForRedirect && !forgotPasswordMode && !registrationMode"
      >
        <div class="row w-100 mt-5 mb-0 align-items-center">
          <div class="col">
            <hr />
          </div>
          <div class="col text-center pt-0 pb-0">
            <p class="m-0" style="font-size: 0.7rem; line-height: 0.8rem">{{ $t('auth.or') }}</p>
            <p class="m-0" style="font-size: 0.7rem; line-height: 0.8rem">{{ $t('auth.login_with') }}</p>
          </div>
          <div class="col">
            <hr />
          </div>
        </div>

        <div class="row mt-4 w-100 gap-0">
          <div class="col-6 pe-1 ps-1 mb-2" v-for="provider in authProviders" :key="provider.id">
            <button class="block secondary provider-button" @click="attemptAuthProviderLogin(provider.id)">
              <Fingerprint v-if="!provider.icon" />
              <svg v-else v-html="sanitizeSvg(provider.icon)" class="custom"></svg>
              {{ provider.name }}
            </button>
          </div>
        </div>
      </template>
    </div>
    <svg id="gradientDefs">
      <linearGradient id="gradient">
        <stop offset="0%" style="stop-color: var(--link-color); stop-opacity: 1" />
        <stop offset="100%" style="stop-color: var(--link-color-hover); stop-opacity: 1" />
      </linearGradient>
    </svg>
  </div>

  <!-- Password Reset Token Screen -->
  <div class="auth-container" v-else-if="!waitingForRedirect">
    <div class="auth-container-inner">
      <h1>{{ t('auth.forgot_password_create_password') }}</h1>
      <p>{{ t('auth.forgot_password_create_password_description') }}</p>
      <div class="input-container">
        <label for="email">{{ t('auth.email') }}</label>
        <input type="text" v-model="email" :placeholder="t('auth.email')" @keyup.enter="moveToPassword" />
      </div>
      <div class="input-container">
        <label for="password">{{ t('auth.password') }}</label>
        <input
          type="password"
          v-model="password"
          :placeholder="t('auth.password')"
          @keyup.enter="attemptResetPassword"
        />
        <label for="password_confirmation">{{ t('auth.confirm_password') }}</label>
        <input
          type="password"
          v-model="password_confirmation"
          :placeholder="t('auth.confirm_password')"
          @keyup.enter="attemptResetPassword"
        />
        <p class="password-hint">{{ t('settings.users.password_min_length', { length: 8 }) }}</p>
      </div>
      <div class="row mt-3 align-items-center">
        <div class="col">
          <button class="block" @click="attemptResetPassword">
            <KeyRound />
            {{ t('auth.save_new_password') }}
          </button>
        </div>
      </div>
    </div>
  </div>

  <!-- Waiting for Redirect Screen -->
  <div class="auth-container" v-else>
    <div class="auth-container-inner">
      <h1>{{ t('auth.password_set') }}</h1>
      <p>{{ t('auth.password_set_description') }}</p>
    </div>
  </div>
</template>

<style scoped lang="scss">
.provider-button {
  svg {
    stroke: url(#gradient);
    &.custom {
      fill: url(#gradient);
    }
  }
}

#gradientDefs {
  opacity: 0;
  position: absolute;
  top: 0;
  left: 0;
  width: 0;
  height: 0;
}

.verification-code-input {
  font-size: 1.5rem;
  letter-spacing: 0.5rem;
  text-align: center;
  font-family: monospace;
}

a.disabled {
  opacity: 0.5;
  pointer-events: none;
}

.password-hint {
  font-size: 0.75rem;
  opacity: 0.6;
  margin-top: 0.4rem;
  margin-bottom: 0;
}
</style>
