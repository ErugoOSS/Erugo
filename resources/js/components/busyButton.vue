<script setup>
import { Loader2 } from 'lucide-vue-next'

// A button that shows a spinner and a "Saving…" style label while its action
// runs, and ignores clicks (mouse or keyboard) until it's done.
const props = defineProps({
  busy: { type: Boolean, default: false },
  // Label shown while busy. Leave empty to keep the normal label.
  busyLabel: { type: String, default: '' }
})

const emit = defineEmits(['click'])

const handleClick = (event) => {
  if (props.busy) {
    event.preventDefault()
    return
  }
  emit('click', event)
}
</script>

<template>
  <button
    :class="{ 'is-busy': busy }"
    :aria-busy="busy ? 'true' : null"
    :aria-disabled="busy ? 'true' : null"
    @click="handleClick"
  >
    <Loader2 v-if="busy" class="busy-spinner" aria-hidden="true" />
    <slot v-else name="icon" />
    <span aria-live="polite">
      <template v-if="busy && busyLabel">{{ busyLabel }}</template>
      <slot v-else />
    </span>
  </button>
</template>

<style scoped>
button.is-busy {
  cursor: progress;
  opacity: 0.85;
}

.busy-spinner {
  animation: busy-button-spin 0.9s linear infinite;
}

@keyframes busy-button-spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}
</style>
