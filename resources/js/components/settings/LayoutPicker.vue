<script setup>
// Picks where the upload panel sits. Each choice is a small drawing of the
// page. Used in Branding (the default for everyone) and My Profile (a user's
// own choice, which can also be "use the default").
import { computed } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { UPLOAD_LAYOUTS } from '../../composables/useUploadLayout'

const props = defineProps({
  modelValue: { type: String, default: null },
  // Adds a "Default" choice, saved as null
  allowDefault: { type: Boolean, default: false },
  // The layout "Default" stands for, so its drawing matches
  defaultLayout: { type: String, default: 'left' },
  // Draw My Shares in the empty space
  showShares: { type: Boolean, default: false },
  name: { type: String, default: 'upload-layout' }
})

const emit = defineEmits(['update:modelValue'])

const { t } = useTranslate()

const choices = computed(() => {
  const list = UPLOAD_LAYOUTS.map((layout) => ({
    value: layout,
    drawn: layout,
    label: t.value(`upload_layout.layouts.${layout}`),
    hint: t.value(`upload_layout.layouts.${layout}_hint`)
  }))
  if (props.allowDefault) {
    list.unshift({
      value: null,
      drawn: props.defaultLayout,
      label: t.value('upload_layout.use_default'),
      hint: t.value('upload_layout.use_default_hint', {
        layout: t.value(`upload_layout.layouts.${props.defaultLayout}`)
      })
    })
  }
  return list
})

const select = (value) => emit('update:modelValue', value)
</script>

<template>
  <div class="layout-picker" role="radiogroup" :aria-label="$t('upload_layout.title')">
    <label
      v-for="choice in choices"
      :key="choice.value ?? 'default'"
      class="layout-choice"
      :class="{ selected: modelValue === choice.value, 'is-default': choice.value === null }"
    >
      <input
        type="radio"
        :name="name"
        :checked="modelValue === choice.value"
        @change="select(choice.value)"
      />
      <span class="layout-drawing" :class="`layout-drawing--${choice.drawn}`" aria-hidden="true">
        <span class="d-logo"></span>
        <span class="d-panel"></span>
        <span class="d-shares" v-if="showShares && choice.drawn !== 'center'"></span>
      </span>
      <span class="layout-label">{{ choice.label }}</span>
      <span class="layout-hint">{{ choice.hint }}</span>
    </label>
  </div>
</template>

<style scoped lang="scss">
.layout-picker {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 120px), 1fr));
  gap: 10px;
}

.layout-choice {
  position: relative;
  display: flex;
  flex-direction: column;
  min-width: 0;
  overflow-wrap: anywhere;
  gap: 4px;
  margin: 0;
  padding: 8px 8px 10px;
  border-radius: 10px;
  border: 1px solid var(--sp-card-line);
  color: var(--sp-card-text);
  cursor: pointer;
  @media (prefers-reduced-motion: no-preference) {
    transition: border-color 120ms ease, background-color 120ms ease;
  }

  &:hover {
    border-color: var(--sp-accent-line);
    background: var(--sp-card-hover);
  }

  &.selected {
    border-color: var(--sp-accent);
    background: var(--sp-accent-soft);
  }

  input {
    position: absolute;
    width: 1px;
    height: 1px;
    padding: 0;
    margin: 0;
    opacity: 0;
    pointer-events: none;
  }

  &:has(input:focus-visible) {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}

.layout-label {
  font-weight: 600;
  font-size: 14px;
  line-height: 1.3;
}

.layout-hint {
  font-size: 12px;
  line-height: 1.4;
  color: color-mix(in srgb, var(--sp-card-text) 74%, transparent);
}

// A tiny page: logo, panel and maybe My Shares, placed by layout
.layout-drawing {
  position: relative;
  display: block;
  aspect-ratio: 16 / 10;
  margin-bottom: 4px;
  border-radius: 6px;
  overflow: hidden;
  background: linear-gradient(
    135deg,
    color-mix(in srgb, var(--sp-accent) 32%, transparent),
    var(--sp-accent-soft)
  );

  .d-logo,
  .d-panel,
  .d-shares {
    position: absolute;
    display: block;
  }

  .d-logo {
    top: 7%;
    width: 18%;
    height: 7%;
    border-radius: 2px;
    background: color-mix(in srgb, var(--panel-section-text-color) 55%, transparent);
  }

  .d-panel {
    top: 20%;
    bottom: 8%;
    width: 30%;
    border-radius: 3px;
    background: var(--panel-background-color);
    box-shadow: 0 1px 4px rgba(0, 0, 0, 0.2);
    outline: 1px solid color-mix(in srgb, var(--panel-section-text-color) 20%, transparent);
    border-top: 3px solid var(--sp-accent);
  }

  .d-shares {
    top: 20%;
    height: 45%;
    width: 40%;
    border-radius: 3px;
    background: repeating-linear-gradient(
      to bottom,
      color-mix(in srgb, var(--sp-card-text) 35%, transparent) 0 5px,
      transparent 5px 8px
    );
    opacity: 0.85;
  }

  &--left {
    .d-logo { left: 6%; }
    .d-panel { left: 6%; }
    .d-shares { right: 8%; }
  }

  &--right {
    .d-logo { right: 6%; }
    .d-panel { right: 6%; }
    .d-shares { left: 8%; }
  }

  &--center {
    .d-logo { left: 41%; }
    .d-panel { left: 35%; }
  }

  &--docked_left,
  &--docked_right {
    .d-panel {
      top: 0;
      bottom: 0;
      width: 32%;
      border-radius: 0;
    }

    .d-shares { top: 22%; }
  }

  &--docked_left {
    .d-panel { left: 0; }
    .d-logo { right: 6%; }
    .d-shares { right: 8%; }
  }

  &--docked_right {
    .d-panel { right: 0; }
    .d-logo { left: 6%; }
    .d-shares { left: 8%; }
  }
}
</style>
