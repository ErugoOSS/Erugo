import { computed, onMounted, ref, watch } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { getMyShares, getAllShares } from '../api'

// Each view keeps its own filters. Only the two settings pages can request
// deleted shares, and only All Shares can request another user's records.
export function useShareData({ allUsers = false, widget = false } = {}) {
  const { t } = useTranslate()
  const toast = useToast()
  const shares = ref([])
  const loaded = ref(false)
  const loading = ref(false)
  const failed = ref(false)
  const owner = ref(null)
  const preference = allUsers ? 'allSharesShowDeleted' : 'showDeletedShares'
  const showDeleted = ref(!widget && localStorage.getItem(preference) === 'true')
  const pending = computed(() => shares.value.filter((share) => share.status === 'pending_deletion'))

  // A slower response for a previous owner or filter must never win.
  let lastRequest = 0
  const loadShares = async () => {
    const request = ++lastRequest
    loading.value = true
    try {
      const data = allUsers
        ? await getAllShares(showDeleted.value, owner.value)
        : await getMyShares(showDeleted.value)
      if (request !== lastRequest) return
      shares.value = data
      failed.value = false
    } catch (error) {
      if (request !== lastRequest) return
      failed.value = true
      console.error(error)
      if (!widget) toast.error(t.value('settings.load_failed'))
    } finally {
      if (request === lastRequest) {
        loaded.value = true
        loading.value = false
      }
    }
  }

  // Saving a limit returns the updated counts but not the joined owner or files.
  const applyDownloadLimit = (updated) => {
    const share = shares.value.find((item) => item.id === updated.id)
    if (share) {
      share.download_limit = updated.download_limit
      share.download_count = updated.download_count
    }
  }

  onMounted(loadShares)
  if (!widget) {
    watch(showDeleted, (enabled) => localStorage.setItem(preference, String(enabled)))
    watch([showDeleted, owner], loadShares)
  }

  return { shares, pending, loaded, loading, failed, loadShares, applyDownloadLimit, showDeleted, owner }
}
