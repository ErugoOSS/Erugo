<script setup>
import { formatLocale } from '../../lib/languages'
import { ref, computed, onMounted, nextTick } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Plus, Trash2, CircleX, Check, Copy, KeyRound } from 'lucide-vue-next'
import { getApiTokens, createApiToken, revokeApiToken } from '../../api'
import BusyButton from '../busyButton.vue'
import SlideUpSheet from '../SlideUpSheet.vue'

// Your own API tokens, for scripts and tools that upload and manage shares.
// A new token is shown once, right after it is made.

defineProps({ email: { type: String, required: true } })

const { t } = useTranslate()
const toast = useToast()

const status = ref(null)
const busy = ref(false)

// The dialog. `step` is one of:
//   create   name, scopes, expiry and (if the account has one) the password
//   created  the new token, shown once
//   revoke   confirm revoking `token`
const dialog = ref(null)
const form = ref({ name: '', abilities: [], expiry: '90', password: '' })
const newToken = ref('')
const copyButton = ref(null)
const passwordInput = ref(null)

// Scope names have a colon and a dash in them, which translation keys can't.
const scopeKey = (ability) => ability.replace(/[:-]/g, '_')

const expiryChoices = [
  { value: '30', label: 'settings.api_tokens.expiry_30' },
  { value: '90', label: 'settings.api_tokens.expiry_90' },
  { value: '365', label: 'settings.api_tokens.expiry_365' },
  { value: '', label: 'settings.api_tokens.expiry_never' }
]

const atLimit = computed(() => !!status.value && status.value.tokens.length >= status.value.max_tokens)

onMounted(async () => {
  try {
    status.value = await getApiTokens()
  } catch (error) {
    toast.error(t.value('settings.api_tokens.load_failed'))
  }
})

// "4 Dec 2026", in the selected language.
const formatDate = (value) => new Date(value).toLocaleDateString(formatLocale.value, { dateStyle: 'medium' })

const openCreate = () => {
  form.value = { name: '', abilities: ['shares:create'], expiry: '90', password: '' }
  dialog.value = { step: 'create' }
}

const close = () => {
  dialog.value = null
  newToken.value = ''
  form.value.password = ''
}

const canCreate = computed(
  () =>
    form.value.name.trim() !== '' &&
    form.value.abilities.length > 0 &&
    (!status.value?.password_required || form.value.password !== '')
)

const submitCreate = async () => {
  if (busy.value || !canCreate.value) {
    return
  }
  busy.value = true
  try {
    const data = await createApiToken(
      form.value.name.trim(),
      form.value.abilities,
      form.value.expiry === '' ? null : Number(form.value.expiry),
      form.value.password
    )
    status.value = data
    newToken.value = data.plain_text_token
    form.value.password = ''
    dialog.value = { step: 'created' }
    nextTick(() => copyButton.value?.focus())
  } catch (error) {
    if (error.code === 'INVALID_PASSWORD') {
      toast.error(t.value('settings.api_tokens.wrong_password'))
      form.value.password = ''
      nextTick(() => passwordInput.value?.focus())
    } else if (error.code === 'TOO_MANY_API_TOKENS') {
      toast.error(t.value('settings.api_tokens.too_many', { count: status.value.max_tokens }))
      close()
    } else if (error.code === 'API_TOKENS_DISABLED') {
      status.value = { ...status.value, enabled: false }
      toast.error(t.value('settings.api_tokens.turned_off'))
      close()
    } else {
      toast.error(t.value('settings.api_tokens.create_failed'))
    }
  } finally {
    busy.value = false
  }
}

const copyToken = async () => {
  try {
    await navigator.clipboard.writeText(newToken.value)
    toast.success(t.value('settings.api_tokens.copied'))
  } catch (error) {
    toast.error(t.value('settings.api_tokens.copy_failed'))
  }
}

const submitRevoke = async () => {
  if (busy.value) {
    return
  }
  busy.value = true
  try {
    status.value = await revokeApiToken(dialog.value.token.id)
    toast.success(t.value('settings.api_tokens.revoked'))
  } catch (error) {
    toast.error(t.value('settings.api_tokens.revoke_failed'))
  } finally {
    busy.value = false
    close()
  }
}

// Only the explicit acknowledgement may dismiss a freshly issued token.
const canDismiss = () => !busy.value && dialog.value?.step !== 'created'
const sheetTitle = computed(() => {
  if (dialog.value?.step === 'created') return t.value('settings.api_tokens.created_title')
  if (dialog.value?.step === 'revoke') return t.value('settings.api_tokens.revoke')
  return t.value('settings.api_tokens.new_token')
})
const sheetDescription = computed(() => {
  if (dialog.value?.step === 'created') return t.value('settings.api_tokens.created_description')
  if (dialog.value?.step === 'revoke') return t.value('settings.api_tokens.revoke_confirm', { name: dialog.value.token.name })
  return ''
})
</script>

