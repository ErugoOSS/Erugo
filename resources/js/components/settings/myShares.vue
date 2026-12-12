<script setup>
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { pruneExpiredShares } from '../../api'
import { useShareData } from '../../composables/useShareData'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import ShareList from '../ShareList.vue'
import SettingsLoading from './SettingsLoading.vue'
import PendingShares from './PendingShares.vue'

const { t } = useTranslate()
const toast = useToast()
const confirmDialog = useConfirmDialog()
const { shares, pending, loaded, loading, failed, loadShares, applyDownloadLimit, showDeleted } = useShareData()

const handlePruneExpiredShares = async () => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.button.myShares.pruneExpired'),
    message: t.value('settings.pendingDeletion.confirmPrompt'),
    okText: t.value('settings.pendingDeletion.deleteAll'),
    cancelText: t.value('settings.cancel'),
    requiredText: 'DELETE'
  })
  if (!confirmed) return
  try {
    await pruneExpiredShares()
    toast.success(t.value('settings.success.pruneExpiredShares'))
    loadShares()
  } catch (error) {
    toast.error(t.value('settings.error.pruneExpiredShares'))
  }
}

defineExpose({ handlePruneExpiredShares })
</script>

<template>
  <div class="my-shares">
    <SettingsLoading :ready="loaded" :loading="loading" variant="table">
      <ShareList
        v-model:show-deleted="showDeleted"
        :shares="shares"
        :loading="loading"
        :failed="failed"
        @refresh="loadShares"
        @limit-saved="applyDownloadLimit"
      />
      <PendingShares
        v-if="!failed && pending.length"
        :shares="pending"
        @refresh="loadShares"
        @prune="handlePruneExpiredShares"
      />
    </SettingsLoading>
  </div>
</template>
