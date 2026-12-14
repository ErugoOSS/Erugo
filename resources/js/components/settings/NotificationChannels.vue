<script setup>
import { formatLocale } from '../../lib/languages'
import { ref, reactive, computed, onMounted, nextTick, watch } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import {
  Plus,
  Send,
  Trash,
  Save,
  Check,
  ChevronDown,
  ArrowLeft,
  ArrowRight,
  Webhook,
  BellRing,
  BellDot,
  MessageCircle,
  Hash,
  Bell
} from 'lucide-vue-next'
import {
  getNotificationChannels,
  createNotificationChannel,
  updateNotificationChannel,
  deleteNotificationChannel,
  testNotificationChannel,
  testNotificationChannelDraft
} from '../../api'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import BusyButton from '../busyButton.vue'
import SettingsGroup from './SettingsGroup.vue'
import SlideUpSheet from '../SlideUpSheet.vue'

// Notification channels: places that get a message when something happens to
// a share. scope "user" lists your own, "instance" the server-wide ones that
// only admins manage.
//
// The page shows a list. Adding and editing happen in a sheet that slides up:
// first a choice of type (adding only), then the form. Each channel is saved
// from the sheet. The page's own save button has nothing to do with them.
//
// The form is built from what the server says each type needs, so a new type
// or field only has to be added there and to the translations.

const props = defineProps({
  scope: {
    type: String,
    default: 'user'
  }
})

const { t } = useTranslate()
const toast = useToast()
const confirmDialog = useConfirmDialog()

const loaded = ref(false)
const types = ref([])
const events = ref([])
const maxChannels = ref(20)
const canManage = ref(true)
const privateAllowed = ref(true)
const channels = ref([])
// Which rows have their list of events open, by channel id.
const expanded = reactive({})

const addButton = ref(null)
const sheetContent = ref(null)

const TYPE_ICONS = { webhook: Webhook, ntfy: BellRing, gotify: BellDot, discord: MessageCircle, slack: Hash }
const typeIcon = (type) => TYPE_ICONS[type] || Bell

// A line of help under the fields that need explaining.
const HINTS = ['webhook.secret', 'webhook.authorization', 'ntfy.url', 'gotify.token', 'discord.url', 'slack.url']
const fieldHint = (type, field) =>
  HINTS.includes(`${type}.${field.name}`) ? t.value(`notification_channels.hint.${type}.${field.name}`) : ''

// Event names have dots in them, which the translation keys can't.
const eventLabel = (event) => t.value(`notification_channels.event.${event.replace('.', '_')}`)
const typeLabel = (type) => t.value(`notification_channels.type.${type}`)
const fieldLabel = (type, field) => t.value(`notification_channels.field.${type}.${field.name}`)

const fieldsOf = (type) => types.value.find((item) => item.type === type)?.fields || []
// The server marks the settings most channels leave alone. Those go in a
// part of the form that stays folded away until it is asked for.
const mainFields = (type) => fieldsOf(type).filter((field) => !field.advanced)
const advancedFields = (type) => fieldsOf(type).filter((field) => field.advanced)

// Some types can sign in more than one way (ntfy: a token, or a username and
// password). The server marks which fields belong to which way, and the form
// asks for one and shows only its fields.
const authChoices = (type) => [...new Set(fieldsOf(type).map((field) => field.auth).filter(Boolean))]
// The choice goes just before the first sign-in field.
const isFirstAuthField = (type, field) => !!field.auth && fieldsOf(type).find((f) => f.auth)?.name === field.name

// In the folded part, fields sit two to a row when they belong together (a
// username and its password), and a number takes half a row. Anything else
// gets the whole row, so there is room to read a "saved" placeholder.
const isWide = (type, field) => {
  if (field.kind === 'number') return false
  return !field.auth || fieldsOf(type).filter((f) => f.auth === field.auth).length === 1
}

// A number with a small range is offered as a list. Where the server says the
// values have names (ntfy's priorities), the name goes beside the number.
const numberChoices = (type, field) => {
  const choices = []
  for (let value = field.min; value <= field.max; value++) {
    choices.push({
      value,
      label: field.named ? `${value} (${t.value(`notification_channels.priority_level.${value}`)})` : String(value)
    })
  }
  return choices
}

const atLimit = computed(() => channels.value.length >= maxChannels.value)

