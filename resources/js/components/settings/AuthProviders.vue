<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount, nextTick, watch } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import {
  Plus,
  Trash,
  Save,
  Check,
  Copy,
  Eye,
  EyeOff,
  ArrowLeft,
  ArrowRight,
  ExternalLink,
  Fingerprint
} from 'lucide-vue-next'
import {
  getAuthProviders,
  getAvailableProviderTypes,
  createAuthProvider,
  updateAuthProvider,
  deleteAuthProvider,
  getCallbackUrl
} from '../../api'
import { sanitizeSvg } from '../../lib/sanitize'
import BusyButton from '../busyButton.vue'
import SettingsGroup from './SettingsGroup.vue'
import SlideUpSheet from '../SlideUpSheet.vue'

// Auth providers: the outside services (Google, Microsoft, any OpenID Connect
// server) that people can sign in with.
//
// Built the same way as NotificationChannels.vue, and sharing its styles: a
// list on the page, and a sheet that slides up for adding and editing. First
// a choice of type (adding only), then the form. Each provider is saved from
// the sheet. The page's own save button has nothing to do with them.
//
// The form's fields come from what the server says each type needs, so a new
// type or field only has to be added there and to the translations.

const { t } = useTranslate()
const toast = useToast()

const loaded = ref(false)
const types = ref([])
const providers = ref([])

// Sign-in through a provider needs a real domain name to come back to, so on
// localhost providers can be looked at but not added or changed.
const onLocalhost = window.location.hostname === 'localhost'

const addButton = ref(null)
const sheetContent = ref(null)
const callbackField = ref(null)

const typeOf = (providerClass) => types.value.find((type) => type.class === providerClass)

const configLabel = (key) => t.value(`settings.system.auth_provider_config_${key}`)

// The server says which fields hold credentials. The guess by name is for a
// type it didn't say it for.
const isSecret = (providerClass, key) =>
  typeOf(providerClass)?.secret_keys?.includes(key) ?? /secret|token|password|key/.test(key)

const load = async () => {
  try {
    const [availableTypes, saved] = await Promise.all([getAvailableProviderTypes(), getAuthProviders()])
    types.value = availableTypes
    providers.value = saved
    loaded.value = true
  } catch (error) {
    toast.error(t.value('settings.system.auth_providers_load_failed'))
  }
}

onMounted(load)

// ---------------------------------------------------------------------------
// The sheet
// ---------------------------------------------------------------------------

// step is "type" (choosing what to add), "form", "delete" or "discard". The
// last two are questions asked in place of the form. `provider` is the saved
// provider being edited, or null for a new one.
const sheet = reactive({ open: false, step: 'type', provider: null, draft: null })

const newUuid = () => {
  // randomUUID is only there on https and localhost.
  if (window.crypto?.randomUUID) return window.crypto.randomUUID()
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
  })
}

const blankDraft = () => ({
  class: '',
  name: '',
  enabled: false,
  allow_registration: false,
  config: {},
  // Which secrets are saved. Their values never come back from the server.
  secrets: {},
  // Which secret fields are showing what is typed in them.
  shown: {},
  uuid: '',
  callbackUrl: '',
  errors: {},
  dirty: false,
  saving: false,
  deleting: false
})

// A new provider gets its uuid here, before it is saved. The callback URL is
// made from it, and that has to be given to the identity provider before the
// client ID and secret it hands back can be filled in.
const newDraft = (type, from = null) => {
  const draft = blankDraft()
  draft.class = type.class
  draft.config = { ...type.provider_config }
  // The name starts as the type's own ("Google"). Going back to change the
  // type keeps a name that was typed in, along with the two switches.
  const typedName = from && from.name !== typeOf(from.class)?.name ? from.name : ''
  draft.name = typedName || type.name
  draft.enabled = from ? from.enabled : false
  draft.allow_registration = from ? from.allow_registration : false
  draft.uuid = from?.uuid || newUuid()
  draft.callbackUrl = from?.callbackUrl || ''
  draft.dirty = !!from?.dirty
  return draft
}

