<script setup>
import { computed } from 'vue'

const props = defineProps({ text: String, examples: Object })
const parts = computed(() => (props.text || '').split(/\{\{\s*([\w.]+)\s*\}\}/))
</script>

<template>
  <template v-for="(part, i) in parts" :key="i">
    <span v-if="i % 2" class="token" :class="{ unknown: !(part in examples) }" :title="String(examples[part] ?? part)">{{ part }}</span>
    <template v-else>{{ part }}</template>
  </template>
</template>

<style scoped>
.token {
  display: inline;
  padding: 2px 5px;
  border-radius: 5px;
  background: #e8efff;
  color: #254aa7;
  font: 500 0.84em/1.5 ui-monospace, monospace;
  box-decoration-break: clone;
  -webkit-box-decoration-break: clone;
}
.unknown { background: #ffe4e6; color: #9f1239; }
</style>