const sentDate = (value) => new Date(value).toLocaleDateString(formatLocale.value, { dateStyle: 'medium' })
const sentTime = (value) => new Date(value).toLocaleTimeString(formatLocale.value, { timeStyle: 'short' })

const sortChannels = () => {
  channels.value.sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id)
}

const load = async () => {
  try {
    const data = await getNotificationChannels(props.scope)
    types.value = data.types
    events.value = data.events
    maxChannels.value = data.max_channels
    canManage.value = data.can_manage
    privateAllowed.value = data.private_addresses_allowed
    channels.value = data.channels
    loaded.value = true
  } catch (error) {
    toast.error(t.value('notification_channels.load_failed'))
  }
}

onMounted(load)

const status = (channel) => {
  if (!channel.enabled) return { key: 'off', tone: '' }
  if (channel.last_status === 'ok') return { key: 'ok', tone: 'success' }
  if (channel.last_status === 'failed') return { key: 'failed', tone: 'danger' }
  return { key: 'never', tone: '' }
}

const failure = (channel) =>
  channel.enabled && channel.last_status === 'failed' && channel.last_error ? channel.last_error : ''

// ---------------------------------------------------------------------------
// The sheet
// ---------------------------------------------------------------------------

// step is "type" (choosing what to add), "form", "delete" or "discard". The
// last two are questions asked in place of the form. `channel` is the saved
// channel being edited, or null for a new one.
const sheet = reactive({ open: false, step: 'type', channel: null, draft: null })

const blankConfig = (type) => Object.fromEntries(fieldsOf(type).map((field) => [field.name, '']))

const newDraft = (type, from = null) => ({
  type,
  name: from?.name || '',
  events: from ? [...from.events] : [...events.value],
  enabled: from ? from.enabled : true,
  config: blankConfig(type),
  secrets: {},
  clear: {},
  auth: '',
  advancedOpen: false,
  errors: {},
  dirty: !!from?.dirty,
  saving: false,
  testing: false,
  deleting: false,
  test: null
})

const draftFor = (channel) => {
  const draft = newDraft(channel.type)
  for (const [name, value] of Object.entries(channel.config || {})) {
    draft.config[name] = value ?? ''
  }
  // Which secrets are saved. Their values never come back from the server.
  draft.secrets = { ...(channel.secrets || {}) }
  // The way of signing in that the channel uses now.
  draft.auth =
    authChoices(channel.type).find((choice) =>
      fieldsOf(channel.type).some(
        (field) => field.auth === choice && (draft.secrets[field.name] || draft.config[field.name])
      )
    ) || ''
  draft.name = channel.name
  draft.events = [...channel.events]
  draft.enabled = channel.enabled
  // Nothing in the folded part should be a surprise, so it starts open when
  // it holds something.
  draft.advancedOpen = advancedFields(channel.type).some(
    (field) => draft.secrets[field.name] || (draft.config[field.name] !== '' && draft.config[field.name] !== null)
  )
  return draft
}

const openAdd = () => {
  sheet.channel = null
  sheet.draft = null
  sheet.step = 'type'
  sheet.open = true
}

const openEdit = (channel) => {
  sheet.channel = channel
  sheet.draft = draftFor(channel)
  sheet.step = 'form'
  sheet.open = true
}

// Going back to change the type keeps the name and events already filled in.
const chooseType = (type) => {
  sheet.draft = newDraft(type, sheet.draft)
  sheet.step = 'form'
}

const busy = computed(() => !!sheet.draft && (sheet.draft.saving || sheet.draft.testing || sheet.draft.deleting))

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

const sheetEyebrow = computed(() => {
  if (sheet.step === 'type') return t.value('notification_channels.new_channel')
  const type = typeLabel(sheet.draft.type)
  return props.scope === 'instance' ? `${type} · ${t.value('notification_channels.scope_instance')}` : type
})

const sheetTitle = computed(() => {
  if (sheet.step === 'type') return t.value('notification_channels.choose_type')
  if (sheet.step === 'delete') return t.value('notification_channels.delete')
  if (sheet.step === 'discard') return t.value('notification_channels.discard_title')
  return t.value(sheet.channel ? 'notification_channels.edit_title' : 'notification_channels.add_title')
})

const sheetDescription = computed(() => {
  if (sheet.step === 'type') return t.value('notification_channels.choose_type_help')
  if (sheet.step !== 'form') return ''
  return t.value(sheet.channel ? 'notification_channels.edit_description' : 'notification_channels.add_description')
})

