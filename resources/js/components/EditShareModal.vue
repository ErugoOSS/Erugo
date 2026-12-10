<script setup>
import { ref, computed, nextTick } from 'vue'
import { updateShareDetails, renameShareFile } from '../api'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { Pencil, X, Check, Folder } from 'lucide-vue-next'

const props = defineProps({
  share: { type: Object, required: true }
})
const emit = defineEmits(['close', 'done'])

const { t } = useTranslate()
const toast = useToast()

const NAME_MAX = 255
const MESSAGE_MAX = 500

const name = ref(props.share.name || '')
const message = ref(props.share.description || '')
const saving = ref(false)
const error = ref(null)
// Something was saved, so the list behind the dialog needs reloading.
let changed = false

// The share list sends file rows as stored; original_name is what people see.
const files = ref(
  (props.share.files || []).map((file) => ({
    id: file.id,
    name: file.original_name || file.name,
    folder: (file.full_path || '').replace(/^\/+|\/+$/g, '')
  }))
)
const sortedFiles = computed(() =>
  [...files.value].sort((a, b) => (a.folder + '/' + a.name).localeCompare(b.folder + '/' + b.name))
)

const editingId = ref(null)
const draft = ref('')
const renaming = ref(false)
const renameError = ref(null)
const draftInput = ref(null)

const detailsChanged = computed(
  () => name.value.trim() !== (props.share.name || '') || message.value.trim() !== (props.share.description || '')
)

const close = () => {
  if (saving.value || renaming.value) return
  if (changed) emit('done')
  emit('close')
}

const saveDetails = async () => {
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
  <div class="modal-backdrop" @click.self="close">
    <div class="modal-box" role="dialog" aria-labelledby="edit-share-title">
      <div class="modal-header">
        <Pencil />
        <h3 id="edit-share-title">{{ $t('settings.editShare.title') }}</h3>
        <button class="close-btn" @click="close" :disabled="saving || renaming" :aria-label="$t('settings.editShare.cancel')">
          <X />
        </button>
      </div>

      <div class="field">
        <label for="edit-share-name">{{ $t('settings.editShare.name') }}</label>
        <input id="edit-share-name" v-model="name" type="text" :maxlength="NAME_MAX" :disabled="saving" />
      </div>

      <div class="field">
        <label for="edit-share-message">{{ $t('settings.editShare.message') }}</label>
        <textarea id="edit-share-message" v-model="message" rows="3" :maxlength="MESSAGE_MAX" :disabled="saving" />
      </div>

      <div v-if="files.length" class="field">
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
              <button class="icon-btn" :disabled="renaming" :aria-label="$t('settings.editShare.rename')" @click="saveRename(file)">
                <Check />
              </button>
              <button class="icon-btn" :disabled="renaming" :aria-label="$t('settings.editShare.cancel')" @click="cancelRename">
                <X />
              </button>
            </template>
            <template v-else>
              <span class="file-name" :title="file.folder ? file.folder + '/' + file.name : file.name">
                <span v-if="file.folder" class="folder"><Folder />{{ file.folder }}/</span>{{ file.name }}
              </span>
              <button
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
        <div v-if="renameError" class="error-msg" role="alert">{{ renameError }}</div>
        <p class="hint">{{ $t('settings.editShare.link_stays') }}</p>
      </div>

      <div v-if="error" class="error-msg" role="alert">{{ error }}</div>

      <div class="modal-footer">
        <button class="secondary" @click="close" :disabled="saving || renaming">{{ $t('settings.editShare.cancel') }}</button>
        <button @click="saveDetails" :disabled="saving || renaming || editingId !== null">
          <Check />
          {{ $t('settings.editShare.save') }}
        </button>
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
  color: var(--panel-section-text-color);
  border-radius: 10px;
  padding: 24px;
  width: min(560px, calc(100vw - 32px));
  max-height: calc(100vh - 32px);
  overflow-y: auto;
  box-shadow: 0 8px 32px rgba(0, 0, 0, 0.3);
}

.modal-header {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 20px;

  svg { width: 1.2rem; height: 1.2rem; }
  h3 { flex: 1; margin: 0; font-size: 1.1rem; }

  .close-btn {
    background: none; border: none; padding: 4px; cursor: pointer;
    display: flex; align-items: center; color: inherit; opacity: 0.6;
    &:hover { opacity: 1; }
    &:disabled { cursor: not-allowed; }
    svg { width: 1rem; height: 1rem; }
  }
}

.field {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-bottom: 16px;

  label, .label { font-size: 0.85rem; opacity: 0.7; }
}

input, textarea {
  width: 100%;
  padding: 10px 12px;
  border-radius: 6px;
  border: 1px solid rgba(128, 128, 128, 0.3);
  background: var(--panel-section-background-color-alt);
  color: inherit;
  font: inherit;
  font-size: 0.9rem;
  box-sizing: border-box;
  &:focus { outline: 2px solid var(--primary-color, #4f6ef7); border-color: transparent; }
  &:disabled { opacity: 0.5; }
}

textarea { resize: vertical; min-height: 4.5em; }

.file-list {
  list-style: none;
  margin: 0;
  padding: 0;
  max-height: 16rem;
  overflow-y: auto;
  border: 1px solid rgba(128, 128, 128, 0.2);
  border-radius: 6px;

  li {
    display: flex;
    align-items: center;
    gap: 6px;
    padding: 4px 6px 4px 12px;
    min-height: 2.5rem;
    & + li { border-top: 1px solid rgba(128, 128, 128, 0.15); }
  }
}

.file-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: 0.9rem;

  .folder {
    opacity: 0.6;
    svg { width: 0.9rem; height: 0.9rem; vertical-align: -0.1rem; margin-right: 4px; }
  }
}

.rename-input { flex: 1; padding: 6px 8px; }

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
  &:hover:not(:disabled) { opacity: 1; }
  &:disabled { opacity: 0.3; cursor: not-allowed; }
  svg { width: 1rem; height: 1rem; }
}

.hint { margin: 0; font-size: 0.8rem; opacity: 0.6; }

.error-msg {
  background: rgba(220, 53, 69, 0.1);
  border: 1px solid rgba(220, 53, 69, 0.3);
  border-radius: 6px;
  padding: 8px 12px;
  font-size: 0.85rem;
  color: #dc3545;
  margin-bottom: 16px;
}

.modal-footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}
</style>
