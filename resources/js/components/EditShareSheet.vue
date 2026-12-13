<script setup>
// Changes a share's name and message and renames its files. Renames are
// saved one at a time as they are confirmed; name and message with Save.
//
//   <EditShareSheet :share="share" @close="share = null" @done="reload" />
//
// Shown while `share` is set; set it to null to close it.
import { ref, computed, watch, nextTick } from 'vue'
import { updateShareDetails, renameShareFile } from '../api'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Pencil, X, Check, Folder } from 'lucide-vue-next'
import SlideUpSheet from './SlideUpSheet.vue'
import BusyButton from './busyButton.vue'

const props = defineProps({
  share: { type: Object, default: null }
})
const emit = defineEmits(['close', 'done'])

const { t } = useTranslate()
const toast = useToast()

const NAME_MAX = 255
const MESSAGE_MAX = 500

const name = ref('')
const message = ref('')
const saving = ref(false)
const error = ref(null)
const files = ref([])
// Something was saved, so the list behind the sheet needs reloading.
let changed = false

const editingId = ref(null)
const draft = ref('')
const renaming = ref(false)
const renameError = ref(null)
const draftInput = ref(null)

watch(
  () => props.share,
  (share) => {
    if (!share) return
    name.value = share.name || ''
    message.value = share.description || ''
    error.value = null
    editingId.value = null
    renameError.value = null
    changed = false
    // The share list sends file rows as stored; original_name is what people see.
    files.value = (share.files || []).map((file) => ({
      id: file.id,
      name: file.original_name || file.name,
      folder: (file.full_path || '').replace(/^\/+|\/+$/g, '')
    }))
  },
  { immediate: true }
)

const sortedFiles = computed(() =>
  [...files.value].sort((a, b) => (a.folder + '/' + a.name).localeCompare(b.folder + '/' + b.name))
)

const detailsChanged = computed(
  () => name.value.trim() !== (props.share?.name || '') || message.value.trim() !== (props.share?.description || '')
)

const close = () => {
  if (changed) emit('done')
  emit('close')
}

const saveDetails = async () => {
  if (saving.value || renaming.value || editingId.value !== null) return
  if (!detailsChanged.value) {
    close()
    return
  }
  saving.value = true
  error.value = null
  try {
    await updateShareDetails(props.share.id, { name: name.value.trim(), description: message.value.trim() })
    changed = true
    toast.success(t.value('settings.editShare.saved'))
    saving.value = false
    close()
  } catch (e) {
    error.value = e.message || t.value('settings.editShare.error.generic')
    saving.value = false
  }
}

const startRename = async (file) => {
  editingId.value = file.id
  draft.value = file.name
  renameError.value = null
  await nextTick()
  const input = Array.isArray(draftInput.value) ? draftInput.value[0] : draftInput.value
  if (input) {
    input.focus()
    // Select the name without its extension, as file managers do.
    const dot = file.name.lastIndexOf('.')
    input.setSelectionRange(0, dot > 0 ? dot : file.name.length)
  }
}

const cancelRename = () => {
  editingId.value = null
  renameError.value = null
}

const RENAME_ERRORS = {
  INVALID_NAME: 'settings.editShare.error.invalid_name',
  NAME_TAKEN: 'settings.editShare.error.name_taken',
  SHARE_STILL_ZIPPED: 'settings.editShare.error.still_zipped',
  BUSY: 'settings.editShare.error.busy'
}

const saveRename = async (file) => {
  const wanted = draft.value.trim()
  if (wanted === '' || wanted === file.name) {
    cancelRename()
    return
  }
  renaming.value = true
  renameError.value = null
  try {
    const renamed = await renameShareFile(props.share.id, file.id, wanted)
    file.name = renamed.name
    changed = true
    editingId.value = null
  } catch (e) {
    renameError.value = RENAME_ERRORS[e.code] ? t.value(RENAME_ERRORS[e.code]) : e.message
  } finally {
    renaming.value = false
  }
}
</script>