const fieldError = (name) => {
  const error = sheet.draft?.errors[name]
  return Array.isArray(error) ? error[0] : error
}

const fieldId = (name) => `nc_${name}_${props.scope}`

// Any change makes the draft unsaved, and the last test result out of date.
// The result sits over the bottom of the form, so it also gets out of the way.
const edited = () => {
  sheet.draft.dirty = true
  sheet.draft.test = null
}

const allEventsChosen = computed(() => !!sheet.draft && events.value.every((e) => sheet.draft.events.includes(e)))
const toggleAllEvents = () => {
  sheet.draft.events = allEventsChosen.value ? [] : [...events.value]
  edited()
}

// What the form asks the server for. Saving and testing send the same thing.
const payload = () => {
  const draft = sheet.draft
  const config = {}
  const clear = []
  for (const field of fieldsOf(draft.type)) {
    // Fields for a way of signing in that isn't chosen are emptied, so an old
    // token isn't left behind when the channel moves to a password.
    if (field.auth && field.auth !== draft.auth) {
      if (field.secret) {
        if (draft.secrets[field.name]) clear.push(field.name)
      } else {
        config[field.name] = ''
      }
      continue
    }
    if (field.secret && draft.clear[field.name]) {
      clear.push(field.name)
      continue
    }
    const value = draft.config[field.name]
    // A blank secret means "keep what's saved", so it isn't sent at all.
    if (field.secret && (value === '' || value === null || value === undefined)) continue
    config[field.name] = value
  }

  return {
    name: draft.name.trim(),
    events: draft.events,
    enabled: draft.enabled,
    config,
    clear_secrets: clear
  }
}

// Shows what the server didn't like, opening the folded part if that is
// where the trouble is.
const showErrors = (errors) => {
  const draft = sheet.draft
  draft.errors = errors || {}
  if (advancedFields(draft.type).some((field) => draft.errors[`config.${field.name}`])) {
    draft.advancedOpen = true
  }
  return Object.keys(draft.errors).length > 0
}

const save = async () => {
  const draft = sheet.draft
  if (busy.value) return
  draft.errors = {}
  draft.test = null

  draft.saving = true
  try {
    if (sheet.channel) {
      const data = await updateNotificationChannel(props.scope, sheet.channel.id, payload())
      channels.value = channels.value.map((c) => (c.id === data.channel.id ? data.channel : c))
    } else {
      const data = await createNotificationChannel(props.scope, { ...payload(), type: draft.type })
      channels.value.push(data.channel)
    }
    sortChannels()
    draft.saving = false
    sheet.open = false
    toast.success(t.value('notification_channels.saved'))
  } catch (error) {
    toast.error(
      showErrors(error?.data?.errors)
        ? t.value('notification_channels.check_fields')
        : error.message || t.value('notification_channels.save_failed')
    )
  } finally {
    draft.saving = false
  }
}

// Sends a test of what is in the form, saved or not, and says how it went
// inside the sheet. A saved channel with nothing changed is tested as it is,
// which also brings the list's status up to date.
const sendTest = async () => {
  const draft = sheet.draft
  if (busy.value) return
  draft.errors = {}
  draft.test = null

  draft.testing = true
  try {
    if (sheet.channel && !draft.dirty) {
      const data = await testNotificationChannel(props.scope, sheet.channel.id)
      updateListed(data.channel)
    } else {
      await testNotificationChannelDraft(props.scope, {
        ...payload(),
        ...(sheet.channel ? { channel_id: sheet.channel.id } : { type: draft.type })
      })
    }
    draft.test = { ok: true, message: t.value('notification_channels.test_sent') }
  } catch (error) {
    // A saved channel comes back with what went wrong written on it.
    if (error?.data?.channel) updateListed(error.data.channel)
    const reason = error?.data?.error || error?.data?.channel?.last_error
    let message = error.message || t.value('notification_channels.test_failed_plain')
    if (showErrors(error?.data?.errors)) {
      message = t.value('notification_channels.check_fields')
    } else if (reason) {
      message = t.value('notification_channels.test_failed', { error: reason })
    }
    draft.test = { ok: false, message }
  } finally {
    draft.testing = false
  }
}

const updateListed = (channel) => {
  channels.value = channels.value.map((c) => (c.id === channel.id ? channel : c))
  if (sheet.channel?.id === channel.id) sheet.channel = channel
}

