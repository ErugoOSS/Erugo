<script setup>
import { ref, computed, onMounted, nextTick } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Plus, Send, Trash, CircleX, Save, Webhook, BellRing, BellDot, MessageCircle, Hash, Bell } from 'lucide-vue-next'
import {
  getNotificationChannels,
  createNotificationChannel,
  updateNotificationChannel,
  deleteNotificationChannel,
  testNotificationChannel
} from '../../api'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import BusyButton from '../busyButton.vue'

// Notification channels: places that get a message when something happens to
// a share. scope "user" lists your own, "instance" the server-wide ones that
// only admins manage.
//
// They work like the auth providers in system settings: a list of cards, each
// opening into its form, and a row at the bottom to add one. Unlike auth
// providers, each channel is saved with its own Save button. The page's own
// save button has nothing to do with them.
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

// One card per channel. `channel` is what the server has, and is null for a
// card that hasn't been saved yet. `draft` is what is in the form. A draft is
// kept until it is saved or cancelled, so closing a card, or opening another,
// never loses what was typed.
const cards = ref([])
let newCards = 0

const newType = ref(null)
const addFormActive = ref(false)
const typeSelect = ref(null)

const TYPE_ICONS = { webhook: Webhook, ntfy: BellRing, gotify: BellDot, discord: MessageCircle, slack: Hash }
const typeIcon = (type) => TYPE_ICONS[type] || Bell

// How many of the form's 12 columns a field takes when the card is wide
// enough, so short fields sit side by side. Anything not listed takes the
// whole row. On a narrow card every field takes the whole row.
const FIELD_WIDTHS = {
  webhook: { secret: 6, authorization: 6 },
  ntfy: { url: 7, topic: 5, username: 6, password: 6, priority: 4 },
  gotify: { token: 8, priority: 4 }
}
const fieldWidth = (type, field) => FIELD_WIDTHS[type]?.[field.name] || 12

// A line of help under the fields that need explaining.
const HINTS = ['webhook.secret', 'webhook.authorization', 'ntfy.url', 'gotify.token', 'discord.url', 'slack.url']
const fieldHint = (type, field) =>
  HINTS.includes(`${type}.${field.name}`) ? t.value(`notification_channels.hint.${type}.${field.name}`) : ''

// Event names have dots in them, which the translation keys can't.
const eventLabel = (event) => t.value(`notification_channels.event.${event.replace('.', '_')}`)
const typeLabel = (type) => t.value(`notification_channels.type.${type}`)
const fieldLabel = (type, field) => t.value(`notification_channels.field.${type}.${field.name}`)

const fieldsOf = (type) => types.value.find((item) => item.type === type)?.fields || []

// Some types can sign in more than one way (ntfy: a token, or a username and
// password). The server marks which fields belong to which way, and the form
// asks for one and shows only its fields.
const authChoices = (type) => [...new Set(fieldsOf(type).map((field) => field.auth).filter(Boolean))]
// The choice goes just before the first sign-in field.
const isFirstAuthField = (type, field) => !!field.auth && fieldsOf(type).find((f) => f.auth)?.name === field.name

const atLimit = computed(() => cards.value.length >= maxChannels.value)

// "4 Dec 2026, 14:05", in the browser's own style.
const formatDate = (value) => new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })

const load = async () => {
  try {
    const data = await getNotificationChannels(props.scope)
    types.value = data.types
    events.value = data.events
    maxChannels.value = data.max_channels
    canManage.value = data.can_manage
    privateAllowed.value = data.private_addresses_allowed
    cards.value = data.channels.map((channel) => ({ key: `c${channel.id}`, channel, draft: null, open: false }))
    loaded.value = true
  } catch (error) {
    toast.error(t.value('notification_channels.load_failed'))
  }
}

onMounted(load)

const blankConfig = (type) => Object.fromEntries(fieldsOf(type).map((field) => [field.name, '']))

const draftFor = (channel) => {
  const config = blankConfig(channel.type)
  for (const [name, value] of Object.entries(channel.config || {})) {
    config[name] = value ?? ''
  }
  // Which secrets are saved. Their values never come back from the server.
  const secrets = { ...(channel.secrets || {}) }
  // The way of signing in that the channel uses now.
  const auth = authChoices(channel.type).find((choice) =>
    fieldsOf(channel.type).some((field) => field.auth === choice && (secrets[field.name] || config[field.name]))
  )

  return {
    type: channel.type,
    name: channel.name,
    events: [...channel.events],
    enabled: channel.enabled,
    config,
    secrets,
    clear: {},
    auth: auth || '',
    errors: {},
    dirty: false,
    saving: false,
    testing: false
  }
}

