<script setup>
import { formatLocale } from '../../lib/languages'
import { computed, ref, watch } from 'vue'
import { CalendarClock, CircleAlert, Database, Download, FileClock, Loader2, Trash2 } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { createBackup, deleteBackup, downloadBackup, getBackups } from '../../api'
import { useBusy } from '../../composables/useBusy'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import { niceFileSize } from '../../utils'
import BusyButton from '../busyButton.vue'
import SettingsGroup from './SettingsGroup.vue'

const props = defineProps({ active: Boolean })
const { t } = useTranslate()
const text = (key, args) => t.value(`settings.system.backups.${key}`, args)
const toast = useToast()
const dialog = useConfirmDialog()
const backups = ref([])
const failed = ref(false)
const { busy: loading, run: runRefresh } = useBusy()
const { busy: creating, run: runCreate } = useBusy()
const deleting = ref(null)
const downloading = ref(null)
const busy = computed(() => loading.value || creating.value || !!deleting.value)
const totalSize = computed(() => niceFileSize(backups.value.reduce((sum, item) => sum + item.size, 0)).replace(/[.,]00(?=\s)/, ''))

// The timestamp is unambiguous across time zones. Keep seconds so backups
// created within the same minute are distinguishable in the confirmation.
const dateFormat = computed(() => new Intl.DateTimeFormat(formatLocale.value, { dateStyle: 'medium' }))
const timeFormat = computed(() => new Intl.DateTimeFormat(formatLocale.value, { timeStyle: 'medium' }))
const rows = computed(() => backups.value.map((backup) => {
  const created = new Date(backup.created_at_timestamp * 1000)
  return {
    ...backup,
    datetime: created.toISOString(),
    date: dateFormat.value.format(created),
    time: timeFormat.value.format(created)
  }
}))

const loadBackups = async () => {
  try {
    backups.value = (await getBackups()).backups
    failed.value = false
  } catch {
    failed.value = true
  }
}

const refresh = () => {
  if (!busy.value) return runRefresh(loadBackups)
}

const create = () => {
  if (busy.value) return
  return runCreate(async () => {
    try {
      const { backup } = await createBackup()
      backups.value.unshift(backup)
      toast.success(text('create_success'))
      if (failed.value) await loadBackups()
    } catch {
      toast.error(text('create_failed'))
    }
  })
}

const download = async (filename) => {
  if (downloading.value || deleting.value === filename) return
  downloading.value = filename
  try {
    await downloadBackup(filename)
    toast.success(text('download_success'))
  } catch {
    toast.error(text('download_failed'))
  } finally {
    downloading.value = null
  }
}

const remove = async ({ filename, date, time }) => {
  if (busy.value || downloading.value === filename) return
  const confirmed = await dialog.show({
    title: text('delete_title'),
    message: text('delete_confirmation', { date, time }),
    okText: text('delete'),
    cancelText: t.value('settings.cancel')
  })
  if (!confirmed) return
  deleting.value = filename
  try {
    await deleteBackup(filename)
    backups.value = backups.value.filter(item => item.filename !== filename)
    toast.success(text('delete_success'))
  } catch {
    toast.error(text('delete_failed'))
  } finally {
    deleting.value = null
  }
}

// Scheduled backups can change while the admin is on another tab.
watch(() => props.active, active => { if (active) refresh() }, { immediate: true })
defineExpose({ refresh, create, loading, creating, busy })
</script>

