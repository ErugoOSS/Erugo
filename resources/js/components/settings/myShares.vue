<script setup>
import { ref, computed, onMounted, inject } from 'vue'
import { RefreshCcw } from 'lucide-vue-next'
import { useSetting } from '../../composables/useSetting'
import { getMyShares, expireShare, extendShare, setDownloadLimit, pruneExpiredShares, requestShareDeletion, undoShareDeletion, purgeShare } from '../../api'
import {
  SquareArrowOutUpRight,
  CalendarPlus,
  CalendarX2,
  HardDriveDownload,
  MessageCircleQuestion,
  Rocket,
  Lock,
  LockOpen,
  ArrowLeftRight,
  Trash2,
  Undo2,
  Clock,
  FilePlus2,
  Copy,
  Folder,
  Link2,
  Search,
  Globe,
  Users,
  ShieldCheck
} from 'lucide-vue-next'
import { useToast } from 'vue-toastification'
import { niceFileSize, niceDate, niceFileName, niceNumber } from '../../utils'
import HelpTip from '../helpTip.vue'
import ExtendShareModal from '../ExtendShareModal.vue'
import ManageShareFilesModal from '../ManageShareFilesModal.vue'
import CloneShareModal from '../CloneShareModal.vue'
import ShareRecipientsModal from '../ShareRecipientsModal.vue'
import RowMenu from './RowMenu.vue'
import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'

const { t } = useTranslate()

const showHelpTip = inject('showHelpTip')
const hideHelpTip = inject('hideHelpTip')

const toast = useToast()
const maxFilesToShow = 4
const loadedShares = ref(false)

const { value: allowFileReplacement } = useSetting('allow_file_replacement', 'system.shares', '1')
const shares = ref([])
const showDeletedShares = ref(false)
const extendModalShare = ref(null)
const manageFilesShare = ref(null)
const replaceFileShare = ref(null)
const cloneShareTarget = ref(null)
const recipientsShare = ref(null)
const search = ref('')
const statusFilter = ref('all')

onMounted(async () => {
  showDeletedShares.value = localStorage.getItem('showDeletedShares') === 'true'
  loadShares()
})

const loadingShares = ref(false)
const loadShares = async () => {
  loadingShares.value = true
  try {
    shares.value = await getMyShares(showDeletedShares.value)
  } catch (error) {
    console.error(error)
    toast.error(t.value('settings.load_failed'))
  } finally {
    loadingShares.value = false
    loadedShares.value = true
  }
}

const activeShares = computed(() =>
  shares.value.filter(s => s.status !== 'pending_deletion')
)

// What the search box and status filter leave showing
const shareStatus = (share) => {
  if (share.deleted) return 'deleted'
  if (share.expired) return 'expired'
  return 'active'
}

const visibleShares = computed(() => {
  const query = search.value.trim().toLowerCase()
  return activeShares.value.filter((share) => {
    if (statusFilter.value !== 'all' && shareStatus(share) !== statusFilter.value) {
      return false
    }
    if (!query) return true
    const haystack = [share.name, share.long_id, ...(share.files || []).map((file) => file.name)]
      .filter(Boolean)
      .join(' ')
      .toLowerCase()
    return haystack.includes(query)
  })
})

const shareSize = (share) => {
  if (share.size) return share.size
  return (share.files || []).reduce((total, file) => total + (Number(file.size) || 0), 0)
}

const shareUrl = (share) => `${window.location.origin}/shares/${share.long_id}`

const copyShareLink = async (share) => {
  try {
    await navigator.clipboard.writeText(shareUrl(share))
    toast.success(t.value('settings.myShares.link_copied'))
  } catch (error) {
    toast.error(t.value('settings.myShares.link_copy_failed'))
  }
}

const openShare = (share) => {
  window.open(shareUrl(share), '_blank', 'noopener')
}