const toggleCard = (card) => {
  if (!card.draft) {
    card.draft = draftFor(card.channel)
  }
  card.open = !card.open
}

// The plus button first shows the list of types, then adds the one chosen,
// the same two steps as adding an auth provider.
const handleAddClicked = async () => {
  if (!newType.value) {
    addFormActive.value = true
    await nextTick()
    typeSelect.value?.focus()
    return
  }

  const type = newType.value
  const card = {
    key: `n${++newCards}`,
    channel: null,
    draft: {
      type,
      name: '',
      events: [...events.value],
      enabled: true,
      config: blankConfig(type),
      secrets: {},
      clear: {},
      auth: '',
      errors: {},
      dirty: true,
      saving: false,
      testing: false
    },
    open: true
  }
  cards.value.push(card)
  newType.value = null
  addFormActive.value = false
  await nextTick()
  document.getElementById(`nc_name_${props.scope}_${card.key}`)?.focus()
}

const fieldError = (card, name) => {
  const error = card.draft.errors[name]
  return Array.isArray(error) ? error[0] : error
}

const save = async (card) => {
  const draft = card.draft
  if (draft.saving) return
  draft.errors = {}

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

  const payload = {
    name: draft.name.trim(),
    events: draft.events,
    enabled: draft.enabled,
    config,
    clear_secrets: clear
  }

  draft.saving = true
  try {
    const data = card.channel
      ? await updateNotificationChannel(props.scope, card.channel.id, payload)
      : await createNotificationChannel(props.scope, { ...payload, type: draft.type })
    card.channel = data.channel
    card.draft = null
    card.open = false
    toast.success(t.value('notification_channels.saved'))
  } catch (error) {
    draft.errors = error?.data?.errors || {}
    toast.error(
      Object.keys(draft.errors).length
        ? t.value('notification_channels.check_fields')
        : error.message || t.value('notification_channels.save_failed')
    )
  } finally {
    draft.saving = false
  }
}

// Sends to the channel as it is saved, so it waits for unsaved changes.
const sendTest = async (card) => {
  const draft = card.draft
  if (draft.testing || draft.dirty) return
  draft.testing = true
  try {
    const data = await testNotificationChannel(props.scope, card.channel.id)
    card.channel = data.channel
    toast.success(t.value('notification_channels.test_sent'))
  } catch (error) {
    // The server sends the channel back with what went wrong on it.
    if (error?.data?.channel) card.channel = error.data.channel
    const reason = error?.data?.channel?.last_error
    toast.error(
      reason
        ? t.value('notification_channels.test_failed', { error: reason })
        : error.message || t.value('notification_channels.test_failed_plain')
    )
  } finally {
    draft.testing = false
  }
}

// Throws away an unsaved new card, or the unsaved edits to a saved one.
const cancel = (card) => {
  if (!card.channel) {
    cards.value = cards.value.filter((other) => other.key !== card.key)
    return
  }
  card.draft = null
  card.open = false
}

const remove = async (card) => {
  const confirmed = await confirmDialog.show({
    title: t.value('notification_channels.delete'),
    message: t.value('notification_channels.confirm_delete', { name: card.channel.name }),
    okText: t.value('notification_channels.delete'),
    cancelText: t.value('settings.close')
  })
  if (!confirmed) return

  try {
    await deleteNotificationChannel(props.scope, card.channel.id)
    cards.value = cards.value.filter((other) => other.key !== card.key)
    toast.success(t.value('notification_channels.deleted'))
  } catch (error) {
    toast.error(error.message || t.value('notification_channels.delete_failed'))
  }
}

const status = (channel) => {
  if (!channel.enabled) return { key: 'off', tone: '' }
  if (channel.last_status === 'ok') return { key: 'ok', tone: 'success' }
  if (channel.last_status === 'failed') return { key: 'failed', tone: 'danger' }
  return { key: 'never', tone: '' }
}
</script>

