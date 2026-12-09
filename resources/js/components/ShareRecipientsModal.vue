<script setup>
import { ref, computed, onMounted } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { Users, ShieldCheck, X, UserPlus } from 'lucide-vue-next'
import { getShareRecipients, addShareRecipient, removeShareRecipient, setShareRecipientsOnly } from '../api'

// Who a share was sent to, and whether only they can download it (issue #374)
const props = defineProps({
  share: {
    type: Object,
    required: true
  }
})

const emit = defineEmits(['close', 'changed'])

const { t } = useTranslate()
const toast = useToast()

const recipients = ref([])
const recipientsOnly = ref(false)
const loaded = ref(false)
const busy = ref(false)
const email = ref('')
const name = ref('')

// The server refuses to remove the last recipient while only recipients can
// download, since nobody could open the share then
const lastOneLocked = computed(() => recipientsOnly.value && recipients.value.length === 1)

const apply = (state) => {
  recipients.value = state.recipients
  recipientsOnly.value = state.recipients_only
}

// Run a change and show the server's answer. The list only shows the switch.
const change = async (request) => {
  busy.value = true
  try {
    const state = await request()
    apply(state)
    emit('changed', state.recipients_only)
    return true
  } catch (error) {
    toast.error(error.message)
    return false
  } finally {
    busy.value = false
  }
}

onMounted(async () => {
  try {
    apply(await getShareRecipients(props.share.id))
  } catch (error) {
    toast.error(error.message)
    emit('close')
  } finally {
    loaded.value = true
  }
})

const add = async () => {
  if (!email.value.trim()) return
  const added = await change(() => addShareRecipient(props.share.id, email.value.trim(), name.value.trim() || null))
  if (added) {
    toast.success(t.value('settings.recipients.added'))
    email.value = ''
    name.value = ''
  }
}

const remove = (recipient) => change(() => removeShareRecipient(props.share.id, recipient.id))

const toggle = (event) => {
  const enabled = event.target.checked
  // Show the old state until the server has agreed
  event.target.checked = recipientsOnly.value
  change(() => setShareRecipientsOnly(props.share.id, enabled))
}
</script>

<template>
  <div class="modal-backdrop" @click.self="emit('close')">
    <div class="modal-box" role="dialog" aria-modal="true" :aria-label="$t('settings.recipients.title')">
      <div class="modal-header">
        <Users />
        <h3>{{ $t('settings.recipients.title') }}</h3>
        <button class="close-btn" :aria-label="$t('settings.recipients.close')" @click="emit('close')"><X /></button>
      </div>
      <p class="share-name">{{ share.name }}</p>

      <template v-if="loaded">
        <label class="only-toggle" :class="{ disabled: recipients.length === 0 }">
          <input
            type="checkbox"
            :checked="recipientsOnly"
            :disabled="busy || recipients.length === 0"
            @change="toggle"
          />
          <ShieldCheck />
          <span>
            <strong>{{ $t('settings.recipients.only') }}</strong>
            <small>{{ $t('settings.recipients.only_hint') }}</small>
          </span>
        </label>

        <ul v-if="recipients.length > 0" class="recipient-rows">
          <li v-for="recipient in recipients" :key="recipient.id">
            <span class="who">
              <strong v-if="recipient.name">{{ recipient.name }}</strong>
              <span>{{ recipient.email }}</span>
            </span>
            <button
              class="icon-only secondary"
              :disabled="busy || lastOneLocked"
              :title="lastOneLocked ? $t('settings.recipients.remove_last') : $t('settings.recipients.remove')"
              :aria-label="$t('settings.recipients.remove')"
              @click="remove(recipient)"
            >
              <X />
            </button>
          </li>
        </ul>
        <p v-else class="empty">{{ $t('settings.recipients.none') }}</p>

        <form class="add-row" @submit.prevent="add">
          <input
            v-model="email"
            type="email"
            required
            :placeholder="$t('settings.recipients.email')"
            :aria-label="$t('settings.recipients.email')"
          />
          <input
            v-model="name"
            type="text"
            :placeholder="$t('settings.recipients.name')"
            :aria-label="$t('settings.recipients.name')"
          />
          <button type="submit" :disabled="busy || !email.trim()">
            <UserPlus />
            {{ $t('settings.recipients.add') }}
          </button>
        </form>
        <p class="hint">{{ $t('settings.recipients.add_hint') }}</p>
      </template>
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
  color: var(--panel-section-text-color);
  border-radius: 10px;
  padding: 24px;
  max-width: 520px;
  width: calc(100% - 32px);
  max-height: calc(100vh - 64px);
  overflow-y: auto;
  box-shadow: 0 8px 32px rgba(0, 0, 0, 0.3);
}

.modal-header {
  display: flex;
  align-items: center;
  gap: 10px;

  svg {
    width: 1.3rem;
    height: 1.3rem;
  }

  h3 {
    flex: 1;
    margin: 0;
    font-size: 1.1rem;
  }

  .close-btn {
    background: none;
    border: none;
    box-shadow: none;
    padding: 4px;
    cursor: pointer;
    display: flex;
    color: inherit;
    opacity: 0.6;

    &:hover {
      opacity: 1;
      background: none;
    }

    svg {
      width: 1rem;
      height: 1rem;
    }
  }
}

.share-name {
  margin: 4px 0 16px;
  font-size: 0.85rem;
  opacity: 0.7;
}

.only-toggle {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 12px;
  border-radius: 8px;
  background: var(--panel-section-background-color-alt);
  cursor: pointer;
  margin-bottom: 16px;

  &.disabled {
    cursor: default;
    opacity: 0.6;
  }

  input[type='checkbox'] {
    width: auto;
    height: auto;
    margin: 3px 0 0;
    flex-shrink: 0;
  }

  svg {
    width: 18px;
    height: 18px;
    flex-shrink: 0;
    margin-top: 1px;
  }

  span {
    display: flex;
    flex-direction: column;
    gap: 2px;
  }

  small {
    font-size: 0.78rem;
    opacity: 0.75;
  }
}

.recipient-rows {
  list-style: none;
  margin: 0 0 16px;
  padding: 0;

  li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 0;
    border-bottom: 1px solid var(--panel-section-background-color-alt);
  }

  .who {
    display: flex;
    flex-direction: column;
    min-width: 0;
    font-size: 0.88rem;

    span {
      overflow: hidden;
      text-overflow: ellipsis;
    }
  }
}

.empty,
.hint {
  font-size: 0.8rem;
  opacity: 0.7;
  margin: 0 0 12px;
}

.add-row {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 6px;

  input {
    flex: 1 1 160px;
    margin: 0;
  }

  button {
    flex: 0 0 auto;
  }
}
</style>
