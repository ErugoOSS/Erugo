<script setup>
import { ref, computed, nextTick, onUnmounted } from 'vue'
import { Ellipsis } from 'lucide-vue-next'

// A "more actions" button for table rows. The menu is positioned against the
// settings page rather than the table, so scrolling tables don't clip it.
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
    default: 'More actions'
  }
})

const open = ref(false)
const button = ref(null)
const menu = ref(null)
const position = ref({ top: 0, right: 0, up: false })

const visibleItems = computed(() => props.items.filter(Boolean))

const place = () => {
  const btn = button.value
  if (!btn) return
  const host = btn.closest('.settings-page') || document.body
  const hostRect = host.getBoundingClientRect()
  const rect = btn.getBoundingClientRect()
  const menuHeight = menu.value?.offsetHeight || 0
  const spaceBelow = window.innerHeight - rect.bottom
  const up = menuHeight > 0 && spaceBelow < menuHeight + 16 && rect.top > spaceBelow

  position.value = {
    top: up ? rect.top - hostRect.top - menuHeight - 6 : rect.bottom - hostRect.top + 6,
    right: hostRect.right - rect.right,
    up
  }
}

const close = () => {
  if (!open.value) return
  open.value = false
  document.removeEventListener('click', onDocumentClick, true)
  document.removeEventListener('keydown', onKeydown)
  window.removeEventListener('resize', close)
  document.removeEventListener('scroll', close, true)
}

const onDocumentClick = (event) => {
  if (menu.value?.contains(event.target) || button.value?.contains(event.target)) return
  close()
}

const onKeydown = (event) => {
  if (event.key === 'Escape') {
    close()
    button.value?.focus()
  }
}

const toggle = async () => {
  if (open.value) {
    close()
    return
  }
  open.value = true
  await nextTick()
  place()
  // Measure again now the menu has a height, in case it has to open upwards
  await nextTick()
  place()
  menu.value?.querySelector('button:not(:disabled)')?.focus()
  document.addEventListener('click', onDocumentClick, true)
  document.addEventListener('keydown', onKeydown)
  window.addEventListener('resize', close)
  document.addEventListener('scroll', close, true)
}

const run = (item) => {
  if (item.disabled) return
  close()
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
  <Teleport to=".settings-page" :disabled="!open">
    <div
      v-if="open"
      ref="menu"
      class="sp-row-menu"
      role="menu"
      :style="{ position: 'absolute', top: `${position.top}px`, right: `${position.right}px` }"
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