<template>
  <SettingsGroup id="backups" :icon="Database" :title="text('title')">
    <template #help>
      <p>{{ text('description') }}</p>
      <p>{{ text('auto_backup_description') }}</p>
    </template>

    <div v-if="failed" class="sp-empty" role="alert">
      <CircleAlert aria-hidden="true" />
      {{ text('load_failed') }}
      <button type="button" class="sp-link-button" :disabled="busy" @click="refresh">{{ text('refresh') }}</button>
    </div>

    <ul v-if="rows.length" class="backup-list" :aria-busy="busy">
      <li v-for="(backup, index) in rows" :key="backup.filename">
        <span class="sp-file-icon" aria-hidden="true"><FileClock /></span>
        <div class="backup-info" :title="backup.filename">
          <div class="backup-date">
            <time :datetime="backup.datetime">{{ backup.date }}</time>
            <span v-if="index === 0" class="sp-pill accent">{{ text('latest') }}</span>
          </div>
          <div class="backup-meta">{{ backup.time }} · {{ niceFileSize(backup.size) }}</div>
        </div>
        <div class="backup-actions">
          <BusyButton
            type="button" class="secondary download" :busy="downloading === backup.filename"
            :aria-label="`${text('download')} · ${backup.date} ${backup.time}`" :title="text('download')"
            :disabled="!!downloading || deleting === backup.filename" @click="download(backup.filename)"
          >
            <template #icon><Download aria-hidden="true" /></template>
            {{ text('download') }}
          </BusyButton>
          <button
            type="button" class="sp-icon-button remove" :title="text('delete')" aria-haspopup="dialog"
            :aria-label="`${text('delete')} · ${backup.date} ${backup.time}`"
            :disabled="busy || downloading === backup.filename" @click="remove(backup)"
          >
            <Loader2 v-if="deleting === backup.filename" class="backup-refreshing" aria-hidden="true" />
            <Trash2 v-else aria-hidden="true" />
          </button>
        </div>
      </li>
    </ul>
    <div v-else-if="!failed" class="sp-empty" role="status">
      <span v-if="loading" class="sp-loading-spinner" aria-hidden="true"></span>
      <FileClock v-else aria-hidden="true" />
      {{ text(loading ? 'loading' : 'no_backups') }}
    </div>

    <div v-if="!failed && (rows.length || !loading)" class="sp-card-footer">
      <span role="status">{{ text('count', { count: rows.length }) }}<template v-if="rows.length"> · {{ totalSize }}</template></span>
      <span class="schedule"><CalendarClock aria-hidden="true" />{{ text('schedule') }}</span>
    </div>
  </SettingsGroup>
</template>

<style scoped lang="scss">
.backup-list {
  list-style: none;
  margin: 0;
  padding: 0;

  li {
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 18px var(--group-pad);
    & + li { border-top: 1px solid var(--sp-card-line); }
    &:hover { background: var(--sp-card-hover); }
  }
}

.backup-info { min-width: 0; }
.backup-date {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px 10px;
  font-size: 16px;
  font-weight: 600;
}

.backup-meta, .sp-card-footer {
  color: color-mix(in srgb, var(--sp-card-text) 70%, transparent);
  font-size: 13px;
}
.backup-meta { margin-top: 4px; font-variant-numeric: tabular-nums; }

.backup-actions {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-left: auto;
  .download {
    margin: 0;
    height: 38px;
    font-size: 14px;
    font-weight: 500;
    padding: 0 14px;
    border-radius: 9px;
    gap: 8px;
    :deep(svg) { margin: 0; width: 16px; height: 16px; }
  }
  .remove {
    width: 38px;
    height: 38px;
    svg { margin: 0; }
    &:focus-visible { outline: 2px solid var(--sp-focus); outline-offset: 2px; }
    &:enabled:is(:hover, :focus-visible) {
      color: var(--color-danger);
      background: color-mix(in srgb, var(--color-danger) 9%, transparent);
    }
  }
}

.sp-card-footer {
  align-items: center;
  flex-wrap: wrap;
  padding-inline: var(--group-pad);
  gap: 8px;
}
.schedule {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  svg { width: 15px; height: 15px; }
}

@container settings-group (max-width: 560px) {
  .backup-list li { gap: 10px; padding-block: 15px; }
  .backup-actions {
    gap: 4px;
    .download {
      width: 38px;
      padding: 0;
      :deep(span) { display: none; }
    }
  }
}

@container settings-group (max-width: 340px) {
  .backup-list .sp-file-icon { display: none; }
}
</style>
