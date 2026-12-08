<script setup>
import { ref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { ShieldCheck, Copy, Check, TriangleAlert, CircleX } from 'lucide-vue-next'

// Slides up with the password for a diagnostics bundle that has just
// downloaded. Built like the sheets on the Users page.
// Based on the diagnostics bundle by RZA-SF (ErugoOSS/Erugo#279).

const props = defineProps({
  active: { type: Boolean, default: false },
  decryptionKey: { type: String, default: '' },
  filename: { type: String, default: '' }
})
const emit = defineEmits(['close'])

const copied = ref(false)
const keyInput = ref(null)
let copiedTimer = null

const copyKey = async () => {
  try {
    await navigator.clipboard.writeText(props.decryptionKey)
  } catch {
    // No clipboard access (plain http, say): select it so it can be copied by hand
    keyInput.value?.select()
    return
  }
  copied.value = true
  clearTimeout(copiedTimer)
  copiedTimer = setTimeout(() => (copied.value = false), 3000)
}

const clickOutside = (event) => {
  if (!event.target.closest('.diag-sheet')) {
    emit('close')
  }
}

const onKeydown = (event) => {
  if (props.active && event.key === 'Escape') emit('close')
}

watch(
  () => props.active,
  async (active) => {
    copied.value = false
    if (active) {
      await nextTick()
      keyInput.value?.select()
    }
  }
)

onMounted(() => document.addEventListener('keydown', onKeydown))

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onKeydown)
  clearTimeout(copiedTimer)
})
</script>

<template>
  <div class="diag-sheet-overlay" :class="{ active }" @click="clickOutside">
    <div class="diag-sheet" role="dialog" aria-modal="true" aria-labelledby="diag-title" :aria-hidden="!active">
      <h2 id="diag-title">
        <ShieldCheck />
        {{ $t('settings.about.diagnostics.ready_title') }}
      </h2>

      <p class="diag-intro">
        {{ $t('settings.about.diagnostics.ready_intro', { filename }) }}
      </p>

      <div class="input-container">
        <label for="diag-key">{{ $t('settings.about.diagnostics.password') }}</label>
        <input id="diag-key" ref="keyInput" class="diag-key" type="text" :value="decryptionKey" readonly />
      </div>

      <div class="diag-warning">
        <TriangleAlert />
        <div>
          <strong>{{ $t('settings.about.diagnostics.warning_title') }}</strong>
          <p>{{ $t('settings.about.diagnostics.warning_body') }}</p>
        </div>
      </div>

      <div class="button-bar">
        <button @click="copyKey">
          <Check v-if="copied" />
          <Copy v-else />
          {{ copied ? $t('settings.about.diagnostics.copied') : $t('settings.about.diagnostics.copy') }}
        </button>
        <button class="secondary close-button" @click="emit('close')">
          <CircleX />
          {{ $t('settings.about.diagnostics.done') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
// Same overlay and sheet as the Users page
.diag-sheet-overlay {
  border-radius: 10px 10px 0 0;
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background: var(--overlay-background-color);
  backdrop-filter: blur(10px);
  z-index: 230;
  opacity: 0;
  pointer-events: none;
  transition: all 0.3s ease;

  h2 {
    margin-bottom: 10px;
    font-size: 24px;
    color: var(--panel-text-color);
    display: flex;
    align-items: center;
    justify-content: center;
    align-self: center;

    svg {
      width: 24px;
      height: 24px;
      margin-right: 10px;
    }
  }

  .diag-sheet {
    position: absolute;
    bottom: 0;
    left: 50%;
    transform: translate(-50%, 100%);
    width: min(500px, 100vw);
    background: var(--panel-background-color);
    color: var(--panel-text-color);
    padding: 20px;
    border-radius: 10px 10px 0 0;
    box-shadow: 0 0 100px 0 rgba(0, 0, 0, 0.5);
    display: flex;
    flex-direction: column;
    align-items: stretch;
    justify-content: flex-start;
    gap: 10px;
    transition: all 0.3s ease;
    padding-bottom: 20px;

    button {
      display: block;
      width: 100%;
      margin: 0;
    }
  }

  &.active {
    opacity: 1;
    pointer-events: auto;

    .diag-sheet {
      transform: translate(-50%, 0%);
    }
  }
}

.diag-intro {
  margin: 0 0 6px;
  font-size: 14px;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.diag-key {
  width: 100%;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 16px;
  letter-spacing: 0.04em;
}

.diag-warning {
  display: flex;
  gap: 12px;
  align-items: flex-start;
  padding: 14px;
  margin-bottom: 6px;
  border-radius: 8px;
  border: 1px solid color-mix(in srgb, #f59e0b 40%, transparent);
  background: color-mix(in srgb, #f59e0b 10%, transparent);

  svg {
    width: 18px;
    height: 18px;
    flex-shrink: 0;
    margin-top: 1px;
    color: #d97706;
  }

  strong {
    display: block;
    margin-bottom: 4px;
    font-size: 13px;
    font-weight: 600;
  }

  p {
    margin: 0;
    font-size: 13px;
    line-height: 1.5;
    opacity: 0.8;
  }
}

.button-bar {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
</style>
