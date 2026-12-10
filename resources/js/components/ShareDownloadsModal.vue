<script setup>
import { ref, onMounted, onUnmounted } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { X, History } from 'lucide-vue-next'
import { getShareDownloads } from '../api'

const props = defineProps({
  share: { type: Object, required: true }
})
const emit = defineEmits(['close'])

const { t } = useTranslate()
const downloads = ref([])
const total = ref(0)
const ipVisible = ref(false)
const loading = ref(true)
const error = ref(null)

const closeButton = ref(null)
const onKeydown = (event) => {
  if (event.key === 'Escape') emit('close')
}

onMounted(async () => {
  window.addEventListener('keydown', onKeydown)
  closeButton.value?.focus()
  try {
    const data = await getShareDownloads(props.share.id)
    downloads.value = data.downloads
    total.value = data.total
    ipVisible.value = data.ip_visible
  } catch (e) {
    error.value = t.value('settings.shareDownloads.error_loading')
  } finally {
    loading.value = false
  }
})

onUnmounted(() => window.removeEventListener('keydown', onKeydown))

const when = (date) => new Date(date).toLocaleString()

// Names kept for a download of some of the files; none means every file.
const filesOf = (download) => {
  if (download.files === null) {
    return t.value('settings.shareDownloads.all_files', { count: download.file_count })
  }
  const more = download.file_count - download.files.length
  return download.files.join(', ') + (more > 0 ? ' ' + t.value('settings.shareDownloads.and_more', { count: more }) : '')
}
</script>

<template>
  <div class="modal-backdrop" @click.self="emit('close')">
    <div class="modal-box" role="dialog" aria-modal="true" :aria-label="$t('settings.shareDownloads.title')">
      <div class="modal-header">
        <History />
        <h3>{{ $t('settings.shareDownloads.title') }} · {{ share.name }}</h3>
        <button ref="closeButton" class="close-btn" @click="emit('close')" :aria-label="$t('settings.shareDownloads.close')"><X /></button>
      </div>

      <p v-if="loading" class="state">{{ $t('settings.shareDownloads.loading') }}</p>
      <p v-else-if="error" class="state error-msg">{{ error }}</p>
      <p v-else-if="downloads.length === 0" class="state">{{ $t('settings.shareDownloads.empty') }}</p>
      <template v-else>
        <div class="log-scroll">
          <table class="log">
            <thead>
              <tr>
                <th>{{ $t('settings.shareDownloads.when') }}</th>
                <th>{{ ipVisible ? $t('settings.shareDownloads.from') : $t('settings.shareDownloads.browser') }}</th>
                <th>{{ $t('settings.shareDownloads.files') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="download in downloads" :key="download.id">
                <td class="nowrap">{{ when(download.created_at) }}</td>
                <td>
                  <span v-if="ipVisible" class="nowrap">{{ download.ip_address }}</span>
                  <small :title="download.user_agent">{{ download.user_agent }}</small>
                </td>
                <td class="files">{{ download.file_count === null ? '—' : filesOf(download) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-if="total > downloads.length" class="footnote">
          {{ $t('settings.shareDownloads.latest', { shown: downloads.length, total }) }}
        </p>
      </template>

      <div class="modal-footer">
        <button class="secondary" @click="emit('close')">{{ $t('settings.shareDownloads.close') }}</button>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.modal-backdrop {
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.5);
  display: flex;
  align-items: center;
  justify-content: center;
  z-index: 1000;
}

.modal-box {
  background: var(--panel-section-background-color);
  border-radius: 10px;
  padding: 24px;
  width: min(760px, calc(100vw - 32px));
  max-height: calc(100vh - 32px);
  display: flex;
  flex-direction: column;
  box-shadow: 0 8px 32px rgba(0, 0, 0, 0.3);
}

.modal-header {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 16px;

  svg { width: 1.2rem; height: 1.2rem; flex-shrink: 0; color: var(--panel-section-text-color); }
  h3 { flex: 1; min-width: 0; margin: 0; font-size: 1.1rem; color: var(--panel-section-text-color); overflow-wrap: anywhere; }

  .close-btn {
    background: none; border: none; padding: 4px; cursor: pointer;
    display: flex; align-items: center; color: var(--panel-section-text-color); opacity: 0.6;
    &:hover { opacity: 1; }
    svg { width: 1rem; height: 1rem; }
  }
}

.state {
  color: var(--panel-section-text-color);
  opacity: 0.7;
  margin: 8px 0 16px;
}

.error-msg {
  opacity: 1;
  color: #dc3545;
}

.log-scroll {
  min-height: 0;
  overflow: auto;
  border: 1px solid rgba(128, 128, 128, 0.25);
  border-radius: 6px;
}

.log {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.85rem;
  color: var(--panel-section-text-color);

  th, td { padding: 8px 12px; text-align: left; vertical-align: top; }
  th { position: sticky; top: 0; background: var(--panel-section-background-color-alt); font-weight: 600; }
  tbody tr + tr td { border-top: 1px solid rgba(128, 128, 128, 0.15); }
  small { display: block; max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; opacity: 0.6; }
  .nowrap { white-space: nowrap; }
  .files { overflow-wrap: anywhere; }
}

.footnote {
  margin: 8px 0 0;
  font-size: 0.8rem;
  color: var(--panel-section-text-color);
  opacity: 0.7;
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}
</style>