const deleteChannel = async (channel) => {
  await deleteNotificationChannel(props.scope, channel.id)
  channels.value = channels.value.filter((c) => c.id !== channel.id)
  delete expanded[channel.id]
  toast.success(t.value('notification_channels.deleted'))
}

// Delete from the sheet. The question has already been asked there.
const confirmDelete = async () => {
  const draft = sheet.draft
  if (busy.value) return
  draft.deleting = true
  try {
    await deleteChannel(sheet.channel)
    draft.deleting = false
    sheet.open = false
    // The Edit button that opened the sheet has gone with its row.
    await nextTick()
    addButton.value?.focus()
  } catch (error) {
    toast.error(error.message || t.value('notification_channels.delete_failed'))
  } finally {
    draft.deleting = false
  }
}

// Delete straight from the list. Only offered when channels are turned off
// for users, when there is no form to open.
const removeFromList = async (channel) => {
  const confirmed = await confirmDialog.show({
    title: t.value('notification_channels.delete'),
    message: t.value('notification_channels.confirm_delete', { name: channel.name }),
    okText: t.value('notification_channels.delete'),
    cancelText: t.value('settings.close')
  })
  if (!confirmed) return

  try {
    await deleteChannel(channel)
  } catch (error) {
    toast.error(error.message || t.value('notification_channels.delete_failed'))
  }
}
</script>

