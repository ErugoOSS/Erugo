<script setup>
import { formatLocale } from '../../lib/languages'
import { ref, computed, onMounted, nextTick } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Smartphone, Fingerprint, KeyRound, Trash2, Plus, CircleX, Check, RefreshCw } from 'lucide-vue-next'
import {
  getTwoFactorStatus,
  startTotpSetup,
  confirmTotpSetup,
  disableTotp,
  regenerateRecoveryCodes,
  getPasskeyRegistrationOptions,
  registerPasskey,
  deletePasskey
} from '../../api'
import { passkeysSupported, createPasskey } from '../../webauthn'
import TotpQr from '../twoFactor/TotpQr.vue'
import RecoveryCodes from '../twoFactor/RecoveryCodes.vue'
import BusyButton from '../busyButton.vue'
import SlideUpSheet from '../SlideUpSheet.vue'

// Your own second factors: an authenticator app, passkeys and recovery codes.
// Every change asks for the current password first.

const { t } = useTranslate()
const toast = useToast()

const status = ref(null)
const canUsePasskeys = passkeysSupported()

// The dialog. `step` is one of:
//   password      ask for the current password, then run `pendingAction`
//   totp          scan the QR code and type a code
//   passkey_name  name a new passkey before the browser prompt
//   codes         show new recovery codes once
const dialog = ref(null)
const password = ref('')
const totpSetup = ref(null)
const totpCode = ref('')
const passkeyName = ref('')
const recoveryCodes = ref([])
const busy = ref(false)
const passwordInput = ref(null)
const codeInput = ref(null)
const passkeyInput = ref(null)
const codesPanel = ref(null)

onMounted(async () => {
  try {
    status.value = await getTwoFactorStatus()
  } catch (error) {
    toast.error(t.value('settings.two_factor.load_failed'))
  }
})

// "4 Dec 2026", in the selected language.
const formatDate = (value) => new Date(value).toLocaleDateString(formatLocale.value, { dateStyle: 'medium' })


const open = (step, extra = {}) => {
  dialog.value = { step, ...extra }
  if (step === 'password') {
    password.value = ''
  }
}

const close = () => {
  dialog.value = null
  password.value = ''
  totpSetup.value = null
  totpCode.value = ''
  passkeyName.value = ''
}

const showCodesIfAny = (data) => {
  status.value = data
  if (data.recovery_codes && data.recovery_codes.length) {
    recoveryCodes.value = data.recovery_codes
    dialog.value = { step: 'codes' }
    nextTick(() => codesPanel.value?.querySelector('button')?.focus())
  } else {
    close()
  }
}

const passwordError = (error) => {
  if (error.code === 'INVALID_PASSWORD') {
    toast.error(t.value('settings.two_factor.wrong_password'))
    password.value = ''
    nextTick(() => passwordInput.value?.focus())
    return true
  }
  if (error.code === 'TWO_FACTOR_REQUIRED_BY_POLICY') {
    toast.error(t.value('settings.two_factor.last_method_required'))
    close()
    return true
  }
  return false
}

// Each action first asks for the password, then runs with it.
const actions = {
  async totp_setup() {
    totpSetup.value = await startTotpSetup(password.value)
    dialog.value = { step: 'totp' }
    nextTick(() => codeInput.value?.focus())
  },
  async totp_disable() {
    status.value = await disableTotp(password.value)
    toast.success(t.value('settings.two_factor.totp_turned_off'))
    close()
  },
  async passkey_add() {
    const options = await getPasskeyRegistrationOptions(password.value)
    dialog.value = { step: 'passkey_name', options }
    nextTick(() => passkeyInput.value?.focus())
  },
  async passkey_delete() {
    status.value = await deletePasskey(dialog.value.passkey.id, password.value)
    toast.success(t.value('settings.two_factor.passkey_removed'))
    close()
  },
  async regenerate() {
    showCodesIfAny(await regenerateRecoveryCodes(password.value))
  }
}

const submitPassword = async () => {
  if (busy.value || password.value === '') {
    return
  }
  busy.value = true
  try {
    await actions[dialog.value.action]()
  } catch (error) {
    if (!passwordError(error)) {
      toast.error(error.message || t.value('settings.two_factor.failed'))
      close()
    }
  } finally {
    busy.value = false
  }
}