const draftFor = (provider) => {
  const draft = blankDraft()
  draft.class = provider.class
  draft.name = provider.name
  draft.enabled = provider.enabled
  draft.allow_registration = provider.allow_registration
  for (const [key, value] of Object.entries(provider.provider_config || {})) {
    draft.config[key] = value ?? ''
  }
  draft.secrets = { ...(provider.secrets_set || {}) }
  draft.uuid = provider.uuid
  draft.callbackUrl = provider.callback_url
  return draft
}

const loadCallbackUrl = async (draft) => {
  if (draft.callbackUrl || onLocalhost) return
  try {
    draft.callbackUrl = await getCallbackUrl(draft.uuid)
  } catch (error) {
    console.error(error)
  }
}

const openAdd = () => {
  sheet.provider = null
  sheet.draft = null
  sheet.step = 'type'
  sheet.open = true
}

const openEdit = (provider) => {
  sheet.provider = provider
  sheet.draft = draftFor(provider)
  sheet.step = 'form'
  sheet.open = true
}

const chooseType = (type) => {
  sheet.draft = newDraft(type, sheet.draft)
  sheet.step = 'form'
  loadCallbackUrl(sheet.draft)
}

const busy = computed(() => !!sheet.draft && (sheet.draft.saving || sheet.draft.deleting))

// The sheet asks before it closes on a click outside or on Escape. Those are
// easy to do by accident, and a half-typed form shouldn't be lost to one.
// Its Cancel and close buttons are a clear enough "no", so they just close.
const beforeClose = (reason) => {
  if (busy.value) return false
  if (sheet.step === 'delete' || sheet.step === 'discard') {
    if (reason === 'button') return true
    sheet.step = 'form'
    return false
  }
  if (reason !== 'button' && sheet.step === 'form' && sheet.draft?.dirty) {
    sheet.step = 'discard'
    return false
  }
  return true
}

const closeSheet = () => {
  if (busy.value) return
  sheet.open = false
}

// Put the cursor somewhere sensible each time the sheet shows something new.
watch(
  () => [sheet.open, sheet.step],
  async ([open]) => {
    if (!open) return
    await nextTick()
    // The buttons are in the sheet's footer, outside this component's part.
    // The sheet is still sliding in, so the browser mustn't scroll the page
    // behind to "reach" it.
    sheetContent.value?.closest('[role="dialog"]')?.querySelector('[data-autofocus]')?.focus({ preventScroll: true })
  }
)

const draftType = computed(() => (sheet.draft ? typeOf(sheet.draft.class) : null))
const draftTypeName = computed(() => draftType.value?.name || sheet.provider?.provider_name || '')
const informationUrl = computed(() => draftType.value?.information_url || sheet.provider?.information_url || '')

const sheetEyebrow = computed(() => {
  if (sheet.step === 'type') return t.value('settings.system.auth_provider_new')
  return draftTypeName.value
})

const sheetTitle = computed(() => {
  if (sheet.step === 'type') return t.value('settings.system.select_auth_provider')
  if (sheet.step === 'delete') return t.value('settings.system.delete_auth_provider')
  if (sheet.step === 'discard') return t.value('notification_channels.discard_title')
  if (onLocalhost) return sheet.provider.name
  return t.value(sheet.provider ? 'settings.system.auth_provider_edit_title' : 'settings.system.auth_provider_add_title')
})

// Under the form's title goes what the server says about this type of provider.
const sheetDescription = computed(() => {
  if (sheet.step === 'type') return t.value('settings.system.select_auth_provider_help')
  if (sheet.step !== 'form') return ''
  return draftType.value?.description || sheet.provider?.provider_description || ''
})

const fieldError = (name) => {
  const error = sheet.draft?.errors[name]
  return Array.isArray(error) ? error[0] : error
}

const fieldId = (name) => `ap_${name}`

const edited = () => {
  sheet.draft.dirty = true
}

// The Copy button says "Copied" for a moment afterwards.
const copied = ref(false)
let copiedTimer = null

const copyCallbackUrl = async () => {
  try {
    await navigator.clipboard.writeText(sheet.draft.callbackUrl)
  } catch {
    // No clipboard access (plain http, say): select it so it can be copied by hand
    callbackField.value?.select()
    return
  }
  copied.value = true
  clearTimeout(copiedTimer)
  copiedTimer = setTimeout(() => (copied.value = false), 3000)
}