<template>
  <div class="list-frame" v-if="loaded">
    <SettingsGroup
      class="item-list" :icon="Bell" :count="channels.length"
      :title="$t(scope === 'instance' ? 'notification_channels.admin.instance_title' : 'notification_channels.my_title')"
      :help="$t(scope === 'instance' ? 'notification_channels.admin.instance_description' : 'notification_channels.description')"
    >
      <template #actions v-if="canManage && !atLimit">
        <button ref="addButton" type="button" @click="openAdd">
          <Plus />
          {{ $t('notification_channels.add') }}
        </button>
      </template>

      <p class="item-list-note" v-if="!canManage">{{ $t('notification_channels.turned_off') }}</p>

      <template v-if="channels.length">
        <div class="item-columns" aria-hidden="true">
          <span>{{ $t('notification_channels.column_channel') }}</span>
          <span>{{ $t('notification_channels.events_label') }}</span>
          <span>{{ $t('notification_channels.column_status') }}</span>
          <span>{{ $t('notification_channels.column_last_sent') }}</span>
          <span></span>
        </div>

        <div class="item-entry" v-for="channel in channels" :key="channel.id">
          <div class="item-row">
            <div class="item-name-cell">
              <div class="item-type-stack">
                <div class="item-symbol" aria-hidden="true"><component :is="typeIcon(channel.type)" /></div>
                <span>{{ typeLabel(channel.type) }}</span>
              </div>
              <strong class="item-name">{{ channel.name }}</strong>
            </div>

            <button
              type="button"
              class="channel-events-button"
              :aria-expanded="!!expanded[channel.id]"
              :aria-controls="`nc_events_${scope}_${channel.id}`"
              :aria-label="`${$t('notification_channels.events_count', { count: channel.events.length })}, ${channel.name}`"
              @click="expanded[channel.id] = !expanded[channel.id]"
            >
              {{ $t('notification_channels.events_count', { count: channel.events.length }) }}
              <ChevronDown aria-hidden="true" />
            </button>

            <div class="channel-health">
              <span class="item-status" :class="status(channel).tone" :title="failure(channel) || null">
                {{ $t(`notification_channels.status.${status(channel).key}`) }}
              </span>
            </div>

            <div class="channel-sent" :data-label="$t('notification_channels.column_last_sent')">
              <template v-if="channel.last_sent_at">
                <span>{{ sentDate(channel.last_sent_at) }}</span>
                <small>{{ sentTime(channel.last_sent_at) }}</small>
              </template>
              <span v-else aria-hidden="true">–</span>
            </div>

            <button
              v-if="canManage"
              type="button"
              class="secondary item-edit"
              :aria-label="`${$t('settings.provider.edit')}, ${channel.name}`"
              @click="openEdit(channel)"
            >
              {{ $t('settings.provider.edit') }}
            </button>
            <!-- With channels turned off for users, all that's left is to remove them -->
            <button
              v-else
              type="button"
              class="secondary item-edit icon-only"
              :aria-label="`${$t('notification_channels.delete')}, ${channel.name}`"
              :title="$t('notification_channels.delete')"
              @click="removeFromList(channel)"
            >
              <Trash />
            </button>
          </div>

          <div class="channel-event-detail" :id="`nc_events_${scope}_${channel.id}`" v-show="expanded[channel.id]">
            <strong>{{ $t('notification_channels.events_label') }}</strong>
            <ul>
              <li v-for="event in channel.events" :key="event"><Check aria-hidden="true" />{{ eventLabel(event) }}</li>
            </ul>
            <p class="channel-failure" v-if="failure(channel)">
              <strong>{{ $t('notification_channels.last_error') }}</strong>
              {{ failure(channel) }}
            </p>
          </div>
          <!-- A failed send says why without the row having to be opened -->
          <p class="channel-failure channel-failure-row" v-if="failure(channel) && !expanded[channel.id]">
            {{ failure(channel) }}
          </p>
        </div>
      </template>

      <div class="item-empty" v-else>
        <h4>{{ $t('notification_channels.none') }}</h4>
        <p v-if="canManage">{{ $t('notification_channels.none_help') }}</p>
      </div>

      <div class="item-list-foot" v-if="canManage && atLimit">
        {{ $t('notification_channels.limit_reached', { count: maxChannels }) }}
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
      <!-- Adding, step one: what kind of channel -->
      <div class="type-options" v-if="sheet.step === 'type'">
        <button
          v-for="(type, index) in types"
          :key="type.type"
          type="button"
          class="type-option"
          :data-autofocus="index === 0 ? '' : null"
          @click="chooseType(type.type)"
        >
          <span class="item-symbol" aria-hidden="true"><component :is="typeIcon(type.type)" /></span>
          <strong>{{ typeLabel(type.type) }}</strong>
          <span class="type-description">{{ $t(`notification_channels.type_description.${type.type}`) }}</span>
          <b>
            {{ $t('notification_channels.set_up', { type: typeLabel(type.type) }) }}
            <ArrowRight aria-hidden="true" />
          </b>
        </button>
      </div>

      <!-- Asked in place of the form -->
      <div class="sheet-question" v-else-if="sheet.step === 'delete'">
        <p>{{ $t('notification_channels.confirm_delete', { name: sheet.channel.name }) }}</p>
      </div>
      <div class="sheet-question" v-else-if="sheet.step === 'discard'">
        <p>{{ $t('notification_channels.discard_message') }}</p>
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
            <label :for="fieldId('name')">{{ $t('notification_channels.name_label') }}</label>
            <input
              :id="fieldId('name')"
              type="text"
              v-model="sheet.draft.name"
              maxlength="100"
              data-autofocus
              :placeholder="$t('notification_channels.name_placeholder')"
              :class="{ error: fieldError('name') }"
              :aria-invalid="fieldError('name') ? 'true' : null"
              :aria-describedby="fieldError('name') ? fieldId('name_error') : null"
            />
            <div class="field-error" :id="fieldId('name_error')" v-if="fieldError('name')">
              {{ fieldError('name') }}
            </div>
          </div>
          <div class="checkbox-container form-enabled">
            <input type="checkbox" :id="fieldId('enabled')" v-model="sheet.draft.enabled" />
            <label :for="fieldId('enabled')">{{ $t('notification_channels.enabled_label') }}</label>
          </div>
        </section>

        <section class="form-connection">
          <h3>{{ $t('notification_channels.connection') }}</h3>
          <p v-if="sheet.draft.type === 'webhook'" class="help-text">{{ $t('notification_channels.webhook_help') }}</p>

          <div class="form-field-grid">
            <div class="form-field" v-for="field in mainFields(sheet.draft.type)" :key="field.name">
              <label :for="fieldId(field.name)">{{ fieldLabel(sheet.draft.type, field) }}</label>
              <input
                :id="fieldId(field.name)"
                :type="field.secret ? 'password' : 'text'"
                v-model="sheet.draft.config[field.name]"
                :autocomplete="field.secret ? 'new-password' : 'off'"
                :placeholder="sheet.draft.secrets[field.name] ? $t('notification_channels.secret_saved') : ''"
                :class="{ error: fieldError(`config.${field.name}`) }"
                :aria-invalid="fieldError(`config.${field.name}`) ? 'true' : null"
                :aria-describedby="fieldId(`${field.name}_help`)"
              />
              <div :id="fieldId(`${field.name}_help`)">
                <div class="field-error" v-if="fieldError(`config.${field.name}`)">
                  {{ fieldError(`config.${field.name}`) }}
                </div>
                <p class="help-text" v-if="fieldHint(sheet.draft.type, field)">
                  {{ fieldHint(sheet.draft.type, field) }}
                </p>
                <p class="help-text" v-if="field.kind === 'url' && !privateAllowed">
                  {{ $t('notification_channels.private_not_allowed') }}
                </p>
              </div>
            </div>
          </div>

          <details
            class="form-advanced"
            v-if="advancedFields(sheet.draft.type).length"
            :open="sheet.draft.advancedOpen"
            @toggle="sheet.draft.advancedOpen = $event.target.open"
          >
            <summary>
              {{ $t(`notification_channels.advanced.${sheet.draft.type}`) }}
              <span>{{ $t('notification_channels.optional') }}</span>
            </summary>

            <div class="form-advanced-fields">
              <template v-for="field in advancedFields(sheet.draft.type)" :key="field.name">
                <div class="form-field form-field-wide" v-if="isFirstAuthField(sheet.draft.type, field)">
                  <label :for="fieldId('auth')">{{ $t('notification_channels.auth.label') }}</label>
                  <select :id="fieldId('auth')" v-model="sheet.draft.auth" :aria-describedby="fieldId('auth_help')">
                    <option value="">{{ $t('notification_channels.auth.none') }}</option>
                    <option v-for="choice in authChoices(sheet.draft.type)" :key="choice" :value="choice">
                      {{ $t(`notification_channels.auth.${choice}`) }}
                    </option>
                  </select>
                  <p class="help-text" :id="fieldId('auth_help')">{{ $t('notification_channels.auth.hint') }}</p>
                </div>

                <div
                  class="form-field"
                  :class="{ 'form-field-wide': isWide(sheet.draft.type, field) }"
                  v-if="!field.auth || field.auth === sheet.draft.auth"
                >
                  <label :for="fieldId(field.name)">{{ fieldLabel(sheet.draft.type, field) }}</label>
                  <select
                    v-if="field.kind === 'number'"
                    :id="fieldId(field.name)"
                    v-model="sheet.draft.config[field.name]"
                    :class="{ error: fieldError(`config.${field.name}`) }"
                  >
                    <option value="">{{ $t('notification_channels.priority_default') }}</option>
                    <option
                      v-for="choice in numberChoices(sheet.draft.type, field)"
                      :key="choice.value"
                      :value="choice.value"
                    >
                      {{ choice.label }}
                    </option>
                  </select>
                  <input
                    v-else
                    :id="fieldId(field.name)"
                    :type="field.secret ? 'password' : 'text'"
                    v-model="sheet.draft.config[field.name]"
                    :autocomplete="field.secret ? 'new-password' : 'off'"
                    :placeholder="sheet.draft.secrets[field.name] ? $t('notification_channels.secret_saved') : ''"
                    :disabled="!!sheet.draft.clear[field.name]"
                    :class="{ error: fieldError(`config.${field.name}`) }"
                    :aria-invalid="fieldError(`config.${field.name}`) ? 'true' : null"
                    :aria-describedby="fieldId(`${field.name}_help`)"
                  />
                  <div :id="fieldId(`${field.name}_help`)">
                    <div class="field-error" v-if="fieldError(`config.${field.name}`)">
                      {{ fieldError(`config.${field.name}`) }}
                    </div>
                    <p class="help-text" v-if="fieldHint(sheet.draft.type, field)">
                      {{ fieldHint(sheet.draft.type, field) }}
                    </p>
                  </div>
                  <!-- An optional secret that's saved can be taken off again -->
                  <div
                    class="checkbox-container"
                    v-if="field.secret && !field.required && !field.auth && sheet.draft.secrets[field.name]"
                  >
                    <input
                      type="checkbox"
                      :id="fieldId(`clear_${field.name}`)"
                      v-model="sheet.draft.clear[field.name]"
                    />
                    <label :for="fieldId(`clear_${field.name}`)">
                      {{ $t('notification_channels.secret_remove') }}
                    </label>
                  </div>
                </div>
              </template>
            </div>
          </details>
        </section>

        <fieldset class="form-side-panel form-events">
          <div class="form-events-heading">
            <legend>{{ $t('notification_channels.events_label') }}</legend>
            <button type="button" class="text-button" @click="toggleAllEvents">
              {{
                allEventsChosen ? $t('notification_channels.deselect_all') : $t('notification_channels.select_all')
              }}
            </button>
          </div>
          <div class="checkbox-container" v-for="event in events" :key="event">
            <input type="checkbox" :id="fieldId(`event_${event}`)" :value="event" v-model="sheet.draft.events" />
            <label :for="fieldId(`event_${event}`)">{{ eventLabel(event) }}</label>
          </div>
          <div class="field-error" v-if="fieldError('events')">{{ fieldError('events') }}</div>
          <p class="help-text form-events-help">{{ $t(`notification_channels.events_help.${scope}`) }}</p>
        </fieldset>

        <!-- So that Enter in a field saves, as the footer's button does -->
        <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true"></button>
      </form>

      <!-- How the last test went. Always here so a screen reader hears it change. -->
      <div
        class="test-result"
        role="status"
        :class="{ shown: sheet.step === 'form' && sheet.draft?.test, failed: sheet.draft?.test && !sheet.draft.test.ok }"
      >
        <template v-if="sheet.step === 'form' && sheet.draft?.test">{{ sheet.draft.test.message }}</template>
      </div>
    </div>

    <template #footer-start>
      <template v-if="sheet.step === 'form'">
        <button v-if="sheet.channel" type="button" class="text-button danger" @click="sheet.step = 'delete'">
          <Trash aria-hidden="true" />
          {{ $t('notification_channels.delete') }}
        </button>
        <button v-else type="button" class="text-button" @click="sheet.step = 'type'">
          <ArrowLeft aria-hidden="true" />
          {{ $t('notification_channels.change_type') }}
        </button>
      </template>
    </template>

    <template #footer-end>
      <template v-if="sheet.step === 'form'">
        <button type="button" class="secondary sheet-action" @click="closeSheet">{{ $t('settings.users.close') }}</button>
        <BusyButton type="button" class="secondary sheet-action" :busy="sheet.draft.testing" @click="sendTest">
          <template #icon><Send /></template>
          {{ $t('notification_channels.send_test') }}
        </BusyButton>
        <BusyButton type="button" class="sheet-action" :busy="sheet.draft.saving" :busy-label="$t('settings.button.saving')" @click="save">
          <template #icon><Plus v-if="!sheet.channel" /><Save v-else /></template>
          {{ sheet.channel ? $t('settings.users.save_changes') : $t('notification_channels.add') }}
        </BusyButton>
      </template>
      <template v-else-if="sheet.step === 'delete'">
        <button type="button" class="secondary sheet-action" data-autofocus @click="sheet.step = 'form'">
          {{ $t('settings.users.close') }}
        </button>
        <BusyButton type="button" class="danger-button sheet-action" :busy="sheet.draft.deleting" @click="confirmDelete">
          <template #icon><Trash /></template>
          {{ $t('notification_channels.delete') }}
        </BusyButton>
      </template>
      <template v-else-if="sheet.step === 'discard'">
        <button type="button" class="secondary sheet-action" data-autofocus @click="sheet.step = 'form'">
          {{ $t('notification_channels.keep_editing') }}
        </button>
        <button type="button" class="sheet-action" @click="sheet.open = false">{{ $t('notification_channels.discard') }}</button>
      </template>
      <button v-else type="button" class="secondary sheet-action" @click="closeSheet">{{ $t('settings.users.close') }}</button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