const submitTotp = async () => {
  if (busy.value || totpCode.value.trim() === '') {
    return
  }
  busy.value = true
  try {
    showCodesIfAny(await confirmTotpSetup(totpCode.value.trim()))
    toast.success(t.value('settings.two_factor.totp_turned_on'))
  } catch (error) {
    if (error.code === 'TWO_FACTOR_SETUP_EXPIRED') {
      toast.error(t.value('settings.two_factor.setup_expired'))
      close()
    } else {
      toast.error(t.value('auth.two_factor.invalid_code'))
      totpCode.value = ''
      nextTick(() => codeInput.value?.focus())
    }
  } finally {
    busy.value = false
  }
}

const submitPasskey = async () => {
  if (busy.value) {
    return
  }
  busy.value = true
  try {
    const credential = await createPasskey(dialog.value.options)
    showCodesIfAny(await registerPasskey(passkeyName.value.trim(), credential))
    toast.success(t.value('settings.two_factor.passkey_added'))
  } catch (error) {
    // NotAllowedError: the browser prompt was cancelled or timed out.
    toast.error(
      error.name === 'NotAllowedError'
        ? t.value('settings.two_factor.passkey_cancelled')
        : t.value('settings.two_factor.passkey_failed')
    )
    close()
  } finally {
    busy.value = false
  }
}

const finishCodes = () => {
  recoveryCodes.value = []
  close()
}

// Only the acknowledgement in RecoveryCodes may dismiss the one-time codes.
const canDismiss = () => !busy.value && dialog.value?.step !== 'codes'
const steps = {
  password: {
    title: 'confirm_password_title', description: 'confirm_password_description',
    icon: KeyRound, button: 'continue', submit: submitPassword
  },
  totp: {
    title: 'totp_title', description: 'scan_description',
    icon: Smartphone, button: 'turn_on', submit: submitTotp
  },
  passkey_name: {
    title: 'add_passkey', description: 'passkey_name_description',
    icon: Fingerprint, button: 'create_passkey', submit: submitPasskey
  },
  codes: { title: 'recovery_title', description: 'codes_description', icon: KeyRound }
}
const step = computed(() => steps[dialog.value?.step])
const canSubmit = computed(() => {
  if (dialog.value?.step === 'password') return password.value !== ''
  if (dialog.value?.step === 'totp') return totpCode.value.trim() !== ''
  return dialog.value?.step === 'passkey_name'
})
</script>