<template>
  <SlideUpSheet
    :open="!!share"
    :title="$t('settings.editShare.title')"
    :before-close="() => !saving && !renaming"
    @close="close"
  >
    <template #title>
      <Pencil />
      {{ $t('settings.editShare.title') }}
    </template>

    <form id="edit-share-form" class="edit-form" @submit.prevent="saveDetails">
      <label for="edit-share-name">{{ $t('settings.editShare.name') }}</label>
      <input
        id="edit-share-name"
        v-model="name"
        type="text"
        :maxlength="NAME_MAX"
        :disabled="saving"
        data-autofocus
      />

      <label for="edit-share-message">{{ $t('settings.editShare.message') }}</label>
      <textarea id="edit-share-message" v-model="message" rows="3" :maxlength="MESSAGE_MAX" :disabled="saving" />

      <template v-if="files.length">
        <span class="label">{{ $t('settings.editShare.files') }}</span>
        <ul class="file-list">
          <li v-for="file in sortedFiles" :key="file.id">
            <template v-if="editingId === file.id">
              <input
                ref="draftInput"
                v-model="draft"
                type="text"
                class="rename-input"
                :maxlength="NAME_MAX"
                :disabled="renaming"
                :aria-label="$t('settings.editShare.new_name', { name: file.name })"
                @keydown.enter.prevent="saveRename(file)"
                @keydown.esc.stop.prevent="cancelRename"
              />
              <button
                type="button"
                class="icon-btn"
                :disabled="renaming"
                :aria-label="$t('settings.editShare.rename')"
                @click="saveRename(file)"
              >
                <Check />
              </button>
              <button
                type="button"
                class="icon-btn"
                :disabled="renaming"
                :aria-label="$t('settings.editShare.cancel')"
                @click="cancelRename"
              >
                <X />
              </button>
            </template>
            <template v-else>
              <span class="file-name" :title="file.folder ? file.folder + '/' + file.name : file.name">
                <span v-if="file.folder" class="folder"><Folder />{{ file.folder }}/</span>{{ file.name }}
              </span>
              <button
                type="button"
                class="icon-btn"
                :disabled="editingId !== null || saving"
                :aria-label="$t('settings.editShare.rename_file', { name: file.name })"
                @click="startRename(file)"
              >
                <Pencil />
              </button>
            </template>
          </li>
        </ul>
        <p v-if="renameError" class="error" role="alert">{{ renameError }}</p>
        <p class="hint">{{ $t('settings.editShare.link_stays') }}</p>
      </template>

      <p v-if="error" class="error" role="alert">{{ error }}</p>
    </form>

    <template #footer-end>
      <BusyButton
        type="submit"
        form="edit-share-form"
        :busy="saving"
        :busy-label="$t('settings.button.saving')"
        :disabled="renaming || editingId !== null"
      >
        <template #icon><Check /></template>
        {{ $t('settings.editShare.save') }}
      </BusyButton>
      <button type="button" class="secondary" :disabled="saving || renaming" @click="close">
        {{ $t('settings.editShare.cancel') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.edit-form {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;
  margin: 8px 0 10px;
  font-size: 14px;

  label,
  .label {
    font-weight: 600;
    margin-top: 8px;
  }

  input,
  textarea {
    margin: 0;
    padding-inline: 14px;
    font-size: 16px;
    border-radius: 9px;
  }

  textarea {
    resize: vertical;
    min-height: 4.5em;
    font: inherit;
  }

  p {
    margin: 0;
    overflow-wrap: anywhere;
  }
}

.file-list {
  list-style: none;
  margin: 0;
  padding: 0;
  max-height: 16rem;
  overflow-y: auto;
  border: 1px solid rgba(128, 128, 128, 0.2);
  border-radius: 9px;

  li {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 4px 6px 4px 12px;
    min-height: 2.5rem;
    & + li {
      border-top: 1px solid rgba(128, 128, 128, 0.15);
    }
  }
}

.file-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;

  .folder {
    opacity: 0.6;
    svg {
      width: 0.9rem;
      height: 0.9rem;
      vertical-align: -0.1rem;
      margin-right: 4px;
    }
  }
}

.edit-form .rename-input {
  flex: 1;
  padding: 6px 8px;
  font-size: 14px;
}

.icon-btn {
  background: none;
  border: none;
  padding: 6px;
  min-width: 2rem;
  min-height: 2rem;
  display: flex;
  align-items: center;
  justify-content: center;
  color: inherit;
  cursor: pointer;
  opacity: 0.7;
  &:hover:not(:disabled) {
    opacity: 1;
  }
  &:disabled {
    opacity: 0.3;
    cursor: not-allowed;
  }
  svg {
    width: 1rem;
    height: 1rem;
  }
}

.hint {
  font-size: 0.8rem;
  opacity: 0.6;
}

.error {
  color: var(--color-danger);
}
</style>
