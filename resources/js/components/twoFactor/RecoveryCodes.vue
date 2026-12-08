<script setup>
import { computed } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Check, Copy, Download } from 'lucide-vue-next'

// New recovery codes, shown once, with Copy, Download and a button to say
// they're saved. Used in My Account and on the sign-in setup screen.
const props = defineProps({
  codes: { type: Array, required: true }
})
const emit = defineEmits(['done'])

const { t } = useTranslate()
const toast = useToast()

const codesText = computed(() => props.codes.join('\n'))

const copyCodes = async () => {
  try {
    await navigator.clipboard.writeText(codesText.value)
    toast.success(t.value('settings.two_factor.codes_copied'))
  } catch (error) {
    toast.error(t.value('settings.two_factor.copy_failed'))
  }
}

const downloadCodes = () => {
  const blob = new Blob([codesText.value + '\n'], { type: 'text/plain' })
  const link = document.createElement('a')
  link.href = URL.createObjectURL(blob)
  link.download = `${window.location.hostname}-recovery-codes.txt`
  link.click()
  URL.revokeObjectURL(link.href)
}
</script>

<template>
  <div class="recovery-codes">
    <ul class="codes">
      <li v-for="code in codes" :key="code">
        <code>{{ code }}</code>
      </li>
    </ul>
    <div class="codes-actions">
      <button class="secondary" @click="copyCodes">
        <Copy />
        {{ $t('settings.two_factor.copy') }}
      </button>
      <button class="secondary" @click="downloadCodes">
        <Download />
        {{ $t('settings.two_factor.download') }}
      </button>
      <button class="codes-done" @click="emit('done')">
        <Check />
        {{ $t('settings.two_factor.saved_them') }}
      </button>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.recovery-codes {
  display: flex;
  flex-direction: column;
  gap: 12px;
  width: 100%;
}

.codes {
  list-style: none;
  padding: 0;
  margin: 0;
  width: 100%;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 6px 16px;
  code {
    font-size: 1rem;
    user-select: all;
  }
}

// Copy and Download share a row; the button that closes gets a row of its
// own, so none of the labels wrap.
.codes-actions {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 8px;
  width: 100%;
  button {
    width: 100%;
    margin: 0;
    white-space: nowrap;
  }
  .codes-done {
    grid-column: 1 / -1;
  }
}
</style>