// The list and the sheet's form look the same as the auth providers ones.
// What they share is in this file. What follows is only what channels add.
@use './listAndSheet';

.item-list {
  --item-columns: minmax(170px, 1fr) 104px 110px 150px 64px;
}

.channel-events-button {
  display: inline-flex;
  align-items: center;
  justify-content: space-between;
  justify-self: start;
  gap: 7px;
  height: 32px;
  margin: 0;
  padding: 6px 10px;
  border: 1px solid var(--item-line);
  border-radius: 6px;
  background: transparent;
  font-size: 12px;
  line-height: 18px;
  white-space: nowrap;
  color: var(--panel-section-text-color);

  &:hover,
  &[aria-expanded='true'] {
    border-color: color-mix(in srgb, var(--link-color) 35%, transparent);
    background: color-mix(in srgb, var(--link-color) 8%, transparent);
    color: var(--panel-section-text-color);
  }

  svg {
    width: 14px;
    height: 14px;
    margin: 0;
    transition: transform 0.15s;
  }

  &[aria-expanded='true'] svg {
    transform: rotate(180deg);
  }
}

.channel-sent {
  display: flex;
  align-items: center;
  gap: 7px;
  font-size: 12px;
  line-height: 20px;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;

  small {
    font-size: 12px;
    color: var(--item-muted);
  }
}