// Everything a row can do, in the order it appears in the row's menu
const rowMenuItems = (share) => [
  { key: 'open', label: t.value('settings.myShares.open_share'), icon: SquareArrowOutUpRight, action: () => openShare(share) },
  {
    key: 'download',
    label: t.value('settings.myShares.download_all'),
    icon: HardDriveDownload,
    disabled: !enableDownloadButton(share),
    action: () => downloadShare(share)
  },
  !share.deleted && {
    key: 'add-files',
    label: t.value('settings.myShares.add_files'),
    icon: FilePlus2,
    divider: true,
    action: () => (manageFilesShare.value = share)
  },
  !share.deleted &&
    share.files.length === 1 &&
    allowFileReplacement.value == '1' && {
      key: 'replace-file',
      label: t.value('settings.myShares.replace_file'),
      icon: RefreshCcw,
      action: () => (replaceFileShare.value = share)
    },
  !share.deleted && {
    key: 'recipients',
    label: t.value('settings.myShares.recipients'),
    icon: Users,
    action: () => (recipientsShare.value = share)
  },
  !share.deleted && {
    key: 'clone',
    label: t.value('settings.myShares.clone_share'),
    icon: Copy,
    action: () => (cloneShareTarget.value = share)
  },
  {
    key: 'expire',
    label: t.value('share.button.expireNow'),
    icon: CalendarX2,
    divider: true,
    disabled: !enableExpireShareButton(share),
    action: () => handleExpireShareClick(share)
  },
  enableExtendShareButton(share) && {
    key: 'extend',
    label: t.value('share.button.extend'),
    icon: CalendarPlus,
    action: () => handleExtendShareClick(share)
  },
  share.pending_deletion && {
    key: 'undo',
    label: t.value('share.button.undoDeletion'),
    icon: Undo2,
    action: () => handleUndoDeletionClick(share)
  },
  enableRequestDeletionButton(share) && {
    key: 'request-deletion',
    label: t.value('share.button.requestDeletion'),
    icon: Trash2,
    danger: true,
    divider: true,
    action: () => handleRequestDeletionClick(share)
  },
  share.deleted && {
    key: 'remove-entry',
    label: t.value('share.button.removeEntry'),
    icon: Trash2,
    danger: true,
    divider: true,
    action: () => handlePurgeShareClick(share)
  }
]

const pendingDeletionShares = computed(() =>
  shares.value.filter(s => s.status === 'pending_deletion')
)

const expiredShares = computed(() =>
  shares.value.filter(s => s.expired && !s.deleted && s.status !== 'pending_deletion')
)

const handleExpireShareClick = async (share) => {
  expireShare(share.id)
    .then(() => {
      toast.success(t.value('settings.success.shareExpired'))
      loadShares()
    })
    .catch((error) => {
      toast.error(t.value('settings.error.shareExpired'))
    })
}

const handleExtendShareClick = (share) => {
  extendModalShare.value = share
}

const handleDownloadLimitChange = async (share) => {
  let newLimit = null
  if (share.download_limit == '' || share.download_limit == null) {
    newLimit = -1
  } else {
    newLimit = parseInt(share.download_limit)
  }

  if (isNaN(newLimit)) {
    return
  }
  setDownloadLimit(share.id, newLimit)
    .then(() => {
      toast.success('Download limit changed')
      loadShares()
    })
    .catch((error) => {
      toast.error('Failed to change download limit')
    })
}

const downloadShare = async (share) => {
  window.location.href = `/api/shares/${share.long_id}/download`
}

const enableExpireShareButton = (share) => {
  return !share.expired && !share.deleted
}

const enableExtendShareButton = (share) => {
  return !share.deleted
}

const enableDownloadButton = (share) => {
  return !share.expired && !share.deleted
}

const enableRequestDeletionButton = (share) => {
  return !share.deleted && !share.pending_deletion
}

const handleRequestDeletionClick = async (share) => {
  const confirmed = confirm(t.value('settings.confirm.requestDeletion'))
  if (!confirmed) return
  requestShareDeletion(share.id)
    .then(() => {
      toast.success(t.value('settings.success.requestDeletion'))
      loadShares()
    })
    .catch(() => {
      toast.error(t.value('settings.error.requestDeletion'))
    })
}

const handleUndoDeletionClick = async (share) => {
  undoShareDeletion(share.id)
    .then(() => {
      toast.success(t.value('settings.success.undoDeletion'))
      loadShares()
    })
    .catch(() => {
      toast.error(t.value('settings.error.undoDeletion'))
    })
}

const handlePurgeShareClick = async (share) => {
  const input = prompt(t.value('settings.pendingDeletion.confirmPrompt'))
  if (input === null) return
  if (input !== 'DELETE') {
    toast.error(t.value('settings.pendingDeletion.confirmMismatch'))
    return
  }
  purgeShare(share.id)
    .then(() => {
      toast.success('Share record removed')
      loadShares()
    })
    .catch((e) => {
      toast.error(e.message || 'Failed to remove share record')
    })
}

