<script setup>
import { ref, onMounted, computed, watch } from 'vue'
import { FolderOpen, BarChart3, Layers, Users, Lock } from 'lucide-vue-next'
import { getSystemStats } from '../../api'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import SectionTabs from './SectionTabs.vue'
import SettingsLoading from './SettingsLoading.vue'
import { useSectionTabs } from '../../composables/useSectionTabs'
import { useSettingsNavigation } from '../../composables/useSettingsNavigation'

const { t } = useTranslate()
const toast = useToast()
const { navigateTo } = useSettingsNavigation()

const stats = ref(null)
const loading = ref(true)
const selectedDays = ref(30)
const refreshing = ref(false)

const daysOptions = computed(() => [
  { label: t.value('settings.stats.downloads.days_option', { days: 7 }), value: 7 },
  { label: t.value('settings.stats.downloads.days_option', { days: 14 }), value: 14 },
  { label: t.value('settings.stats.downloads.days_option', { days: 30 }), value: 30 },
  { label: t.value('settings.stats.downloads.days_option', { days: 60 }), value: 60 },
  { label: t.value('settings.stats.downloads.days_option', { days: 90 }), value: 90 }
])

defineEmits(['navItemClicked'])

const sectionTabs = computed(() => [
  { key: 'storage-stats', label: t.value('settings.stats.nav.storage') },
  { key: 'share-stats', label: t.value('settings.stats.nav.shares') },
  { key: 'download-stats', label: t.value('settings.stats.nav.downloads') },
  { key: 'user-stats', label: t.value('settings.stats.nav.users') }
])
// Stats read best as one page, so these tabs jump to each section
const { activeSection, selectSection } = useSectionTabs('stats', sectionTabs, { scroll: true })

onMounted(async () => {
  await loadStats()
})

watch(selectedDays, async () => {
  await loadStats()
})

const loadStats = async () => {
  try {
    loading.value = true
    stats.value = await getSystemStats(selectedDays.value)
  } catch (error) {
    toast.error(t.value('settings.stats.error_loading'))
    console.error(error)
  } finally {
    loading.value = false
    refreshing.value = false
  }
}

const refreshStats = async () => {
  refreshing.value = true
  await loadStats()
}

//define exposed methods
defineExpose({
  refreshStats
})

// Same rules as StatsController::formatBytes, for figures worked out here
const formatBytes = (bytes) => {
  const units = ['B', 'KB', 'MB', 'GB', 'TB']
  let value = Math.max(Number(bytes) || 0, 0)
  let unit = 0
  while (value >= 1024 && unit < units.length - 1) {
    value /= 1024
    unit++
  }
  return `${Math.round(value * 100) / 100} ${units[unit]}`
}

// "22.02 GB" -> { value: '22.02', unit: 'GB' }, so the unit can be drawn smaller
const splitSize = (formatted) => {
  const [value, unit = ''] = String(formatted ?? '').split(' ')
  return { value, unit }
}

const storage = computed(() => stats.value?.storage || {})
const diskUsed = computed(() => splitSize(storage.value.disk_used_formatted))
// Matches the meter: amber over 80% used, red over 95%
const diskPillClass = computed(() => {
  const used = storage.value.disk_usage_percent || 0
  if (used > 95) return 'danger'
  if (used > 80) return 'warning'
  return 'success'
})
const diskAvailablePercent = computed(() => Math.round((100 - (storage.value.disk_usage_percent || 0)) * 10) / 10)
const logical = computed(() => splitSize(storage.value.logical_formatted))
const physical = computed(() => splitSize(storage.value.physical_formatted))
const difference = computed(() => splitSize(formatBytes(storage.value.dedup_savings_bytes)))

// Share lifecycle bar: each status as a share of all three
const lifecycle = computed(() => {
  const shares = stats.value?.shares || {}
  const parts = [
    { key: 'active', count: shares.active || 0 },
    { key: 'expired', count: shares.expired || 0 },
    { key: 'deleted', count: shares.deleted || 0 }
  ]
  const sum = parts.reduce((total, part) => total + part.count, 0)
  return parts.map((part) => ({ ...part, percent: sum ? (part.count / sum) * 100 : 0 }))
})

