<script setup>
import { ref, computed, onMounted } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Plus, Pencil, Send, Trash2, Power, CircleX, Save } from 'lucide-vue-next'
import {
  getNotificationChannels,
  createNotificationChannel,
  updateNotificationChannel,
  deleteNotificationChannel,
  testNotificationChannel
} from '../../api'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import { useBusy } from '../../composables/useBusy'
import BusyButton from '../busyButton.vue'
import RowMenu from './RowMenu.vue'

// Notification channels: places that get a message when something happens to
// a share. scope "user" lists your own, "instance" the server-wide ones that
// only admins manage. Both use the same form.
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
const channels = ref([])
const types = ref([])
const events = ref([])
const maxChannels = ref(20)
const canManage = ref(true)
const privateAllowed = ref(true)

// The channel being added or edited, or null when the form is closed.
const form = ref(null)
const errors = ref({})
const { busy: saving, run: runSave } = useBusy()
const { busy: testing, run: runTest } = useBusy()

const atLimit = computed(() => channels.value.length >= maxChannels.value)
const formFields = computed(() => types.value.find((type) => type.type === form.value?.type)?.fields || [])

// Event names have dots in them, which the translation keys can't.
const eventLabel = (event) => t.value(`notification_channels.event.${event.replace('.', '_')}`)
const typeLabel = (type) => t.value(`notification_channels.type.${type}`)
const fieldLabel = (field) => t.value(`notification_channels.field.${form.value.type}.${field.name}`)

// A line of help under the fields that need explaining.
const HINTS = ['webhook.secret', 'webhook.authorization', 'ntfy.url', 'ntfy.token', 'gotify.token', 'discord.url', 'slack.url']
const fieldHint = (field) => {
  const key = `${form.value.type}.${field.name}`
  return HINTS.includes(key) ? t.value(`notification_channels.hint.${key}`) : ''
}

// "4 Dec 2026, 14:05", in the browser's own style.
const formatDate = (value) => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })

const load = async () => {
  try {
    const data = await getNotificationChannels(props.scope)
    channels.value = data.channels
    types.value = data.types
    events.value = data.events
    maxChannels.value = data.max_channels
    canManage.value = data.can_manage
    privateAllowed.value = data.private_addresses_allowed
    loaded.value = true
  } catch (error) {
    toast.error(t.value('notification_channels.load_failed'))
  }
}

onMounted(load)

const replaceChannel = (channel) => {
  if (!channel) return
  const index = channels.value.findIndex((c) => c.id === channel.id)
  if (index === -1) {
    channels.value.push(channel)
  } else {
    channels.value[index] = channel
  }
}

const blankConfig = (type) => {
  const config = {}
  for (const field of types.value.find((item) => item.type === type)?.fields || []) {
    config[field.name] = ''
  }
  return config
}

const openCreate = () => {
  errors.value = {}
  const type = types.value[0]?.type || 'webhook'
  form.value = {
    id: null,
    type,
    name: '',
    events: [...events.value],
    enabled: true,
    config: blankConfig(type),
    secrets: {},
    clear: {}
  }
}

const openEdit = (channel) => {
  errors.value = {}
  const config = blankConfig(channel.type)
  for (const [name, value] of Object.entries(channel.config || {})) {
    config[name] = value ?? ''
  }
  form.value = {
    id: channel.id,
    type: channel.type,
    name: channel.name,
    events: [...channel.events],
    enabled: channel.enabled,
    config,
    // Which secrets are saved. Their values never come back from the server.
    secrets: { ...(channel.secrets || {}) },
    clear: {}
  }
}

const close = () => {
  form.value = null
  errors.value = {}
}

const overlayClick = (e) => {
  if (!e.target.closest('.user-form')) {
    close()
  }
}

// Switching type while adding starts the type's settings again.
const typeChanged = () => {
  form.value.config = blankConfig(form.value.type)
  errors.value = {}
}

const fieldError = (name) => {
  const error = errors.value[name]
  return Array.isArray(error) ? error[0] : error
}

const save = async () => {
  errors.value = {}
  const current = form.value

  const config = {}
  for (const field of formFields.value) {
    const value = current.config[field.name]
    // A blank secret means "keep what's saved", so it isn't sent at all.
    if (field.secret && (value === '' || value === null || value === undefined)) continue
    config[field.name] = value
  }

  const payload = {
    name: current.name.trim(),
    events: current.events,
    enabled: current.enabled,
    config,
    clear_secrets: Object.keys(current.clear).filter((name) => current.clear[name])
  }

  try {
    const data = current.id
      ? await updateNotificationChannel(props.scope, current.id, payload)
      : await createNotificationChannel(props.scope, { ...payload, type: current.type })
    replaceChannel(data.channel)
    toast.success(t.value('notification_channels.saved'))
    close()
  } catch (error) {
    errors.value = error?.data?.errors || {}
    toast.error(
      Object.keys(errors.value).length
        ? t.value('notification_channels.check_fields')
        : error.message || t.value('notification_channels.save_failed')
    )
  }
}

