<script setup>
import { computed, inject } from 'vue'
import { ChevronDown } from 'lucide-vue-next'
import SettingsHelp from './SettingsHelp.vue'
import SettingsListInput from './SettingsListInput.vue'

defineOptions({ inheritAttrs: false })
const props = defineProps({
  id: { type: String, required: true },
  anchor: String,
  label: { type: String, required: true },
  type: { type: String, default: 'text' },
  help: { type: String, default: '' },
  hint: { type: String, default: '' },
  error: { type: String, default: '' },
  unit: { type: String, default: '' }
})
const model = defineModel()
const showHelp = inject('settingsHelpOpen', null)
const describedBy = computed(() => [
  props.error && props.id + '-error',
  props.unit && props.id + '-unit',
  props.hint && props.id + '-hint',
  props.help && showHelp?.value && props.id + '-help'
].filter(Boolean).join(' ') || undefined)
</script>

<template>
  <div class="settings-field" :id="anchor" :class="{ toggle: type === 'checkbox' }">
    <label :for="id">{{ label }}</label>
    <div class="control" :class="{ 'with-unit': unit || $slots['unit-select'] }">
      <select v-if="type === 'select'" :id="id" v-model="model" v-bind="$attrs" :aria-describedby="describedBy">
        <slot />
      </select>
      <textarea v-else-if="type === 'textarea'" :id="id" v-model="model" v-bind="$attrs" :aria-describedby="describedBy" />
      <SettingsListInput
        v-else-if="type === 'list'"
        :id="id"
        v-model="model"
        v-bind="$attrs"
        :aria-describedby="describedBy"
        :aria-invalid="error ? true : undefined"
      />
      <input
        v-else
        :id="id"
        :type="type"
        v-model="model"
        v-bind="$attrs"
        :role="type === 'checkbox' ? 'switch' : undefined"
        :aria-invalid="error ? true : undefined"
        :aria-describedby="describedBy"
      />
      <span v-if="unit" :id="id + '-unit'" class="unit">{{ unit }}</span>
      <slot name="unit-select" />
      <ChevronDown v-if="type === 'select' || $slots['unit-select']" aria-hidden="true" />
    </div>
    <p v-if="error" :id="id + '-error'" class="note error" role="alert">{{ error }}</p>
    <p v-if="hint" :id="id + '-hint'" class="note">{{ hint }}</p>
    <SettingsHelp v-if="help" :id="id + '-help'" :open="showHelp" inset>
      {{ help }}
      <slot name="help" />
    </SettingsHelp>
    <div v-if="$slots.below" class="below"><slot name="below" /></div>
  </div>
</template>

<style lang="scss" scoped>
@mixin stacked-field {
  grid-template-columns: minmax(0, 1fr);
  label { margin-bottom: 7px; }
}

.settings-field {
  display: grid;
  grid-template-columns: minmax(0, 35fr) minmax(0, 65fr);
  align-items: center;
  column-gap: 20px;
  min-height: 66px;
  margin-inline: var(--group-pad);
  padding-block: 14px;
  font-size: 14px;
  line-height: 1.45;

  & + & { border-top: 1px solid var(--sp-card-line); }
  label { color: inherit; font-weight: 500; margin: 0; }
  &.toggle {
    grid-template-columns: minmax(0, 1fr) auto;
    label { cursor: pointer; }
    .control { min-height: 37px; }
  }
  &:has(textarea, .list-input) { @include stacked-field; }
}

