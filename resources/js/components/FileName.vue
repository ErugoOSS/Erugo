<script setup>
import { computed } from 'vue'

const props = defineProps({ name: { type: String, required: true } })

// Only the prefix can shrink. Keep the extension and a few preceding
// characters visible, without splitting a Unicode code point in two.
const parts = computed(() => {
  const chars = Array.from(props.name)
  return { start: chars.slice(0, -8).join(''), end: chars.slice(-8).join('') }
})
</script>

<template>
  <span class="file-name" :title="name"><span>{{ parts.start }}</span>{{ parts.end }}</span>
</template>

<style scoped>
.file-name {
  display: flex;
  min-width: 0;
  overflow: hidden;
  white-space: pre;
}

.file-name > span {
  overflow: hidden;
  text-overflow: ellipsis;
}
</style>
