<script setup>
// How long until a share expires: a number and a unit. Used by the uploader
// for a new share and by Extend share for one that exists.
//
//   <ExpiryPicker v-model:value="days" v-model:unit="unit" :max-days="maxExpiryDays()" />
//
// With a maximum it shows "Max: N" in the chosen unit, only offers units
// that fit inside it, and brings a number that goes past it back to the
// maximum with a message. Changing the unit converts the number, so 14 days
// becomes 2 weeks.
import { computed, watch, nextTick } from 'vue'
import { ChevronDown } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { UNIT_DAYS } from '../lib/expiry'

const props = defineProps({
  value: { type: [Number, String], required: true },
  unit: { type: String, default: 'days' },
  // The most days from today allowed. null for no maximum.
  maxDays: { type: Number, default: null }
})
const emit = defineEmits(['update:value', 'update:unit'])

const { t } = useTranslate()
const toast = useToast()

const maxInUnit = (unit) => (props.maxDays === null ? null : Math.max(1, Math.floor(props.maxDays / UNIT_DAYS[unit])))
const maxForUnit = computed(() => maxInUnit(props.unit))

const units = computed(() =>
  Object.keys(UNIT_DAYS).filter((unit) => props.maxDays === null || unit === 'days' || props.maxDays >= UNIT_DAYS[unit])
)

// A number typed past the maximum goes back to it, with a message. A number
// changed by switching units is brought back without one.
let quiet = false
watch(
  () => props.value,
  (value) => {
    if (maxForUnit.value === null || !(Number(value) > maxForUnit.value)) return
    if (!quiet) {
      toast.error(t.value('uploader.expiry_too_long', { value: maxForUnit.value }))
    }
    emit('update:value', maxForUnit.value)
  }
)

const setValue = (event) => {
  const raw = event.target.value
  emit('update:value', raw === '' ? '' : Number(raw))
}

const setUnit = (event) => {
  const unit = event.target.value
  const converted = Math.max(1, Math.round((Number(props.value) * UNIT_DAYS[props.unit]) / UNIT_DAYS[unit]))
  const max = maxInUnit(unit)
  quiet = true
  emit('update:unit', unit)
  emit('update:value', max === null ? converted : Math.min(converted, max))
  nextTick(() => (quiet = false))
}
</script>

<template>
  <div class="expiry-picker">
    <span class="max-value" v-if="maxForUnit !== null" aria-hidden="true">
      {{ $t('uploader.expiry_max_value', { value: maxForUnit }) }}
    </span>
    <input
      type="number"
      min="1"
      :value="value"
      :aria-label="$t('uploader.expiry_amount')"
      @input="setValue"
    />
    <select :value="unit" :aria-label="$t('uploader.expiry_unit_label')" @change="setUnit">
      <option v-for="choice in units" :key="choice" :value="choice">
        {{ $t('uploader.expiry_unit.' + choice, { value: Number(value) }) }}
      </option>
    </select>
    <ChevronDown aria-hidden="true" />
  </div>
</template>

<style lang="scss" scoped>
.expiry-picker {
  position: relative;
  display: flex;
  align-items: center;
  width: 100%;
  min-width: 0;
  background: var(--input-background-color);
  border: 1px solid var(--input-border-color);
  border-radius: 9px;
  color: var(--input-text-color);
  overflow: hidden;

  &:focus-within {
    border-color: var(--input-border-color-focus);
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--link-color) 12%, transparent);
  }

  input[type='number'], select {
    min-width: 0;
    margin: 0;
    height: 42px;
    border: 0;
    border-radius: 0;
    background: transparent;
    font-size: 16px;
  }

  select {
    width: auto;
    flex: none;
    max-width: 45%;
    border-inline-start: 1px solid var(--input-border-color);
    padding: 0 34px 0 13px;
    appearance: none;
    text-overflow: ellipsis;
    cursor: pointer;
    background: color-mix(in srgb, var(--input-text-color) 5%, transparent);
    &:focus-visible { background: color-mix(in srgb, var(--link-color) 12%, transparent); }
  }

  svg {
    position: absolute;
    right: 12px;
    width: 16px;
    height: 16px;
    pointer-events: none;
  }

  input[type='number'] {
    text-align: right;

    &::-webkit-inner-spin-button,
    &::-webkit-outer-spin-button {
      opacity: 0;
      -moz-appearance: textfield;
      appearance: textfield;
      pointer-events: none;
    }
  }

  .max-value {
    flex: none;
    max-width: 42%;
    padding-inline-start: 12px;
    font-size: 13px;
    color: color-mix(in srgb, currentColor 72%, transparent);
    pointer-events: none;
  }
}
</style>