<template>
  <div class="setting-group-body" v-if="status">
    <p class="two-factor-state" :class="{ on: status.enabled }">
      {{ status.enabled ? $t('settings.two_factor.state_on') : $t('settings.two_factor.state_off') }}
    </p>
    <p class="help-text two-factor-required" v-if="status.required">
      {{ $t('settings.two_factor.required_by_admin') }}
    </p>

    <div class="factors">
      <!-- Authenticator app -->
      <div class="factor">
        <div class="factor-icon" aria-hidden="true"><Smartphone /></div>
        <div class="factor-body">
          <h3>{{ $t('settings.two_factor.totp_title') }}</h3>
          <small>{{ status.totp_enabled ? $t('settings.two_factor.on') : $t('settings.two_factor.totp_hint') }}</small>
        </div>
        <button type="button" aria-haspopup="dialog" v-if="!status.totp_enabled" @click="open('password', { action: 'totp_setup' })">
          <Plus aria-hidden="true" />
          {{ $t('settings.two_factor.set_up') }}
        </button>
        <button type="button" aria-haspopup="dialog" v-else class="secondary" @click="open('password', { action: 'totp_disable' })">
          <CircleX aria-hidden="true" />
          {{ $t('settings.two_factor.turn_off') }}
        </button>
      </div>

      <!-- Passkeys -->
      <div class="factor">
        <div class="factor-icon" aria-hidden="true"><Fingerprint /></div>
        <div class="factor-body">
          <h3>{{ $t('settings.two_factor.passkeys_title') }}</h3>
          <small v-if="!canUsePasskeys">{{ $t('settings.two_factor.passkeys_unsupported') }}</small>
          <small v-else>{{ $t('settings.two_factor.passkeys_hint') }}</small>
        </div>
        <button type="button" aria-haspopup="dialog" v-if="canUsePasskeys" @click="open('password', { action: 'passkey_add' })">
          <Plus aria-hidden="true" />
          {{ $t('settings.two_factor.add_passkey') }}
        </button>
        <div class="passkey-table" v-if="status.passkeys.length">
          <table class="sp-table">
            <thead>
              <tr>
                <th>{{ $t('settings.two_factor.column_name') }}</th>
                <th>{{ $t('settings.two_factor.column_added') }}</th>
                <th>{{ $t('settings.two_factor.column_last_used') }}</th>
                <th><span class="sp-visually-hidden">{{ $t('settings.two_factor.remove_passkey') }}</span></th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="passkey in status.passkeys" :key="passkey.id">
                <td class="passkey-name" :title="passkey.name">{{ passkey.name }}</td>
                <td class="passkey-date">
                  <span class="date-label" aria-hidden="true">{{ $t('settings.two_factor.column_added') }}</span>
                  {{ formatDate(passkey.created_at) }}
                </td>
                <td class="passkey-date">
                  <span class="date-label" aria-hidden="true">{{ $t('settings.two_factor.column_last_used') }}</span>
                  <template v-if="passkey.last_used_at">{{ formatDate(passkey.last_used_at) }}</template>
                  <span v-else class="sp-muted">{{ $t('settings.two_factor.not_used') }}</span>
                </td>
                <td class="sp-right">
                  <button
                    type="button" aria-haspopup="dialog"
                    class="sp-icon-button"
                    :title="$t('settings.two_factor.remove_passkey')"
                    :aria-label="`${$t('settings.two_factor.remove_passkey')} · ${passkey.name}`"
                    @click="open('password', { action: 'passkey_delete', passkey })"
                  >
                    <Trash2 aria-hidden="true" />
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <!-- Recovery codes -->
      <div class="factor" v-if="status.enabled">
        <div class="factor-icon" aria-hidden="true"><KeyRound /></div>
        <div class="factor-body">
          <h3>{{ $t('settings.two_factor.recovery_title') }}</h3>
          <small>{{ $t('settings.two_factor.recovery_remaining', { count: status.recovery_codes_remaining }) }}</small>
        </div>
        <button type="button" aria-haspopup="dialog" class="secondary" @click="open('password', { action: 'regenerate' })">
          <RefreshCw aria-hidden="true" />
          {{ $t('settings.two_factor.new_codes') }}
        </button>
      </div>
    </div>
  </div>

  <SlideUpSheet
    :open="!!dialog"
    :title="step ? $t(`settings.two_factor.${step.title}`) : ''"
    :description="step ? $t(`settings.two_factor.${step.description}`) : ''"
    :before-close="canDismiss"
    teleport-to="body"
    @close="close"
  >
    <template #title>
      <template v-if="step">
        <component :is="step.icon" aria-hidden="true" />
        {{ $t(`settings.two_factor.${step.title}`) }}
      </template>
    </template>

    <div v-if="dialog?.step === 'codes'" ref="codesPanel" class="codes-panel">
      <RecoveryCodes :codes="recoveryCodes" @done="finishCodes" />
    </div>
    <form v-else-if="step" id="two-factor-form" class="factor-form" @submit.prevent="step.submit()">
      <label v-if="dialog.step === 'password'">
        {{ $t('settings.users.current_password') }}
        <input
          id="two_factor_password"
          ref="passwordInput"
          type="password"
          v-model="password"
          autocomplete="current-password"
          :readonly="busy"
          data-autofocus
        />
      </label>
      <template v-else-if="dialog.step === 'totp'">
        <TotpQr :uri="totpSetup.otpauth_uri" :secret="totpSetup.secret" />
        <label>
          {{ $t('auth.two_factor.code') }}
          <input
            id="two_factor_setup_code"
            ref="codeInput"
            type="text"
            v-model="totpCode"
            class="code-input"
            inputmode="numeric"
            maxlength="6"
            autocomplete="one-time-code"
            placeholder="000000"
            :readonly="busy"
          />
        </label>
      </template>
      <label v-else-if="dialog.step === 'passkey_name'">
        {{ $t('settings.two_factor.passkey_name') }}
        <input
          id="passkey_name"
          ref="passkeyInput"
          type="text"
          v-model="passkeyName"
          maxlength="100"
          :placeholder="$t('settings.two_factor.passkey_name_placeholder')"
          :readonly="busy"
        />
      </label>
    </form>

    <template #footer-end>
      <template v-if="step?.button">
        <BusyButton form="two-factor-form" type="submit" :busy="busy" :disabled="!canSubmit">
          <template #icon>
            <Fingerprint v-if="dialog.step === 'passkey_name'" aria-hidden="true" />
            <Check v-else aria-hidden="true" />
          </template>
          {{ $t(`settings.two_factor.${step.button}`) }}
        </BusyButton>
        <button type="button" class="secondary" :disabled="busy" @click="close">
          <CircleX aria-hidden="true" />
          {{ $t('settings.cancel') }}
        </button>
      </template>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.setting-group-body {
  container-type: inline-size;
}