.control {
  position: relative;
  display: flex;
  align-items: center;
  min-width: 0;

  &.with-unit, .list-input, input:not([type='checkbox']), select, textarea, :slotted(select) {
    min-width: 0;
    margin: 0;
    padding: 9px 13px;
    height: 42px;
    font-size: 15px;
    font-weight: 400;
    line-height: 1.4;
    border-radius: 9px;
    border: 1px solid var(--input-border-color);
    background: var(--input-background-color);
    color: var(--input-text-color);
    transition: border-color 150ms, box-shadow 150ms;

    &:hover { border-color: color-mix(in srgb, var(--input-text-color) 38%, transparent); }
    &:focus-within {
      outline: 0;
      border-color: var(--sp-focus);
      box-shadow: 0 0 0 3px var(--sp-accent-soft);
    }
    &:disabled, &[readonly] {
      background: var(--panel-section-background-color-alt);
      color: var(--panel-text-color-alt);
      border-style: dashed;
      cursor: not-allowed;
    }
    &[aria-invalid='true'] { border-color: var(--color-danger); }
  }
  .list-input {
    width: 100%;
    height: auto;
    padding: 6px;
    &:has([aria-invalid='true']) { border-color: var(--color-danger); }
  }
  textarea { height: auto; resize: vertical; }
  select, :slotted(select) {
    appearance: none;
    cursor: pointer;
    padding-right: 36px;
    text-overflow: ellipsis;
  }
  &:has(input[type='number']) { max-width: 220px; }
  svg {
    position: absolute;
    right: 13px;
    width: 16px;
    height: 16px;
    pointer-events: none;
    color: var(--input-text-color);
  }

  // The value and its unit share one frame, including the focus ring.
  &.with-unit {
    padding: 0;
    overflow: hidden;
    &:has([aria-invalid='true']) { border-color: var(--color-danger); }

    input[type='number'], :slotted(select) {
      height: 100%;
      border: 0;
      border-radius: 0;
      background: transparent;
      box-shadow: none;
    }
    .unit, :slotted(select) {
      flex: none;
      width: auto;
      height: 100%;
      background: color-mix(in srgb, var(--input-text-color) 5%, transparent);
      border-left: 1px solid var(--input-border-color);
    }
    .unit {
      display: flex;
      align-items: center;
      padding-inline: 13px;
      font-size: 14px;
      color: color-mix(in srgb, var(--input-text-color) 78%, transparent);
      white-space: nowrap;
    }
    :slotted(select:hover), :slotted(select:focus) {
      background: var(--sp-accent-soft);
    }
  }
}

.control input[type='checkbox'] {
  appearance: none;
  width: 40px;
  height: 23px;
  padding: 3px;
  margin: 0;
  border: 0;
  border-radius: 20px;
  background: color-mix(in srgb, var(--sp-card-text) 40%, transparent);
  cursor: pointer;

  &::before {
    content: '';
    display: block;
    width: 17px;
    height: 17px;
    border-radius: 50%;
    background: var(--checkbox-checked-check-color);
    box-shadow: 0 1px 3px rgb(0 0 0 / 16%);
  }
  &:checked {
    background: var(--checkbox-checked-background-color);
    &::before { transform: translateX(17px); }
  }
  &:focus-visible { outline: 2px solid var(--sp-focus); outline-offset: 3px; }
  @media (prefers-reduced-motion: no-preference) {
    &::before { transition: transform 160ms ease; }
  }
  @media (forced-colors: active) {
    appearance: auto;
    &::before { display: none; }
  }
}

.note, .below {
  grid-column: 1 / -1;
  margin: 7px 0 0;
  font-size: 13px;
  line-height: 1.55;
}
.note {
  color: color-mix(in srgb, var(--sp-card-text) 74%, transparent);
  &.error { color: var(--color-danger); }
}

@container settings-group (min-width: 720px) {
  .field-columns > .settings-field {
    margin: 0;
    padding-block: 18px;
    @include stacked-field;
    grid-row: span 3;
    grid-template-rows: subgrid;
    align-items: start;
    border-top: none;

    label { align-self: end; }
    .control { max-width: none; }
    .settings-help { align-self: stretch; }
  }

  .field-columns.paired > .settings-field {
    grid-template-columns: minmax(0, 1fr) min(47%, 185px);
    grid-row: span 2;
    align-items: center;
    label { align-self: center; margin-bottom: 0; }
  }
}

@container settings-group (max-width: 570px) {
  .settings-field:not(.toggle):not(:has(input[type='number'])) { @include stacked-field; }
  .control :is(input:not([type='checkbox']), select, textarea) { font-size: 16px; }
}

@container settings-group (max-width: 719px) {
  .settings-field:has(input[type='number']) {
    grid-template-columns: minmax(0, 1fr) min(52%, 185px);
  }
}

@container settings-group (max-width: 310px) {
  .settings-field:has(input[type='number']) {
    @include stacked-field;
  }
}
</style>
