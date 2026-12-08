<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { ShieldCheck, Fingerprint, Smartphone, KeyRound, ArrowLeft } from 'lucide-vue-next'
import { twoFactorLogin, twoFactorPasskeyOptions, twoFactorPasskeyLogin } from '../api'
import { passkeysSupported, getPasskeyAssertion } from '../webauthn'

// The second step of a password sign-in, for accounts with two-factor
// authentication. The parent passes the challenge from the sign-in response
// and gets the session data back through `success`.
const props = defineProps({
  challenge: { type: Object, required: true }
})
const emit = defineEmits(['success', 'cancel'])

const { t } = useTranslate()
const toast = useToast()

const methods = computed(() => props.challenge.methods || [])
const canUsePasskey = computed(() => methods.value.includes('passkey') && passkeysSupported())

// The other ways in, shown as buttons under the main one.
const otherMethods = computed(() =>
  [
    methods.value.includes('totp') && { mode: 'totp', icon: Smartphone, label: 'auth.two_factor.use_authenticator' },
    canUsePasskey.value && { mode: 'passkey', icon: Fingerprint, label: 'auth.two_factor.use_a_passkey' },
    methods.value.includes('recovery') && { mode: 'recovery', icon: KeyRound, label: 'auth.two_factor.use_recovery_code' }
  ].filter((method) => method && method.mode !== mode.value)
)

// Start on the authenticator app if there is one, then a passkey.
const mode = ref(methods.value.includes('totp') ? 'totp' : canUsePasskey.value ? 'passkey' : 'recovery')
const code = ref('')
const busy = ref(false)
const codeInput = ref(null)

const focusCode = () => nextTick(() => codeInput.value?.focus())

onMounted(focusCode)

const switchTo = (newMode) => {
  mode.value = newMode
  code.value = ''
  if (newMode !== 'passkey') {
    focusCode()
  }
}

const handleError = (error) => {
  if (error.code === 'TWO_FACTOR_EXPIRED') {
    toast.error(t.value('auth.two_factor.expired'))
    emit('cancel')
    return
  }
  if (error.code === 'TWO_FACTOR_LOCKED') {
    toast.error(t.value('auth.two_factor.locked'))
    return
  }
  if (error.code === 'TWO_FACTOR_INVALID_PASSKEY' || error.name === 'NotAllowedError') {
    toast.error(t.value('auth.two_factor.passkey_failed'))
    return
  }
  toast.error(t.value('auth.two_factor.invalid_code'))
  code.value = ''
  focusCode()
}

const submitCode = async () => {
  if (busy.value || code.value.trim() === '') {
    return
  }
  busy.value = true
  try {
    emit('success', await twoFactorLogin(props.challenge.two_factor_token, mode.value, code.value.trim()))
  } catch (error) {
    handleError(error)
  } finally {
    busy.value = false
  }
}

// Six digits from an authenticator app: send as soon as they're in.
const onCodeInput = () => {
  if (mode.value === 'totp' && /^\d{6}$/.test(code.value.replace(/\s/g, ''))) {
    submitCode()
  }
}

const usePasskey = async () => {
  if (busy.value) {
    return
  }
  busy.value = true
  try {
    const options = await twoFactorPasskeyOptions(props.challenge.two_factor_token)
    const credential = await getPasskeyAssertion(options)
    emit('success', await twoFactorPasskeyLogin(props.challenge.two_factor_token, credential))
  } catch (error) {
    handleError(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="auth-container">
    <div class="auth-container-inner">
      <h1>{{ $t('auth.two_factor.title') }}</h1>

      <template v-if="mode === 'passkey'">
        <p>{{ $t('auth.two_factor.passkey_description') }}</p>
        <div class="row mt-3 align-items-center w-100">
          <div class="col-12 ps-0 pe-0">
            <button class="block" @click="usePasskey" :disabled="busy">
              <Fingerprint />
              {{ $t('auth.two_factor.use_passkey') }}
            </button>
          </div>
        </div>
      </template>

      <template v-else>
        <p v-if="mode === 'totp'">{{ $t('auth.two_factor.totp_description') }}</p>
        <p v-else>{{ $t('auth.two_factor.recovery_description') }}</p>
        <div class="input-container">
          <label for="two_factor_code">
            {{ mode === 'totp' ? $t('auth.two_factor.code') : $t('auth.two_factor.recovery_code') }}
          </label>
          <input
            id="two_factor_code"
            ref="codeInput"
            type="text"
            v-model="code"
            :class="{ 'verification-code-input': mode === 'totp' }"
            :inputmode="mode === 'totp' ? 'numeric' : 'text'"
            :maxlength="mode === 'totp' ? 6 : 20"
            :placeholder="mode === 'totp' ? '000000' : 'xxxxx-xxxxxx'"
            autocomplete="one-time-code"
            autocapitalize="off"
            spellcheck="false"
            @input="onCodeInput"
            @keyup.enter="submitCode"
          />
        </div>
        <div class="row mt-3 align-items-center w-100">
          <div class="col-12 ps-0 pe-0">
            <button class="block" @click="submitCode" :disabled="busy">
              <ShieldCheck />
              {{ busy ? $t('auth.verifying') : $t('auth.two_factor.verify') }}
            </button>
          </div>
        </div>
      </template>

      <template v-if="otherMethods.length">
        <div class="row w-100 mt-4 mb-0 align-items-center">
          <div class="col"><hr /></div>
          <div class="col-auto text-center">
            <p class="m-0 divider-label">{{ $t('auth.or') }}</p>
          </div>
          <div class="col"><hr /></div>
        </div>
        <div class="row mt-3 w-100">
          <div class="col-12 ps-0 pe-0 mb-2" v-for="method in otherMethods" :key="method.mode">
            <button class="block secondary" @click="switchTo(method.mode)" :disabled="busy">
              <component :is="method.icon" />
              {{ $t(method.label) }}
            </button>
          </div>
        </div>
      </template>

      <a href="" class="back-link mt-3" @click.prevent="emit('cancel')">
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

.divider-label {
  font-size: 0.7rem;
  line-height: 0.8rem;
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
