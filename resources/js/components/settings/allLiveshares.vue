<script setup>
import { ref, computed, onMounted } from 'vue'
import { getAllLiveshares, deleteLiveshare } from '../../api'
import {
  SquareArrowOutUpRight,
  Trash2,
  Rocket,
  FileText,
  Share2
} from 'lucide-vue-next'
import { useToast } from 'vue-toastification'
import { niceFileSize, niceDate } from '../../utils'
import RowMenu from './RowMenu.vue'
import { useTranslate } from '@tolgee/vue'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import SettingsLoading from './SettingsLoading.vue'

const emit = defineEmits(['ownersLoaded'])

const { t } = useTranslate()
const confirmDialog = useConfirmDialog()
const toast = useToast()
const liveshares = ref([])
const loaded = ref(false)
const selectedOwnerId = ref(null)

const visibleLiveshares = computed(() => {
  if (!selectedOwnerId.value) return liveshares.value
  return liveshares.value.filter((ls) => ls.owner?.id === selectedOwnerId.value)
})

onMounted(async () => {
  await loadLiveshares()
})

const loadingLiveshares = ref(false)
const loadLiveshares = async () => {
  loadingLiveshares.value = true
  try {
    liveshares.value = await getAllLiveshares()
    emit('ownersLoaded', collectOwners())
  } catch (error) {
    toast.error(t.value('settings.liveshares.error.load'))
  }
  loadingLiveshares.value = false
  loaded.value = true
}

const collectOwners = () => {
  const owners = new Map()
  liveshares.value.forEach((ls) => {
    if (ls.owner) {
      owners.set(ls.owner.id, ls.owner)
    }
  })
  return [...owners.values()].sort((a, b) => a.name.localeCompare(b.name))
}

const setOwnerFilter = (ownerId) => {
  selectedOwnerId.value = ownerId
}

const handleDeleteLiveshare = async (liveshare) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.liveshares.delete'),
    message: t.value('settings.liveshares.confirmDelete', { name: liveshare.name }),
    okText: t.value('settings.liveshares.delete'),
    cancelText: t.value('settings.close')
  })
  if (!confirmed) return

  try {
    await deleteLiveshare(liveshare.long_id)
    toast.success(t.value('settings.liveshares.success.deleted'))
    await loadLiveshares()
  } catch (error) {
    toast.error(error.message || t.value('settings.liveshares.error.delete'))
  }
}

const openWorkspace = (liveshare) => {
  window.open(`/liveshares/${liveshare.long_id}`, '_blank')
}

const rowMenuItems = (liveshare) => [
  {
    key: 'open',
    label: t.value('settings.liveshares.openWorkspace'),
    icon: SquareArrowOutUpRight,
    action: () => openWorkspace(liveshare)
  },
  {
    key: 'delete',
    label: t.value('settings.liveshares.delete'),
    icon: Trash2,
    danger: true,
    divider: true,
    action: () => handleDeleteLiveshare(liveshare)
  }
]

defineExpose({
  setOwnerFilter
})
</script>

<template>
  <div class="all-liveshares">
    <SettingsLoading :ready="loaded" :loading="loadingLiveshares" variant="table">
    <section class="sp-card">
      <div v-if="visibleLiveshares.length > 0" class="sp-table-scroll">
        <table class="sp-table">
          <thead>
            <tr>
              <th>{{ $t('settings.liveshares.table.name') }}</th>
              <th>{{ $t('settings.liveshares.table.owner') }}</th>
              <th>{{ $t('settings.liveshares.table.files') }}</th>
              <th>{{ $t('settings.liveshares.table.created') }}</th>
              <th class="sp-right">{{ $t('settings.liveshares.table.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="ls in visibleLiveshares" :key="ls.id">
              <td class="name-cell">
                <div class="sp-identity">
                  <span class="sp-file-icon">
                    <Share2 />
                  </span>
                  <div class="liveshare-text">
                    <strong class="sp-name">{{ ls.name }}</strong>
                    <small v-if="ls.description" class="liveshare-desc">{{ ls.description }}</small>
                  </div>
                </div>
              </td>
              <td class="owner-cell">
                <template v-if="ls.owner">
                  <strong class="owner-name">{{ ls.owner.name }}</strong>
                  <small v-if="ls.owner.email" class="owner-email">{{ ls.owner.email }}</small>
                </template>
              </td>
              <td class="nowrap">
                <div class="stat-cell">
                  <FileText class="stat-icon" />
                  {{ $t('settings.liveshares.fileCount', { count: ls.file_count }) }}
                  <span class="sp-muted">· {{ niceFileSize(ls.size) }}</span>
                </div>
              </td>
              <td class="nowrap">{{ niceDate(ls.created_at) }}</td>
              <td class="sp-right">
                <div class="sp-actions">
                  <button class="secondary" @click="openWorkspace(ls)" :title="$t('settings.liveshares.openWorkspace')">
                    <SquareArrowOutUpRight />
                    {{ $t('settings.liveshares.open') }}
                  </button>
                  <RowMenu :items="rowMenuItems(ls)" :label="$t('settings.table.more_actions')" />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else-if="loaded" class="sp-empty">
        <Rocket />
        <p>{{ $t('settings.liveshares.noneAll') }}</p>
      </div>
      <div v-else class="sp-empty">
        <p>{{ $t('settings.liveshares.loading') }}</p>
      </div>

      <div v-if="visibleLiveshares.length > 0" class="sp-card-footer">
        <span>{{ $t('settings.liveshares.count', { count: visibleLiveshares.length }) }}</span>
      </div>
    </section>
    </SettingsLoading>
  </div>
</template>

<style lang="scss" scoped>
.name-cell {
  min-width: 220px;
}

.liveshare-text {
  min-width: 0;
  max-width: 420px;
}

.liveshare-text .liveshare-desc {
  display: block;
  line-height: 1.45;
}

.owner-cell {
  min-width: 160px;
  max-width: 240px;

  .owner-name {
    display: block;
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .owner-email {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.nowrap {
  white-space: nowrap;
}

.stat-cell {
  display: flex;
  align-items: center;
  gap: 6px;

  .stat-icon {
    width: 15px;
    height: 15px;
    opacity: 0.6;
  }
}
</style>
