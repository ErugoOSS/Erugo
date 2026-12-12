<script setup>
import { CircleX, AlertTriangle } from 'lucide-vue-next'
import { useConfirmDialog } from '../composables/useConfirmDialog'
import SlideUpSheet from './SlideUpSheet.vue'

const { isActive, title, message, okText, cancelText, requiredText, enteredText, canConfirm, confirm, cancel } =
  useConfirmDialog()
</script>

<template>
  <SlideUpSheet :open="isActive" :title="title" :description="message" @close="cancel">
    <template #title>
      <AlertTriangle aria-hidden="true" :class="{ warning: requiredText }" />
      {{ title }}
    </template>

    <label v-if="requiredText" class="confirmation-field">
      {{ $t('settings.confirm.typeToConfirm', { word: requiredText }) }}
      <input
        v-model="enteredText"
        type="text"
        autocomplete="off"
        autocorrect="off"
        :spellcheck="false"
        data-autofocus
        @keydown.enter.prevent="confirm"
      />
    </label>

    <template #footer-end>
      <button type="button" :disabled="!canConfirm" @click="confirm">
        {{ okText }}
      </button>
      <button type="button" class="secondary close-button" @click="cancel">
        <CircleX />
        {{ cancelText }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.warning {
  color: var(--color-danger);
  flex-shrink: 0;
}

.confirmation-field {
  width: 100%;
  margin-top: 6px;
  font-weight: 600;
  font-size: 14px;

  input {
    margin-top: 6px;
    padding-inline: 14px;
    font-size: 16px;
    font-weight: 500;
    border-radius: 9px;
  }
}

button {
  min-height: var(--button-height);
  height: auto;
  margin: 0;
  padding: 10px;
  line-height: 1.25;
}
</style>
