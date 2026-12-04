<script setup>
import { ref, nextTick } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { ShieldCheck, Fingerprint, Smartphone, ArrowLeft } from 'lucide-vue-next'
import { setupStartTotp, setupConfirmTotp, setupPasskeyOptions, setupAddPasskey } from '../api'
import { passkeysSupported, createPasskey } from '../webauthn'
import TotpQr from './twoFactor/TotpQr.vue'
import RecoveryCodes from './twoFactor/RecoveryCodes.vue'

// Shown after a correct password when the admin requires two-factor and the
// account has no method yet. Adding one finishes the sign-in: the parent
// gets the session through `success` once the recovery codes are saved.
const props = defineProps({
  setup: { type: Object, required: true }
})
const emit = defineEmits(['success', 'cancel'])

const { t } = useTranslate()
const toast = useToast()

const canUsePasskeys = passkeysSupported()

// choose, totp, passkey or codes
const step = ref('choose')
const busy = ref(false)
const totpSetup = ref(null)
const code = ref('')
const codeInput = ref(null)
const passkeyName = ref('')
const recoveryCodes = ref([])
// The session from the server, held back until the codes are saved.
let session = null

const handleExpired = (error) => {
  if (error.code === 'TWO_FACTOR_SETUP_EXPIRED') {
    toast.error(t.value('auth.two_factor_setup.expired'))
    emit('cancel')
    return true
  }
  return false
}

const finished = (result) => {
  session = result.session
  if (result.recoveryCodes.length) {
    recoveryCodes.value = result.recoveryCodes
    step.value = 'codes'
  } else {
    emit('success', session)
  }
}

const chooseTotp = async () => {
  if (busy.value) {
    return
  }
  busy.value = true
  try {
    totpSetup.value = await setupStartTotp(props.setup.setup_token)
    code.value = ''
    step.value = 'totp'
    nextTick(() => codeInput.value?.focus())
  } catch (error) {
    if (!handleExpired(error)) {
      toast.error(t.value('settings.two_factor.failed'))
    }
  } finally {
    busy.value = false
  }
}

const submitTotp = async () => {
  if (busy.value || code.value.trim() === '') {
    return
  }
  busy.value = true
  try {
    finished(await setupConfirmTotp(props.setup.setup_token, code.value.trim()))
  } catch (error) {
    if (!handleExpired(error)) {
      toast.error(t.value('auth.two_factor.invalid_code'))
      code.value = ''
      nextTick(() => codeInput.value?.focus())
    }
  } finally {
    busy.value = false
  }
}

// Six digits from the app: send as soon as they're in.
const onCodeInput = () => {
  if (/^\d{6}$/.test(code.value.replace(/\s/g, ''))) {
    submitTotp()
  }
}

const choosePasskey = () => {
  passkeyName.value = ''
  step.value = 'passkey'
}

