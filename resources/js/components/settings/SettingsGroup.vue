<script setup>
import { provide, ref, useId } from 'vue'
import { CircleHelp } from 'lucide-vue-next'
import SettingsHelp from './SettingsHelp.vue'

defineProps({
  title: { type: String, required: true },
  icon: { type: [Object, Function], required: true },
  help: { type: String, default: '' },
  count: Number,
  fieldHelp: Boolean
})

// Each group controls just its own notes, including fields added conditionally.
const showHelp = ref(false)
provide('settingsHelpOpen', showHelp)
const titleId = useId()
const helpId = useId()
</script>

<template>
  <section class="sp-card settings-group" :aria-labelledby="titleId">
    <div class="group-heading">
      <span class="symbol"><component :is="icon" aria-hidden="true" /></span>
      <h2 :id="titleId">
        {{ title }}
        <span v-if="count != null" class="sp-pill accent">{{ count }}</span>
      </h2>
      <div v-if="$slots.actions" class="sp-card-actions"><slot name="actions" /></div>
      <button
        v-if="fieldHelp || help || $slots.help"
        type="button"
        class="sp-help-toggle"
        :id="helpId"
        :aria-labelledby="`${helpId} ${titleId}`"
        :aria-expanded="showHelp"
        @click="showHelp = !showHelp"
      >
        <CircleHelp aria-hidden="true" />
        {{ $t('settings.nav.help') }}
      </button>
    </div>
    <SettingsHelp v-if="help || $slots.help" :open="showHelp">
      <slot name="help">{{ help }}</slot>
    </SettingsHelp>
    <slot />
  </section>
</template>

<style lang="scss" scoped>
.settings-group {
  --group-pad: 24px;
  container: settings-group / inline-size;
  min-width: 0;
  overflow-wrap: anywhere;
}

.group-heading {
  display: flex;
  align-items: center;
  gap: 11px;
  padding: 16px var(--group-pad);
  border-bottom: 1px solid var(--sp-card-line);

  h2 {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    margin: 0 auto 0 0;
    font-size: 17px;
    font-weight: 600;
    line-height: 1.3;
    color: inherit;
    .sp-pill { flex: none; }
  }

  .symbol {
    display: grid;
    place-items: center;
    width: 32px;
    height: 32px;
    flex: none;
    background: var(--sp-accent-soft);
    color: var(--sp-accent);
    border-radius: 9px;
    svg { width: 18px; height: 18px; margin: 0; }
  }

  .sp-help-toggle { margin-right: -8px; }
  .sp-card-actions { flex: none; }
}

@container settings-group (max-width: 600px) {
  .group-heading:has(.sp-card-actions) {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) auto;
    .sp-card-actions { grid-row: 2; grid-column: 1 / -1; }
  }
}

@media (max-width: 600px) {
  .settings-group { --group-pad: 16px; }
  .group-heading { padding-block: 12px; gap: 8px; }
}
</style>
