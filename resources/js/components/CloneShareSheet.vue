<script setup>
// Makes a copy of a share, under a new name if one is given. Slides up from
// the bottom like the app's other small forms.
//
//   <CloneShareSheet :share="share" @close="share = null" @done="reload" />
//
// Shown while `share` is set; set it to null to close it.
import { ref, watch } from 'vue'
import { Copy, CircleX } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { cloneShare } from '../api'
import SlideUpSheet from './SlideUpSheet.vue'
import BusyButton from './busyButton.vue'

const props = defineProps({
  share: { type: Object, default: null }
})
const emit = defineEmits(['close', 'done'])

const { t } = useTranslate()
const toast = useToast()

const open = ref(false)
const newName = ref('')
const cloning = ref(false)
const error = ref(null)

watch(
  () => props.share,
  (share) => {
    open.value = !!share
    if (share) {
      newName.value = share.name
      error.value = null
    }
  },
  { immediate: true }
)

const closeSheet = () => {
  open.value = false
  emit('close')
}

const handleClone = async () => {
  if (cloning.value) return
  cloning.value = true
  error.value = null
  try {
    await cloneShare(props.share.id, newName.value.trim() || null)
    toast.success(t.value('settings.myShares.clone_done'))
    emit('done')
    closeSheet()
  } catch (e) {
    error.value = e.message || t.value('settings.myShares.clone_failed')
  } finally {
    cloning.value = false
  }
}
</script>

<template>
  <SlideUpSheet
    :open="open"
    :title="$t('settings.myShares.clone_share')"
    :before-close="() => !cloning"
    @close="emit('close')"
    @update:open="open = $event"
  >
    <template #title>
      <Copy />
      {{ $t('settings.myShares.clone_share') }}
    </template>

    <p class="clone-description">{{ $t('settings.myShares.clone_description') }}</p>

    <div class="input-container">
      <label for="clone_share_name">{{ $t('settings.myShares.clone_name') }}</label>
      <input
        id="clone_share_name"
        v-model="newName"
        type="text"
        :placeholder="share?.name"
        :disabled="cloning"
        :class="{ error: error }"
        data-autofocus
        @keyup.enter="handleClone"
      />
      <div class="error-message" v-if="error">{{ error }}</div>
    </div>

    <template #footer-end>
      <BusyButton :busy="cloning" :busy-label="$t('settings.myShares.cloning')" @click="handleClone">
        <template #icon><Copy /></template>
        {{ $t('settings.myShares.clone_share') }}
      </BusyButton>
      <button class="secondary close-button" @click="closeSheet" :disabled="cloning">
        <CircleX />
        {{ $t('settings.close') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.clone-description {
  margin: 0;
}

.input-container {
  width: 100%;
}
</style>