const sendTest = async (channel) => {
  try {
    const data = await testNotificationChannel(props.scope, channel.id)
    replaceChannel(data.channel)
    toast.success(t.value('notification_channels.test_sent'))
  } catch (error) {
    // The server sends the channel back with what went wrong on it.
    replaceChannel(error?.data?.channel)
    const reason = error?.data?.channel?.last_error
    toast.error(
      reason
        ? t.value('notification_channels.test_failed', { error: reason })
        : error.message || t.value('notification_channels.test_failed_plain')
    )
  }
}

const toggle = async (channel) => {
  try {
    const data = await updateNotificationChannel(props.scope, channel.id, { enabled: !channel.enabled })
    replaceChannel(data.channel)
  } catch (error) {
    toast.error(error.message || t.value('notification_channels.save_failed'))
  }
}

const remove = async (channel) => {
  const confirmed = await confirmDialog.show({
    title: t.value('notification_channels.delete'),
    message: t.value('notification_channels.confirm_delete', { name: channel.name }),
    okText: t.value('notification_channels.delete'),
    cancelText: t.value('settings.close')
  })
  if (!confirmed) return

  try {
    await deleteNotificationChannel(props.scope, channel.id)
    channels.value = channels.value.filter((c) => c.id !== channel.id)
    toast.success(t.value('notification_channels.deleted'))
  } catch (error) {
    toast.error(error.message || t.value('notification_channels.delete_failed'))
  }
}

const rowMenuItems = (channel) => [
  canManage.value && {
    key: 'edit',
    icon: Pencil,
    label: t.value('notification_channels.edit'),
    action: () => openEdit(channel)
  },
  canManage.value && {
    key: 'test',
    icon: Send,
    label: t.value('notification_channels.send_test'),
    action: () => sendTest(channel)
  },
  canManage.value && {
    key: 'toggle',
    icon: Power,
    label: channel.enabled ? t.value('notification_channels.turn_off') : t.value('notification_channels.turn_on'),
    action: () => toggle(channel)
  },
  {
    key: 'delete',
    icon: Trash2,
    label: t.value('notification_channels.delete'),
    danger: true,
    divider: canManage.value,
    action: () => remove(channel)
  }
]

const status = (channel) => {
  if (!channel.enabled) return { key: 'off', tone: '' }
  if (channel.last_status === 'ok') return { key: 'ok', tone: 'success' }
  if (channel.last_status === 'failed') return { key: 'failed', tone: 'danger' }
  return { key: 'never', tone: '' }
}
</script>

