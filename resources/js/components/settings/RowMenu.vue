<script setup>
import { ref, computed, nextTick, onUnmounted } from 'vue'
import { Ellipsis } from 'lucide-vue-next'

// Keep the menu outside scrolling lists. In settings it shares the page's
// stacking context. On the upload screen it is fixed to the viewport.
//
// items: [{ key, label, icon, action, danger, disabled, divider }]
// Falsy entries are skipped, so callers can write `cond && { ... }`.
// `divider: true` draws a line above that item.
const props = defineProps({
  items: {
    type: Array,
    required: true
  },
  label: {
    type: String,
    required: true
  }
})

const open = ref(false)
const button = ref(null)
const menu = ref(null)
const position = ref({})
const host = ref(null)

const visibleItems = computed(() => props.items.filter(Boolean))

const place = () => {
  const btn = button.value
  if (!btn) return
  const hostRect = host.value?.getBoundingClientRect()
  const rect = btn.getBoundingClientRect()
  const menuHeight = menu.value?.offsetHeight || 0
  const spaceBelow = window.innerHeight - rect.bottom
  const up = menuHeight > 0 && spaceBelow < menuHeight + 16 && rect.top > spaceBelow

  position.value = {
    position: host.value ? 'absolute' : 'fixed',
    top: `${Math.max(6, up ? rect.top - menuHeight - 6 : rect.bottom + 6) - (hostRect?.top ?? 0)}px`,
    right: `${(hostRect?.right ?? window.innerWidth) - rect.right}px`,
    maxHeight: `${Math.max(rect.top, spaceBelow) - 14}px`
  }
}

const close = () => {
  if (!open.value) return
  open.value = false
  document.removeEventListener('click', onDocumentClick, true)
  document.removeEventListener('keydown', onKeydown)
  window.removeEventListener('resize', close)
  document.removeEventListener('scroll', onScroll, true)
}

const onScroll = (event) => {
  if (event.target !== menu.value) close()
}

const onDocumentClick = (event) => {
  if (menu.value?.contains(event.target) || button.value?.contains(event.target)) return
  close()
}

const onKeydown = (event) => {
  if (event.key === 'Escape' || event.key === 'Tab') {
    close()
    button.value?.focus({ preventScroll: true })
    return
  }
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return
  const items = [...menu.value.querySelectorAll('button:not(:disabled)')]
  if (!items.length) return
  event.preventDefault()
  const step = event.key === 'ArrowDown' ? 1 : -1
  items[(items.indexOf(document.activeElement) + step + items.length) % items.length].focus()
}

const toggle = async () => {
  if (open.value) {
    close()
    return
  }
  host.value = button.value.closest('.settings-page')
  open.value = true
  await nextTick()
  place()
  // Measure again now the menu has a height, in case it has to open upwards
  await nextTick()
  place()
  menu.value?.querySelector('button:not(:disabled)')?.focus({ preventScroll: true })
  document.addEventListener('click', onDocumentClick, true)
  document.addEventListener('keydown', onKeydown)
  window.addEventListener('resize', close)
  document.addEventListener('scroll', onScroll, true)
}

const run = (item) => {
  if (item.disabled) return
  close()
  button.value?.focus({ preventScroll: true })
  if (typeof item.action === 'function') {
    item.action()
  }
}

onUnmounted(close)
</script>

<template>
  <button
    ref="button"
    type="button"
    class="sp-icon-button sp-row-menu-button"
    :aria-label="label"
    :title="label"
    aria-haspopup="menu"
    :aria-expanded="open"
    @click.stop="toggle"
  >
    <Ellipsis />
  </button>
  <Teleport :to="host || 'body'" :disabled="!open">
    <div
      v-if="open"
      ref="menu"
      class="sp-row-menu"
      role="menu"
      :style="position"
    >
      <template v-for="item in visibleItems" :key="item.key || item.label">
        <div v-if="item.divider" class="sp-menu-divider" role="separator"></div>
        <button
          type="button"
          role="menuitem"
          :class="{ danger: item.danger }"
          :disabled="item.disabled"
          @click="run(item)"
        >
          <component :is="item.icon" v-if="item.icon" />
          {{ item.label }}
        </button>
      </template>
    </div>
  </Teleport>
</template>

<style lang="scss" scoped>
.sp-row-menu {
  position: fixed;
  z-index: 205;
  overflow-y: auto;
  overscroll-behavior: contain;
  width: max-content;
  min-width: 210px;
  max-width: calc(100vw - 48px);
  padding: 5px;
  text-align: left;
  background: var(--panel-section-background-color);
  color: var(--panel-section-text-color);
  border: 1px solid color-mix(in srgb, var(--panel-section-text-color) 12%, transparent);
  border-radius: 10px;
  box-shadow: 0 10px 30px rgba(0, 0, 0, 0.18);

  button {
    all: unset;
    box-sizing: border-box;
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    padding: 9px 10px;
    border-radius: 6px;
    font-size: 13px;
    cursor: pointer;
    overflow-wrap: anywhere;
    color: inherit;

    svg {
      margin: 0;
      width: 15px;
      height: 15px;
      opacity: 0.8;
    }

    &:hover,
    &:focus-visible {
      background: color-mix(in srgb, var(--panel-section-text-color) 5%, transparent);
    }

    &:disabled {
      opacity: 0.4;
      cursor: default;
      background: none;
    }

    &.danger {
      color: var(--color-danger);
    }
  }

  .sp-menu-divider {
    height: 1px;
    margin: 5px 4px;
    background: color-mix(in srgb, var(--panel-section-text-color) 12%, transparent);
  }
}
</style>
