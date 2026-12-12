<script setup>
// My Shares, shown in the empty space beside the upload panel when the
// layout isn't centred and the admin or user has switched it on.
import { ref, computed, onMounted, onUnmounted, watch } from 'vue'
import { Copy, ExternalLink, Lock, Search, ArrowRight } from 'lucide-vue-next'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { getMyShares } from '../../api'
import { emitter, store } from '../../store'
import { niceFileSize, niceDate, niceNumber } from '../../utils'
import { openSettings } from '../../composables/useSettingsNavigation'

const { t } = useTranslate()
const toast = useToast()

const shares = ref([])
const loaded = ref(false)
const failed = ref(false)
const search = ref('')
const filter = ref('active')

const loadShares = async () => {
  try {
    shares.value = await getMyShares(false)
    failed.value = false
  } catch (error) {
    console.error('[sideShares] could not load shares', error)
    failed.value = true
  } finally {
    loaded.value = true
  }
}

const isLive = (share) => !share.expired && !share.deleted && share.status !== 'pending_deletion'

const counts = computed(() => {
  const listed = shares.value.filter((share) => !share.deleted && share.status !== 'pending_deletion')
  const active = listed.filter(isLive).length
  return { active, expired: listed.length - active }
})

const visibleShares = computed(() => {
  const query = search.value.trim().toLowerCase()
  return shares.value.filter((share) => {
    if (share.deleted || share.status === 'pending_deletion') return false
    if (filter.value === 'active' && !isLive(share)) return false
    if (filter.value === 'expired' && isLive(share)) return false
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

const shareTitle = (share) => {
  if (share.name) return share.name
  const files = share.files || []
  if (files.length === 1) return files[0].name
  return share.long_id
}

const shareUrl = (share) => `${window.location.origin}/shares/${share.long_id}`

const copyLink = async (share) => {
  try {
    await navigator.clipboard.writeText(shareUrl(share))
    toast.success(t.value('settings.myShares.link_copied', 'Link copied'))
  } catch {
    toast.error(t.value('settings.myShares.link_copy_failed', 'Could not copy the link'))
  }
}

const expiryLabel = (share) => {
  if (!isLive(share)) {
    return t.value('upload_layout.side_shares.expired_on', { date: niceDate(share.expires_at) })
  }
  if (!share.expires_at) return t.value('share.never', 'Never')
  return t.value('upload_layout.side_shares.expires_on', { date: niceDate(share.expires_at) })
}

const openAll = () => openSettings('myShares')

onMounted(() => {
  loadShares()
  emitter.on('shareCreated', loadShares)
  emitter.on('shareUpdated', loadShares)
})

onUnmounted(() => {
  emitter.off('shareCreated', loadShares)
  emitter.off('shareUpdated', loadShares)
})

// Shares may have been expired, extended or deleted in settings
watch(
  () => store.settingsOpen,
  (open) => {
    if (!open) loadShares()
  }
)
</script>

<template>
  <aside class="side-shares" :aria-label="$t('upload_layout.side_shares.title')">
    <div class="side-shares-card">
      <header class="side-shares-header">
        <h2>{{ $t('upload_layout.side_shares.title') }}</h2>
        <button type="button" class="side-shares-all secondary" @click="openAll">
          {{ $t('upload_layout.side_shares.manage') }}
          <ArrowRight />
        </button>
      </header>

      <div class="side-shares-tools" v-if="loaded && !failed && counts.active + counts.expired > 0">
        <div class="side-shares-filter" role="tablist">
          <button
            type="button"
            role="tab"
            :aria-selected="filter === 'active'"
            :class="{ active: filter === 'active' }"
            @click="filter = 'active'"
          >
            {{ $t('upload_layout.side_shares.active') }}
            <span class="count">{{ counts.active }}</span>
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="filter === 'expired'"
            :class="{ active: filter === 'expired' }"
            @click="filter = 'expired'"
          >
            {{ $t('upload_layout.side_shares.expired') }}
            <span class="count">{{ counts.expired }}</span>
          </button>
        </div>
        <label class="side-shares-search">
          <Search aria-hidden="true" />
          <input
            type="search"
            v-model="search"
            :placeholder="$t('settings.myShares.search', 'Search shares…')"
            :aria-label="$t('settings.myShares.search', 'Search shares…')"
          />
        </label>
      </div>

      <div class="side-shares-body">
        <p class="side-shares-empty" v-if="!loaded">{{ $t('upload_layout.side_shares.loading') }}</p>
        <p class="side-shares-empty" v-else-if="failed">{{ $t('upload_layout.side_shares.load_failed') }}</p>
        <p class="side-shares-empty" v-else-if="counts.active + counts.expired === 0">
          {{ $t('upload_layout.side_shares.none') }}
        </p>
        <p class="side-shares-empty" v-else-if="visibleShares.length === 0">
          {{ $t('upload_layout.side_shares.no_match') }}
        </p>

        <ul class="side-shares-list" v-else>
          <li v-for="share in visibleShares" :key="share.id" :class="{ expired: !isLive(share) }">
            <div class="side-share-main">
              <div class="side-share-title">
                <span class="name" :title="shareTitle(share)">{{ shareTitle(share) }}</span>
                <Lock
                  v-if="share.password_protected"
                  class="lock"
                  :aria-label="$t('upload_layout.side_shares.password')"
                />
              </div>
              <div class="side-share-meta">
                <span>{{ $t('share.files.count', { count: (share.files || []).length, value: (share.files || []).length }) }}</span>
                <span>{{ niceFileSize(shareSize(share)) }}</span>
                <span>{{ $t('upload_layout.side_shares.downloads', { count: share.download_count || 0, value: niceNumber(share.download_count || 0) }) }}</span>
              </div>
              <div class="side-share-expiry">{{ expiryLabel(share) }}</div>
            </div>
            <div class="side-share-actions">
              <button
                type="button"
                class="secondary icon-only"
                :title="$t('settings.myShares.copy_link', 'Copy link')"
                :aria-label="$t('settings.myShares.copy_link', 'Copy link')"
                @click="copyLink(share)"
                :disabled="!isLive(share)"
              >
                <Copy />
              </button>
              <a
                class="side-share-open"
                :href="shareUrl(share)"
                target="_blank"
                rel="noopener"
                :title="$t('upload_layout.side_shares.open')"
                :aria-label="$t('upload_layout.side_shares.open')"
              >
                <ExternalLink />
              </a>
            </div>
          </li>
        </ul>
      </div>
    </div>
  </aside>
</template>

<style scoped lang="scss">
.side-shares {
  display: none;
  flex: 1 1 auto;
  min-width: 0;
  min-height: 0;
  justify-content: center;
  align-items: flex-start;

  // Only when there's room for it beside a 500px panel
  @media (min-width: 1100px) {
    display: flex;
  }
}

.side-shares-card {
  display: flex;
  flex-direction: column;
  width: 100%;
  max-width: 680px;
  max-height: 100%;
  min-height: 0;
  background: var(--uploader-background-color);
  color: var(--uploader-text-color);
  backdrop-filter: blur(10px);
  border-radius: var(--panel-border-radius);
  overflow: hidden;
}

.side-shares-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 16px 16px 12px 20px;
  background: var(--uploader-header-background-color);
  color: var(--uploader-header-text-color);

  h2 {
    margin: 0;
    font-size: 1.15rem;
    font-weight: 600;
  }
}

.side-shares-all {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  width: auto;
  height: 34px;
  padding: 0 12px;
  font-size: 0.85rem;
  white-space: nowrap;

  svg {
    width: 15px;
    height: 15px;
  }
}

.side-shares-tools {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 16px;
  border-bottom: 1px solid color-mix(in srgb, var(--uploader-text-color), transparent 90%);
}

.side-shares-filter {
  display: inline-flex;
  gap: 4px;
  flex-shrink: 0;

  button {
    width: auto;
    height: 30px;
    padding: 0 10px;
    font-size: 0.8rem;
    background: transparent;
    color: var(--uploader-text-color);
    border-radius: calc(var(--button-border-radius) * 0.7);

    &:hover {
      background: var(--uploader-item-background-color);
      color: var(--uploader-item-text-color);
    }

    &.active {
      background: var(--primary-button-background-color);
      color: var(--primary-button-text-color);
    }

    .count {
      margin-left: 4px;
      opacity: 0.7;
      font-variant-numeric: tabular-nums;
    }
  }
}

.side-shares-search {
  display: flex;
  align-items: center;
  gap: 6px;
  flex: 1 1 auto;
  min-width: 0;
  margin: 0;
  padding: 0 10px;
  height: 30px;
  background: var(--uploader-item-background-color);
  color: var(--uploader-item-text-color);
  border-radius: calc(var(--button-border-radius) * 0.7);

  svg {
    width: 14px;
    height: 14px;
    flex-shrink: 0;
    opacity: 0.6;
  }

  input {
    flex: 1 1 auto;
    min-width: 0;
    height: 100%;
    // The global input style adds a bottom margin, which pushes the text up
    margin: 0;
    padding: 0;
    border: none;
    background: transparent;
    color: inherit;
    font-size: 0.85rem;
    outline: none;
    box-shadow: none;
  }
}

.side-shares-body {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  padding: 10px;
}

.side-shares-empty {
  margin: 0;
  padding: 30px 10px;
  text-align: center;
  font-size: 0.9rem;
  opacity: 0.7;
}

.side-shares-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 3px;

  li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 8px 8px 12px;
    background: var(--uploader-item-background-color);
    color: var(--uploader-item-text-color);
    border-radius: var(--panel-border-radius);

    &.expired {
      opacity: 0.6;
    }
  }
}

.side-share-main {
  flex: 1 1 auto;
  min-width: 0;
}

.side-share-title {
  display: flex;
  align-items: center;
  gap: 6px;

  .name {
    font-weight: 500;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .lock {
    width: 13px;
    height: 13px;
    flex-shrink: 0;
    opacity: 0.7;
  }
}

.side-share-meta,
.side-share-expiry {
  font-size: 0.78rem;
  opacity: 0.75;
}

.side-share-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 0 10px;
}

.side-share-actions {
  display: flex;
  gap: 4px;
  flex-shrink: 0;

  button,
  .side-share-open {
    width: 36px;
    height: 36px;
    padding: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: calc(var(--button-border-radius) * 0.7);

    svg {
      width: 16px;
      height: 16px;
    }
  }

  .side-share-open {
    background: var(--secondary-button-background-color);
    color: var(--secondary-button-text-color);

    &:hover {
      background: var(--secondary-button-background-color-hover);
      color: var(--secondary-button-text-color-hover);
    }
  }
}
</style>
