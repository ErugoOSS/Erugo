<script setup>
import { ref, onMounted, onUnmounted, computed } from 'vue'
import { useTolgee } from '@tolgee/vue'
import { Languages as LanguageIcon } from 'lucide-vue-next'
import { domData } from '../domData'
import { languages } from '../lib/languages'

import 'flag-icons/css/flag-icons.min.css'

const tolgee = useTolgee(['language'])

const dropdownVisible = ref(false)
const trigger = ref(null)
const showLanguageSelector = computed(() => {
  return domData().show_language_selector === true
})

const closeOutside = (event) => {
  if (!event.target.closest('.language-selector')) {
    dropdownVisible.value = false
  }
}

const closeDropdown = () => {
  if (!dropdownVisible.value) return
  dropdownVisible.value = false
  trigger.value?.focus({ preventScroll: true })
}

const setLanguage = (language) => {
  closeDropdown()
  tolgee.value.changeLanguage(language)
  localStorage.setItem('language', language)
}

const toggleDropdown = () => {
  dropdownVisible.value = !dropdownVisible.value
}

const currentLanguage = computed(() => {
  return tolgee.value.getLanguage()
})

onMounted(() => {
  document.addEventListener('click', closeOutside)
  document.addEventListener('focusin', closeOutside)
})

onUnmounted(() => {
  document.removeEventListener('click', closeOutside)
  document.removeEventListener('focusin', closeOutside)
})
</script>
<template>
  <div
    class="language-selector"
    v-if="showLanguageSelector"
    @keydown.esc="closeDropdown"
  >
    <button
      ref="trigger"
      type="button"
      class="language-trigger"
      :aria-expanded="dropdownVisible"
      :aria-label="$t('settings.system.groups.language')"
      @click="toggleDropdown"
    >
      <LanguageIcon aria-hidden="true" />
    </button>
    <div class="language-selector-dropdown" :class="{ visible: dropdownVisible }" :inert="!dropdownVisible">
      <button
        v-for="language in languages"
        :key="language.code"
        type="button"
        class="language-selector-dropdown-item"
        :lang="language.code"
        :aria-pressed="currentLanguage === language.code"
        @click="setLanguage(language.code)"
      >
        <span :class="'fi fi-' + language.flag" aria-hidden="true"></span>
        <span>{{ language.name }}</span>
      </button>
    </div>
  </div>
</template>

<style scoped lang="scss">
.language-selector {
  position: absolute;
  top: 20px;
  right: 20px;
  z-index: 200;
  background: var(--primary-button-background-color);
  color: var(--primary-button-text-color);
  width: var(--icon-only-button-width);
  height: var(--button-height);
  border-radius: var(--button-border-radius);
  cursor: pointer;

  display: flex;
  flex-direction: row;
  align-items: center;
  justify-content: center;
  gap: 5px;
  opacity: 0.4;
  transition: all 0.3s ease-in-out;
  transform-origin: top right;
  transform: scale(0.8);

  @media (max-width: 900px) {
    top: 5px;
    right: 5px;
    transform: scale(1);
  }

  &:hover,
  &:focus-within,
  &:has(.visible) {
    background: var(--primary-button-background-color-hover);
    color: var(--primary-button-text-color-hover);
    opacity: 1;
    transform: scale(1);
  }

  .language-trigger {
    width: 100%;
    height: 100%;
    padding: 0;
    margin: 0;
    background: transparent;
    color: inherit;
  }

  svg {
    width: 20px;
    height: 20px;
    margin: -2px 0 0;
  }
  .language-selector-dropdown {
    position: absolute;
    top: calc(100% + 5px);
    right: 0;
    background: var(--panel-item-background-color);
    padding: 6px;
    width: max-content;
    max-height: calc(100dvh - var(--button-height) - 36px);
    overflow-y: auto;
    box-shadow: 0 4px 16px #0002;
    display: flex;
    flex-direction: column;
    gap: 5px;
    border-radius: 12px;
    z-index: 100;
    opacity: 0;
    transition: opacity 160ms ease, transform 160ms ease;
    transform: translateY(-5px);
    pointer-events: none;

    &.visible {
      opacity: 1;
      transform: translateY(0px);
      pointer-events: auto;
    }

    .language-selector-dropdown-item {
      display: flex;
      flex-direction: row;
      align-items: center;
      justify-content: flex-start;
      gap: 10px;
      width: 100%;
      height: auto;
      background: transparent;
      cursor: pointer;
      font-size: 14px;
      padding: 10px 12px;
      border-radius: 7px;
      margin: 0;
      color: var(--panel-text-color);
      &[aria-pressed='true'] {
        background: var(--primary-button-background-color);
        color: var(--primary-button-text-color);
      }

      &:hover {
        background: var(--primary-button-background-color-hover);
        color: var(--primary-button-text-color-hover);
      }

      span.fi {
        border-radius: 5px;
        width: 15px;
        margin-top: -1px;
      }
    }
  }
}
</style>
