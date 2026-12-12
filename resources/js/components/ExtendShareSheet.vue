<script setup>
// Changes when a share expires. Slides up from the bottom like the app's
// other small forms.
//
//   <ExtendShareSheet :share="share" :is-admin="store.isAdmin()" @close="share = null" @extended="reload" />
//
// Shown while `share` is set; set it to null to close it.
//
// Three ways to set it: a time from today, picked the same way as in the
// uploader; a date; or (admins only) no expiry. The sheet shows the date the
// share will end up with before it is saved. Non-admins can't go past the
// Maximum Expiry Time from today, and nobody past ten years.
import { ref, computed, watch } from 'vue'
import { CalendarPlus, CircleX } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { extendShare } from '../api'
import { domData } from '../domData'
import { niceDate } from '../utils'
import { expiryDateFrom, maxExpiryDays } from '../lib/expiry'
import SlideUpSheet from './SlideUpSheet.vue'
import BusyButton from './busyButton.vue'
import ExpiryPicker from './ExpiryPicker.vue'

const props = defineProps({
  share: { type: Object, default: null },
  // Admins have no maximum and can take the expiry off, as the server allows
  isAdmin: { type: Boolean, default: false }
})
const emit = defineEmits(['close', 'extended'])

const { t } = useTranslate()
const toast = useToast()

const DAY = 24 * 60 * 60 * 1000

// Days from today the share can be set to. null is no limit.
const maxDays = computed(() => (props.isAdmin ? null : maxExpiryDays()))

// Where the picker starts: the uploader's default for a new share, or the
// days the share has left if that's longer, so opening the sheet never
// suggests an earlier date. Kept inside the maximum.
const startingDays = (share) => {
  let days = parseInt(domData().default_expiry_time) || 7
  if (share.expires_at) {
    const left = Math.ceil((new Date(share.expires_at) - now.value) / DAY)
    days = Math.max(days, left)
  }
  return maxDays.value === null ? days : Math.min(days, maxDays.value)
}

const open = ref(false)
// The moment the sheet opened. Everything here counts from it, so the
// limit and the new date agree to the millisecond.
const now = ref(new Date())
const mode = ref('in')
const expiryValue = ref(7)
const expiryUnit = ref('days')
const specificDate = ref('')
const saving = ref(false)

watch(
  () => props.share,
  (share) => {
    open.value = !!share
    if (share) {
      now.value = new Date()
      mode.value = 'in'
      expiryValue.value = startingDays(share)
      expiryUnit.value = 'days'
      specificDate.value = ''
    }
  },
  { immediate: true }
)

const modes = computed(() => [
  { key: 'in', label: t.value('settings.extendShare.mode_in') },
  { key: 'date', label: t.value('settings.extendShare.mode_date') },
  ...(props.isAdmin ? [{ key: 'never', label: t.value('settings.extendShare.mode_never') }] : [])
])

const currentExpiry = computed(() => (props.share?.expires_at ? new Date(props.share.expires_at) : null))
const alreadyExpired = computed(() => !!currentExpiry.value && currentExpiry.value <= now.value)