<template>
  <div class="setting-group-body" v-if="loaded">
    <p class="help-text" v-if="!canManage">{{ $t('notification_channels.turned_off') }}</p>
    <p class="channels-note" v-if="cards.length === 0">{{ $t('notification_channels.none') }}</p>

    <svg class="gradient-defs" aria-hidden="true">
      <linearGradient :id="`nc-icon-gradient-${scope}`">
        <stop offset="0%" style="stop-color: var(--link-color); stop-opacity: 1" />
        <stop offset="100%" style="stop-color: var(--link-color-hover); stop-opacity: 1" />
      </linearGradient>
    </svg>

    <div class="setting-group-body-item channel" v-for="card in cards" :key="card.key">
      <div class="channel-summary" :class="{ open: card.open }">
        <div class="icon" :style="{ '--nc-icon-stroke': `url(#nc-icon-gradient-${scope})` }">
          <component :is="typeIcon(card.channel?.type || card.draft.type)" />
        </div>
        <div class="channel-title">
          <small>{{ typeLabel(card.channel?.type || card.draft.type) }}</small>
          <h6 :title="card.channel?.name">{{ card.channel?.name || $t('notification_channels.new_channel') }}</h6>
        </div>
        <div class="channel-events" v-if="card.channel">
          <span v-for="event in card.channel.events" :key="event" class="sp-pill small">{{ eventLabel(event) }}</span>
        </div>
        <div class="channel-status">
          <template v-if="card.channel">
            <span class="sp-pill" :class="status(card.channel).tone">
              {{ $t(`notification_channels.status.${status(card.channel).key}`) }}
            </span>
            <small
              v-if="card.channel.enabled && card.channel.last_status === 'failed' && card.channel.last_error"
              class="channel-error"
            >
              {{ card.channel.last_error }}
            </small>
            <small v-else-if="card.channel.last_sent_at">{{ formatDate(card.channel.last_sent_at) }}</small>
          </template>
          <span v-if="card.draft?.dirty && !card.open" class="sp-pill warning">
            {{ $t('notification_channels.unsaved') }}
          </span>
        </div>
        <button
          v-if="canManage || !card.channel"
          type="button"
          :aria-expanded="card.open"
          :aria-controls="`nc_form_${scope}_${card.key}`"
          @click="toggleCard(card)"
        >
          {{ $t('settings.provider.edit') }}
        </button>
        <!-- With channels turned off for users, all that's left is to remove them -->
        <button v-else type="button" class="secondary" @click="remove(card)">
          {{ $t('notification_channels.delete') }}
        </button>
      </div>

      <div
        class="channel-form"
        :id="`nc_form_${scope}_${card.key}`"
        v-if="card.draft"
        v-show="card.open"
        @input="card.draft.dirty = true"
        @change="card.draft.dirty = true"
      >
        <div class="nc-grid">
          <div class="nc-field" style="--span: 7">
            <label :for="`nc_name_${scope}_${card.key}`">{{ $t('notification_channels.name_label') }}</label>
            <input
              :id="`nc_name_${scope}_${card.key}`"
              type="text"
              v-model="card.draft.name"
              maxlength="100"
              :placeholder="$t('notification_channels.name_placeholder')"
              :class="{ error: fieldError(card, 'name') }"
            />
            <div class="field-error" v-if="fieldError(card, 'name')">{{ fieldError(card, 'name') }}</div>
          </div>
          <div class="nc-field nc-enabled" style="--span: 5">
            <div class="checkbox-container">
              <input type="checkbox" :id="`nc_enabled_${scope}_${card.key}`" v-model="card.draft.enabled" />
              <label :for="`nc_enabled_${scope}_${card.key}`">{{ $t('notification_channels.enabled_label') }}</label>
            </div>
          </div>

          <template v-for="field in fieldsOf(card.draft.type)" :key="field.name">
            <template v-if="isFirstAuthField(card.draft.type, field)">
              <div class="nc-field" style="--span: 6">
                <label :for="`nc_auth_${scope}_${card.key}`">{{ $t('notification_channels.auth.label') }}</label>
                <select :id="`nc_auth_${scope}_${card.key}`" v-model="card.draft.auth">
                  <option value="">{{ $t('notification_channels.auth.none') }}</option>
                  <option v-for="choice in authChoices(card.draft.type)" :key="choice" :value="choice">
                    {{ $t(`notification_channels.auth.${choice}`) }}
                  </option>
                </select>
                <p class="help-text">{{ $t('notification_channels.auth.hint') }}</p>
              </div>
              <!-- Fills the rest of the row, so the sign-in fields start under the choice -->
              <div class="nc-field" style="--span: 6" aria-hidden="true"></div>
            </template>

            <div
              v-if="!field.auth || field.auth === card.draft.auth"
              class="nc-field"
              :style="{ '--span': fieldWidth(card.draft.type, field) }"
            >
              <label :for="`nc_${field.name}_${scope}_${card.key}`">{{ fieldLabel(card.draft.type, field) }}</label>
              <input
                :id="`nc_${field.name}_${scope}_${card.key}`"
                :type="field.kind === 'number' ? 'number' : field.secret ? 'password' : 'text'"
                v-model="card.draft.config[field.name]"
                :min="field.min"
                :max="field.max"
                :autocomplete="field.secret ? 'new-password' : 'off'"
                :placeholder="card.draft.secrets[field.name] ? $t('notification_channels.secret_saved') : ''"
                :disabled="!!card.draft.clear[field.name]"
                :class="{ error: fieldError(card, `config.${field.name}`) }"
              />
              <div class="field-error" v-if="fieldError(card, `config.${field.name}`)">
                {{ fieldError(card, `config.${field.name}`) }}
              </div>
              <p class="help-text" v-if="fieldHint(card.draft.type, field)">{{ fieldHint(card.draft.type, field) }}</p>
              <p class="help-text" v-if="field.kind === 'url' && !privateAllowed">
                {{ $t('notification_channels.private_not_allowed') }}
              </p>
              <!-- An optional secret that's saved can be taken off again -->
              <div
                class="checkbox-container"
                v-if="field.secret && !field.required && !field.auth && card.draft.secrets[field.name]"
              >
                <input
                  type="checkbox"
                  :id="`nc_clear_${field.name}_${scope}_${card.key}`"
                  v-model="card.draft.clear[field.name]"
                />
                <label :for="`nc_clear_${field.name}_${scope}_${card.key}`">
                  {{ $t('notification_channels.secret_remove') }}
                </label>
              </div>
            </div>
          </template>
        </div>

        <fieldset class="nc-events">
          <legend>{{ $t('notification_channels.events_label') }}</legend>
          <div class="nc-events-grid">
            <div v-for="event in events" :key="event">
              <div class="checkbox-container">
                <input
                  type="checkbox"
                  :id="`nc_event_${event}_${scope}_${card.key}`"
                  :value="event"
                  v-model="card.draft.events"
                />
                <label :for="`nc_event_${event}_${scope}_${card.key}`">{{ eventLabel(event) }}</label>
              </div>
            </div>
          </div>
          <div class="field-error" v-if="fieldError(card, 'events')">{{ fieldError(card, 'events') }}</div>
        </fieldset>

        <div class="button-bar">
          <BusyButton :busy="card.draft.saving" :busy-label="$t('settings.button.saving')" @click="save(card)">
            <template #icon><Save /></template>
            {{ $t('notification_channels.save') }}
          </BusyButton>
          <BusyButton
            v-if="card.channel"
            class="secondary"
            :busy="card.draft.testing"
            :disabled="card.draft.dirty"
            @click="sendTest(card)"
          >
            <template #icon><Send /></template>
            {{ $t('notification_channels.send_test') }}
          </BusyButton>
          <button type="button" class="secondary" @click="cancel(card)">
            <CircleX />
            {{ $t('settings.users.close') }}
          </button>
        </div>
        <p class="help-text test-note" v-if="card.channel && card.draft.dirty">
          {{ $t('notification_channels.test_needs_save') }}
        </p>
        <!-- A plain link under the form, as on the auth provider cards -->
        <button v-if="card.channel" type="button" class="delete-channel" @click="remove(card)">
          <Trash />
          {{ $t('notification_channels.delete') }}
        </button>
      </div>
    </div>

    <p class="channels-note" v-if="canManage && atLimit">
      {{ $t('notification_channels.limit_reached', { count: maxChannels }) }}
    </p>
    <div class="setting-group-body-item channel" v-else-if="canManage">
      <div class="channel-summary">
        <div class="new-channel-form" :class="{ active: addFormActive }">
          <select
            ref="typeSelect"
            v-model="newType"
            :aria-label="$t('notification_channels.choose_type')"
            :tabindex="addFormActive ? 0 : -1"
          >
            <option :value="null">{{ $t('notification_channels.choose_type') }}</option>
            <option v-for="type in types" :key="type.type" :value="type.type">{{ typeLabel(type.type) }}</option>
          </select>
          <button
            type="button"
            class="new-channel-button icon-only"
            :aria-label="$t('notification_channels.add')"
            :title="$t('notification_channels.add')"
            :disabled="addFormActive && !newType"
            @click="handleAddClicked"
          >
            <Plus />
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
// The cards follow the auth provider cards in system.vue.
.setting-group-body {
  container-type: inline-size;
}

