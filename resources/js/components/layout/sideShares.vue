<script setup>
import { onMounted, onUnmounted, watch } from 'vue'
import { ArrowRight } from 'lucide-vue-next'
import { emitter, store } from '../../store'
import { openSettings } from '../../composables/useSettingsNavigation'
import { useShareData } from '../../composables/useShareData'
import ShareList from '../ShareList.vue'

const { shares, loaded, failed, loadShares, applyDownloadLimit } = useShareData({ widget: true })

onMounted(() => {
  emitter.on('shareCreated', loadShares)
  emitter.on('shareUpdated', loadShares)
})

onUnmounted(() => {
  emitter.off('shareCreated', loadShares)
  emitter.off('shareUpdated', loadShares)
})

// Pick up changes made on either settings page when returning to the upload view.
watch(() => store.settingsOpen, (open) => {
  if (!open) loadShares()
})
</script>

<template>
  <aside class="side-shares" :aria-label="$t('upload_layout.side_shares.title')">
    <ShareList
      widget
      :shares="shares"
      :loading="!loaded"
      :failed="failed"
      @refresh="loadShares"
      @limit-saved="applyDownloadLimit"
    >
      <template #header>
        <header class="side-shares-header">
          <h2>{{ $t('upload_layout.side_shares.title') }}</h2>
          <button type="button" class="side-shares-all secondary" @click="openSettings('myShares')">
            {{ $t('upload_layout.side_shares.manage') }}
            <ArrowRight />
          </button>
        </header>
      </template>
    </ShareList>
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

.side-shares-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 14px 18px;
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
    margin: 0;
    width: 15px;
    height: 15px;
  }
}
</style>
