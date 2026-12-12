<script setup>
import { ref, onMounted } from 'vue'
import { getLiveshares, createLiveshare, deleteLiveshare } from '../../api'
import {
  SquareArrowOutUpRight,
  Plus,
  Trash2,
  Rocket,
  CircleX,
  FileText,
  Loader2,
  Share2
} from 'lucide-vue-next'
import { useToast } from 'vue-toastification'
import { niceFileSize, niceDate } from '../../utils'
import RowMenu from './RowMenu.vue'
import { useTranslate } from '@tolgee/vue'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import SettingsLoading from './SettingsLoading.vue'

const { t } = useTranslate()
const confirmDialog = useConfirmDialog()
const toast = useToast()
const liveshares = ref([])
const loaded = ref(false)
const creating = ref(false)

const showCreateForm = ref(false)
const newName = ref('')
const newDescription = ref('')

onMounted(async () => {
  await loadLiveshares()
})

const loadingLiveshares = ref(false)
const loadLiveshares = async () => {
  loadingLiveshares.value = true
  try {
    liveshares.value = await getLiveshares()
  } catch (error) {
    toast.error(t.value('settings.liveshares.error.load'))
  }
  loadingLiveshares.value = false
  loaded.value = true
}

const handleCreateLiveshare = async () => {
  if (!newName.value.trim()) {
    toast.error(t.value('settings.liveshares.error.nameRequired'))
    return
  }

  creating.value = true
  try {
    await createLiveshare(newName.value.trim(), newDescription.value.trim() || null)
    toast.success(t.value('settings.liveshares.success.created'))
    creating.value = false
    closeCreateForm()
    await loadLiveshares()
  } catch (error) {
    toast.error(error.message || t.value('settings.liveshares.error.create'))
  }
  creating.value = false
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

const openCreateForm = () => {
  showCreateForm.value = true
}

const closeCreateForm = () => {
  if (creating.value) return
  showCreateForm.value = false
  newName.value = ''
  newDescription.value = ''
}

const createFormClickOutside = (event) => {
  if (!event.target.closest('.liveshare-form')) {
    closeCreateForm()
  }
}

// Only owners can delete a liveshare
const rowMenuItems = (liveshare) => [
  {
    key: 'open',
    label: t.value('settings.liveshares.openWorkspace'),
    icon: SquareArrowOutUpRight,
    action: () => openWorkspace(liveshare)
  },
  liveshare.my_role === 'owner' && {
    key: 'delete',
    label: t.value('settings.liveshares.delete'),
    icon: Trash2,
    danger: true,
    divider: true,
    action: () => handleDeleteLiveshare(liveshare)
  }
]

defineExpose({
  openCreateForm
})
</script>

<template>
  <div class="my-liveshares">
    <SettingsLoading :ready="loaded" :loading="loadingLiveshares" variant="table">
    <section class="sp-card">
      <div v-if="liveshares.length > 0" class="sp-table-scroll">
        <table class="sp-table">
          <thead>
            <tr>
              <th>{{ $t('settings.liveshares.table.name') }}</th>
              <th>{{ $t('settings.liveshares.table.role') }}</th>
              <th>{{ $t('settings.liveshares.table.files') }}</th>
              <th>{{ $t('settings.liveshares.table.created') }}</th>
              <th class="sp-right">{{ $t('settings.liveshares.table.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="ls in liveshares" :key="ls.id">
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
              <td class="nowrap">
                <span class="sp-pill role-pill" :class="{ accent: ls.my_role === 'owner' }">{{ ls.my_role }}</span>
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
        <p>{{ $t('settings.liveshares.noneMine') }}</p>
      </div>
      <div v-else class="sp-empty">
        <p>{{ $t('settings.liveshares.loading') }}</p>
      </div>

      <div v-if="liveshares.length > 0" class="sp-card-footer">
        <span>{{ $t('settings.liveshares.count', { count: liveshares.length }) }}</span>
      </div>
    </section>
    </SettingsLoading>
  </div>

  <div class="liveshare-form-overlay" :class="{ active: showCreateForm }" @click="createFormClickOutside">
    <div class="liveshare-form">
      <h2>
        <Plus />
        {{ $t('settings.liveshares.create.title') }}
      </h2>
      <p>{{ $t('settings.liveshares.create.description') }}</p>
      <div class="input-container">
        <label for="new_liveshare_name">{{ $t('settings.liveshares.create.nameLabel') }}</label>
        <input
          type="text"
          id="new_liveshare_name"
          v-model="newName"
          :placeholder="$t('settings.liveshares.create.namePlaceholder')"
          maxlength="255"
          required
          @keyup.enter="handleCreateLiveshare"
        />
      </div>
      <div class="input-container">
        <label for="new_liveshare_description">{{ $t('settings.liveshares.create.descriptionLabel') }}</label>
        <textarea
          id="new_liveshare_description"
          v-model="newDescription"
          :placeholder="$t('settings.liveshares.create.descriptionPlaceholder')"
          maxlength="1000"
          rows="3"
        ></textarea>
      </div>
      <div class="button-bar">
        <button @click="handleCreateLiveshare" :disabled="creating || !newName.trim()">
          <Loader2 v-if="creating" class="spin" />
          <Plus v-else />
          {{ $t('settings.liveshares.create.submit') }}
        </button>
        <button class="secondary close-button" @click="closeCreateForm" :disabled="creating">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.liveshare-form-overlay {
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

    svg {
      width: 24px;
      height: 24px;
      margin-right: 10px;
    }
  }

  .liveshare-form {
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
    align-items: flex-start;
    justify-content: flex-start;
    gap: 10px;
    transition: all 0.3s ease;

    textarea {
      resize: vertical;
    }

    button {
      display: block;
      width: 100%;
    }
  }

  &.active {
    opacity: 1;
    pointer-events: auto;
    .liveshare-form {
      transform: translate(-50%, 0%);
    }
  }
}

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

.nowrap {
  white-space: nowrap;
}

.role-pill {
  text-transform: capitalize;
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

.spin {
  animation: spin 1s linear infinite;
}

@keyframes spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}
</style>