.channels-note {
  margin: 0 0 12px;
  font-size: 14px;
  color: var(--sp-card-muted);
}

.gradient-defs {
  position: absolute;
  width: 0;
  height: 0;
  opacity: 0;
}

.channel {
  margin-bottom: 8px;
}

.channel-summary {
  display: flex;
  align-items: center;
  gap: 14px;
  min-height: 80px;
  padding: 10px 14px;
  background: var(--panel-section-background-color-alt);
  border-radius: var(--panel-border-radius);

  &.open {
    border-bottom-left-radius: 0;
    border-bottom-right-radius: 0;
  }

  .icon svg {
    display: block;
    width: 2rem;
    height: 2rem;
    stroke: var(--nc-icon-stroke);
  }

  .channel-title {
    flex: 1;
    min-width: 0;

    h6 {
      margin: -2px 0 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  }

  small {
    display: block;
    font-size: 0.7rem;
    color: var(--panel-text-color-alt);
  }

  .channel-events {
    display: flex;
    flex-wrap: wrap;
    gap: 3px;
    max-width: 230px;
  }

  .channel-status {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 3px;
    max-width: 170px;
  }

  .channel-error {
    overflow-wrap: anywhere;
  }

  > button {
    margin: 0;
    flex-shrink: 0;
  }
}

// No room for the events on a narrow card. They are in the form anyway.
@container (max-width: 560px) {
  .channel-summary .channel-events {
    display: none;
  }
}

@container (max-width: 400px) {
  .channel-summary {
    flex-wrap: wrap;

    .channel-status {
      order: 3;
      flex-basis: 100%;
      max-width: none;
      flex-direction: row;
      align-items: center;
      flex-wrap: wrap;
      gap: 6px;
    }
  }
}

.channel-form {
  padding: 1rem;
  margin-bottom: 10px;
  background: var(--panel-section-background-color-alt);
  border-top: 1px solid var(--input-border-color);
  border-radius: 0 0 var(--panel-border-radius) var(--panel-border-radius);

  // Bootstrap's columns go by the width of the window. The card can be
  // narrow in a wide window (it shares the page with the help panel), so
  // this grid goes by the width of the card instead.
  .nc-grid {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));
    column-gap: 16px;
  }

  .nc-field {
    grid-column: span 12;
    margin-bottom: 4px;
  }

  .nc-enabled .checkbox-container {
    margin-bottom: 12px;
  }

  // The messages here are sentences, so they go under the field.
  .field-error {
    margin: -6px 0 8px;
    font-size: 0.8rem;
    color: var(--color-danger);
  }

  .help-text {
    margin: -4px 0 8px;
  }

  .test-note {
    margin: 8px 0 0;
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
}

