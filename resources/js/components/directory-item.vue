<script setup>
import { ChevronDown, Folder, Trash, Loader, Check, Clock } from 'lucide-vue-next'
import { niceFileSize, getApiUrl } from '../utils'
import { getFileIcon, niceType } from './liveshare/fileHelpers'
import FileName from './FileName.vue'

const apiUrl = getApiUrl()

const props = defineProps({
  structure: {
    type: Object,
    required: true
  },
  isRoot: {
    type: Boolean,
    default: false
  },
  readOnly: {
    type: Boolean,
    default: false
  },
  shareCode: {
    type: String,
    default: null
  },
  // Password for a protected share, sent with single-file downloads
  password: {
    type: String,
    default: ''
  },
  currentPath: {
    type: String,
    default: ''
  },
  // Upload state props
  isUploading: {
    type: Boolean,
    default: false
  },
  currentUploadingFile: {
    type: String,
    default: ''
  },
  currentFileProgress: {
    type: Number,
    default: 0
  },
  completedFiles: {
    type: Array,
    default: () => []
  },
  // Path of each file uploading right now, mapped to its percentage
  activeUploads: {
    type: Object,
    default: () => ({})
  },
  disabled: {
    type: Boolean,
    default: false
  }
})

// Determine upload status for a file
const getFileStatus = (file) => {
  const filePath = file.fullPath || file.name
  if (props.completedFiles.includes(filePath)) {
    return 'completed'
  }
  if (Object.hasOwn(props.activeUploads, filePath) || props.currentUploadingFile === filePath) {
    return 'uploading'
  }
  if (props.isUploading) {
    return 'waiting'
  }
  return 'idle'
}

const getFileProgress = (file) => {
  const filePath = file.fullPath || file.name
  return props.activeUploads[filePath] ?? props.currentFileProgress
}

defineEmits(['remove-file'])

// Build the full path for a file and trigger download
function downloadFile(file) {
  if (!props.shareCode) return
  const directory = props.currentPath || file.full_path
  const filePath = directory ? `${directory}/${file.name}` : file.name
  const downloadUrl = `${apiUrl}/api/shares/${props.shareCode}/download/file/${encodeURIComponent(filePath)}`

  if (!props.password) {
    window.location.href = downloadUrl
    return
  }

  // Protected share: POST the password in a form so it stays out of the URL.
  const form = document.createElement('form')
  form.action = downloadUrl
  form.method = 'POST'
  const passwordInput = document.createElement('input')
  passwordInput.type = 'hidden'
  passwordInput.name = 'password'
  passwordInput.value = props.password
  form.appendChild(passwordInput)
  document.body.appendChild(form)
  form.submit()
  setTimeout(() => document.body.removeChild(form), 0)
}
</script>

<template>
  <div class="directory-structure" :class="{ 'is-root': isRoot }">
    <div
      v-for="file in structure.files"
      :key="file.fullPath || file.name"
      class="upload-basket-item"
      :class="{
        'clickable': readOnly && shareCode && !disabled,
        'pending': disabled,
        'is-uploading': getFileStatus(file) === 'uploading',
        'is-completed': getFileStatus(file) === 'completed',
        'is-waiting': getFileStatus(file) === 'waiting'
      }"
      @click="readOnly && shareCode && !disabled ? downloadFile(file) : null"
    >
      <component :is="getFileIcon(file.type)" class="item-icon" aria-hidden="true" />
      <div class="file-info">
        <FileName class="name" :name="file.name" />
        <div class="meta">{{ niceFileSize(file.size) }} · {{ niceType(file) || $t('common.unknown') }}</div>
      </div>
      <div class="upload-status" v-if="isUploading">
        <Clock v-if="getFileStatus(file) === 'waiting'" class="status-icon waiting" />
        <template v-else-if="getFileStatus(file) === 'uploading'">
          <Loader class="status-icon uploading spin" />
          <span class="progress-text">{{ Math.round(getFileProgress(file)) }}%</span>
        </template>
        <Check v-else-if="getFileStatus(file) === 'completed'" class="status-icon completed" />
      </div>
      <button
        v-else-if="!readOnly"
        type="button"
        class="remove-file"
        :aria-label="$t('settings.list.remove', { item: file.name })"
        :title="$t('settings.list.remove', { item: file.name })"
        @click="$emit('remove-file', file)"
      >
        <Trash aria-hidden="true" />
      </button>
    </div>

    <details v-for="(folder, name) in structure.directories" :key="name" class="upload-basket-folder" open>
      <summary class="directory-header" :title="name">
        <Folder class="item-icon" aria-hidden="true" />
        <span>{{ name }}</span>
        <ChevronDown class="chevron" aria-hidden="true" />
      </summary>
      <directory-item
        v-bind="$props"
        :structure="folder"
        :is-root="false"
        :current-path="currentPath ? `${currentPath}/${name}` : name"
        @remove-file="$emit('remove-file', $event)"
      />
    </details>
  </div>
</template>

<style scoped lang="scss">
.directory-structure {
  width: 100%;
  min-width: 0;
  container: basket / inline-size;
}

.directory-header {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 10px;
  font-weight: 500;
  font-size: 14px;
  cursor: pointer;
  &::-webkit-details-marker { display: none; }

  span {
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  .chevron {
    flex: none;
    margin-left: auto;
    width: 16px;
    height: 16px;
    transform: rotate(-90deg);
    @media (prefers-reduced-motion: no-preference) { transition: transform 150ms; }
  }
}

details[open] > .directory-header .chevron { transform: none; }

// Stop indenting once the remaining room is needed for the filename.
@container basket (min-width: 245px) {
  .upload-basket-folder > .directory-structure { padding-left: 14px; }
}

.upload-basket-item.clickable {
  cursor: pointer;
  &:hover { background: var(--panel-section-background-color-alt); }
}

// Upload status styles
.upload-status {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-left: auto;
  flex: none;
  font-size: 0.85em;
  
  .status-icon {
    width: 16px;
    height: 16px;
    
    &.waiting {
      opacity: 0.5;
    }
    
    &.uploading {
      color: var(--link-color);
    }
    
    &.completed {
      color: var(--color-success);
    }
    
    &.spin {
      @media (prefers-reduced-motion: no-preference) { animation: spin 1s linear infinite; }
    }
  }
  
  .progress-text {
    min-width: 40px;
    text-align: right;
    font-variant-numeric: tabular-nums;
    color: var(--link-color);
  }
}

@keyframes spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}

.upload-basket-item {
  &.is-uploading {
    box-shadow: inset 3px 0 var(--link-color);
  }

  &.is-completed {
    opacity: 0.7;
  }

  &.is-waiting {
    opacity: 0.6;
  }
}

.upload-basket-item.pending {
  opacity: 0.45;
  cursor: not-allowed;

  &:hover {
    background-color: transparent;
  }
}
</style>