// Downloads per day for the chart
const chartDays = computed(() => {
  if (!stats.value?.downloads?.by_day) return []
  return Object.entries(stats.value.downloads.by_day).map(([date, count]) => ({
    date,
    label: new Date(`${date}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric' }),
    count
  }))
})

const chartMax = computed(() => Math.max(1, ...chartDays.value.map((day) => day.count)))

// Four dates along the bottom: first, two in between, and today
const chartAxis = computed(() => {
  const days = chartDays.value
  if (days.length < 2) return days.map((day) => day.label)
  const last = days.length - 1
  return [0, Math.round(last / 3), Math.round((last * 2) / 3), last].map((index) => days[index].label)
})

const topUsers = computed(() => stats.value?.users?.top_users || [])
const topUserMax = computed(() => Math.max(1, ...topUsers.value.map((user) => user.shares_count)))

const initials = (name) =>
  String(name || '?')
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0].toUpperCase())
    .join('')
</script>

<template>
  <div class="container-fluid stats-page">
    <SectionTabs :model-value="activeSection" :tabs="sectionTabs" links @update:model-value="selectSection" />

    <SettingsLoading :ready="!!stats" :loading="loading" variant="cards">
      <!-- Headline figures -->
      <div class="stats-metrics">
        <div class="sp-card stats-metric">
          <div class="stats-metric-label">
            <span>{{ $t('settings.stats.tiles.active_shares') }}</span>
            <FolderOpen />
          </div>
          <strong>{{ stats.shares.active }}</strong>
          <small>{{ $t('settings.stats.tiles.active_shares_sub', { total: stats.shares.total }) }}</small>
        </div>
        <div class="sp-card stats-metric">
          <div class="stats-metric-label">
            <span>{{ $t('settings.stats.tiles.created') }}</span>
            <BarChart3 />
          </div>
          <strong>{{ stats.shares.recent_7_days }}</strong>
          <small>{{ $t('settings.stats.tiles.created_sub') }}</small>
        </div>
        <div class="sp-card stats-metric">
          <div class="stats-metric-label">
            <span>{{ $t('settings.stats.shares.total_files') }}</span>
            <Layers />
          </div>
          <strong>{{ stats.shares.total_files }}</strong>
          <small>{{ $t('settings.stats.tiles.files_sub', { average: stats.shares.avg_files_per_share }) }}</small>
        </div>
        <div class="sp-card stats-metric">
          <div class="stats-metric-label">
            <span>{{ $t('settings.stats.tiles.active_users') }}</span>
            <Users />
          </div>
          <strong>{{ stats.users.active }}</strong>
          <small>{{ $t('settings.stats.tiles.active_users_sub', { total: stats.users.total }) }}</small>
        </div>
      </div>

      <div class="stats-overview">
        <!-- Disk storage -->
        <section class="sp-card stats-card" id="storage-stats" data-section="storage-stats">
          <div class="stats-card-heading">
            <div>
              <h2>{{ $t('settings.stats.storage.card_title') }}</h2>
              <p>{{ $t('settings.stats.storage.card_description') }}</p>
            </div>
            <span class="sp-pill small" :class="diskPillClass">
              {{ $t('settings.stats.storage.available_badge', { percent: diskAvailablePercent }) }}
            </span>
          </div>

          <div class="disk-value">
            <strong>
              {{ diskUsed.value }} <span>{{ diskUsed.unit }}</span>
            </strong>
            <span>{{ $t('settings.stats.storage.used_of', { total: storage.disk_total_formatted }) }}</span>
            <b>{{ storage.disk_usage_percent }}%</b>
          </div>
          <div
            class="disk-track"
            role="meter"
            :aria-label="$t('settings.stats.storage.disk_usage')"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-valuenow="storage.disk_usage_percent"
            :aria-valuetext="`${storage.disk_used_formatted} / ${storage.disk_total_formatted}`"
          >
            <span
              :class="{ warning: storage.disk_usage_percent > 80, danger: storage.disk_usage_percent > 95 }"
              :style="{ width: `${storage.disk_usage_percent}%` }"
            ></span>
          </div>
          <div class="disk-legend">
            <span><i></i>{{ $t('settings.stats.storage.used_legend', { amount: storage.disk_used_formatted }) }}</span>
            <span>{{ $t('settings.stats.storage.free_legend', { amount: storage.disk_free_formatted }) }}</span>
          </div>

          <div class="storage-figures">
            <div>
              <span>{{ $t('settings.stats.storage.logical_label') }}</span>
              <strong>
                {{ logical.value }} <small>{{ logical.unit }}</small>
              </strong>
              <em>{{ storage.shares_usage_percent }}% {{ $t('settings.stats.storage.of_disk') }}</em>
            </div>
            <div>
              <span>{{ $t('settings.stats.storage.physical_label') }}</span>
              <strong>
                {{ physical.value }} <small>{{ physical.unit }}</small>
              </strong>
              <em>{{ storage.physical_usage_percent }}% {{ $t('settings.stats.storage.of_disk') }}</em>
            </div>
            <div>
              <span>{{ $t('settings.stats.storage.difference') }}</span>
              <strong>
                {{ difference.value }} <small>{{ difference.unit }}</small>
              </strong>
              <em>{{ $t('settings.stats.storage.dedup_savings_label') }}</em>
            </div>
          </div>

          <details class="stats-help">
            <summary>{{ $t('settings.stats.storage.help_summary') }}</summary>
            <p>{{ $t('settings.stats.help.physical_storage_description') }}</p>
            <p>{{ $t('settings.stats.help.storage_description') }}</p>
            <p>{{ $t('settings.stats.help.disk_usage_description') }}</p>
          </details>
        </section>

        <!-- Share lifecycle -->
        <section class="sp-card stats-card" id="share-stats" data-section="share-stats">
          <div class="stats-card-heading">
            <div>
              <h2>{{ $t('settings.stats.shares.lifecycle_title') }}</h2>
              <p>{{ $t('settings.stats.shares.lifecycle_description') }}</p>
            </div>
            <span class="stats-total">
              {{ stats.shares.total }} <small>{{ $t('settings.stats.shares.total_label') }}</small>
            </span>
          </div>

          <div
            class="lifecycle-bar"
            role="img"
            :aria-label="
              $t('settings.stats.shares.lifecycle_summary', {
                active: stats.shares.active,
                expired: stats.shares.expired,
                deleted: stats.shares.deleted
              })
            "
          >
            <template v-for="part in lifecycle" :key="part.key">
              <span v-if="part.count" :class="part.key" :style="{ width: `${part.percent}%` }"></span>
            </template>
          </div>

          <div class="lifecycle-row">
            <span><i class="active"></i>{{ $t('settings.stats.shares.active') }}</span>
            <strong>{{ stats.shares.active }}</strong>
          </div>
          <div class="lifecycle-row">
            <span><i class="expired"></i>{{ $t('settings.stats.shares.expired') }}</span>
            <strong>{{ stats.shares.expired }}</strong>
          </div>
          <div class="lifecycle-row">
            <span><i class="deleted"></i>{{ $t('settings.stats.shares.deleted') }}</span>
            <strong>{{ stats.shares.deleted }}</strong>
          </div>

          <div class="protected-note">
            <Lock />
            <span>
              <strong>{{ $t('settings.stats.shares.protected_count', { count: stats.shares.password_protected }) }}</strong>
              <small>{{ $t('settings.stats.shares.protected_note') }}</small>
            </span>
          </div>

          <details class="stats-help">
            <summary>{{ $t('settings.stats.shares.help_summary') }}</summary>
            <p>{{ $t('settings.stats.help.shares_description') }}</p>
            <p>{{ $t('settings.stats.help.active_vs_expired_description') }}</p>
          </details>
        </section>
      </div>

      <!-- Download activity -->
      <section class="sp-card stats-card" id="download-stats" data-section="download-stats">
        <div class="stats-card-heading">
          <div>
            <h2>{{ $t('settings.stats.downloads.title') }}</h2>
            <p>{{ $t('settings.stats.downloads.card_description') }}</p>
          </div>
          <label class="stats-period">
            <span>{{ $t('settings.stats.downloads.period') }}</span>
            <select v-model="selectedDays" class="sp-select">
              <option v-for="opt in daysOptions" :key="opt.value" :value="opt.value">
                {{ opt.label }}
              </option>
            </select>
          </label>
        </div>

        <div class="download-layout">
          <div class="download-chart-area">
            <div class="download-summary">
              <strong>{{ stats.downloads.total_in_period }}</strong>
              <span>
                {{ $t('settings.stats.downloads.download_count', { count: stats.downloads.total_in_period }) }}
                <small>{{ $t('settings.stats.downloads.in_last_days', { days: selectedDays }) }}</small>
              </span>
            </div>

            <div class="download-chart" v-if="chartDays.length">
              <div class="chart-y-label">{{ chartMax }}</div>
              <div class="daily-chart" role="img" :aria-label="$t('settings.stats.downloads.chart_title')">
                <div
                  v-for="day in chartDays"
                  :key="day.date"
                  class="day-column"
                  :title="`${day.label}: ${day.count} ${$t('settings.stats.downloads.downloads')}`"
                >
                  <span v-if="day.count" class="day-bar" :style="{ height: `${(day.count / chartMax) * 100}%` }">
                    <b v-if="chartDays.length <= 31">{{ day.count }}</b>
                  </span>
                </div>
              </div>
              <div class="chart-axis">
                <span v-for="(label, index) in chartAxis" :key="index">{{ label }}</span>
              </div>
            </div>
          </div>

          <div class="download-aside">
            <div>
              <span>{{ $t('settings.stats.downloads.all_time') }}</span>
              <strong>{{ stats.downloads.all_time }}</strong>
            </div>
            <div>
              <span>{{ $t('settings.stats.downloads.unique_downloaders') }}</span>
              <strong>{{ stats.downloads.unique_downloaders }}</strong>
              <small>{{ $t('settings.stats.help.unique_downloaders_description') }}</small>
            </div>
            <div class="most-downloaded" v-if="stats.downloads.top_shares?.length">
              <span>{{ $t('settings.stats.downloads.top_shares') }}</span>
              <ol>
                <li v-for="share in stats.downloads.top_shares" :key="share.id">
                  <FolderOpen />
                  <span>
                    <strong>{{ share.name || share.long_id }}</strong>
                    <small>{{ $t('settings.stats.downloads.download_total', { count: share.download_count }) }}</small>
                  </span>
                </li>
              </ol>
            </div>
          </div>
        </div>

        <details class="stats-help">
          <summary>{{ $t('settings.stats.downloads.help_summary') }}</summary>
          <p>{{ $t('settings.stats.help.downloads_description') }}</p>
        </details>
      </section>

      <!-- Users -->
      <section class="sp-card stats-card" id="user-stats" data-section="user-stats">
        <div class="stats-card-heading">
          <div>
            <h2>{{ $t('settings.stats.users.card_title') }}</h2>
            <p>{{ $t('settings.stats.users.card_description') }}</p>
          </div>
          <button type="button" class="sp-link-button" @click="navigateTo('users')">
            {{ $t('settings.stats.users.manage') }}
          </button>
        </div>

        <div class="users-layout">
          <div class="user-figures">
            <div>
              <span>{{ $t('settings.stats.users.total_users') }}</span>
              <strong>{{ stats.users.total }}</strong>
            </div>
            <div>
              <span>{{ $t('settings.stats.users.active') }}</span>
              <strong>{{ stats.users.active }}</strong>
            </div>
            <div>
              <span>{{ $t('settings.stats.users.admins') }}</span>
              <strong>{{ stats.users.admins }}</strong>
            </div>
            <div>
              <span>{{ $t('settings.stats.users.guests') }}</span>
              <strong>{{ stats.users.guests }}</strong>
            </div>
            <div>
              <span>{{ $t('settings.stats.users.with_shares') }}</span>
              <strong>{{ stats.users.with_shares }}</strong>
            </div>
          </div>

          <div class="ranked-users" v-if="topUsers.length">
            <h3>
              {{ $t('settings.stats.users.top_users') }}
              <span>{{ $t('settings.stats.users.by_share_count') }}</span>
            </h3>
            <div v-for="user in topUsers" :key="user.id" class="ranked-user" :title="user.email">
              <span class="avatar">{{ initials(user.name) }}</span>
              <strong>{{ user.name }}</strong>
              <span class="user-bar"><i :style="{ width: `${(user.shares_count / topUserMax) * 100}%` }"></i></span>
              <b>{{ $t('settings.stats.users.share_count', { count: user.shares_count }) }}</b>
            </div>
          </div>
        </div>

        <details class="stats-help">
          <summary>{{ $t('settings.stats.users.help_summary') }}</summary>
          <p>{{ $t('settings.stats.help.users_description') }}</p>
          <p>{{ $t('settings.stats.help.guest_users_description') }}</p>
        </details>
      </section>
    </SettingsLoading>
  </div>
</template>

<style lang="scss" scoped>
// Colours all come from the theme (see styles/_settings.scss for the --sp-*
// values). Theme backgrounds can be gradients, so they're only ever used
// through the cards' own `background`, never mixed here.
.stats-page {
  container-type: inline-size;
}

// Headline figures
.stats-metrics {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 16px;
  margin-bottom: 24px;
}

.stats-metrics > .sp-card.stats-metric {
  // Cards in a grid don't need the stacking gap other settings cards get
  margin: 0;
}

.stats-metric {
  padding: 22px 24px;
  display: flex;
  flex-direction: column;

  strong {
    font-size: 30px;
    font-weight: 600;
    line-height: 1.1;
    margin: 14px 0 10px;
  }

  small {
    font-size: 12px;
    color: var(--sp-card-muted);
  }
}

.stats-metric-label {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  font-size: 13px;
  color: var(--sp-card-muted);

  svg {
    width: 17px;
    height: 17px;
    flex-shrink: 0;
    opacity: 0.7;
  }
}

// Cards
.stats-overview {
  display: grid;
  grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr);
  gap: 24px;
  margin-bottom: 24px;
}

.stats-card {
  padding: 26px 28px;

  & + & {
    margin-top: 24px;
  }

  .stats-overview > &.sp-card + &.sp-card {
    margin-top: 0;
  }
}

.stats-card-heading {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  margin-bottom: 24px;

  h2 {
    font-size: 17px;
    font-weight: 600;
    margin: 0 0 6px;
  }

  p {
    font-size: 13px;
    color: var(--sp-card-muted);
    margin: 0;
  }

  .sp-pill {
    flex-shrink: 0;
  }

  .sp-link-button {
    flex-shrink: 0;
    font-size: 13px;
  }
}

.stats-help {
  border-top: 1px solid var(--sp-card-line);
  margin-top: 22px;
  padding-top: 14px;

  summary {
    cursor: pointer;
    font-size: 12px;
    color: var(--sp-accent);
    width: fit-content;
  }

  p {
    font-size: 13px;
    line-height: 1.6;
    color: var(--sp-card-muted);
    margin: 10px 0 0;
  }
}

// Disk storage
.disk-value {
  display: flex;
  align-items: baseline;
  gap: 10px;
  flex-wrap: wrap;

  strong {
    font-size: 32px;
    font-weight: 600;
    line-height: 1;

    span {
      font-size: 17px;
      font-weight: 500;
      color: var(--sp-card-muted);
    }
  }

  > span {
    font-size: 13px;
    color: var(--sp-card-muted);
  }

  b {
    margin-left: auto;
    font-size: 15px;
    font-weight: 600;
    color: var(--sp-accent);
  }
}

.disk-track {
  height: 8px;
  border-radius: 8px;
  background: var(--sp-accent-soft);
  margin: 18px 0 10px;
  overflow: hidden;

  span {
    display: block;
    height: 100%;
    min-width: 4px;
    border-radius: inherit;
    background: var(--sp-accent);

    &.warning {
      background: var(--color-warning);
    }

    &.danger {
      background: var(--color-danger);
    }
  }
}

.disk-legend {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  font-size: 12px;
  color: var(--sp-card-muted);

  i {
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 2px;
    background: var(--sp-accent);
    margin-right: 7px;
  }
}

.storage-figures {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
  border-top: 1px solid var(--sp-card-line);
  margin-top: 26px;
  padding-top: 20px;

  span {
    display: block;
    font-size: 12px;
    color: var(--sp-card-muted);
    margin-bottom: 8px;
  }

  strong {
    font-size: 22px;
    font-weight: 600;
    color: var(--sp-accent);

    small {
      font-size: 11px;
      font-weight: 500;
      color: var(--sp-card-muted);
    }
  }

  em {
    display: block;
    font-style: normal;
    font-size: 11px;
    color: var(--sp-card-muted);
    margin-top: 4px;
  }
}

// Share lifecycle
.stats-total {
  font-size: 24px;
  font-weight: 600;
  color: var(--sp-accent);
  white-space: nowrap;

  small {
    font-size: 11px;
    font-weight: 400;
    color: var(--sp-card-muted);
  }
}

.lifecycle-bar {
  display: flex;
  gap: 3px;
  height: 9px;
  border-radius: 9px;
  overflow: hidden;
  margin: 8px 0 14px;
  background: var(--sp-card-line);
}

// The same three colours mark the bar and the key beside each count
.lifecycle-bar span,
.lifecycle-row i {
  &.active {
    background: var(--sp-accent);
  }

  &.expired {
    background: var(--color-warning);
  }

  &.deleted {
    background: color-mix(in srgb, var(--sp-card-text) 22%, transparent);
  }
}

.lifecycle-row {
  display: flex;
  justify-content: space-between;
  align-items: center;
  padding: 9px 0;
  font-size: 14px;
  color: var(--sp-card-muted);

  i {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 2px;
    margin-right: 10px;
  }

  strong {
    font-weight: 600;
    color: var(--sp-card-text);
  }
}

.protected-note {
  display: flex;
  gap: 12px;
  align-items: flex-start;
  border-top: 1px solid var(--sp-card-line);
  margin-top: 16px;
  padding-top: 18px;

  svg {
    width: 16px;
    height: 16px;
    flex-shrink: 0;
    margin-top: 2px;
    color: var(--sp-card-muted);
  }

  strong {
    display: block;
    font-size: 13px;
    font-weight: 600;
    color: var(--sp-accent);
  }

  small {
    font-size: 12px;
    color: var(--sp-card-muted);
  }
}

// Download activity
.stats-period {
  display: flex;
  align-items: center;
  gap: 10px;
  font-size: 13px;
  color: var(--sp-card-muted);
  margin: 0;

  select {
    min-width: 130px;
  }
}

.download-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 260px;
  gap: 32px;
}

.download-summary {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 18px;

  strong {
    font-size: 34px;
    font-weight: 600;
    line-height: 1;
  }

  span {
    font-size: 14px;
    color: var(--sp-accent);
    line-height: 1.3;
  }

  small {
    display: block;
    font-size: 12px;
    color: var(--sp-card-muted);
  }
}

.download-chart {
  position: relative;
  padding-left: 24px;
}

.chart-y-label {
  position: absolute;
  left: 0;
  top: -6px;
  font-size: 11px;
  color: var(--sp-card-muted);
}

.daily-chart {
  height: 140px;
  display: flex;
  align-items: flex-end;
  gap: 3px;
  border-top: 1px dashed var(--sp-card-line);
  border-bottom: 1px solid var(--sp-card-line);
}

.day-column {
  flex: 1 1 0;
  min-width: 0;
  height: 100%;
  display: flex;
  align-items: flex-end;
  justify-content: center;
}

.day-bar {
  position: relative;
  width: 100%;
  max-width: 22px;
  min-height: 3px;
  border-radius: 3px 3px 0 0;
  background: var(--sp-accent);

  b {
    position: absolute;
    bottom: 100%;
    left: 50%;
    transform: translateX(-50%);
    padding-bottom: 4px;
    font-size: 11px;
    font-weight: 500;
    color: var(--sp-card-muted);
  }
}

.chart-axis {
  display: flex;
  justify-content: space-between;
  font-size: 11px;
  color: var(--sp-card-muted);
  margin-top: 10px;
}

.download-aside {
  border-left: 1px solid var(--sp-card-line);
  padding-left: 28px;
  display: flex;
  flex-direction: column;
  gap: 20px;

  > div > span {
    display: block;
    font-size: 12px;
    color: var(--sp-card-muted);
    margin-bottom: 6px;
  }

  > div > strong {
    font-size: 22px;
    font-weight: 600;
  }

  > div > small {
    display: block;
    font-size: 11px;
    color: var(--sp-card-muted);
    margin-top: 4px;
  }
}

.most-downloaded {
  border-top: 1px solid var(--sp-card-line);
  padding-top: 18px;

  ol {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 10px;
  }

  li {
    display: flex;
    gap: 10px;
    align-items: flex-start;

    svg {
      width: 15px;
      height: 15px;
      flex-shrink: 0;
      margin-top: 2px;
      color: var(--sp-card-muted);
    }

    strong {
      display: block;
      font-size: 13px;
      font-weight: 500;
      color: var(--sp-accent);
      overflow-wrap: anywhere;
    }

    small {
      font-size: 11px;
      color: var(--sp-card-muted);
    }
  }
}

// Users
.users-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 36px;
}

.user-figures {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
  gap: 18px 12px;
  align-content: start;

  span {
    display: block;
    font-size: 12px;
    color: var(--sp-card-muted);
    margin-bottom: 8px;
  }

  strong {
    font-size: 24px;
    font-weight: 600;
    color: var(--sp-accent);
  }
}

.ranked-users {
  h3 {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    font-size: 13px;
    font-weight: 600;
    margin: 0 0 14px;

    span {
      font-size: 11px;
      font-weight: 400;
      color: var(--sp-card-muted);
    }
  }
}

.ranked-user {
  display: grid;
  // A fixed name column keeps every bar starting at the same point
  grid-template-columns: 30px minmax(0, 130px) minmax(40px, 1fr) auto;
  align-items: center;
  gap: 12px;
  padding: 7px 0;
  font-size: 13px;

  .avatar {
    width: 30px;
    height: 30px;
    border-radius: 50%;
    display: grid;
    place-items: center;
    font-size: 11px;
    font-weight: 600;
    background: var(--sp-accent-soft);
    color: var(--sp-accent);
  }

  strong {
    font-weight: 500;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  b {
    font-size: 12px;
    font-weight: 400;
    color: var(--sp-card-muted);
    white-space: nowrap;
  }
}

.user-bar {
  height: 5px;
  border-radius: 5px;
  background: var(--sp-accent-soft);
  overflow: hidden;

  i {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--sp-accent);
  }
}

// Narrower widths, measured on the stats page itself
@container (max-width: 1050px) {
  .stats-overview {
    grid-template-columns: minmax(0, 1fr);
  }
}

@container (max-width: 820px) {
  .stats-metrics {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .download-layout,
  .users-layout {
    grid-template-columns: minmax(0, 1fr);
  }

  .download-aside {
    border-left: 0;
    padding-left: 0;
    border-top: 1px solid var(--sp-card-line);
    padding-top: 20px;
  }
}

@container (max-width: 520px) {
  .stats-card {
    padding: 20px;
  }

  .stats-card-heading {
    flex-wrap: wrap;
  }

  .storage-figures {
    grid-template-columns: minmax(0, 1fr);
  }

  .stats-metric strong {
    font-size: 26px;
  }
}
</style>
