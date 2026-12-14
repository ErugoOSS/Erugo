<script setup>
import { Clock, OctagonX, Trash2, Undo2 } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { undoShareDeletion } from '../../api'
import { niceShortDate } from '../liveshare/fileHelpers'
import { shareTitle } from '../../lib/shareList'

defineProps({
  shares: { type: Array, required: true },
  allUsers: Boolean
})
const emit = defineEmits(['refresh', 'prune', 'delete-now'])
const { t } = useTranslate()
const toast = useToast()

const undo = async (share) => {
  try {
    await undoShareDeletion(share.id)
    toast.success(t.value('settings.success.undoDeletion'))
    emit('refresh')
  } catch {
    toast.error(t.value('settings.error.undoDeletion'))
  }
}
</script>

<template>
  <section class="sp-card pending-deletion">
    <div class="sp-toolbar">
      <div>
        <h2 class="sp-section-title">
          <Clock />
          {{ $t('settings.pendingDeletion.title') }}
        </h2>
        <p>{{ $t('settings.pendingDeletion.description') }}</p>
      </div>
      <button v-if="!allUsers" class="secondary danger-button" @click="emit('prune')">
        <Trash2 />
        {{ $t('settings.pendingDeletion.deleteAll') }}
      </button>
    </div>
    <ul>
      <li v-for="share in shares" :key="share.id">
        <div class="pending-share">
          <strong>{{ shareTitle(share) }}</strong>
          <span v-if="allUsers">{{ share.user_name }}<template v-if="share.user_email"> · {{ share.user_email }}</template></span>
          <span>
            {{ $t('share.files.count', { count: share.files.length, value: share.files.length }) }}
            · {{ $t('settings.pendingDeletion.requestedOn') }} {{ niceShortDate(share.deletion_requested_at) }}
            <template v-if="allUsers && share.deletion_requested_by"> · {{ share.deletion_requested_by }}</template>
          </span>
        </div>
        <div class="sp-actions">
          <button class="secondary" @click="undo(share)">
            <Undo2 />
            {{ $t('share.button.undoDeletion') }}
          </button>
          <button v-if="allUsers" class="secondary danger-button" @click="emit('delete-now', share)">
            <OctagonX />
            {{ $t('share.button.deleteImmediately') }}
          </button>
        </div>
      </li>
    </ul>
  </section>
</template>

<style lang="scss" scoped>
.pending-deletion {
  .sp-section-title { margin-bottom: 4px; }

  p, span {
    margin: 0;
    font-size: 13px;
    color: var(--sp-card-muted);
  }

  ul {
    list-style: none;
    padding: 0;
    margin: 0;
  }

  li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 14px;
    padding: 18px 20px;
    border-top: 1px solid var(--sp-card-line);
  }

  .pending-share {
    display: grid;
    gap: 4px;
    font-size: 15px;
    overflow-wrap: anywhere;
  }

  .sp-actions {
    justify-content: flex-start;
    flex-wrap: wrap;
  }

  .danger-button { color: var(--color-danger); }
}
</style>