.channel-event-detail {
  padding: 16px 24px 18px 92px;
  border-top: 1px solid var(--item-line);
  background: var(--item-tint);

  > strong {
    font-size: 11px;
    font-weight: 600;
    color: var(--item-muted);
  }

  ul {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px 24px;
    max-width: 500px;
    margin: 12px 0 0;
    padding: 0;
    list-style: none;
  }

  li {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 13px;

    svg {
      flex-shrink: 0;
      width: 14px;
      height: 14px;
      color: var(--link-color);
    }
  }
}

.channel-failure {
  margin: 14px 0 0;
  font-size: 12px;
  overflow-wrap: anywhere;
  color: var(--color-danger);

  strong {
    display: block;
    font-size: 11px;
    font-weight: 600;
  }
}

.channel-failure-row {
  margin: -12px 0 0;
  padding: 0 24px 16px 92px;
}

@container (max-width: 820px) {
  .item-list {
    --item-columns: minmax(140px, 1fr) 96px 104px 140px 56px;
  }
}

// The phone layout: name and Edit on the first line, events and status on
// the second, the date on the third.
@container (max-width: 680px) {
  .channel-events-button {
    grid-column: 1;
    grid-row: 2;
    margin-left: 68px;
  }

  .channel-health {
    grid-column: 2;
    grid-row: 2;
    text-align: right;
  }

  .channel-sent {
    grid-column: 1 / -1;
    flex-wrap: wrap;
    margin-left: 68px;

    &::before {
      content: attr(data-label);
      color: var(--item-muted);
    }
  }

  .channel-event-detail {
    padding: 16px 20px 18px;

    ul {
      grid-template-columns: 1fr;
    }
  }

  .channel-failure-row {
    margin-top: -6px;
    padding: 0 20px 16px 88px;
  }
}

