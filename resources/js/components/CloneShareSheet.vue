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
import { shareTitle } from '../lib/shareList'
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
      newName.value = share.name ?? ''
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
  if (cloning.value || !props.share) return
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
    :description="$t('settings.myShares.clone_description')"
    :before-close="() => !cloning"
    @close="emit('close')"
    @update:open="open = $event"
  >
    <template #title>
      <Copy />
      {{ $t('settings.myShares.clone_share') }}
    </template>

    <form id="clone-share-form" class="clone-form" @submit.prevent="handleClone">
      <label for="clone_share_name">{{ $t('settings.myShares.clone_name') }}</label>
      <input
        id="clone_share_name"
        v-model="newName"
        type="text"
        :placeholder="share ? shareTitle(share) : ''"
        :disabled="cloning"
        :aria-invalid="!!error"
        :aria-describedby="error ? 'clone-share-error' : undefined"
        data-autofocus
        @input="error = null"
      />
      <p v-if="error" id="clone-share-error" role="alert">{{ error }}</p>
    </form>

    <template #footer-end>
      <BusyButton type="submit" form="clone-share-form" :busy="cloning" :busy-label="$t('settings.myShares.cloning')">
        <template #icon><Copy /></template>
        {{ $t('settings.myShares.clone_share') }}
      </BusyButton>
      <button type="button" class="secondary close-button" @click="closeSheet" :disabled="cloning">
        <CircleX />
        {{ $t('settings.cancel') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.clone-form {
  width: 100%;
  margin: 8px 0 10px;
  font-size: 14px;

  label { font-weight: 600; }

  input {
    margin: 6px 0 0;
    padding-inline: 14px;
    font-size: 16px;
    border-radius: 9px;
    &[aria-invalid='true'] { border-color: var(--color-danger); }
  }

  p {
    margin: 6px 0 0;
    color: var(--color-danger);
    overflow-wrap: anywhere;
  }
}
</style>
