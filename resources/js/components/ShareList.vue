<script setup>
import { ref, computed, watch } from 'vue'
import { useSetting } from '../composables/useSetting'
import {
  expireShare,
  requestShareDeletion,
  purgeShare
} from '../api'
import {
  SquareArrowOutUpRight,
  CalendarPlus,
  CalendarX2,
  HardDriveDownload,
  RefreshCcw,
  Rocket,
  Trash2,
  OctagonX,
  FilePlus2,
  Copy,
  Link2,
  Search,
  Pencil
} from 'lucide-vue-next'
import { useToast } from 'vue-toastification'
import { niceFileSize } from '../utils'
import { matchingShareRows, shareLabel } from '../lib/shareList'
import ListToolbar from './ListToolbar.vue'
import ShareRow from './ShareRow.vue'
import DownloadLimitSheet from './DownloadLimitSheet.vue'
import ExtendShareSheet from './ExtendShareSheet.vue'
import { store } from '../store'
import ShareFilesUploader from './ShareFilesUploader.vue'
import CloneShareSheet from './CloneShareSheet.vue'
import EditShareSheet from './EditShareSheet.vue'
import { useTranslate } from '@tolgee/vue'
import { useConfirmDialog } from '../composables/useConfirmDialog'

// The uploader shows the personal list in a compact, independently scrolling card.
// Only All Shares supplies users and handles immediate deletion.
const props = defineProps({
  shares: { type: Array, required: true },
  widget: Boolean,
  users: { type: Array, default: null },
  loading: Boolean,
  failed: Boolean
})
const emit = defineEmits(['refresh', 'limit-saved', 'delete-now'])
const showDeleted = defineModel('showDeleted', { type: Boolean, default: false })
const owner = defineModel('owner', { default: null })
const allUsers = computed(() => props.users !== null)
const { t } = useTranslate()
const confirmDialog = useConfirmDialog()

const toast = useToast()
const { value: allowFileReplacement } = useSetting('allow_file_replacement', 'system.shares', '1')
const extendModalShare = ref(null)
const limitTarget = ref(null)
// The share the uploader is putting files into, and whether it adds or replaces
const filesTarget = ref(null)
const cloneShareTarget = ref(null)
const editShareTarget = ref(null)
const search = ref('')
const statusFilter = ref(props.widget ? 'active' : 'all')

watch(showDeleted, (enabled) => {
  if (!enabled && statusFilter.value === 'deleted') statusFilter.value = 'all'
})

const listedShares = computed(() => props.shares.filter((share) =>
  share.status !== 'pending_deletion' && (!share.deleted || showDeleted.value)
))

const matchingShares = computed(() => matchingShareRows(listedShares.value, search.value, allUsers.value))

const filters = computed(() => {
  const counts = { all: matchingShares.value.length, active: 0, expired: 0, limit_reached: 0, deleted: 0 }
  for (const row of matchingShares.value) counts[row.status]++
  // Category labels describe groups of shares. Row badges describe one share.
  const labels = {
    all: t.value('settings.myShares.all'),
    active: t.value('settings.stats.shares.active'),
    expired: t.value('settings.stats.shares.expired')
  }
  if (counts.limit_reached || statusFilter.value === 'limit_reached') {
    labels.limit_reached = t.value('settings.myShares.status_limit_reached')
  }
  if (showDeleted.value) labels.deleted = t.value('settings.stats.shares.deleted')
  return Object.entries(labels).map(([key, label]) => ({ key, label, count: counts[key] }))
})

const visibleShares = computed(() =>
  matchingShares.value.filter((row) => statusFilter.value === 'all' || row.status === statusFilter.value)
)