<template>
  <div class="setting-group-body" v-if="loaded">
    <p class="help-text channels-off" v-if="!canManage">{{ $t('notification_channels.turned_off') }}</p>

    <div class="channels-head">
      <p class="channels-count">
        <template v-if="channels.length === 0">{{ $t('notification_channels.none') }}</template>
        <template v-else-if="atLimit">{{ $t('notification_channels.limit_reached', { count: maxChannels }) }}</template>
      </p>
      <button v-if="canManage" :disabled="atLimit" @click="openCreate">
        <Plus />
        {{ $t('notification_channels.add') }}
      </button>
    </div>

    <div class="channels-table" v-if="channels.length">
      <table class="sp-table">
        <thead>
          <tr>
            <th>{{ $t('notification_channels.column_name') }}</th>
            <th class="channel-events">{{ $t('notification_channels.column_events') }}</th>
            <th>{{ $t('notification_channels.column_status') }}</th>
            <th><span class="sp-visually-hidden">{{ $t('settings.table.more_actions') }}</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="channel in channels" :key="channel.id">
            <td class="channel-name" :title="channel.name">
              <strong>{{ channel.name }}</strong>
              <small>{{ typeLabel(channel.type) }}</small>
            </td>
            <td class="channel-events">
              <span v-for="event in channel.events" :key="event" class="sp-pill small">{{ eventLabel(event) }}</span>
            </td>
            <td class="channel-status">
              <span class="sp-pill" :class="status(channel).tone">
                {{ $t(`notification_channels.status.${status(channel).key}`) }}
              </span>
              <small v-if="channel.enabled && channel.last_status === 'failed' && channel.last_error" class="channel-error">
                {{ channel.last_error }}
              </small>
              <small v-else-if="channel.last_sent_at">{{ formatDate(channel.last_sent_at) }}</small>
            </td>
            <td class="sp-right">
              <RowMenu :items="rowMenuItems(channel)" :label="$t('settings.table.more_actions')" />
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: !!form }" @click="overlayClick">
    <div class="user-form" v-if="form">
      <h2>{{ form.id ? $t('notification_channels.edit') : $t('notification_channels.add') }}</h2>

      <div class="input-container">
        <label :for="`nc_type_${scope}`">{{ $t('notification_channels.type_label') }}</label>
        <!-- The type is fixed once the channel exists: each type has its own settings -->
        <select :id="`nc_type_${scope}`" v-model="form.type" :disabled="!!form.id" @change="typeChanged">
          <option v-for="type in types" :key="type.type" :value="type.type">{{ typeLabel(type.type) }}</option>
        </select>
      </div>

      <div class="input-container">
        <label :for="`nc_name_${scope}`">{{ $t('notification_channels.name_label') }}</label>
        <input
          :id="`nc_name_${scope}`"
          type="text"
          v-model="form.name"
          maxlength="100"
          :placeholder="$t('notification_channels.name_placeholder')"
          :class="{ error: fieldError('name') }"
        />
        <div class="field-error" v-if="fieldError('name')">{{ fieldError('name') }}</div>
      </div>

      <div class="input-container" v-for="field in formFields" :key="`${form.type}.${field.name}`">
        <label :for="`nc_${field.name}_${scope}`">{{ fieldLabel(field) }}</label>
        <input
          :id="`nc_${field.name}_${scope}`"
          :type="field.kind === 'number' ? 'number' : field.secret ? 'password' : 'text'"
          v-model="form.config[field.name]"
          :min="field.min"
          :max="field.max"
          :autocomplete="field.secret ? 'new-password' : 'off'"
          :placeholder="form.secrets[field.name] ? $t('notification_channels.secret_saved') : ''"
          :disabled="!!form.clear[field.name]"
          :class="{ error: fieldError(`config.${field.name}`) }"
        />
        <div class="field-error" v-if="fieldError(`config.${field.name}`)">
          {{ fieldError(`config.${field.name}`) }}
        </div>
        <p class="help-text" v-if="fieldHint(field)">{{ fieldHint(field) }}</p>
        <p class="help-text" v-if="field.kind === 'url' && !privateAllowed">
          {{ $t('notification_channels.private_not_allowed') }}
        </p>
        <!-- An optional secret that's saved can be taken off again -->
        <div class="checkbox-container" v-if="field.secret && !field.required && form.secrets[field.name]">
          <input type="checkbox" :id="`nc_clear_${field.name}_${scope}`" v-model="form.clear[field.name]" />
          <label :for="`nc_clear_${field.name}_${scope}`">{{ $t('notification_channels.secret_remove') }}</label>
        </div>
      </div>

      <div class="input-container">
        <label>{{ $t('notification_channels.events_label') }}</label>
        <div class="checkbox-container" v-for="event in events" :key="event">
          <input type="checkbox" :id="`nc_event_${event}_${scope}`" :value="event" v-model="form.events" />
          <label :for="`nc_event_${event}_${scope}`">{{ eventLabel(event) }}</label>
        </div>
        <div class="field-error" v-if="fieldError('events')">{{ fieldError('events') }}</div>
      </div>

      <div class="input-container">
        <div class="checkbox-container">
          <input type="checkbox" :id="`nc_enabled_${scope}`" v-model="form.enabled" />
          <label :for="`nc_enabled_${scope}`">{{ $t('notification_channels.enabled_label') }}</label>
        </div>
      </div>

      <div class="button-bar">
        <BusyButton :busy="saving" :busy-label="$t('settings.button.saving')" @click="runSave(save)">
          <template #icon><Save /></template>
          {{ $t('notification_channels.save') }}
        </BusyButton>
        <!-- Tests what is saved, so it's only there for a channel that exists -->
        <BusyButton
          v-if="form.id"
          class="secondary"
          :busy="testing"
          @click="runTest(() => sendTest(form))"
        >
          <template #icon><Send /></template>
          {{ $t('notification_channels.send_test') }}
        </BusyButton>
        <button class="secondary" @click="close">
          <CircleX />
          {{ $t('settings.users.close') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.setting-group-body {
  container-type: inline-size;
}

.channels-off {
  margin: 0 0 12px;
}

.channels-head {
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

.channels-count {
  margin: 0;
  font-size: 14px;
  color: var(--sp-card-muted);
}

// The same table style as the other lists in settings.
.channels-table {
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

  small {
    display: block;
    font-size: 0.75rem;
    color: var(--panel-text-color-alt);
  }

  // The name takes whatever the other columns leave, and is cut short with "…"
  .channel-name {
    width: 100%;
    max-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;

    strong {
      font-weight: 500;
    }
  }

  .channel-events .sp-pill {
    display: flex;
    width: fit-content;
    margin: 2px 0;
  }

  .channel-status {
    white-space: nowrap;
  }

  .channel-error {
    max-width: 180px;
    white-space: normal;
    overflow-wrap: anywhere;
  }
}

// No room for the events column on a phone.
@container (max-width: 480px) {
  .channels-table .channel-events {
    display: none;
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

  // The messages here are sentences, so they go under the field. The usual
  // .error-message sits inside the field, which only suits a word or two.
  .field-error {
    margin: -6px 0 8px;
    font-size: 0.8rem;
    color: var(--color-danger);
  }

  .help-text {
    margin: -4px 0 8px;
  }

  // The global checkbox leaves a second row free for help text. These have
  // none, so close the rows up.
  .checkbox-container {
    grid-template-rows: auto;
    margin-bottom: 8px;

    label {
      font-size: 0.9rem;
      font-weight: 400;
    }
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
