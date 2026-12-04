<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import QRCode from 'qrcode'
import { Smartphone, Fingerprint, KeyRound, Trash2, Plus, CircleX, Check, Copy, Download, RefreshCw } from 'lucide-vue-next'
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
const totpQr = ref('')
const totpCode = ref('')
const passkeyName = ref('')
const recoveryCodes = ref([])
const busy = ref(false)
const passwordInput = ref(null)
const codeInput = ref(null)

onMounted(async () => {
  try {
    status.value = await getTwoFactorStatus()
  } catch (error) {
    toast.error(t.value('settings.two_factor.load_failed'))
  }
})

// "4 Dec 2026", in the browser's own date style.
const formatDate = (value) => new Date(value).toLocaleDateString(undefined, { dateStyle: 'medium' })


const open = (step, extra = {}) => {
  dialog.value = { step, ...extra }
  if (step === 'password') {
    password.value = ''
    nextTick(() => passwordInput.value?.focus())
  }
}

const close = () => {
  dialog.value = null
  password.value = ''
  totpSetup.value = null
  totpQr.value = ''
  totpCode.value = ''
  passkeyName.value = ''
}

const showCodesIfAny = (data) => {
  status.value = data
  if (data.recovery_codes && data.recovery_codes.length) {
    recoveryCodes.value = data.recovery_codes
    dialog.value = { step: 'codes' }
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
  return false
}

// Each action first asks for the password, then runs with it.
const actions = {
  async totp_setup() {
    totpSetup.value = await startTotpSetup(password.value)
    totpQr.value = await QRCode.toString(totpSetup.value.otpauth_uri, { type: 'svg', margin: 1 })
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

const codesText = computed(() => recoveryCodes.value.join('\n'))

const copyCodes = async () => {
  try {
    await navigator.clipboard.writeText(codesText.value)
    toast.success(t.value('settings.two_factor.codes_copied'))
  } catch (error) {
    toast.error(t.value('settings.two_factor.copy_failed'))
  }
}

const downloadCodes = () => {
  const blob = new Blob([codesText.value + '\n'], { type: 'text/plain' })
  const link = document.createElement('a')
  link.href = URL.createObjectURL(blob)
  link.download = `${window.location.hostname}-recovery-codes.txt`
  link.click()
  URL.revokeObjectURL(link.href)
}

const finishCodes = () => {
  recoveryCodes.value = []
  close()
}

const overlayClick = (e) => {
  // The recovery codes are only shown once, so don't lose them to a stray click.
  if (dialog.value?.step !== 'codes' && !e.target.closest('.user-form')) {
    close()
  }
}
</script>

<template>
  <div class="setting-group-body" v-if="status">
    <p class="two-factor-state" :class="{ on: status.enabled }">
      {{ status.enabled ? $t('settings.two_factor.state_on') : $t('settings.two_factor.state_off') }}
    </p>

    <div class="factors">
    <!-- Authenticator app -->
    <div class="factor">
      <div class="factor-icon"><Smartphone /></div>
      <div class="factor-body">
        <h6>{{ $t('settings.two_factor.totp_title') }}</h6>
        <small>{{ status.totp_enabled ? $t('settings.two_factor.on') : $t('settings.two_factor.totp_hint') }}</small>
      </div>
      <button v-if="!status.totp_enabled" @click="open('password', { action: 'totp_setup' })">
        <Plus />
        {{ $t('settings.two_factor.set_up') }}
      </button>
      <button v-else class="secondary" @click="open('password', { action: 'totp_disable' })">
        <CircleX />
        {{ $t('settings.two_factor.turn_off') }}
      </button>
    </div>

    <!-- Passkeys -->
    <div class="factor">
      <div class="factor-icon"><Fingerprint /></div>
      <div class="factor-body">
        <h6>{{ $t('settings.two_factor.passkeys_title') }}</h6>
        <small v-if="!canUsePasskeys">{{ $t('settings.two_factor.passkeys_unsupported') }}</small>
        <small v-else>{{ $t('settings.two_factor.passkeys_hint') }}</small>
      </div>
      <button v-if="canUsePasskeys" @click="open('password', { action: 'passkey_add' })">
        <Plus />
        {{ $t('settings.two_factor.add_passkey') }}
      </button>
      <div class="passkey-table" v-if="status.passkeys.length">
        <table class="sp-table">
          <thead>
            <tr>
              <th>{{ $t('settings.two_factor.column_name') }}</th>
              <th class="passkey-added">{{ $t('settings.two_factor.column_added') }}</th>
              <th>{{ $t('settings.two_factor.column_last_used') }}</th>
              <th><span class="sp-visually-hidden">{{ $t('settings.two_factor.remove_passkey') }}</span></th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="passkey in status.passkeys" :key="passkey.id">
              <td class="passkey-name" :title="passkey.name">{{ passkey.name }}</td>
              <td class="passkey-date passkey-added">{{ formatDate(passkey.created_at) }}</td>
              <td class="passkey-date">
                <template v-if="passkey.last_used_at">{{ formatDate(passkey.last_used_at) }}</template>
                <span v-else class="sp-muted">{{ $t('settings.two_factor.not_used') }}</span>
              </td>
              <td class="sp-right">
                <button
                  class="sp-icon-button"
                  :title="$t('settings.two_factor.remove_passkey')"
                  :aria-label="$t('settings.two_factor.remove_passkey')"
                  @click="open('password', { action: 'passkey_delete', passkey })"
                >
                  <Trash2 />
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Recovery codes -->
    <div class="factor" v-if="status.enabled">
      <div class="factor-icon"><KeyRound /></div>
      <div class="factor-body">
        <h6>{{ $t('settings.two_factor.recovery_title') }}</h6>
        <small>{{ $t('settings.two_factor.recovery_remaining', { count: status.recovery_codes_remaining }) }}</small>
      </div>
      <button class="secondary" @click="open('password', { action: 'regenerate' })">
        <RefreshCw />
        {{ $t('settings.two_factor.new_codes') }}
      </button>
    </div>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: !!dialog }" @click="overlayClick">
    <div class="user-form" v-if="dialog">
      <!-- Current password -->
      <template v-if="dialog.step === 'password'">
        <h2>{{ $t('settings.two_factor.confirm_password_title') }}</h2>
        <p>{{ $t('settings.two_factor.confirm_password_description') }}</p>
        <div class="input-container">
          <label for="two_factor_password">{{ $t('settings.users.current_password') }}</label>
          <input
            id="two_factor_password"
            ref="passwordInput"
            type="password"
            v-model="password"
            autocomplete="current-password"
            @keyup.enter="submitPassword"
          />
        </div>
        <div class="button-bar">
          <button @click="submitPassword" :disabled="busy">
            <Check />
            {{ $t('settings.two_factor.continue') }}
          </button>
          <button class="secondary" @click="close">
            <CircleX />
            {{ $t('settings.users.close') }}
          </button>
        </div>
      </template>

      <!-- Authenticator app setup -->
      <template v-else-if="dialog.step === 'totp'">
        <h2>{{ $t('settings.two_factor.totp_title') }}</h2>
        <p>{{ $t('settings.two_factor.scan_description') }}</p>
        <div class="qr" v-html="totpQr"></div>
        <details class="manual-key">
          <summary>{{ $t('settings.two_factor.cant_scan') }}</summary>
          <code>{{ totpSetup.secret }}</code>
        </details>
        <div class="input-container">
          <label for="two_factor_setup_code">{{ $t('auth.two_factor.code') }}</label>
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
            @keyup.enter="submitTotp"
          />
        </div>
        <div class="button-bar">
          <button @click="submitTotp" :disabled="busy">
            <Check />
            {{ $t('settings.two_factor.turn_on') }}
          </button>
          <button class="secondary" @click="close">
            <CircleX />
            {{ $t('settings.users.close') }}
          </button>
        </div>
      </template>

      <!-- Name a new passkey -->
      <template v-else-if="dialog.step === 'passkey_name'">
        <h2>{{ $t('settings.two_factor.add_passkey') }}</h2>
        <p>{{ $t('settings.two_factor.passkey_name_description') }}</p>
        <div class="input-container">
          <label for="passkey_name">{{ $t('settings.two_factor.passkey_name') }}</label>
          <input
            id="passkey_name"
            type="text"
            v-model="passkeyName"
            maxlength="100"
            :placeholder="$t('settings.two_factor.passkey_name_placeholder')"
            @keyup.enter="submitPasskey"
          />
        </div>
        <div class="button-bar">
          <button @click="submitPasskey" :disabled="busy">
            <Fingerprint />
            {{ $t('settings.two_factor.create_passkey') }}
          </button>
          <button class="secondary" @click="close">
            <CircleX />
            {{ $t('settings.users.close') }}
          </button>
        </div>
      </template>

      <!-- New recovery codes, shown once -->
      <template v-else-if="dialog.step === 'codes'">
        <h2>{{ $t('settings.two_factor.recovery_title') }}</h2>
        <p>{{ $t('settings.two_factor.codes_description') }}</p>
        <ul class="codes">
          <li v-for="code in recoveryCodes" :key="code"><code>{{ code }}</code></li>
        </ul>
        <div class="button-bar codes-actions">
          <button class="secondary" @click="copyCodes">
            <Copy />
            {{ $t('settings.two_factor.copy') }}
          </button>
          <button class="secondary" @click="downloadCodes">
            <Download />
            {{ $t('settings.two_factor.download') }}
          </button>
          <button class="codes-done" @click="finishCodes">
            <Check />
            {{ $t('settings.two_factor.saved_them') }}
          </button>
        </div>
      </template>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.two-factor-state {
  margin: 0 0 12px;
  font-size: 14px;
  color: var(--sp-card-muted);
  &.on {
    color: var(--panel-text-color);
    font-weight: 600;
  }
}

.setting-group-body {
  container-type: inline-size;
}

// One grid for every row, so the buttons on the right all take the width of
// the widest one, whatever the language.
.factors {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
}

.factor {
  grid-column: 1 / -1;
  display: grid;
  grid-template-columns: subgrid;
  align-items: center;
  column-gap: 12px;
  padding: 12px 16px;
  margin-bottom: 8px;
  background: var(--panel-section-background-color-alt);
  border-radius: var(--panel-border-radius);

  h6 {
    margin: 0;
  }

  small {
    font-size: 0.75rem;
    color: var(--panel-text-color-alt);
  }

  > button {
    // The global button style is width: fit-content, which stops a button
    // stretching to fill its grid cell, and adds a right margin to any
    // button that is not the last child.
    width: auto;
    margin: 0;
    justify-self: stretch;
    white-space: nowrap;
    justify-content: center;
  }
}

// On a narrow screen the buttons go under the text, full width, so the
// descriptions aren't squeezed into a thin column.
@container (max-width: 480px) {
  .factors {
    grid-template-columns: auto minmax(0, 1fr);
  }
  .factor > button {
    grid-column: 2;
    margin-top: 10px;
  }
  .factor-icon {
    align-self: start;
  }
}

// The passkeys, in the same table style as the other lists in settings.
.passkey-table {
  grid-column: 1 / -1;
  margin-top: 12px;
  border-radius: 8px;
  overflow: hidden;

  .sp-table {
    th,
    td {
      padding: 8px 12px;
    }
    td:last-child {
      padding: 4px 8px 4px 0;
    }
  }

  // The name takes whatever the dates leave, and is cut short with "…"
  .passkey-name {
    width: 100%;
    max-width: 0;
    font-weight: 500;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .passkey-date {
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .sp-icon-button {
    margin: 0;
    vertical-align: middle;
  }
}

// No room for the Added column on a phone.
@container (max-width: 480px) {
  .passkey-table .passkey-added {
    display: none;
  }
}

.factor-icon svg {
  width: 1.6rem;
  height: 1.6rem;
}

.factor-body {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.qr {
  align-self: center;
  width: 200px;
  height: 200px;
  padding: 8px;
  background: #fff;
  border-radius: 8px;
  :deep(svg) {
    width: 100%;
    height: 100%;
  }
}

.manual-key {
  font-size: 0.85rem;
  code {
    display: block;
    margin-top: 6px;
    word-break: break-all;
    user-select: all;
  }
}

.code-input {
  font-size: 1.5rem;
  letter-spacing: 0.5rem;
  text-align: center;
  font-family: monospace;
}

.codes {
  list-style: none;
  padding: 0;
  margin: 0;
  width: 100%;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px 16px;
  code {
    font-size: 1rem;
    user-select: all;
  }
}

.button-bar {
  display: flex;
  gap: 8px;
  width: 100%;
  flex-wrap: wrap;
  button {
    flex: 1;
    white-space: nowrap;
  }
}

// Copy and Download share a row; the button that closes the dialog gets a
// row of its own, so none of the labels wrap.
.codes-actions {
  display: grid;
  grid-template-columns: 1fr 1fr;
  button {
    width: 100%;
  }
  .codes-done {
    grid-column: 1 / -1;
  }
}

.user-form-overlay {
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background: var(--overlay-background-color);
  backdrop-filter: blur(10px);
  z-index: 230;
  opacity: 0;
  pointer-events: none;
  transition: all 0.3s ease;

  h2 {
    margin-bottom: 0;
    font-size: 22px;
    color: var(--panel-text-color);
  }

  p {
    margin: 0;
  }

  .user-form {
    position: absolute;
    bottom: 0;
    left: 50%;
    transform: translate(-50%, 100%);
    width: min(500px, 100vw);
    max-height: 100vh;
    overflow-y: auto;
    background: var(--panel-background-color);
    color: var(--panel-text-color);
    padding: 20px;
    border-radius: 10px 10px 0 0;
    box-shadow: 0 0 100px 0 rgba(0, 0, 0, 0.5);
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 12px;
    transition: all 0.3s ease;
  }

  .input-container {
    width: 100%;
  }

  &.active {
    opacity: 1;
    pointer-events: auto;
    .user-form {
      transform: translate(-50%, 0%);
    }
  }
}
</style>