const handlePruneExpiredShares = async () => {
  const input = prompt(t.value('settings.pendingDeletion.confirmPrompt'))
  if (input === null) return // cancelled
  if (input !== 'DELETE') {
    toast.error(t.value('settings.pendingDeletion.confirmMismatch'))
    return
  }
  try {
    await pruneExpiredShares()
    toast.success(t.value('settings.success.pruneExpiredShares'))
    loadShares()
  } catch (error) {
    toast.error(t.value('settings.error.pruneExpiredShares'))
  }
}

const setShowDeletedShares = (value) => {
  showDeletedShares.value = value
  localStorage.setItem('showDeletedShares', value)
  if (!value && statusFilter.value === 'deleted') {
    statusFilter.value = 'all'
  }
  loadShares()
}

defineExpose({
  handlePruneExpiredShares,
  setShowDeletedShares
})
</script>

<template>
  <div class="my-shares">
    <ShareRecipientsModal
      v-if="recipientsShare"
      :share="recipientsShare"
      @close="recipientsShare = null"
      @changed="(only) => (recipientsShare.recipients_only = only)"
    />
    <ExtendShareModal
      v-if="extendModalShare"
      :share="extendModalShare"
      :is-admin="false"
      @close="extendModalShare = null"
      @extended="loadShares"
    />
    <ManageShareFilesModal
      v-if="manageFilesShare"
      :share="manageFilesShare"
      mode="add"
      @close="manageFilesShare = null"
      @done="loadShares"
    />
    <ManageShareFilesModal
      v-if="replaceFileShare"
      :share="replaceFileShare"
      mode="replace"
      @close="replaceFileShare = null"
      @done="loadShares"
    />
    <CloneShareModal
      v-if="cloneShareTarget"
      :share="cloneShareTarget"
      @close="cloneShareTarget = null"
      @done="loadShares"
    />
    <HelpTip id="download-limit-help-tip" :header="$t('settings.help.downloadLimit.title')">
      <p>
        {{ $t('settings.help.downloadLimit.description') }}
      </p>
      <p>
        {{ $t('settings.help.downloadLimit.description2') }}
      </p>
    </HelpTip>

    <SettingsLoading :ready="loadedShares" :loading="loadingShares" variant="table">
    <!-- Expired shares notice (informational) -->
    <div v-if="expiredShares.length > 0" class="sp-notice warning">
      <CalendarX2 />
      <div>
        <strong>{{ $t('settings.expiredShares.title', { count: expiredShares.length }) }}</strong>
        <p class="notice-text">{{ $t('settings.expiredShares.notice') }}</p>
      </div>
    </div>

    <section class="sp-card">
      <div class="sp-toolbar">
        <label class="sp-search">
          <Search />
          <input
            v-model="search"
            type="search"
            :placeholder="$t('settings.myShares.search')"
            :aria-label="$t('settings.myShares.search')"
          />
        </label>
        <div class="sp-filters">
          <select v-model="statusFilter" class="sp-select" :aria-label="$t('settings.myShares.filter_status')">
            <option value="all">{{ $t('settings.myShares.status_all') }}</option>
            <option value="active">{{ $t('settings.myShares.status_active') }}</option>
            <option value="expired">{{ $t('settings.myShares.status_expired') }}</option>
            <option v-if="showDeletedShares" value="deleted">{{ $t('settings.myShares.status_deleted') }}</option>
          </select>
          <label class="sp-check">
            <input
              type="checkbox"
              :checked="showDeletedShares"
              @change="setShowDeletedShares($event.target.checked)"
            />
            {{ $t('settings.system.show_deleted_shares') }}
          </label>
        </div>
      </div>

      <div v-if="visibleShares.length > 0" class="sp-table-scroll">
        <table class="sp-table">
          <thead>
            <tr>
              <th>{{ $t('settings.table.name') }}</th>
              <th>{{ $t('settings.table.files') }}</th>
              <th>
                {{ $t('settings.table.downloads') }}
                <MessageCircleQuestion
                  class="help-icon"
                  role="button"
                  :aria-label="$t('settings.help.downloadLimit.title')"
                  @click.stop="showHelpTip($event, '#download-limit-help-tip')"
                />
              </th>
              <th>{{ $t('settings.table.dates') }}</th>
              <th class="sp-right">{{ $t('settings.table.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="share in visibleShares"
              :key="share.id"
              :class="{ 'reverse-share': share.shared_with_me, 'is-deleted': share.deleted }"
            >
              <td class="share-cell">
                <div class="sp-identity">
                  <span class="sp-file-icon">
                    <ArrowLeftRight v-if="share.shared_with_me" />
                    <Folder v-else />
                  </span>
                  <div class="share-text">
                    <div class="slide-text">
                      <strong class="content sp-name">{{ share.name }}</strong>
                    </div>
                    <a :href="`/shares/${share.long_id}`" target="_blank" class="share-link">
                      {{ share.long_id }}
                      <SquareArrowOutUpRight />
                    </a>
                    <small>
                      <template v-if="share.deleted">
                        <Trash2 />
                        {{ $t('share.deleted') }}
                      </template>
                      <template v-else-if="share.password_protected">
                        <Lock />
                        {{ $t('share.passwordProtected') }}
                      </template>
                      <!-- "Open" would contradict the badge below -->
                      <template v-else-if="!share.recipients_only">
                        <LockOpen />
                        {{ $t('share.passwordNotProtected') }}
                      </template>
                      <span v-if="share.shared_with_me" class="sp-pill accent small">
                        {{ $t('settings.myShares.reverse_share') }}
                      </span>
                      <span v-if="share.recipients_only" class="sp-pill accent small">
                        <ShieldCheck />
                        {{ $t('settings.myShares.recipients_only') }}
                      </span>
                    </small>
                  </div>
                </div>
              </td>
              <td class="files-cell">
                <div class="files-summary">
                  {{ $t('share.files.count', { count: share.files.length, value: share.files.length }) }}
                  <span class="sp-muted">· {{ niceFileSize(shareSize(share)) }}</span>
                </div>
                <ul class="files-list">
                  <li v-for="file in share.files.slice(0, maxFilesToShow)" :key="file.id" :title="file.name">
                    <span class="file-name">{{ niceFileName(file.name) }}</span>
                    <span class="file-size">{{ niceFileSize(file.size) }}</span>
                  </li>
                  <li v-if="share.files.length > maxFilesToShow" class="some-more">
                    {{ $t('settings.myShares.and_more', { count: share.files.length - maxFilesToShow }) }}
                  </li>
                </ul>
              </td>
              <td class="downloads-cell">
                <div class="download-limit">
                  <span class="download-count" :title="$t('settings.table.downloads')">
                    {{ niceNumber(share.download_count) }}
                  </span>
                  <span class="divider" aria-hidden="true">/</span>
                  <input
                    class="download-limit-input"
                    v-model="share.download_limit"
                    @change="handleDownloadLimitChange(share)"
                    placeholder="∞"
                    :aria-label="$t('limit')"
                    :title="$t('limit')"
                  />
                </div>
              </td>
              <td class="dates-cell">
                <div class="date-main">
                  <template v-if="share.expired">
                    <span class="sp-pill danger">{{ $t('share.expired') }}</span>
                  </template>
                  <template v-else>
                    <span class="date-label">{{ $t('share.expires') }}</span>
                    {{ share.expires_at ? niceDate(share.expires_at) : $t('share.never', 'Never') }}
                  </template>
                </div>
                <small>{{ $t('share.created') }}: {{ niceDate(share.created_at) }}</small>
                <small>
                  {{ $t('share.deletes') }}:
                  <strong v-if="share.deleted" class="text-danger">{{ $t('share.deleted') }}</strong>
                  <template v-else>
                    {{ share.deletes_at ? niceDate(share.deletes_at) : $t('share.never', 'Never') }}
                  </template>
                </small>
              </td>
              <td class="sp-right">
                <div class="sp-actions">
                  <button
                    class="secondary copy-link"
                    :disabled="share.deleted"
                    :title="$t('settings.myShares.copy_link')"
                    :aria-label="$t('settings.myShares.copy_link')"
                    @click="copyShareLink(share)"
                  >
                    <Link2 />
                    <span class="sp-collapsible-label">{{ $t('settings.myShares.copy_link') }}</span>
                  </button>
                  <RowMenu :items="rowMenuItems(share)" :label="$t('settings.table.more_actions')" />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else-if="activeShares.length > 0" class="sp-empty">
        <Search />
        <p>{{ $t('settings.myShares.no_matches') }}</p>
      </div>
      <div v-else class="sp-empty">
        <Rocket />
        <p>{{ $t('settings.noShares') }}</p>
      </div>

      <div v-if="loadedShares && activeShares.length > 0" class="sp-card-footer">
        <span>{{ $t('settings.myShares.count', { count: visibleShares.length }) }}</span>
      </div>
    </section>

    <!-- Pending Deletion Section -->
    <section v-if="pendingDeletionShares.length > 0" class="sp-card pending-deletion">
      <div class="sp-toolbar">
        <div>
          <h2 class="sp-section-title">
            <Clock />
            {{ $t('settings.pendingDeletion.title') }}
          </h2>
          <p class="pending-description">{{ $t('settings.pendingDeletion.description') }}</p>
        </div>
        <div class="sp-card-actions">
          <button class="secondary danger-button" @click="handlePruneExpiredShares">
            <Trash2 />
            {{ $t('settings.pendingDeletion.deleteAll') }}
          </button>
        </div>
      </div>
      <div class="sp-table-scroll">
        <table class="sp-table">
          <thead>
            <tr>
              <th>{{ $t('settings.table.name') }}</th>
              <th>{{ $t('settings.table.files') }}</th>
              <th>{{ $t('settings.pendingDeletion.requestedOn') }}</th>
              <th class="sp-right">{{ $t('settings.table.actions') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="share in pendingDeletionShares" :key="share.id">
              <td>
                <div class="sp-identity">
                  <span class="sp-file-icon">
                    <Clock />
                  </span>
                  <div class="share-text">
                    <div class="slide-text">
                      <strong class="content sp-name">{{ share.name }}</strong>
                    </div>
                    <small>{{ $t('share.status.pendingDeletion') }}</small>
                  </div>
                </div>
              </td>
              <td>
                {{ $t('share.files.count', { count: share.files.length, value: share.files.length }) }}
              </td>
              <td>{{ niceDate(share.deletion_requested_at) }}</td>
              <td class="sp-right">
                <div class="sp-actions">
                  <button @click="handleUndoDeletionClick(share)" class="secondary">
                    <Undo2 />
                    {{ $t('share.button.undoDeletion') }}
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
    </SettingsLoading>
  </div>
</template>

<style lang="scss" scoped>
.notice-text {
  margin: 2px 0 0;
  font-size: 13px;
  opacity: 0.85;
}

.share-cell {
  min-width: 240px;
  max-width: 340px;
}

.share-text {
  min-width: 0;
}

.slide-text {
  max-width: 260px;
}

.share-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-top: 2px;
  font-size: 12px;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  color: var(--link-color);
  text-decoration: none;

  svg {
    width: 12px;
    height: 12px;
  }

  &:hover {
    color: var(--link-color-hover);
    text-decoration: underline;
  }
}

.files-cell {
  min-width: 180px;
}

.files-summary {
  white-space: nowrap;
}

.files-list {
  list-style: none;
  margin: 6px 0 0;
  padding: 0;
  max-width: 240px;
  font-size: 12px;

  li {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    padding: 2px 0;
    color: color-mix(in srgb, var(--table-row-text-color) 70%, transparent);
  }

  .file-name {
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .file-size {
    flex-shrink: 0;
    opacity: 0.8;
  }

  .some-more {
    font-style: italic;
  }
}

.help-icon {
  cursor: pointer;
}

.downloads-cell {
  white-space: nowrap;
}

.download-limit {
  display: inline-flex;
  align-items: center;
  gap: 6px;

  .download-count {
    font-weight: 600;
    min-width: 1.5em;
    text-align: right;
  }

  .divider {
    opacity: 0.4;
  }

  .download-limit-input {
    width: 64px;
    height: 32px;
    margin: 0;
    padding: 0 8px;
    text-align: center;
    font-size: 13px;
  }
}

.dates-cell {
  white-space: nowrap;

  .date-main {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  .date-label {
    color: color-mix(in srgb, var(--table-row-text-color) 62%, transparent);
  }
}

tr.is-deleted td {
  opacity: 0.75;
}

.pending-deletion {
  margin-top: 24px;

  .sp-section-title {
    margin-bottom: 4px;
  }

  .pending-description {
    margin: 0;
    font-size: 13px;
    color: var(--sp-card-muted);
  }
}

.danger-button {
  color: var(--color-danger) !important;
}
</style>
