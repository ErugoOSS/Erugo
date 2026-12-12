<script setup>
defineProps({
  open: Boolean,
  inset: Boolean
})
</script>

<template>
  <div class="settings-help" :class="{ inset }" :aria-hidden="!open" :inert="!open">
    <div class="clip">
      <div class="content"><slot /></div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.settings-help {
  display: grid;
  grid-template-rows: 1fr;
  grid-column: 1 / -1;
  min-width: 0;

  &[aria-hidden='true'] {
    grid-template-rows: 0fr;
    opacity: 0;
    visibility: hidden;
  }

  @media (prefers-reduced-motion: no-preference) {
    transition: grid-template-rows 200ms ease, opacity 200ms ease, visibility 200ms;
  }
}

// Keep padding inside the clipped row so even long notes can close to zero.
.clip {
  display: grid;
  min-height: 0;
  overflow: hidden;
}

.content {
  background: var(--sp-card-hover);
  padding: 14px var(--group-pad);
  font-size: 14px;
  line-height: 1.55;
  :slotted(p) { margin: 0; }
  :slotted(p + p) { margin-top: 8px; }
}

.inset .content {
  margin-top: 10px;
  padding: 10px 14px;
  border-radius: 9px;
  white-space: pre-line;
}
</style>