// A date as the yyyy-mm-dd a date input takes, in the browser's own time zone
const inputDate = (date) => {
  const pad = (n) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

const tenYearsOut = () => {
  const date = new Date(now.value)
  date.setFullYear(date.getFullYear() + 10)
  return date
}

const latestAllowed = computed(() =>
  maxDays.value === null ? tenYearsOut() : new Date(now.value.getTime() + maxDays.value * DAY)
)

const minDate = computed(() => inputDate(new Date(now.value.getTime() + DAY)))
const maxDate = computed(() => inputDate(latestAllowed.value))

// Where the share would end up. undefined while the choice isn't finished.
const newExpiry = computed(() => {
  if (mode.value === 'never') return null
  if (mode.value === 'date') {
    return specificDate.value ? new Date(`${specificDate.value}T00:00:00`) : undefined
  }
  const count = Number(expiryValue.value)
  if (!Number.isFinite(count) || count < 1) return undefined
  return expiryDateFrom(count, expiryUnit.value, now.value)
})

// Setting a time from today can bring the expiry forward. That's allowed,
// but the sheet says so.
const earlierThanNow = computed(
  () => !!newExpiry.value && !!currentExpiry.value && !alreadyExpired.value && newExpiry.value < currentExpiry.value
)

// What's wrong with the choice, if anything. Saving waits until it's fixed.
// The picker already keeps a time from today inside the maximum.
const problem = computed(() => {
  if (mode.value === 'never') return null
  if (newExpiry.value === undefined) {
    return mode.value === 'date' ? t.value('settings.extendShare.pick_date') : t.value('settings.extendShare.invalid_amount')
  }
  if (newExpiry.value > latestAllowed.value) {
    return maxDays.value === null
      ? t.value('settings.extendShare.too_far')
      : t.value('settings.extendShare.too_late', { date: niceDate(latestAllowed.value) })
  }
  return null
})

const closeSheet = () => {
  open.value = false
  emit('close')
}

const save = async () => {
  if (saving.value || problem.value) return
  let payload
  if (mode.value === 'never') payload = { unlimited: true }
  else if (mode.value === 'date') payload = { expires_at: specificDate.value }
  else payload = { expires_at: newExpiry.value.toISOString() }

  saving.value = true
  try {
    await extendShare(props.share.id, payload)
    toast.success(t.value('settings.success.shareExtended'))
    emit('extended')
    closeSheet()
  } catch (err) {
    toast.error(err.message || t.value('settings.error.shareExtended'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SlideUpSheet
    :open="open"
    :title="$t('settings.extendShare.title')"
    :before-close="() => !saving"
    @close="emit('close')"
    @update:open="open = $event"
  >
    <template #title>
      <CalendarPlus />
      {{ $t('settings.extendShare.title') }}
    </template>

    <dl class="expiry-summary">
      <div>
        <dt>{{ $t('settings.extendShare.current_expiry') }}</dt>
        <dd>
          {{ currentExpiry ? niceDate(currentExpiry) : $t('share.never', 'Never') }}
          <span v-if="alreadyExpired" class="expired-tag">{{ $t('settings.myShares.status_expired') }}</span>
        </dd>
      </div>
      <div>
        <dt>{{ $t('settings.extendShare.new_expiry') }}</dt>
        <dd :class="{ muted: newExpiry === undefined }">
          <template v-if="newExpiry === null">{{ $t('share.never', 'Never') }}</template>
          <template v-else-if="newExpiry">{{ niceDate(newExpiry) }}</template>
          <template v-else>–</template>
        </dd>
      </div>
    </dl>

    <div class="mode-choice" role="radiogroup" :aria-label="$t('settings.extendShare.mode_label')">
      <button
        v-for="choice in modes"
        :key="choice.key"
        type="button"
        role="radio"
        :aria-checked="mode === choice.key"
        :class="{ active: mode === choice.key }"
        @click="mode = choice.key"
      >
        {{ choice.label }}
      </button>
    </div>

    <!-- All three sit in the same spot, so the sheet keeps the height of the
         tallest whichever is picked. Each has one line under it for its hint,
         or for what's wrong. -->
    <div class="mode-panels">
      <div class="mode-panel expiry-in" :class="{ current: mode === 'in' }" :inert="mode !== 'in'">
        <ExpiryPicker v-model:value="expiryValue" v-model:unit="expiryUnit" :max-days="maxDays" />
        <p class="problem" v-if="mode === 'in' && problem" role="alert">{{ problem }}</p>
        <p class="field-hint" v-else>
          {{ $t('settings.extendShare.from_today') }}
          <template v-if="earlierThanNow">{{ $t('settings.extendShare.earlier') }}</template>
        </p>
      </div>

      <div class="mode-panel" :class="{ current: mode === 'date' }" :inert="mode !== 'date'">
        <input
          type="date"
          v-model="specificDate"
          :aria-label="$t('settings.extendShare.date_label')"
          :min="minDate"
          :max="maxDate"
          :class="{ error: problem && specificDate }"
          @keyup.enter="save"
        />
        <p class="problem" v-if="mode === 'date' && problem && specificDate" role="alert">{{ problem }}</p>
        <p class="field-hint" v-else-if="maxDays !== null">
          {{ $t('settings.extendShare.date_limit', { date: niceDate(latestAllowed) }) }}
        </p>
      </div>

      <div class="mode-panel" v-if="isAdmin" :class="{ current: mode === 'never' }" :inert="mode !== 'never'">
        <p class="field-hint">{{ $t('settings.extendShare.never_description') }}</p>
      </div>
    </div>

    <template #footer-end>
      <BusyButton :busy="saving" :busy-label="$t('settings.button.saving')" :disabled="!!problem" @click="save">
        <template #icon><CalendarPlus /></template>
        {{ $t('share.button.extend') }}
      </BusyButton>
      <button class="secondary close-button" @click="closeSheet" :disabled="saving">
        <CircleX />
        {{ $t('settings.close') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.expiry-summary {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
  width: 100%;
  margin: 0;

  > div {
    padding: 10px 12px;
    border-radius: var(--panel-border-radius);
    background: var(--panel-item-background-color);
  }

  dt {
    font-size: 12px;
    font-weight: 400;
    opacity: 0.7;
  }

  dd {
    margin: 2px 0 0;
    font-size: 16px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;

    &.muted {
      opacity: 0.4;
    }
  }

  .expired-tag {
    margin-left: 6px;
    font-size: 12px;
    font-weight: 500;
    color: var(--color-danger);
  }
}

// Laid out like the filter in the My Shares list beside the uploader
.mode-choice {
  display: flex;
  gap: 4px;
  width: 100%;
  padding: 4px;
  border-radius: var(--button-border-radius);
  background: var(--panel-item-background-color);

  // The sheet makes its buttons full width; these share the row
  button {
    flex: 1;
    width: auto;
    height: 34px;
    margin: 0;
    padding: 0 10px;
    font-size: 0.85rem;
    background: transparent;
    color: var(--panel-text-color);
    border-radius: calc(var(--button-border-radius) * 0.7);

    &:hover:not(.active) {
      background: color-mix(in srgb, var(--panel-text-color) 8%, transparent);
    }

    &.active {
      background: var(--primary-button-background-color);
      color: var(--primary-button-text-color);
    }
  }
}

.mode-panels {
  display: grid;
  width: 100%;
}

.mode-panel {
  grid-area: 1 / 1;
  display: flex;
  flex-direction: column;
  gap: 8px;
  visibility: hidden;

  &.current {
    visibility: visible;
  }

  input {
    margin: 0;
  }
}

// The uploader runs these fields together; here they stand apart
.expiry-in {
  --expiry-picker-gap: 10px;

  :deep(input),
  :deep(select) {
    margin: 0;
  }
}

.field-hint {
  margin: 0;
  font-size: 13px;
  opacity: 0.7;
}

.problem {
  margin: 0;
  font-size: 13px;
  color: var(--color-danger);
}
</style>
