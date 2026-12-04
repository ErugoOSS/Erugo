<script setup>
import { ref } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Fingerprint } from 'lucide-vue-next'
import { appPasskeyOptions, appPasskeyAnswer } from '../api'
import { passkeysSupported, getPasskeyAssertion } from '../webauthn'

// The page the mobile app opens in a browser sheet to use a passkey, either as
// the second step of signing in (/auth/app-passkey) or to sign in with just a
// passkey (/auth/app-passkey/sign-in). The app can't use this server's
// passkeys itself. When the passkey checks out, the browser goes back to the
// app with a one-time code. See App\Services\AppPasskeyHandoff.

const { t } = useTranslate()
const toast = useToast()

const state = new URLSearchParams(window.location.search).get('state') || ''
const signIn = window.location.pathname === '/auth/app-passkey/sign-in'

// Messages for errors that send the browser back to the app
const finalErrors = {
  TWO_FACTOR_LOCKED: 'auth.two_factor.locked',
  TWO_FACTOR_EXPIRED: 'auth.two_factor.expired',
  PASSKEY_LOGIN_DISABLED: 'auth.passkey_login.turned_off'
}

// 'ready', 'returning' (on the way back to the app) or 'expired'
const status = ref(state.length === 64 ? 'ready' : 'expired')
const busy = ref(false)
const supported = passkeysSupported()

const backToApp = (url) => {
  status.value = 'returning'
  window.location.href = url
}

const usePasskey = async () => {
  if (busy.value) {
    return
  }
  busy.value = true
  try {
    const options = await appPasskeyOptions(state)
    const credential = await getPasskeyAssertion(options)
    backToApp(await appPasskeyAnswer(state, credential))
  } catch (error) {
    if (error.data?.redirect_url) {
      // Timed out, locked or turned off: trying again here can't help, so
      // the app gets the error and takes it from there.
      toast.error(t.value(finalErrors[error.code] || 'auth.two_factor.expired'))
      backToApp(error.data.redirect_url)
    } else if (error.code === 'TWO_FACTOR_EXPIRED') {
      status.value = 'expired'
    } else {
      // Cancelled, timed out in the browser, or a passkey the server
      // doesn't know: let them try again.
      toast.error(t.value(signIn ? 'auth.passkey_login.failed' : 'auth.two_factor.passkey_failed'))
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="auth-container">
    <div class="auth-container-inner">
      <h1>{{ $t(signIn ? 'auth.passkey_login.button' : 'auth.two_factor.title') }}</h1>

      <p v-if="status === 'expired'">{{ $t('auth.two_factor.app_passkey_expired') }}</p>
      <p v-else-if="status === 'returning'">{{ $t('auth.two_factor.app_passkey_returning') }}</p>
      <p v-else-if="!supported">
        {{ $t(signIn ? 'auth.passkey_login.app_unsupported' : 'auth.two_factor.app_passkey_unsupported') }}
      </p>

      <template v-else>
        <p>{{ $t(signIn ? 'auth.passkey_login.app_description' : 'auth.two_factor.app_passkey_description') }}</p>
        <div class="row mt-3 align-items-center w-100">
          <div class="col-12 ps-0 pe-0">
            <button class="block" @click="usePasskey" :disabled="busy">
              <Fingerprint />
              {{ $t('auth.two_factor.use_passkey') }}
            </button>
          </div>
        </div>
      </template>
    </div>
  </div>
</template>