const submitPasskey = async () => {
  if (busy.value) {
    return
  }
  busy.value = true
  try {
    const options = await setupPasskeyOptions(props.setup.setup_token)
    const credential = await createPasskey(options)
    finished(await setupAddPasskey(props.setup.setup_token, passkeyName.value.trim(), credential))
  } catch (error) {
    if (!handleExpired(error)) {
      // NotAllowedError: the browser prompt was cancelled or timed out.
      toast.error(
        error.name === 'NotAllowedError'
          ? t.value('settings.two_factor.passkey_cancelled')
          : t.value('settings.two_factor.passkey_failed')
      )
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="auth-container">
    <div class="auth-container-inner">
      <!-- Pick a method -->
      <template v-if="step === 'choose'">
        <h1 class="text-center">{{ $t('auth.two_factor_setup.title') }}</h1>
        <p>{{ $t('auth.two_factor_setup.description') }}</p>
        <div class="row mt-3 w-100">
          <div class="col-12 ps-0 pe-0 mb-2">
            <button class="block" @click="chooseTotp" :disabled="busy">
              <Smartphone />
              {{ $t('auth.two_factor_setup.use_authenticator') }}
            </button>
          </div>
          <div class="col-12 ps-0 pe-0" v-if="canUsePasskeys">
            <button class="block secondary" @click="choosePasskey" :disabled="busy">
              <Fingerprint />
              {{ $t('auth.two_factor.use_a_passkey') }}
            </button>
          </div>
        </div>
        <p class="help-text text-center mt-3">{{ $t('auth.two_factor_setup.more_later') }}</p>
      </template>

      <!-- Authenticator app -->
      <template v-else-if="step === 'totp'">
        <h1>{{ $t('settings.two_factor.totp_title') }}</h1>
        <p>{{ $t('settings.two_factor.scan_description') }}</p>
        <div class="totp-qr mb-3">
          <TotpQr :uri="totpSetup.otpauth_uri" :secret="totpSetup.secret" />
        </div>
        <div class="input-container">
          <label for="two_factor_setup_code">{{ $t('auth.two_factor.code') }}</label>
          <input
            id="two_factor_setup_code"
            ref="codeInput"
            type="text"
            v-model="code"
            class="verification-code-input"
            inputmode="numeric"
            maxlength="6"
            placeholder="000000"
            autocomplete="one-time-code"
            @input="onCodeInput"
            @keyup.enter="submitTotp"
          />
        </div>
        <div class="row mt-3 align-items-center w-100">
          <div class="col-12 ps-0 pe-0">
            <button class="block" @click="submitTotp" :disabled="busy">
              <ShieldCheck />
              {{ busy ? $t('auth.verifying') : $t('settings.two_factor.turn_on') }}
            </button>
          </div>
        </div>
      </template>

      <!-- Passkey -->
      <template v-else-if="step === 'passkey'">
        <h1>{{ $t('settings.two_factor.add_passkey') }}</h1>
        <p>{{ $t('settings.two_factor.passkey_name_description') }}</p>
        <div class="input-container">
          <label for="two_factor_setup_passkey_name">{{ $t('settings.two_factor.passkey_name') }}</label>
          <input
            id="two_factor_setup_passkey_name"
            type="text"
            v-model="passkeyName"
            maxlength="100"
            :placeholder="$t('settings.two_factor.passkey_name_placeholder')"
            @keyup.enter="submitPasskey"
          />
        </div>
        <div class="row mt-3 align-items-center w-100">
          <div class="col-12 ps-0 pe-0">
            <button class="block" @click="submitPasskey" :disabled="busy">
              <Fingerprint />
              {{ $t('settings.two_factor.create_passkey') }}
            </button>
          </div>
        </div>
      </template>

      <!-- Recovery codes, shown once, then into the app -->
      <template v-else-if="step === 'codes'">
        <h1>{{ $t('settings.two_factor.recovery_title') }}</h1>
        <p>{{ $t('settings.two_factor.codes_description') }}</p>
        <div class="w-100 mt-2">
          <RecoveryCodes :codes="recoveryCodes" @done="emit('success', session)" />
        </div>
      </template>

      <a v-if="step === 'totp' || step === 'passkey'" href="" class="back-link mt-3" @click.prevent="step = 'choose'">
        <ArrowLeft />
        {{ $t('auth.two_factor_setup.another_way') }}
      </a>
      <a v-else-if="step === 'choose'" href="" class="back-link mt-3" @click.prevent="emit('cancel')">
        <ArrowLeft />
        {{ $t('auth.back_to_login') }}
      </a>
    </div>
  </div>
</template>

<style scoped lang="scss">
.verification-code-input {
  font-size: 1.5rem;
  letter-spacing: 0.5rem;
  text-align: center;
  font-family: monospace;
}

.totp-qr {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  width: 100%;
}

.back-link {
  align-self: center;
  font-size: 0.85rem;

  svg {
    width: 14px;
    height: 14px;
    margin-top: -2px;
  }
}
</style>
