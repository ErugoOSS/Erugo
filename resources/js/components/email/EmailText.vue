<script setup>
import { computed } from 'vue'

const props = defineProps({ text: String, examples: Object })
const parts = computed(() => (props.text || '').split(/\{\{\s*([\w.]+)\s*\}\}/))
</script>

<template>
  <template v-for="(part, i) in parts" :key="i">
    <span v-if="i % 2" class="email-token" :class="{ unknown: !(part in examples) }" :title="String(examples[part] ?? part)">{{ part }}</span>
    <template v-else>{{ part }}</template>
  </template>
</template>