.two-factor-state {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0;
  font-size: 14px;
  font-weight: 500;
  color: var(--sp-card-text);

  &::before {
    content: '';
    flex: none;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--sp-card-muted);
  }

  &.on::before { background: var(--color-success); }
}

.two-factor-required {
  margin: 12px 0 0;
  padding: 10px 14px;
  background: var(--sp-card-hover);
  border-radius: 9px;
}

// Align the available actions across all methods, in every language.
.factors {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  margin-top: 16px;
}

.factor {
  grid-column: 1 / -1;
  display: grid;
  grid-template-columns: subgrid;
  align-items: center;
  column-gap: 12px;
  padding: 18px 0;
  border-top: 1px solid var(--sp-card-line);
  &:last-child { padding-bottom: 0; }

  h3 {
    margin: 0 0 3px;
    font-size: 15px;
    font-weight: 600;
  }

  small {
    display: block;
    font-size: 13px;
    line-height: 1.5;
    color: color-mix(in srgb, var(--sp-card-text) 72%, transparent);
  }

  > button {
    margin: 0;
    width: auto;
    min-height: 38px;
    height: auto;
    padding: 8px 14px;
    gap: 8px;
    font-size: 14px;
    line-height: 1.3;
    border-radius: 9px;
    svg { width: 16px; height: 16px; margin: 0; }
  }
}

.factor-icon {
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: 9px;
  background: var(--sp-accent-soft);
  color: var(--sp-accent);
  svg { width: 19px; height: 19px; }
}

@container (max-width: 510px) {
  .factors { grid-template-columns: auto minmax(0, 1fr); }
  .factor > button {
    grid-column: 1 / -1;
    margin-top: 12px;
  }
  .factor-icon { align-self: start; }
}

.passkey-table {
  grid-column: 1 / -1;
  margin-top: 16px;
  border-radius: 9px;
  border: 1px solid var(--sp-card-line);
  overflow: hidden;

  .sp-table {
    th, td { padding: 12px; }
    td:last-child { padding: 4px 8px 4px 0; }
  }

  .passkey-name {
    width: 100%;
    max-width: 0;
    font-weight: 600;
    overflow-wrap: anywhere;
  }

  .passkey-date { white-space: nowrap; font-variant-numeric: tabular-nums; }
  .date-label { display: none; }
  .sp-icon-button {
    vertical-align: middle;
    &:is(:hover, :focus-visible) { color: var(--color-danger); }
  }
}

@container (max-width: 510px) {
  .passkey-table .sp-table {
    &, tbody { display: block; }
    thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }

    tr {
      display: grid;
      grid-template-columns: minmax(0, 1fr) auto;
      align-items: center;
      gap: 6px;
      padding: 12px;
      & + tr { border-top: 1px solid var(--sp-card-line); }
    }

    td, td:last-child { padding: 0; border: 0; }
    .passkey-name { max-width: none; }
    .sp-right { grid-area: 1 / 2; }
    .passkey-date {
      grid-column: 1 / -1;
      display: flex;
      justify-content: space-between;
      gap: 8px;
      font-size: 13px;
      white-space: normal;
    }
    .date-label { display: inline; opacity: .75; }
  }
}

.factor-form {
  display: flex;
  flex-direction: column;
  gap: 14px;
  width: 100%;
  font-size: 14px;

  label { font-weight: 600; }
  input {
    margin: 6px 0 0;
    padding-inline: 14px;
    font-size: 16px;
    font-weight: 400;
    border-radius: 9px;
  }

  .code-input {
    font-size: 1.5rem;
    letter-spacing: 0.5rem;
    text-align: center;
    font-family: monospace;
  }
}

.codes-panel {
  width: 100%;

  :deep(.codes) {
    grid-template-columns: repeat(auto-fit, minmax(min(145px, 100%), 1fr));
    text-align: center;
    padding: 12px;
    border-radius: 9px;
    background: var(--panel-item-background-color);
  }

  :deep(.codes code) {
    overflow-wrap: anywhere;
    color: var(--panel-item-text-color);
  }

  :deep(.codes-actions button) {
    min-height: var(--button-height);
    height: auto;
    padding: 10px;
    gap: 8px;
    white-space: normal;
    line-height: 1.25;
    overflow-wrap: anywhere;
  }
  :deep(.codes-actions button svg) { width: 18px; height: 18px; margin: 0; }
}
</style>
