<script setup>
import { vAutoHeight } from './autoHeight'

defineProps({ view: [Boolean, String, Number] })
</script>

<template>
  <div v-auto-height="view" class="editor-swap">
    <Transition name="sp-swap" @before-leave="el => el.inert = true">
      <slot />
    </Transition>
  </div>
</template>

<style scoped>
.editor-swap {
  position: relative;
  display: flow-root;
}
</style>