.nc-events {
  margin: 8px 0 4px;
  padding: 0;
  border: 0;

  legend {
    float: none;
    width: auto;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 600;
  }
}

.nc-events-grid {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  column-gap: 16px;
}

@container (min-width: 500px) {
  .channel-form .nc-field {
    grid-column: span var(--span, 12);
  }

  // Lines the checkbox up with the name field beside it.
  .channel-form .nc-enabled {
    display: flex;
    align-items: center;
    padding-top: 12px;

    .checkbox-container {
      margin-bottom: 8px;
    }
  }

  .nc-events-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

.button-bar {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-start;
  gap: 8px;
  margin-top: 8px;

  button {
    margin: 0;
    white-space: nowrap;
  }
}

@container (max-width: 480px) {
  .button-bar button {
    flex: 1 1 40%;
    justify-content: center;
  }
}

// Not one of the form's buttons: a quiet link, red when pointed at.
.delete-channel {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  margin: 14px 0 0;
  padding: 0;
  border: 0;
  background: none;
  box-shadow: none;
  font-size: 0.8rem;
  font-weight: 400;
  color: var(--panel-text-color);
  cursor: pointer;

  &:hover,
  &:focus-visible {
    background: none;
    color: var(--color-danger);
  }

  svg {
    width: 15px;
    height: 15px;
  }
}

// The add row: a plus button on its own, which makes room for the list of
// types when pressed.
.new-channel-form {
  position: relative;
  display: flex;
  align-items: center;
  width: 100%;
  min-height: 50px;

  select {
    width: calc(100% - 60px);
    margin: 0;
    opacity: 0;
    pointer-events: none;
    transition: all 0.3s ease;
  }

  .new-channel-button {
    position: absolute;
    right: 50%;
    top: 50%;
    margin: 0;
    transform: translateX(50%) translateY(-50%);
    transition: all 0.3s ease;
    filter: grayscale(100%);
    opacity: 0.4;
  }

  &:hover .new-channel-button,
  .new-channel-button:focus-visible {
    filter: grayscale(0%);
    opacity: 1;
  }

  &.active {
    select {
      opacity: 1;
      pointer-events: auto;
    }

    .new-channel-button {
      right: 0;
      transform: translateX(0) translateY(-50%);
      filter: grayscale(0%);
      opacity: 1;
    }
  }
}
</style>
