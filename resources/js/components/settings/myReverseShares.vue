<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { ArrowLeftRight, SquareArrowOutUpRight, Ban, Inbox, Search } from 'lucide-vue-next'
import { getReverseShareInvites, revokeReverseShareInvite } from '../../api'
import { niceDate, niceFileSize } from '../../utils'
import { emitter } from '../../store'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import SettingsLoading from './SettingsLoading.vue'

const { t } = useTranslate()
const confirmDialog = useConfirmDialog()
const toast = useToast()

const invites = ref([])
const total = ref(0)
const loaded = ref(false)
const loading = ref(false)
const search = ref('')
const statusFilter = ref('all')
const revoking = ref(null)

const load = async () => {
  loading.value = true
  try {
    const data = await getReverseShareInvites()
    invites.value = data.invites
    total.value = data.total
  } catch (error) {
    console.error(error)
    toast.error(t.value('settings.load_failed'))
  } finally {
    loading.value = false
    loaded.value = true
  }
}

onMounted(() => {
  load()
  emitter.on('reverseShareInviteSent', load)
})
onUnmounted(() => emitter.off('reverseShareInviteSent', load))

// "Waiting" covers both: the link wasn't opened yet, or it was and nothing arrived.
const waiting = (invite) => invite.status === 'open' || invite.status === 'opened'

// The status filter's options, labelled settings.reverseShares.status_<filter>.
// "open" also shows the opened ones: both are still waiting.
const filters = ['all', 'open', 'completed', 'expired', 'revoked']
const filterGroup = (invite) => (waiting(invite) ? 'open' : invite.status)

const visible = computed(() => {
  const needle = search.value.trim().toLowerCase()
  return invites.value.filter((invite) => {
    if (statusFilter.value !== 'all' && filterGroup(invite) !== statusFilter.value) return false
    if (!needle) return true
    return [invite.recipient_name, invite.recipient_email, invite.message, invite.share?.name]
      .some((value) => (value || '').toLowerCase().includes(needle))
  })
})

const statusPill = {
  open: 'accent',
  opened: 'warning',
  completed: 'success',
  expired: 'danger',
  revoked: 'danger'
}

const statusLabel = (status) => t.value(`settings.reverseShares.status_${status}`)

// In the script: an ICU plural's closing braces would end a {{ }} in the template.
const footer = computed(() =>
  total.value > invites.value.length
    ? t.value('settings.reverseShares.latest', { shown: invites.value.length, total: total.value })
    : t.value('settings.reverseShares.count', { count: invites.value.length })
)

const revoke = async (invite) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.reverseShares.revoke'),
    message: t.value('settings.reverseShares.confirm_revoke', { name: invite.recipient_name }),
    okText: t.value('settings.reverseShares.revoke'),
    cancelText: t.value('settings.cancel')
  })
  if (!confirmed) return
  revoking.value = invite.id
  try {
    const updated = await revokeReverseShareInvite(invite.id)
    invites.value = invites.value.map((item) => (item.id === updated.id ? updated : item))
    toast.success(t.value('settings.reverseShares.revoked'))
  } catch (error) {
    console.error(error)
    toast.error(t.value('settings.reverseShares.revoke_failed'))
  } finally {
    revoking.value = null
  }
}

</script>

<template>
  <div class="my-reverse-shares">
    <SettingsLoading :ready="loaded" :loading="loading" variant="table">
      <section class="sp-card">
        <div class="sp-toolbar">
          <label class="sp-search">
            <Search />
            <input
              v-model="search"
              type="search"
              :placeholder="$t('settings.reverseShares.search')"
              :aria-label="$t('settings.reverseShares.search')"
            />
          </label>
          <div class="sp-filters">
            <select
              v-model="statusFilter"
              class="sp-select"
              :aria-label="$t('settings.reverseShares.filter_status')"
            >
              <option v-for="filter in filters" :key="filter" :value="filter">
                {{ $t(`settings.reverseShares.status_${filter}`) }}
              </option>
            </select>
          </div>
        </div>

        <div v-if="visible.length > 0" class="sp-table-scroll">
          <table class="sp-table">
            <thead>
              <tr>
                <th>{{ $t('settings.reverseShares.recipient') }}</th>
                <th>{{ $t('settings.reverseShares.status') }}</th>
                <th>{{ $t('settings.table.dates') }}</th>
                <th class="sp-right">{{ $t('settings.table.actions') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="invite in visible" :key="invite.id">
                <td>
                  <div class="sp-identity">
                    <span class="sp-file-icon"><ArrowLeftRight /></span>
                    <div class="invite-text">
                      <strong class="sp-name">{{ invite.recipient_name }}</strong>
                      <small class="sp-muted">{{ invite.recipient_email }}</small>
                      <small v-if="invite.message" class="invite-message" :title="invite.message">
                        {{ invite.message }}
                      </small>
                    </div>
                  </div>
                </td>
                <td>
                  <span class="sp-pill" :class="statusPill[invite.status]">{{ statusLabel(invite.status) }}</span>
                  <template v-if="invite.share">
                    <a :href="`/shares/${invite.share.long_id}`" target="_blank" class="share-link">
                      {{ invite.share.name || invite.share.long_id }}
                      <SquareArrowOutUpRight />
                    </a>
                    <small class="sp-muted">
                      {{ $t('share.files.count', { count: invite.share.file_count, value: invite.share.file_count }) }}
                      · {{ niceFileSize(invite.share.size) }}
                    </small>
                  </template>
                </td>
                <td class="dates-cell">
                  <small>{{ $t('settings.reverseShares.sent') }}: {{ niceDate(invite.created_at) }}</small>
                  <small v-if="invite.completed_at">
                    {{ $t('settings.reverseShares.received') }}: {{ niceDate(invite.completed_at) }}
                  </small>
                  <small v-else-if="invite.revoked_at">
                    {{ $t('settings.reverseShares.withdrawn_on') }}: {{ niceDate(invite.revoked_at) }}
                  </small>
                  <small v-else-if="invite.expires_at">
                    {{ $t('share.expires') }}: {{ niceDate(invite.expires_at) }}
                  </small>
                </td>
                <td class="sp-right">
                  <div class="sp-actions">
                    <button
                      v-if="waiting(invite)"
                      class="secondary"
                      :disabled="revoking === invite.id"
                      :title="$t('settings.reverseShares.revoke')"
                      @click="revoke(invite)"
                    >
                      <Ban />
                      {{ $t('settings.reverseShares.revoke') }}
                    </button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-else-if="invites.length > 0" class="sp-empty">
          <Search />
          <p>{{ $t('settings.reverseShares.no_matches') }}</p>
        </div>
        <div v-else class="sp-empty">
          <Inbox />
          <p>{{ $t('settings.reverseShares.empty') }}</p>
        </div>

        <div v-if="invites.length > 0" class="sp-card-footer">
          <span>{{ footer }}</span>
        </div>
      </section>
    </SettingsLoading>
  </div>
</template>

<style lang="scss" scoped>
.invite-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.invite-message {
  max-width: 320px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-style: italic;
  opacity: 0.8;
}

.share-link {
  display: flex;
  width: fit-content;
  align-items: center;
  gap: 4px;
  margin-top: 6px;
  font-size: 12px;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  color: var(--link-color);
  text-decoration: none;

  svg {
    width: 12px;
    height: 12px;
  }
}

.dates-cell small {
  display: block;
}
</style>