onBeforeUnmount(() => clearTimeout(copiedTimer))

const save = async () => {
  const draft = sheet.draft
  if (busy.value || onLocalhost) return
  draft.errors = {}

  // A secret left blank is sent blank. The server keeps the saved one.
  const payload = {
    name: draft.name.trim(),
    enabled: draft.enabled,
    allow_registration: draft.allow_registration,
    provider_config: { ...draft.config }
  }

  draft.saving = true
  try {
    if (sheet.provider) {
      const saved = await updateAuthProvider(sheet.provider.id, payload)
      providers.value = providers.value.map((p) => (p.id === saved.id ? saved : p))
    } else {
      const saved = await createAuthProvider({ ...payload, class: draft.class, uuid: draft.uuid })
      providers.value.push(saved)
    }
    draft.saving = false
    sheet.open = false
    toast.success(t.value('settings.system.auth_provider_saved'))
  } catch (error) {
    draft.errors = error?.data?.errors || {}
    // Only the fields in the form can be pointed at. Anything else the server
    // didn't like is said in the message.
    const shown = Object.keys(draft.errors).some((key) => key === 'name' || key.startsWith('provider_config.'))
    toast.error(
      shown ? t.value('notification_channels.check_fields') : t.value('settings.system.auth_provider_save_failed')
    )
  } finally {
    draft.saving = false
  }
}

// The question has already been asked in the sheet.
const confirmDelete = async () => {
  const draft = sheet.draft
  if (busy.value) return
  draft.deleting = true
  try {
    await deleteAuthProvider(sheet.provider.id)
    providers.value = providers.value.filter((p) => p.id !== sheet.provider.id)
    toast.success(t.value('settings.system.auth_provider_deleted'))
    draft.deleting = false
    sheet.open = false
    // The Edit button that opened the sheet has gone with its row.
    await nextTick()
    addButton.value?.focus()
  } catch (error) {
    toast.error(t.value('settings.system.auth_provider_delete_failed'))
  } finally {
    draft.deleting = false
  }
}
</script>