const totalSize = computed(() => visibleShares.value.reduce((total, row) => total + row.size, 0))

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
const rowMenuItems = (share, status) => [
  !props.widget && !share.deleted && {
    key: 'open',
    label: t.value('settings.myShares.open_share'),
    icon: SquareArrowOutUpRight,
    action: () => openShare(share)
  },
  share.expired && !share.deleted && {
    key: 'copy',
    label: t.value('settings.myShares.copy_link'),
    icon: Link2,
    action: () => copyShareLink(share)
  },
  status === 'active' && {
    key: 'download',
    label: t.value('settings.myShares.download_all'),
    icon: HardDriveDownload,
    action: () => downloadShare(share)
  },
  !share.deleted && {
    key: 'edit',
    label: t.value('settings.myShares.edit_share'),
    icon: Pencil,
    divider: true,
    action: () => (editShareTarget.value = share)
  },
  !allUsers.value && !share.deleted && {
    key: 'add-files',
    label: t.value('settings.myShares.add_files'),
    icon: FilePlus2,
    action: () => (filesTarget.value = { share, mode: 'add' })
  },
  !allUsers.value &&
    !share.deleted &&
    share.files.length === 1 &&
    allowFileReplacement.value == '1' && {
      key: 'replace-file',
      label: t.value('settings.myShares.replace_file'),
      icon: RefreshCcw,
      action: () => (filesTarget.value = { share, mode: 'replace' })
    },
  !allUsers.value && !share.deleted && {
    key: 'clone',
    label: t.value('settings.myShares.clone_share'),
    icon: Copy,
    action: () => (cloneShareTarget.value = share)
  },
  !share.expired && !share.deleted && {
    key: 'expire',
    label: t.value('share.button.expireNow'),
    icon: CalendarX2,
    divider: true,
    action: () => handleExpireShareClick(share)
  },
  !share.expired && !share.deleted && {
    key: 'extend',
    label: t.value('share.button.extend'),
    icon: CalendarPlus,
    action: () => handleExtendShareClick(share)
  },
  !share.deleted && {
    key: 'request-deletion',
    label: t.value('share.button.requestDeletion'),
    icon: Trash2,
    danger: true,
    divider: true,
    action: () => handleRequestDeletionClick(share)
  },
  allUsers.value && share.expired && !share.deleted && {
    key: 'delete-now',
    label: t.value('share.button.deleteImmediately'),
    icon: OctagonX,
    danger: true,
    action: () => emit('delete-now', share)
  },
  share.deleted && {
    key: 'remove-entry',
    label: t.value('share.button.removeEntry'),
    icon: Trash2,
    danger: true,
    action: () => handlePurgeShareClick(share)
  }
]

const handleExpireShareClick = async (share) => {
  expireShare(share.id)
    .then(() => {
      toast.success(t.value('settings.success.shareExpired'))
      emit('refresh')
    })
    .catch((error) => {
      toast.error(t.value('settings.error.shareExpired'))
    })
}

const handleExtendShareClick = (share) => {
  extendModalShare.value = share
}

const downloadShare = async (share) => {
  window.location.href = `/api/shares/${share.long_id}/download`
}

const handleRequestDeletionClick = async (share) => {
  const confirmed = await confirmDialog.show({
    title: t.value('share.button.requestDeletion'),
    message: t.value('settings.confirm.requestDeletion', { name: shareLabel(share) }),
    okText: t.value('share.button.requestDeletion'),
    cancelText: t.value('settings.cancel')
  })
  if (!confirmed) return
  requestShareDeletion(share.id)
    .then(() => {
      toast.success(t.value('settings.success.requestDeletion'))
      emit('refresh')
    })
    .catch(() => {
      toast.error(t.value('settings.error.requestDeletion'))
    })
}

const handlePurgeShareClick = async (share) => {
  const confirmed = await confirmDialog.show({
    title: t.value('share.button.removeEntry'),
    message: t.value('settings.confirm.removeEntry', { name: shareLabel(share) }),
    okText: t.value('share.button.removeEntry'),
    cancelText: t.value('settings.cancel'),
    requiredText: 'DELETE'
  })
  if (!confirmed) return
  purgeShare(share.id)
    .then(() => {
      toast.success(t.value('settings.success.removeEntry'))
      emit('refresh')
    })
    .catch(() => {
      toast.error(t.value('settings.error.removeEntry'))
    })
}

const clearFilters = () => {
  search.value = ''
  statusFilter.value = 'all'
  if (allUsers.value) owner.value = null
}
</script>

