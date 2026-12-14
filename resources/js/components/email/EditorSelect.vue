<script setup>
import { ChevronDown } from 'lucide-vue-next'
</script>

<template>
  <span class="editor-select">
    <slot />
    <ChevronDown aria-hidden="true" />
  </span>
</template>

<style scoped lang="scss">
.editor-select {
  display: inline-grid;
  position: relative;
  align-items: center;
  min-width: 0;
  max-width: 100%;
  color: var(--input-text-color);

  :slotted(select) {
    appearance: none;
    width: 100%;
    min-width: 0;
    height: 34px;
    margin: 0;
    padding-block: 0;
    padding-inline: 12px 34px;
    text-overflow: ellipsis;
    font: inherit;
    color: inherit;
    background: var(--input-background-color);
    border: 1px solid var(--input-border-color);
    border-radius: min(9px, var(--button-border-radius));
    cursor: pointer;
    transition: border-color 150ms, box-shadow 150ms;
    &:hover { border-color: var(--sp-accent-line); }
    &:focus { border-color: var(--sp-focus); box-shadow: 0 0 0 3px var(--sp-accent-soft); }
    &:disabled { cursor: not-allowed; }
  }
  svg {
    position: absolute;
    inset-inline-end: 11px;
    width: 16px;
    height: 16px;
    margin: 0;
    pointer-events: none;
  }
}
</style>
