<script setup>
import { ref, useId } from 'vue'
import { CircleHelp } from 'lucide-vue-next'
import SettingsHelp from './SettingsHelp.vue'

defineProps({ label: { type: String, required: true } })
const open = ref(false)
const id = useId()
</script>

<template>
  <div class="disclosure">
    <button class="sp-help-toggle" type="button" :aria-controls="id" :aria-expanded="open" @click="open = !open">
      <CircleHelp aria-hidden="true" />
      {{ label }}
    </button>
    <SettingsHelp :id="id" :open="open" inset><slot /></SettingsHelp>
  </div>
</template>

<style scoped lang="scss">
.disclosure {
  border-top: 1px solid var(--sp-card-line);
  margin-top: 18px;
  padding-top: 10px;

  .sp-help-toggle { margin-inline: -8px; }
}
</style>