// ---------------------------------------------------------------------------
// Inside the sheet
// ---------------------------------------------------------------------------
.form-advanced {
  margin-top: 8px;
  padding: 13px 15px;
  border: 1px solid var(--item-line);
  border-radius: 8px;
  background: color-mix(in srgb, var(--panel-text-color) 2%, transparent);

  summary {
    font-size: 13px;
    font-weight: 600;
    cursor: pointer;

    span {
      margin-left: 8px;
      font-size: 11px;
      font-weight: 400;
      color: var(--item-muted);
    }
  }

  &[open] summary {
    margin-bottom: 16px;
  }

  .form-advanced-fields {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 16px;
  }

  .form-field-wide {
    grid-column: 1 / -1;
  }

  .checkbox-container {
    margin: 2px 0 4px;
  }
}

.form-events {
  .form-events-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;

    legend {
      margin: 0;
    }
  }

  .checkbox-container {
    margin-bottom: 14px;
  }

  .form-events-help {
    margin: 4px 0 0;
    padding-top: 14px;
    border-top: 1px solid var(--item-line);
  }
}

// Stays in view at the bottom of the form while the form scrolls.
.test-result {
  position: sticky;
  bottom: 0;
  margin-top: 20px;
  padding: 12px 14px;
  border: 1px solid color-mix(in srgb, var(--color-success) 35%, transparent);
  border-radius: 8px;
  background: color-mix(in srgb, var(--color-success) 12%, var(--panel-background-color));
  font-size: 13px;
  line-height: 1.5;
  overflow-wrap: anywhere;
  color: var(--panel-text-color);

  // Empty until a test has run. It is hidden from sight but left in the
  // page, or a screen reader wouldn't hear the result arrive.
  &:not(.shown) {
    position: absolute;
    width: 1px;
    height: 1px;
    margin: -1px;
    padding: 0;
    border: 0;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
  }

  &.failed {
    border-color: color-mix(in srgb, var(--color-danger) 35%, transparent);
    background: color-mix(in srgb, var(--color-danger) 12%, var(--panel-background-color));
  }
}

@media (max-width: 420px) {
  .form-advanced .form-advanced-fields {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
