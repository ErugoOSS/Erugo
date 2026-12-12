<script setup>
import { ref, onMounted } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { getUsers, deleteShareImmediately } from '../../api'
import { shareLabel } from '../../lib/shareList'
import { useShareData } from '../../composables/useShareData'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import ShareList from '../ShareList.vue'
import SettingsLoading from './SettingsLoading.vue'
import PendingShares from './PendingShares.vue'

const { t } = useTranslate()
const toast = useToast()
const confirmDialog = useConfirmDialog()
const { shares, pending, loaded, loading, failed, loadShares, applyDownloadLimit, showDeleted, owner } =
  useShareData({ allUsers: true })
const users = ref([])

const loadUsers = async () => {
  try {
    const data = await getUsers()
    users.value = data.users || []
  } catch (error) {
    console.error('Failed to load users', error)
  }
}

onMounted(loadUsers)

const handleDeleteImmediatelyClick = async (share) => {
  const confirmation = await confirmDialog.show({
    title: t.value('share.button.deleteImmediately'),
    message: t.value('settings.confirm.deleteImmediately', { name: shareLabel(share) }),
    okText: t.value('share.button.deleteImmediately'),
    cancelText: t.value('settings.cancel'),
    requiredText: 'DELETE'
  })
  if (!confirmation) return
  deleteShareImmediately(share.id, confirmation)
    .then(() => {
      toast.success(t.value('settings.success.deleteImmediately'))
      loadShares()
    })
    .catch(() => {
      toast.error(t.value('settings.error.deleteImmediately'))
    })
}

// The Users page opens All Shares with a specific owner selected.
const setUserFilter = (id) => {
  owner.value = id || null
}

defineExpose({ setUserFilter, loadShares })
</script>

<template>
  <div class="all-shares">
    <SettingsLoading :ready="loaded" :loading="loading" variant="table">
      <ShareList
        v-model:show-deleted="showDeleted"
        v-model:owner="owner"
        :users="users"
        :shares="shares"
        :loading="loading"
        :failed="failed"
        @refresh="loadShares"
        @limit-saved="applyDownloadLimit"
        @delete-now="handleDeleteImmediatelyClick"
      />
      <PendingShares
        v-if="!failed && pending.length"
        :shares="pending"
        all-users
        @refresh="loadShares"
        @delete-now="handleDeleteImmediatelyClick"
      />
    </SettingsLoading>
  </div>
</template>