<template>
  <div class="setting-group-body" v-if="status">
    <p class="help-text tokens-off" v-if="!status.enabled">
      {{ $t('settings.api_tokens.turned_off') }}
    </p>

    <div class="tokens-head">
      <p class="tokens-count">
        {{ $t('settings.api_tokens.count', { count: status.tokens.length, max: status.max_tokens }) }}
      </p>
      <button type="button" aria-haspopup="dialog" @click="openCreate" :disabled="!status.enabled || atLimit">
        <Plus aria-hidden="true" />
        {{ $t('settings.api_tokens.new_token') }}
      </button>
    </div>

    <div class="token-table" v-if="status.tokens.length">
      <table class="sp-table">
        <thead>
          <tr>
            <th>{{ $t('settings.api_tokens.column_name') }}</th>
            <th>{{ $t('settings.api_tokens.column_created') }}</th>
            <th>{{ $t('settings.api_tokens.column_last_used') }}</th>
            <th>{{ $t('settings.api_tokens.column_expires') }}</th>
            <th><span class="sp-visually-hidden">{{ $t('settings.api_tokens.revoke') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="token in status.tokens" :key="token.id">
            <td class="token-name" :title="`${token.name} (${token.abilities.join(', ')})`">
              {{ token.name }}
              <small>{{ token.abilities.join(', ') }}</small>
            </td>
            <td class="token-date">
              <span class="date-label" aria-hidden="true">{{ $t('settings.api_tokens.column_created') }}</span>
              {{ formatDate(token.created_at) }}
            </td>
            <td class="token-date">
              <span class="date-label" aria-hidden="true">{{ $t('settings.api_tokens.column_last_used') }}</span>
              <template v-if="token.last_used_at">{{ formatDate(token.last_used_at) }}</template>
              <span v-else class="sp-muted">{{ $t('settings.api_tokens.not_used') }}</span>
            </td>
            <td class="token-date">
              <span class="date-label" aria-hidden="true">{{ $t('settings.api_tokens.column_expires') }}</span>
              <span v-if="token.expired" class="token-expired">{{ $t('settings.api_tokens.expired') }}</span>
              <template v-else-if="token.expires_at">{{ formatDate(token.expires_at) }}</template>
              <span v-else class="sp-muted">{{ $t('settings.api_tokens.never') }}</span>
            </td>
            <td class="sp-right">
              <button
                type="button"
                aria-haspopup="dialog"
                class="sp-icon-button"
                :title="$t('settings.api_tokens.revoke')"
                :aria-label="`${$t('settings.api_tokens.revoke')} · ${token.name}`"
                @click="dialog = { step: 'revoke', token }"
              >
                <Trash2 aria-hidden="true" />
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-else class="sp-empty">
      <KeyRound aria-hidden="true" />
      {{ $t('settings.api_tokens.none') }}
    </div>
  </div>

  <SlideUpSheet
    :open="!!dialog"
    :title="sheetTitle"
    :description="sheetDescription"
    :before-close="canDismiss"
    teleport-to="body"
    @close="close"
  >
    <template #title>
      <Trash2 v-if="dialog?.step === 'revoke'" aria-hidden="true" />
      <KeyRound v-else aria-hidden="true" />
      {{ sheetTitle }}
    </template>

    <form v-if="dialog?.step === 'create'" id="api-token-form" class="token-form" @submit.prevent="submitCreate">
      <label>
        {{ $t('settings.api_tokens.column_name') }}
        <input
          id="api_token_name"
          type="text"
          autocomplete="off"
          v-model="form.name"
          maxlength="100"
          :placeholder="$t('settings.api_tokens.name_placeholder')"
          :readonly="busy"
          data-autofocus
        />
      </label>
      <fieldset class="scopes" :disabled="busy">
        <legend>{{ $t('settings.api_tokens.scopes') }}</legend>
        <label class="scope" v-for="ability in status.abilities" :key="ability">
          <input type="checkbox" :id="`api_token_scope_${scopeKey(ability)}`" :value="ability" v-model="form.abilities" />
          <span>
            {{ $t(`settings.api_tokens.scope.${scopeKey(ability)}`) }}
            <small>{{ $t(`settings.api_tokens.scope_help.${scopeKey(ability)}`) }}</small>
          </span>
        </label>
      </fieldset>
      <label>
        {{ $t('settings.api_tokens.column_expires') }}
        <select id="api_token_expiry" v-model="form.expiry" :disabled="busy">
          <option v-for="choice in expiryChoices" :key="choice.value" :value="choice.value">
            {{ $t(choice.label) }}
          </option>
        </select>
      </label>
      <!-- Give password managers the account identity so they leave the token name alone. -->
      <input v-if="status.password_required" type="text" hidden autocomplete="username" :value="email" />
      <label v-if="status.password_required">
        {{ $t('settings.users.current_password') }}
        <input
          id="api_token_password"
          ref="passwordInput"
          type="password"
          v-model="form.password"
          autocomplete="current-password"
          :readonly="busy"
        />
      </label>
    </form>
    <code v-else-if="dialog?.step === 'created'" class="new-token">{{ newToken }}</code>

    <template #footer-end>
      <template v-if="dialog?.step === 'created'">
        <button ref="copyButton" type="button" class="secondary" @click="copyToken">
          <Copy aria-hidden="true" />
          {{ $t('settings.api_tokens.copy') }}
        </button>
        <button type="button" @click="close">
          <Check aria-hidden="true" />
          {{ $t('settings.api_tokens.saved_it') }}
        </button>
      </template>
      <template v-else>
        <BusyButton v-if="dialog?.step === 'revoke'" type="button" :busy="busy" @click="submitRevoke">
          <template #icon><Trash2 aria-hidden="true" /></template>
          {{ $t('settings.api_tokens.revoke') }}
        </BusyButton>
        <BusyButton v-else form="api-token-form" type="submit" :busy="busy" :disabled="!canCreate">
          <template #icon><KeyRound aria-hidden="true" /></template>
          {{ $t('settings.api_tokens.create') }}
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

.tokens-off {
  margin: 0 0 14px;
  padding: 10px 14px;
  background: var(--sp-card-hover);
  border-radius: 9px;
}

.tokens-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;

  button {
    margin: 0;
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

.tokens-count {
  margin: 0;
  font-size: 14px;
  color: var(--sp-card-muted);
}

.token-table {
  border-radius: 9px;
  border: 1px solid var(--sp-card-line);
  overflow: hidden;

  .sp-table {
    th, td { padding: 12px; }
    td:last-child { padding: 4px 8px 4px 0; }
  }

  .token-name {
    width: 100%;
    max-width: 0;
    font-weight: 600;
    overflow-wrap: anywhere;

    small {
      display: block;
      font-weight: 400;
      line-height: 1.5;
    }
  }

  .token-date { white-space: nowrap; font-variant-numeric: tabular-nums; }
  .date-label { display: none; }
  .token-expired { color: var(--color-danger); font-weight: 600; }
  .sp-icon-button {
    vertical-align: middle;
    &:is(:hover, :focus-visible) { color: var(--color-danger); }
  }
}

// Stack the dates beneath the name instead of squeezing out the token name.
@container (max-width: 640px) {
  .token-table .sp-table {
    &, tbody { display: block; }
    thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); }

    tr {
      display: grid;
      grid-template-columns: minmax(0, 1fr) auto;
      align-items: start;
      gap: 6px;
      padding: 12px;
      & + tr { border-top: 1px solid var(--sp-card-line); }
    }

    td, td:last-child { padding: 0; border: 0; }
    .token-name { max-width: none; margin-bottom: 4px; }
    .sp-right { grid-area: 1 / 2; }
    .token-date {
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

.token-form {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  width: 100%;
  font-size: 14px;

  label, legend { font-size: inherit; font-weight: 600; }
  legend { float: none; padding: 0; margin: 0 0 6px; }

  input:not([type='checkbox']), select {
    margin: 6px 0 0;
    font-size: 16px;
    font-weight: 400;
    border-radius: 9px;
    height: 44px;
    padding-left: 13px;
  }
}

.scopes {
  min-width: 0;
  border: 0;
  margin: 0;
  padding: 0;
}

.scope {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  cursor: pointer;
  padding: 10px 12px;
  background: var(--panel-item-background-color);
  color: var(--panel-item-text-color);
  border-radius: 9px;

  & + & { margin-top: 6px; }
  input {
    width: 18px;
    height: 18px;
    margin: 1px 0 0;
    accent-color: var(--link-color);
    cursor: pointer;
    flex: none;
    &:focus-visible { outline: 2px solid var(--input-border-color-focus); outline-offset: 2px; }
  }
  small {
    display: block;
    font-size: 13px;
    font-weight: 400;
    line-height: 1.4;
    opacity: .8;
  }
}

.new-token {
  display: block;
  width: 100%;
  padding: 14px;
  font-size: 15px;
  overflow-wrap: anywhere;
  user-select: all;
  background: var(--panel-item-background-color);
  color: var(--panel-item-text-color);
  border-radius: 9px;
}
</style>
