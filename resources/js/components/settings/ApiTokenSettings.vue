<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Plus, Trash2, CircleX, Check, Copy, KeyRound } from 'lucide-vue-next'
import { getApiTokens, createApiToken, revokeApiToken } from '../../api'

// Your own API tokens, for scripts and tools that upload and manage shares.
// A new token is shown once, right after it is made.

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
const nameInput = ref(null)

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

// "4 Dec 2026", in the browser's own date style.
const formatDate = (value) => new Date(value).toLocaleDateString(undefined, { dateStyle: 'medium' })

const openCreate = () => {
  form.value = { name: '', abilities: ['shares:create'], expiry: '90', password: '' }
  dialog.value = { step: 'create' }
  nextTick(() => nameInput.value?.focus())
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
  } catch (error) {
    if (error.code === 'INVALID_PASSWORD') {
      toast.error(t.value('settings.api_tokens.wrong_password'))
      form.value.password = ''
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

const overlayClick = (e) => {
  // The new token is only shown once, so don't lose it to a stray click.
  if (dialog.value?.step !== 'created' && !e.target.closest('.user-form')) {
    close()
  }
}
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
      <button @click="openCreate" :disabled="!status.enabled || atLimit">
        <Plus />
        {{ $t('settings.api_tokens.new_token') }}
      </button>
    </div>

    <div class="token-table" v-if="status.tokens.length">
      <table class="sp-table">
        <thead>
          <tr>
            <th>{{ $t('settings.api_tokens.column_name') }}</th>
            <th class="token-created">{{ $t('settings.api_tokens.column_created') }}</th>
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
            <td class="token-date token-created">{{ formatDate(token.created_at) }}</td>
            <td class="token-date">
              <template v-if="token.last_used_at">{{ formatDate(token.last_used_at) }}</template>
              <span v-else class="sp-muted">{{ $t('settings.api_tokens.not_used') }}</span>
            </td>
            <td class="token-date">
              <span v-if="token.expired" class="token-expired">{{ $t('settings.api_tokens.expired') }}</span>
              <template v-else-if="token.expires_at">{{ formatDate(token.expires_at) }}</template>
              <span v-else class="sp-muted">{{ $t('settings.api_tokens.never') }}</span>
            </td>
            <td class="sp-right">
              <button
                class="sp-icon-button"
                :title="$t('settings.api_tokens.revoke')"
                :aria-label="$t('settings.api_tokens.revoke')"
                @click="dialog = { step: 'revoke', token }"
              >
                <Trash2 />
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else class="tokens-empty">{{ $t('settings.api_tokens.none') }}</p>
  </div>

  <div class="user-form-overlay" :class="{ active: !!dialog }" @click="overlayClick">
    <div class="user-form" v-if="dialog">
      <!-- New token -->
      <template v-if="dialog.step === 'create'">
        <h2>{{ $t('settings.api_tokens.new_token') }}</h2>
        <div class="input-container">
          <label for="api_token_name">{{ $t('settings.api_tokens.column_name') }}</label>
          <input
            id="api_token_name"
            ref="nameInput"
            type="text"
            v-model="form.name"
            maxlength="100"
            :placeholder="$t('settings.api_tokens.name_placeholder')"
          />
        </div>

        <div class="scopes">
          <label class="scopes-label">{{ $t('settings.api_tokens.scopes') }}</label>
          <div class="scope" v-for="ability in status.abilities" :key="ability">
            <div class="checkbox-container">
              <input type="checkbox" :id="`api_token_scope_${scopeKey(ability)}`" :value="ability" v-model="form.abilities" />
              <label :for="`api_token_scope_${scopeKey(ability)}`">
                {{ $t(`settings.api_tokens.scope.${scopeKey(ability)}`) }}
              </label>
            </div>
            <p class="help-text">{{ $t(`settings.api_tokens.scope_help.${scopeKey(ability)}`) }}</p>
          </div>
        </div>

        <div class="input-container">
          <label for="api_token_expiry">{{ $t('settings.api_tokens.column_expires') }}</label>
          <select id="api_token_expiry" v-model="form.expiry">
            <option v-for="choice in expiryChoices" :key="choice.value" :value="choice.value">
              {{ $t(choice.label) }}
            </option>
          </select>
        </div>

        <div class="input-container" v-if="status.password_required">
          <label for="api_token_password">{{ $t('settings.users.current_password') }}</label>
          <input
            id="api_token_password"
            type="password"
            v-model="form.password"
            autocomplete="current-password"
            @keyup.enter="submitCreate"
          />
        </div>

        <div class="button-bar">
          <button @click="submitCreate" :disabled="busy || !canCreate">
            <KeyRound />
            {{ $t('settings.api_tokens.create') }}
          </button>
          <button class="secondary" @click="close">
            <CircleX />
            {{ $t('settings.users.close') }}
          </button>
        </div>
      </template>

      <!-- The new token, shown once -->
      <template v-else-if="dialog.step === 'created'">
        <h2>{{ $t('settings.api_tokens.created_title') }}</h2>
        <p>{{ $t('settings.api_tokens.created_description') }}</p>
        <code class="new-token">{{ newToken }}</code>
        <div class="button-bar">
          <button class="secondary" @click="copyToken">
            <Copy />
            {{ $t('settings.api_tokens.copy') }}
          </button>
          <button @click="close">
            <Check />
            {{ $t('settings.api_tokens.saved_it') }}
          </button>
        </div>
      </template>

      <!-- Revoke a token -->
      <template v-else-if="dialog.step === 'revoke'">
        <h2>{{ $t('settings.api_tokens.revoke') }}</h2>
        <p>{{ $t('settings.api_tokens.revoke_confirm', { name: dialog.token.name }) }}</p>
        <div class="button-bar">
          <button @click="submitRevoke" :disabled="busy">
            <Trash2 />
            {{ $t('settings.api_tokens.revoke') }}
          </button>
          <button class="secondary" @click="close">
            <CircleX />
            {{ $t('settings.users.close') }}
          </button>
        </div>
      </template>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.setting-group-body {
  container-type: inline-size;
}

.tokens-off {
  margin: 0 0 12px;
}

.tokens-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 12px;

  button {
    margin: 0;
    white-space: nowrap;
  }
}

.tokens-count,
.tokens-empty {
  margin: 0;
  font-size: 14px;
  color: var(--sp-card-muted);
}

// The tokens, in the same table style as the passkeys and the other lists
// in settings.
.token-table {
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
  .token-name {
    width: 100%;
    max-width: 0;
    font-weight: 500;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;

    small {
      display: block;
      font-weight: 400;
      font-size: 0.75rem;
      color: var(--panel-text-color-alt);
      overflow: hidden;
      text-overflow: ellipsis;
    }
  }

  .token-date {
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }

  .token-expired {
    font-weight: 600;
  }

  .sp-icon-button {
    margin: 0;
    vertical-align: middle;
  }
}

// No room for the Created column on a phone.
@container (max-width: 480px) {
  .token-table .token-created {
    display: none;
  }
}

.scopes {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 8px;

  .scopes-label {
    display: block;
  }

  // The shared checkbox style keeps a second row free under the label,
  // which would push the description away from it.
  .scope .checkbox-container {
    grid-template-rows: auto;
  }

  .scope .help-text {
    margin: 2px 0 0 30px;
    font-size: 0.8rem;
    color: var(--panel-text-color-alt);
  }
}

.new-token {
  display: block;
  width: 100%;
  padding: 12px;
  font-size: 0.95rem;
  word-break: break-all;
  user-select: all;
  background: var(--panel-section-background-color-alt);
  color: var(--panel-text-color);
  border-radius: var(--panel-border-radius);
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