<template>
  <div class="list-frame" v-if="loaded">
    <SettingsGroup
      class="item-list" :icon="Fingerprint" :title="$t('settings.system.auth_providers')" :count="providers.length"
      :help="$t('settings.system.auth_providers_description')"
    >
      <template #actions v-if="!onLocalhost">
        <button ref="addButton" type="button" @click="openAdd">
          <Plus />
          {{ $t('settings.system.auth_provider_add') }}
        </button>
      </template>

      <p class="item-list-note" v-if="onLocalhost">{{ $t('settings.system.auth_providers_description_localhost') }}</p>

      <template v-if="providers.length">
        <div class="item-columns" aria-hidden="true">
          <span>{{ $t('settings.system.auth_provider_column_provider') }}</span>
          <span>{{ $t('notification_channels.column_status') }}</span>
          <span>{{ $t('settings.system.auth_provider_column_registration') }}</span>
          <span></span>
        </div>

        <div class="item-entry" v-for="provider in providers" :key="provider.id">
          <div class="item-row">
            <div class="item-name-cell">
              <div class="item-type-stack">
                <div class="item-symbol" aria-hidden="true">
                  <svg v-if="provider.icon" v-html="sanitizeSvg(provider.icon)" class="custom"></svg>
                  <Fingerprint v-else />
                </div>
                <span>{{ provider.provider_name }}</span>
              </div>
              <strong class="item-name">{{ provider.name }}</strong>
            </div>

            <div class="provider-status">
              <span class="item-status" :class="{ success: provider.enabled }">
                {{ provider.enabled ? $t('settings.system.enabled') : $t('settings.system.disabled') }}
              </span>
            </div>

            <div class="provider-registration" :data-label="$t('settings.system.auth_provider_column_registration')">
              {{
                provider.allow_registration
                  ? $t('settings.system.auth_provider_registration_allowed')
                  : $t('settings.system.auth_provider_registration_not_allowed')
              }}
            </div>

            <button
              type="button"
              class="secondary item-edit"
              :aria-label="`${onLocalhost ? $t('settings.provider.view') : $t('settings.provider.edit')}, ${provider.name}`"
              @click="openEdit(provider)"
            >
              {{ onLocalhost ? $t('settings.provider.view') : $t('settings.provider.edit') }}
            </button>
          </div>
        </div>
      </template>

      <div class="item-empty" v-else>
        <h4>{{ $t('settings.system.auth_providers_none') }}</h4>
        <p v-if="!onLocalhost">{{ $t('settings.system.auth_providers_none_help') }}</p>
      </div>
    </SettingsGroup>
  </div>

  <SlideUpSheet
    v-model:open="sheet.open"
    size="large"
    :eyebrow="sheet.open ? sheetEyebrow : ''"
    :title="sheet.open ? sheetTitle : ''"
    :description="sheet.open ? sheetDescription : ''"
    :before-close="beforeClose"
  >
    <div class="item-sheet" ref="sheetContent">
      <p v-if="sheet.step === 'type'" class="help-text">
        <strong>{{ $t('settings.system.provider_trust_warning') }}</strong>
        {{ $t('settings.system.provider_trust_warning_description') }}
      </p>
      <!-- Adding, step one: what kind of provider -->
      <div class="type-options" v-if="sheet.step === 'type'">
        <button
          v-for="(type, index) in types"
          :key="type.class"
          type="button"
          class="type-option"
          :data-autofocus="index === 0 ? '' : null"
          @click="chooseType(type)"
        >
          <span class="item-symbol" aria-hidden="true">
            <svg v-if="type.icon" v-html="sanitizeSvg(type.icon)" class="custom"></svg>
            <Fingerprint v-else />
          </span>
          <strong>{{ type.name }}</strong>
          <span class="type-description">{{ type.description }}</span>
          <b>
            {{ $t('notification_channels.set_up', { type: type.name }) }}
            <ArrowRight aria-hidden="true" />
          </b>
        </button>
      </div>

      <!-- Asked in place of the form -->
      <div class="sheet-question" v-else-if="sheet.step === 'delete'">
        <p>{{ $t('settings.system.delete_auth_provider_confirmation', { name: sheet.provider.name }) }}</p>
      </div>
      <div class="sheet-question" v-else-if="sheet.step === 'discard'">
        <p>{{ $t('settings.system.auth_provider_discard_message') }}</p>
      </div>

      <form
        v-else-if="sheet.draft"
        class="item-form"
        novalidate
        @submit.prevent="save"
        @input="edited"
        @change="edited"
      >
        <section class="form-identity">
          <div class="form-field form-name">
            <label :for="fieldId('name')">{{ $t('settings.system.auth_provider_name') }}</label>
            <input
              :id="fieldId('name')"
              type="text"
              v-model="sheet.draft.name"
              maxlength="255"
              data-autofocus
              :readonly="onLocalhost"
              :class="{ error: fieldError('name') }"
              :aria-invalid="fieldError('name') ? 'true' : null"
              :aria-describedby="fieldError('name') ? fieldId('name_error') : null"
            />
            <div class="field-error" :id="fieldId('name_error')" v-if="fieldError('name')">
              {{ fieldError('name') }}
            </div>
          </div>
          <div class="checkbox-container form-enabled">
            <input type="checkbox" :id="fieldId('enabled')" v-model="sheet.draft.enabled" :disabled="onLocalhost" />
            <label :for="fieldId('enabled')">{{ $t('settings.system.auth_provider_enabled') }}</label>
          </div>
        </section>

        <section class="form-connection">
          <h3>{{ $t('notification_channels.connection') }}</h3>

          <div class="connection-fields">
            <div class="form-field" v-for="(value, key) in sheet.draft.config" :key="key">
              <label :for="fieldId(key)">{{ configLabel(key) }}</label>
              <div class="secret-input" v-if="isSecret(sheet.draft.class, key)">
                <input
                  :id="fieldId(key)"
                  :type="sheet.draft.shown[key] ? 'text' : 'password'"
                  v-model="sheet.draft.config[key]"
                  autocomplete="new-password"
                  :readonly="onLocalhost"
                  :class="{ error: fieldError(`provider_config.${key}`) }"
                  :aria-invalid="fieldError(`provider_config.${key}`) ? 'true' : null"
                  :aria-describedby="fieldId(`${key}_help`)"
                />
                <button
                  type="button"
                  class="icon-only secret-toggle"
                  :aria-label="
                    sheet.draft.shown[key] ? $t('settings.system.secret_hide') : $t('settings.system.secret_show')
                  "
                  :title="
                    sheet.draft.shown[key] ? $t('settings.system.secret_hide') : $t('settings.system.secret_show')
                  "
                  @click="sheet.draft.shown[key] = !sheet.draft.shown[key]"
                >
                  <EyeOff v-if="sheet.draft.shown[key]" />
                  <Eye v-else />
                </button>
              </div>
              <input
                v-else
                :id="fieldId(key)"
                type="text"
                v-model="sheet.draft.config[key]"
                autocomplete="off"
                :readonly="onLocalhost"
                :class="{ error: fieldError(`provider_config.${key}`) }"
                :aria-invalid="fieldError(`provider_config.${key}`) ? 'true' : null"
                :aria-describedby="fieldId(`${key}_help`)"
              />
              <div :id="fieldId(`${key}_help`)">
                <div class="field-error" v-if="fieldError(`provider_config.${key}`)">
                  {{ fieldError(`provider_config.${key}`) }}
                </div>
                <!-- Said under the field: half a row is too narrow for it as a placeholder -->
                <p class="help-text" v-if="sheet.draft.secrets[key] && !fieldError(`provider_config.${key}`)">
                  {{ $t('settings.system.secret_saved_placeholder') }}
                </p>
              </div>
            </div>
          </div>

          <a
            v-if="informationUrl"
            :href="informationUrl"
            target="_blank"
            rel="noopener noreferrer"
            class="provider-info-link"
          >
            <ExternalLink aria-hidden="true" />
            {{ $t('settings.system_auth_provider_info_link', { name: draftTypeName }) }}
          </a>
        </section>

        <section class="form-side-panel">
          <!-- Not on localhost: there is no address there a provider could come back to -->
          <div class="form-callback" v-if="!onLocalhost">
            <h3 :id="fieldId('callback_label')">{{ $t('settings.system.callback_url') }}</h3>
            <textarea
              ref="callbackField"
              rows="3"
              readonly
              :value="sheet.draft.callbackUrl"
              :aria-labelledby="fieldId('callback_label')"
              :aria-describedby="fieldId('callback_help')"
            ></textarea>
            <p class="help-text" :id="fieldId('callback_help')">{{ $t('settings.system.callback_url_description') }}</p>
            <button
              type="button"
              class="secondary copy-button"
              :disabled="!sheet.draft.callbackUrl"
              @click="copyCallbackUrl"
            >
              <Check v-if="copied" aria-hidden="true" />
              <Copy v-else aria-hidden="true" />
              <span aria-live="polite">
                {{ copied ? $t('settings.system.callback_url_copied') : $t('settings.system.callback_url_copy') }}
              </span>
            </button>
          </div>

          <div class="form-registration">
            <div class="checkbox-container">
              <input
                type="checkbox"
                :id="fieldId('allow_registration')"
                v-model="sheet.draft.allow_registration"
                :disabled="onLocalhost"
                :aria-describedby="fieldId('allow_registration_help')"
              />
              <label :for="fieldId('allow_registration')">
                {{ $t('settings.system.auth_provider_allow_registration') }}
              </label>
            </div>
            <p class="help-text" :id="fieldId('allow_registration_help')">
              {{ $t('settings.system.auth_provider_allow_registration_description') }}
            </p>
          </div>
        </section>

        <!-- So that Enter in a field saves, as the footer's button does -->
        <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true"></button>
      </form>
    </div>

    <template #footer-start>
      <template v-if="sheet.step === 'form' && !onLocalhost">
        <button v-if="sheet.provider" type="button" class="text-button danger" @click="sheet.step = 'delete'">
          <Trash aria-hidden="true" />
          {{ $t('settings.system.delete_auth_provider') }}
        </button>
        <button v-else type="button" class="text-button" @click="sheet.step = 'type'">
          <ArrowLeft aria-hidden="true" />
          {{ $t('notification_channels.change_type') }}
        </button>
      </template>
    </template>

    <template #footer-end>
      <template v-if="sheet.step === 'form' && !onLocalhost">
        <button type="button" class="secondary sheet-action" @click="closeSheet">{{ $t('settings.users.close') }}</button>
        <BusyButton type="button" class="sheet-action" :busy="sheet.draft.saving" :busy-label="$t('settings.button.saving')" @click="save">
          <template #icon><Plus v-if="!sheet.provider" /><Save v-else /></template>
          {{ sheet.provider ? $t('settings.users.save_changes') : $t('settings.system.auth_provider_add') }}
        </BusyButton>
      </template>
      <template v-else-if="sheet.step === 'delete'">
        <button type="button" class="secondary sheet-action" data-autofocus @click="sheet.step = 'form'">
          {{ $t('settings.users.close') }}
        </button>
        <BusyButton type="button" class="danger-button sheet-action" :busy="sheet.draft.deleting" @click="confirmDelete">
          <template #icon><Trash /></template>
          {{ $t('settings.system.delete_auth_provider') }}
        </BusyButton>
      </template>
      <template v-else-if="sheet.step === 'discard'">
        <button type="button" class="secondary sheet-action" data-autofocus @click="sheet.step = 'form'">
          {{ $t('notification_channels.keep_editing') }}
        </button>
        <button type="button" class="sheet-action" @click="sheet.open = false">{{ $t('notification_channels.discard') }}</button>
      </template>
      <button v-else type="button" class="secondary sheet-action" @click="closeSheet">
        {{ onLocalhost && sheet.step === 'form' ? $t('settings.close') : $t('settings.users.close') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
// The list and the sheet's form look the same as the notification channels
// ones. What they share is in this file. What follows is only what auth
// providers add.
@use './listAndSheet';

.item-list {
  --item-columns: minmax(170px, 1fr) 110px 150px 64px;
}

// A provider's own icon is a drawing from the server, not one of ours.
.item-symbol svg.custom {
  fill: currentColor;
}

.provider-registration {
  font-size: 12px;
  line-height: 20px;
  white-space: nowrap;
}

@container (max-width: 820px) {
  .item-list {
    --item-columns: minmax(140px, 1fr) 104px 140px 56px;
  }
}

// The phone layout: name and Edit on the first line, the status on the
// second, self-registration on the third.
@container (max-width: 680px) {
  .provider-status {
    grid-column: 1 / -1;
    grid-row: 2;
    margin-left: 68px;
  }

  .provider-registration {
    grid-column: 1 / -1;
    margin-left: 68px;
    white-space: normal;

    &::before {
      content: attr(data-label);
      margin-right: 7px;
      color: var(--item-muted);
    }
  }
}

// ---------------------------------------------------------------------------
// Inside the sheet
// ---------------------------------------------------------------------------

// Two fields to a row. One left over at the end takes the whole row, which
// suits the Base URL.
.connection-fields {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  column-gap: 16px;

  .form-field:last-child:nth-child(odd) {
    grid-column: 1 / -1;
  }
}

// The show and hide button sits inside the end of its field.
.secret-input {
  position: relative;

  input {
    padding-right: 50px;
  }

  .secret-toggle {
    position: absolute;
    top: 5px;
    right: 5px;
    width: 40px;
    height: 40px;
    margin: 0;
    border-radius: 50%;
  }
}

.provider-info-link {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-top: 6px;
  font-size: 13px;

  svg {
    width: 15px;
    height: 15px;
  }
}

.form-callback {
  margin-bottom: 18px;
  padding-bottom: 18px;
  border-bottom: 1px solid var(--item-line);

  textarea {
    margin-bottom: 6px;
    font-size: 13px;
    line-height: 1.5;
    resize: none;
    overflow-wrap: anywhere;
  }

  .copy-button {
    height: 32px;
    min-height: 32px;
    margin: 6px 0 0;
    padding: 6px 12px;
    font-size: 12px;

    svg {
      width: 15px;
      height: 15px;
    }
  }
}

.form-registration {
  .help-text {
    margin: 8px 0 0;
  }
}

@media (max-width: 420px) {
  .connection-fields {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
