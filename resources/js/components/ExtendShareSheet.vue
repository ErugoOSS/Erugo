<script setup>
// Changes when a share expires. Slides up from the bottom like the app's
// other small forms.
//
//   <ExtendShareSheet :share="share" :is-admin="false" @close="share = null" @extended="reload" />
//
// Shown while `share` is set; set it to null to close it.
//
// Three ways to change it: push it back by some days, weeks or months, pick
// a date, or (admins only) take the expiry off. The sheet shows the date the
// share will end up with before it is saved, worked out the way the server
// does it, and stops a date past the limits the server would turn down.
import { ref, computed, watch } from 'vue'
import { CalendarPlus, CircleX } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { extendShare } from '../api'
import { domData } from '../domData'
import { niceDate } from '../utils'
import SlideUpSheet from './SlideUpSheet.vue'
import BusyButton from './busyButton.vue'

const props = defineProps({
  share: { type: Object, default: null },
  // Admins have no maximum and can take the expiry off
  isAdmin: { type: Boolean, default: false }
})
const emit = defineEmits(['close', 'extended'])

const { t } = useTranslate()
const toast = useToast()

const DAY = 24 * 60 * 60 * 1000

// Days from today a non-admin can go to. null is no limit.
const maxExpiryDays = computed(() => {
  if (props.isAdmin) return null
  const days = parseInt(domData().max_expiry_time)
  return Number.isFinite(days) && days > 0 ? days : null
})

const open = ref(false)
const mode = ref('relative')
const amount = ref(7)
const unit = ref('days')
const specificDate = ref('')
const saving = ref(false)

watch(
  () => props.share,
  (share) => {
    open.value = !!share
    if (share) {
      mode.value = 'relative'
      amount.value = 7
      unit.value = 'days'
      specificDate.value = ''
    }
  },
  { immediate: true }
)

const modes = computed(() => [
  { key: 'relative', label: t.value('settings.extendShare.mode_relative') },
  { key: 'date', label: t.value('settings.extendShare.mode_date') },
  ...(props.isAdmin ? [{ key: 'never', label: t.value('settings.extendShare.mode_never') }] : [])
])

const currentExpiry = computed(() => (props.share?.expires_at ? new Date(props.share.expires_at) : null))
const alreadyExpired = computed(() => !!currentExpiry.value && currentExpiry.value <= new Date())

// A date as the yyyy-mm-dd a date input takes, in the browser's own time zone
const inputDate = (date) => {
  const pad = (n) => String(n).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
}

const tenYearsOut = () => {
  const date = new Date()
  date.setFullYear(date.getFullYear() + 10)
  return date
}

const latestAllowed = computed(() =>
  maxExpiryDays.value === null ? tenYearsOut() : new Date(Date.now() + maxExpiryDays.value * DAY)
)

const minDate = computed(() => inputDate(new Date(Date.now() + DAY)))
const maxDate = computed(() => inputDate(latestAllowed.value))

// Where the share would end up. Extending adds to the current expiry, or to
// now if the share has already expired or never did.
const newExpiry = computed(() => {
  if (mode.value === 'never') return null
  if (mode.value === 'date') {
    return specificDate.value ? new Date(`${specificDate.value}T00:00:00`) : undefined
  }
  const count = parseInt(amount.value)
  if (!Number.isFinite(count) || count < 1) return undefined
  const base = currentExpiry.value && !alreadyExpired.value ? new Date(currentExpiry.value) : new Date()
  if (unit.value === 'months') base.setMonth(base.getMonth() + count)
  else base.setDate(base.getDate() + count * (unit.value === 'weeks' ? 7 : 1))
  return base
})

// What's wrong with the choice, if anything. Saving waits until it's fixed.
const problem = computed(() => {
  if (mode.value === 'never') return null
  if (newExpiry.value === undefined) {
    return mode.value === 'date' ? t.value('settings.extendShare.pick_date') : t.value('settings.extendShare.invalid_amount')
  }
  if (newExpiry.value > latestAllowed.value) {
    return maxExpiryDays.value === null
      ? t.value('settings.extendShare.too_far')
      : t.value('settings.extendShare.too_late', { days: maxExpiryDays.value })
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
  else payload = { amount: parseInt(amount.value), unit: unit.value }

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

    <div class="input-container" v-if="mode === 'relative'">
      <div class="relative-fields">
        <input
          type="number"
          v-model="amount"
          min="1"
          :aria-label="$t('settings.extendShare.amount_label')"
          :class="{ error: problem }"
          data-autofocus
          @keyup.enter="save"
        />
        <select v-model="unit" :aria-label="$t('settings.extendShare.unit_label')">
          <option value="days">{{ $t('uploader.expiry_unit.days') }}</option>
          <option value="weeks">{{ $t('uploader.expiry_unit.weeks') }}</option>
          <option value="months">{{ $t('uploader.expiry_unit.months') }}</option>
        </select>
      </div>
      <p class="field-hint">
        {{ alreadyExpired || !currentExpiry ? $t('settings.extendShare.from_today') : $t('settings.extendShare.from_current') }}
      </p>
    </div>

    <div class="input-container" v-else-if="mode === 'date'">
      <label for="extend_share_date">{{ $t('settings.extendShare.date_label') }}</label>
      <input
        id="extend_share_date"
        type="date"
        v-model="specificDate"
        :min="minDate"
        :max="maxDate"
        :class="{ error: problem && specificDate }"
        @keyup.enter="save"
      />
      <p class="field-hint" v-if="maxExpiryDays !== null">
        {{ $t('settings.extendShare.date_limit', { date: niceDate(latestAllowed) }) }}
      </p>
    </div>

    <p class="field-hint never-note" v-else>{{ $t('settings.extendShare.never_description') }}</p>

    <p class="problem" v-if="problem && (mode !== 'date' || specificDate)" role="alert">{{ problem }}</p>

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

.input-container {
  width: 100%;
  margin-bottom: 0;
}

.relative-fields {
  display: flex;
  gap: 10px;

  input {
    flex: 1;
    min-width: 0;
  }

  select {
    flex: 1.5;
    min-width: 0;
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