<template>
  <Teleport to="body" :disabled="!widget">
    <ExtendShareSheet
      :share="extendModalShare"
      :is-admin="store.isAdmin()"
      @close="extendModalShare = null"
      @extended="emit('refresh')"
    />
    <ShareFilesUploader
      v-if="!allUsers"
      :share="filesTarget?.share ?? null"
      :mode="filesTarget?.mode ?? 'add'"
      @close="filesTarget = null"
      @done="!widget && emit('refresh')"
    />
    <CloneShareSheet v-if="!allUsers" :share="cloneShareTarget" @close="cloneShareTarget = null" @done="emit('refresh')" />
    <EditShareSheet :share="editShareTarget" @close="editShareTarget = null" @done="emit('refresh')" />
    <DownloadLimitSheet :share="limitTarget" @close="limitTarget = null" @saved="emit('limit-saved', $event)" />
  </Teleport>
  <section class="share-list" :class="{ 'sp-card': !widget, compact: widget }">
    <slot name="header" />
    <ListToolbar
      v-if="!widget || listedShares.length"
      v-model:status="statusFilter"
      v-model:search="search"
      :compact="widget"
      :filters="filters"
      :filter-label="$t('settings.myShares.filter_status')"
      :search-label="$t(allUsers ? 'settings.allShares.search' : 'settings.myShares.search_files')"
    >
      <select
        v-if="allUsers"
        v-model="owner"
        class="sp-select"
        :aria-label="$t('settings.allShares.filterByUser')"
      >
        <option :value="null">{{ $t('settings.allShares.allUsers') }}</option>
        <option v-for="user in users" :key="user.id" :value="user.id">
          {{ user.name }} ({{ user.email }})
        </option>
      </select>
    </ListToolbar>

    <p v-if="widget && loading" role="status" class="sp-empty">{{ $t('upload_layout.side_shares.loading') }}</p>
    <div v-else-if="failed" class="sp-empty">
      <p>{{ $t('settings.load_failed') }}</p>
      <button class="sp-link-button" @click="emit('refresh')">{{ $t('settings.myShares.retry') }}</button>
    </div>
    <ul v-else-if="visibleShares.length" class="shares">
      <ShareRow
        v-for="{ share, status, size, match } in visibleShares"
        :key="share.id"
        :share="share"
        :status="status"
        :size="size"
        :match="match"
        :widget="widget"
        :show-owner="allUsers"
        :menu-items="rowMenuItems(share, status)"
        @copy="copyShareLink(share)"
        @extend="handleExtendShareClick(share)"
        @limit="limitTarget = share"
      />
    </ul>
    <div v-else-if="listedShares.length || owner || search.trim()" class="sp-empty">
      <Search />
      <p>{{ $t('settings.myShares.empty_filter') }}</p>
      <button class="sp-link-button" @click="clearFilters">{{ $t('settings.myShares.clear_filters') }}</button>
    </div>
    <div v-else class="sp-empty">
      <Rocket />
      <p>{{ $t(allUsers ? 'settings.allShares.noShares' : widget ? 'upload_layout.side_shares.none' : 'settings.noShares') }}</p>
    </div>

    <div v-if="!widget" class="sp-card-footer">
      <span role="status">
        {{ $t('settings.myShares.count', { count: visibleShares.length }) }}
        <template v-if="visibleShares.length"> · {{ niceFileSize(totalSize) }}</template>
      </span>
      <label class="sp-check">
        <input
          type="checkbox"
          role="switch"
          v-model="showDeleted"
          :disabled="loading"
        />
        {{ $t('settings.system.show_deleted_shares') }}
      </label>
    </div>
  </section>
</template>

<style lang="scss" scoped>
.share-list {
  container-type: inline-size;
  --list-gutter: clamp(16px, 3cqi, 28px);

  .sp-card-footer {
    align-items: center;
    flex-wrap: wrap;
    padding: 15px var(--list-gutter);
    font-size: 13px;
  }

  .sp-check {
    color: inherit;
    font-size: inherit;
  }

  .sp-check input[type='checkbox'] {
    appearance: none;
    display: flex;
    align-items: center;
    flex-shrink: 0;
    cursor: pointer;
    width: 32px;
    height: 18px;
    padding: 3px;
    border: 0;
    border-radius: 10px;
    background: color-mix(in srgb, var(--sp-card-text) 30%, transparent);

    &::after {
      content: '';
      width: 12px;
      height: 12px;
      border-radius: 50%;
      background: var(--panel-section-background-color);
      box-shadow: 0 1px 2px rgb(0 0 0 / 20%);
      transition: transform 150ms ease;
    }

    &:checked {
      background: var(--checkbox-checked-background-color);
      &::after {
        transform: translateX(14px);
        background: var(--checkbox-checked-check-color);
      }
    }
  }
}

.shares {
  margin: 0;
  padding: 0;
  list-style: none;
}

// The widget uses the uploader's theme and only the rows scroll.
.share-list.compact {
  --sp-card-text: var(--uploader-item-text-color);
  --sp-card-line: color-mix(in srgb, var(--sp-card-text) 12%, transparent);
  --sp-card-hover: color-mix(in srgb, var(--sp-card-text) 5%, transparent);
  --sp-accent: var(--link-color);
  --sp-accent-soft: color-mix(in srgb, var(--sp-accent) 12%, transparent);
  --sp-accent-line: color-mix(in srgb, var(--sp-accent) 30%, transparent);
  --sp-focus: var(--input-border-color-focus);
  --list-gutter: 18px;
  display: flex;
  flex-direction: column;
  width: 100%;
  max-width: 680px;
  min-height: 0;
  max-height: 100%;
  overflow: hidden;
  border-radius: var(--panel-border-radius);
  background: var(--uploader-item-background-color);
  color: var(--sp-card-text);
  backdrop-filter: blur(10px);

  .shares {
    min-height: 0;
    overflow-y: auto;
    overscroll-behavior: contain;
  }

  .sp-empty {
    padding: 32px 16px;
    text-align: center;
    font-size: 14px;

    p { margin: 8px 0; }
    button {
      padding: 0;
      height: auto;
      background: none;
      color: var(--sp-accent);
      text-decoration: underline;
    }
  }

  :focus-visible {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}
</style>
