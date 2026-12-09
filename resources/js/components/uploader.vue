<script setup>
import { ref, computed, onBeforeUnmount, onMounted, watch, nextTick } from 'vue'
import {
  CircleSlash2,
  CircleX,
  FilePlus,
  FolderPlus,
  Upload,
  Copy,
  X,
  Loader,
  Check,
  Plus,
  Pause,
  Play,
  Clock9,
  ChevronDown,
  Lock,
  LockOpen,
  RotateCcw,
  Eye,
  EyeOff,
  Dices
} from 'lucide-vue-next'
import { generatePassword, niceFileSize, niceTime, simpleUUID } from '../utils'
import { getHealth, getMyProfile, uploadFilesInChunks, uploadFilesToShare, logout } from '../api'
import Recipient from './recipient.vue'
import { uploadController } from '../store'
import { domData } from '../domData'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { store, emitter } from '../store'
import DirectoryItem from './directory-item.vue'
import SlideUpSheet from './SlideUpSheet.vue'
import ExpiryPicker from './ExpiryPicker.vue'
import { expiryDateFrom, maxExpiryDays } from '../lib/expiry'
import { filesByDirectory, withoutFile } from '../lib/uploadBasket'

const props = defineProps({
  // A share that already exists, for the files to go into. Without one the
  // uploader makes a new share, as on the upload page.
  targetShare: { type: Object, default: null },
  // With a targetShare: 'add' puts the files beside the share's own, and
  // 'replace' swaps a single-file share's file for one new file.
  targetMode: { type: String, default: 'add' }
})

// done: the files are in targetShare, with the share as the server now has it
// uploading: true when an upload starts, false when it ends either way
const emit = defineEmits(['done', 'uploading'])

const addingToShare = computed(() => !!props.targetShare)
const replacing = computed(() => addingToShare.value && props.targetMode === 'replace')

const { t } = useTranslate()
const toast = useToast()
const fileInput = ref(null)
const sharePanelVisible = ref(false)
const shareUrl = ref('')
const currentlyUploading = ref(false)
const uploadBasket = ref([])
const maxShareSize = ref(0)
const uploadProgress = ref(0)
const uploadedBytes = ref(0)
const totalBytes = ref(0)
// Replacing a file can rename the share, so the name starts as it is now
const shareName = ref(props.targetShare?.name ?? '')
const shareDescription = ref('')
// The message field starts at one line and grows with the text, up to its CSS max-height (#300)
const shareDescriptionField = ref(null)
const fitShareDescription = () => {
  const field = shareDescriptionField.value
  if (!field) return
  field.style.height = 'auto'
  field.style.height = `${field.scrollHeight + field.offsetHeight - field.clientHeight}px`
}
watch(shareDescription, () => nextTick(fitShareDescription))
// A new width wraps the text differently (window resize, phone rotation); a new height is our own doing
let shareDescriptionWidth = 0
const shareDescriptionResize =
  typeof ResizeObserver === 'undefined'
    ? null
    : new ResizeObserver(([entry]) => {
        if (entry.contentRect.width === shareDescriptionWidth) return
        shareDescriptionWidth = entry.contentRect.width
        fitShareDescription()
      })
watch(shareDescriptionField, (field, previous) => {
  if (previous) shareDescriptionResize?.unobserve(previous)
  if (field) shareDescriptionResize?.observe(field)
})
onBeforeUnmount(() => shareDescriptionResize?.disconnect())
const isPaused = ref(false)
const pauseLabel = computed(() => isPaused.value
  ? t.value('uploader.resume', 'Resume upload')
  : t.value('uploader.pause', 'Pause upload'))
const currentFileName = ref('')
const currentFileIndex = ref(0)
const totalFiles = ref(0)
const currentChunk = ref(0)
const totalChunks = ref(0)
const currentFileProgress = ref(0)
const currentFileUploadedBytes = ref(0)
const currentFileTotalBytes = ref(0)
const currentFilePath = ref('')
const completedFiles = ref([])
// Path of each file uploading right now, mapped to its percentage
const activeUploads = ref({})
const uploadStartTime = ref(null)
const uploadTick = ref(0) // Reactive trigger for time-based computed properties
let uploadTickInterval = null
onBeforeUnmount(() => clearInterval(uploadTickInterval))

// Speed calculation baseline (reset on pause/resume to keep speed accurate)
const speedBaselineTime = ref(null)
const speedBaselineBytes = ref(0)
const accumulatedElapsedTime = ref(0) // Track total elapsed time across pause/resume cycles
const lastKnownSpeed = ref(0) // Store speed before pausing

// Upload speed and time tracking
const uploadSpeed = computed(() => {
  // eslint-disable-next-line no-unused-vars
  const _ = uploadTick.value // Force reactivity on tick
  // When paused (no baseline time), return the last known speed
  if (!speedBaselineTime.value) return lastKnownSpeed.value
  const bytesSinceBaseline = uploadedBytes.value - speedBaselineBytes.value
  if (bytesSinceBaseline <= 0) return lastKnownSpeed.value
  const elapsedSeconds = (Date.now() - speedBaselineTime.value) / 1000
  if (elapsedSeconds <= 0) return lastKnownSpeed.value
  return bytesSinceBaseline / elapsedSeconds // bytes per second
})

const timeElapsed = computed(() => {
  // eslint-disable-next-line no-unused-vars
  const _ = uploadTick.value // Force reactivity on tick
  if (!speedBaselineTime.value) return accumulatedElapsedTime.value
  return accumulatedElapsedTime.value + (Date.now() - speedBaselineTime.value) / 1000 // seconds
})

const timeRemaining = computed(() => {
  if (uploadSpeed.value <= 0 || totalBytes.value === 0) return 0
  const bytesRemaining = totalBytes.value - uploadedBytes.value
  return bytesRemaining / uploadSpeed.value // seconds
})
const timeRemainingText = computed(() =>
  niceTime(timeRemaining.value, {
    h: t.value('uploader.time_remaining_hours_suffix', 'h'),
    m: t.value('uploader.time_remaining_minutes_suffix', 'm'),
    s: t.value('uploader.time_remaining_suffix', 's')
  })
)
const expiryValue = ref(domData().default_expiry_time)
const expiryUnit = ref('days')
const errors = ref({
  shareName: null
})

const shareFormPassword = ref('')
const shareFormPasswordConfirm = ref('')

const sharePassword = ref('')
const sharePasswordConfirm = ref('')

const passwordFormErrors = ref({
  password: null,
  passwordConfirm: null
})

const recipients = ref([])

// Interrupted upload detection
const UPLOAD_STATE_KEY = 'erugo_upload_in_progress'
const showInterruptedUploadPanel = ref(false)
const interruptedUploadInfo = ref(null)

// Save upload state to localStorage when upload starts
const saveUploadState = () => {
  const state = {
    timestamp: Date.now(),
    fileCount: uploadBasket.value.length,
    totalSize: totalSize.value,
    files: uploadBasket.value.map(f => ({
      name: f.name,
      size: f.size,
      path: f.path || '',
      fullPath: f.fullPath || f.name
    })),
    shareName: shareName.value,
    shareDescription: shareDescription.value
  }
  try {
    localStorage.setItem(UPLOAD_STATE_KEY, JSON.stringify(state))
  } catch (e) {
    console.warn('Failed to save upload state to localStorage:', e)
  }
}

// Clear upload state from localStorage
const clearUploadState = () => {
  try {
    localStorage.removeItem(UPLOAD_STATE_KEY)
  } catch (e) {
    console.warn('Failed to clear upload state from localStorage:', e)
  }
}

// Check for interrupted upload on mount
const checkForInterruptedUpload = () => {
  try {
    const savedState = localStorage.getItem(UPLOAD_STATE_KEY)
    if (savedState) {
      const state = JSON.parse(savedState)
      // Only show if the saved state is less than 7 days old
      const maxAge = 7 * 24 * 60 * 60 * 1000 // 7 days in milliseconds
      if (Date.now() - state.timestamp < maxAge) {
        interruptedUploadInfo.value = state
        showInterruptedUploadPanel.value = true
      } else {
        // Clear old state
        clearUploadState()
      }
    }
  } catch (e) {
    console.warn('Failed to check for interrupted upload:', e)
    clearUploadState()
  }
}

const dismissInterruptedUploadPanel = () => {
  showInterruptedUploadPanel.value = false
}

const dismissAndClearInterruptedUpload = () => {
  showInterruptedUploadPanel.value = false
  clearUploadState()
}

onMounted(async () => {
  //grab the max share size from the health check
  const health = await getHealth()
  maxShareSize.value = health.max_share_size

  // Check for interrupted upload. Only the upload page saves one, so only it
  // offers to pick it up again.
  if (!addingToShare.value) {
    checkForInterruptedUpload()
  }
})

watch(currentlyUploading, (uploading) => emit('uploading', uploading))

const showFilePicker = () => {
  fileInput.value.webkitdirectory = false
  fileInput.value.click()
}

const showFolderPicker = () => {
  fileInput.value.webkitdirectory = true
  fileInput.value.click()
}

const resetFileInput = () => {
  fileInput.value.value = null
}

const dropzone = ref(null)

const handleDrop = (e) => {
  e.preventDefault()
  e.stopPropagation()
  dropBoxRemoveActiveClass()

  const items = e.dataTransfer.items || []

  for (const item of items) {
    if (item.kind === 'file') {
      // For Chromium-based browsers
      const entry = item.webkitGetAsEntry?.()
      if (entry?.isDirectory) {
        // A single-file share can't take a folder
        if (replacing.value) continue
        console.log(`Got directory: ${entry.name}`)
        recurseDirectory(entry, entry.name)
        continue
      }

      const file = item.getAsFile()
      if (file) {
        pushFile(file, '')
        // Replacing takes the first file dropped
        if (replacing.value) break
      }
    }
  }
}

const handleFileSelect = (event) => {
  const files = event.target.files

  if (files.length > 0) {
    for (let i = 0; i < files.length; i++) {
      const file = files[i]

      // Check if it's a directory (webkitdirectory attribute adds a webkitRelativePath property)
      if (file.webkitRelativePath) {
        // Extract directory path from the webkitRelativePath
        const pathParts = file.webkitRelativePath.split('/')
        const directoryPath = pathParts.slice(0, -1).join('/')

        // Create file with path information
        const fileWithPath = new File([file], file.name, {
          type: file.type,
          lastModified: file.lastModified
        })

        fileWithPath.path = directoryPath
        fileWithPath.fullPath = file.webkitRelativePath
        pushFile(fileWithPath)
      } else {
        // Regular file
        pushFile(file)
      }
    }
  }

  resetFileInput()
}

const recurseDirectory = (entry, path) => {
  if (!entry || typeof entry.createReader !== 'function') {
    console.error('Invalid directory entry:', entry)
    return
  }

  console.log(`Recursing directory: ${path}`)
  const reader = entry.createReader()

  // Read entries in batches (the API might not return all entries at once)
  const readAllEntries = () => {
    reader.readEntries(
      (entries) => {
        if (entries.length === 0) {
          // No more entries, we're done with this directory
          return
        }

        for (const childEntry of entries) {
          if (childEntry.isDirectory) {
            recurseDirectory(childEntry, `${path}/${childEntry.name}`)
          } else if (childEntry.isFile) {
            childEntry.file(
              (file) => {
                // Create file with path information
                const fileWithPath = new File([file], file.name, {
                  type: file.type,
                  lastModified: file.lastModified
                })
                // Add path information
                fileWithPath.path = path
                fileWithPath.fullPath = `${path}/${file.name}`
                pushFile(fileWithPath)
              },
              (error) => {
                console.error('Error getting file:', error)
              }
            )
          }
        }

        // Continue reading more entries (the API might return entries in batches)
        readAllEntries()
      },
      (error) => {
        console.error('Error reading directory entries:', error)
      }
    )
  }

  readAllEntries()
}

const pushFile = (file) => {
  const ignore = ['.DS_Store', 'Thumbs.db', 'desktop.ini']

  if (ignore.includes(file.name)) {
    return
  }

  // Replacing takes one file, so a new one takes the place of the last. If
  // the share was named after its old file, it follows the new one.
  if (replacing.value) {
    const oldFileName = uploadBasket.value[0]?.name ?? props.targetShare.files?.[0]?.name
    if (shareName.value === '' || shareName.value === oldFileName) {
      shareName.value = file.name
    }
    uploadBasket.value = [file]
    return
  }

  // Check if the file has path information
  const fileKey = file.fullPath || file.name

  // Check if the file is already in the upload basket using the full path if available
  if (!uploadBasket.value.some((item) => (item.fullPath || item.name) === fileKey)) {
    uploadBasket.value.push(file)

    // If the share name is empty, set it to the top-level directory name or file name
    if (shareName.value === '' && !addingToShare.value) {
      if (file.path) {
        // Use the top directory name
        const topDir = file.path.split('/')[0]
        shareName.value = topDir
      } else {
        shareName.value = file.name
      }
    }
  }
}

const removeFile = (file) => {
  uploadBasket.value = withoutFile(uploadBasket.value, file)
}

const totalSize = computed(() => {
  return uploadBasket.value.reduce((acc, file) => acc + file.size, 0)
})

// Added files count towards the max share size along with the share's own.
// A replaced file doesn't, since it goes.
const existingShareSize = computed(() => {
  if (!addingToShare.value || replacing.value) return 0
  const share = props.targetShare
  return Number(share.size) || (share.files || []).reduce((acc, file) => acc + (Number(file.size) || 0), 0)
})
const shareSizeAfterUpload = computed(() => existingShareSize.value + totalSize.value)

const uploadFiles = async () => {
  if (currentlyUploading.value || !uploadBasket.value.length) return
  if (shareSizeAfterUpload.value > maxShareSize.value) {
    toast.error(t.value('uploader.size_exceeded', 'This share exceeds the {limit} size limit.', {
      limit: niceFileSize(maxShareSize.value)
    }))
    return
  }

  const uploadId = simpleUUID()
  currentlyUploading.value = true
  isPaused.value = false
  uploadStartTime.value = Date.now()
  // Initialize speed baseline for accurate speed calculation
  speedBaselineTime.value = Date.now()
  speedBaselineBytes.value = 0
  accumulatedElapsedTime.value = 0
  // Start tick interval for updating time-based computed properties
  if (uploadTickInterval) clearInterval(uploadTickInterval)
  uploadTickInterval = setInterval(() => {
    uploadTick.value++
  }, 1000)
  uploadController.resumeUpload()

  await doTusUpload(uploadId)
}

// Into a new share, or into targetShare. Either way the progress and the end
// come back the same.
const startUpload = (uploadId, onProgress, onComplete, onError) => {
  if (addingToShare.value) {
    const newName = replacing.value ? shareName.value.trim() || null : null
    return uploadFilesToShare(
      uploadBasket.value,
      props.targetShare.id,
      props.targetMode,
      newName,
      onProgress,
      onComplete,
      onError
    )
  }
  return uploadFilesInChunks(
    uploadBasket.value,
    uploadId,
    shareName.value,
    shareDescription.value,
    recipients.value,
    expiryDateFrom(expiryValue.value, expiryUnit.value),
    sharePassword.value,
    sharePasswordConfirm.value,
    onProgress,
    onComplete,
    onError
  )
}

const doTusUpload = async (uploadId) => {
  const pageTitleAtStart = document.title
  const reportError = (error) => {
    console.error('Upload error:', error)
    toast.error(t.value('uploader.upload_failed', 'Upload failed. {reason}', { reason: error.message }))
  }

  try {
    await getMyProfile()
    if (!addingToShare.value) saveUploadState()
    showInterruptedUploadPanel.value = false

    await startUpload(
      uploadId,
      (progress) => {
        uploadProgress.value = progress.percentage
        uploadedBytes.value = progress.uploadedBytes
        totalBytes.value = progress.totalBytes

        if (progress.currentFileName) {
          currentFileName.value = progress.currentFileName
        }

        if (progress.currentFile && progress.totalFiles) {
          currentFileIndex.value = progress.currentFile
          totalFiles.value = progress.totalFiles
        }

        if (progress.currentChunk && progress.totalChunks) {
          currentChunk.value = progress.currentChunk
          totalChunks.value = progress.totalChunks
        }

        // Per-file progress and tracking
        if (progress.currentFileProgress !== undefined) {
          currentFileProgress.value = progress.currentFileProgress
          currentFileUploadedBytes.value = progress.currentFileUploadedBytes
          currentFileTotalBytes.value = progress.currentFileTotalBytes
        }

        // Several files can upload at once, so the uploader reports which
        // are in progress and which have finished.
        if (progress.activeUploads) {
          activeUploads.value = progress.activeUploads
        }
        if (progress.completedFilePaths) {
          completedFiles.value = progress.completedFilePaths
          if (progress.currentFilePath) {
            currentFilePath.value = progress.currentFilePath
          }
        } else if (progress.currentFilePath) {
          // Bundled uploads only report one file at a time
          // If the file changed, mark the previous one as completed
          if (currentFilePath.value && currentFilePath.value !== progress.currentFilePath) {
            if (!completedFiles.value.includes(currentFilePath.value)) {
              completedFiles.value.push(currentFilePath.value)
            }
          }
          currentFilePath.value = progress.currentFilePath
        }

        //set the page title to the progress
        document.title = `${Math.round(progress.percentage)}% - ${currentFileName.value}`
      },
      (result) => {
        // Mark the last file as completed
        if (currentFilePath.value && !completedFiles.value.includes(currentFilePath.value)) {
          completedFiles.value.push(currentFilePath.value)
        }
        if (addingToShare.value) {
          // The share already has its link, so there's no panel to show it
          emit('done', result.data.share)
          emitter.emit('shareUpdated', result.data.share)
        } else {
          // Clear the interrupted upload state on successful completion
          clearUploadState()
          if (store.isGuest()) {
            thankGuestForUpload()
          } else {
            showSharePanel(createShareURL(result.data.share.long_id))
            // The My Shares panel beside the uploader picks this up
            emitter.emit('shareCreated', result.data.share)
          }
        }
        uploadBasket.value = []
        shareName.value = ''
        shareDescription.value = ''
      },
      reportError
    )
  } catch (error) {
    reportError(error)
  } finally {
    document.title = pageTitleAtStart
    currentlyUploading.value = false
    resetUploadState()
  }
}

const resetUploadState = () => {
  // Stop the tick interval
  if (uploadTickInterval) {
    clearInterval(uploadTickInterval)
    uploadTickInterval = null
  }
  uploadProgress.value = 0
  uploadedBytes.value = 0
  totalBytes.value = 0
  currentFileName.value = ''
  currentFileIndex.value = 0
  totalFiles.value = 0
  currentChunk.value = 0
  totalChunks.value = 0
  currentFileProgress.value = 0
  currentFileUploadedBytes.value = 0
  currentFileTotalBytes.value = 0
  currentFilePath.value = ''
  completedFiles.value = []
  activeUploads.value = {}
  uploadStartTime.value = null
  speedBaselineTime.value = null
  speedBaselineBytes.value = 0
  accumulatedElapsedTime.value = 0
  lastKnownSpeed.value = 0
  uploadTick.value = 0
}

const createShareURL = (longId) => {
  const currentUrl = window.location.href
  const baseUrl = currentUrl.split('/').slice(0, -1).join('/')
  return `${baseUrl}/shares/${longId}`
}

const thankGuestForUpload = () => {
  logout()
  store.setMode('thank_guest_for_upload')
}

const showSharePanel = (url) => {
  sharePanelVisible.value = true
  shareUrl.value = url
}

const showCopySuccess = ref(false)

const copyShareUrl = async () => {
  try {
    await navigator.clipboard.writeText(shareUrl.value)
    showCopySuccess.value = true
    setTimeout(() => {
      showCopySuccess.value = false
    }, 1000)
  } catch {
    toast.error(t.value('settings.myShares.link_copy_failed'))
  }
}

const removeRecipient = (recipient) => {
  recipients.value = recipients.value.filter((item) => item !== recipient)
}

const addRecipient = () => {
  const recipient = {
    id: Symbol('recipient'),
    email: null,
    name: null,
    showPopover: true
  }
  recipients.value.push(recipient)
}

const togglePause = () => {
  isPaused.value = !isPaused.value
  console.log(isPaused.value ? 'Upload paused' : 'Upload resumed')
  if (isPaused.value) {
    // Pausing: save current speed before stopping
    lastKnownSpeed.value = uploadSpeed.value
    // Accumulate elapsed time so far
    if (speedBaselineTime.value) {
      accumulatedElapsedTime.value += (Date.now() - speedBaselineTime.value) / 1000
    }
    speedBaselineTime.value = null // Stop time tracking while paused
    uploadController.pauseUpload()
  } else {
    // Resuming: reset baseline for fresh speed calculation
    speedBaselineTime.value = Date.now()
    speedBaselineBytes.value = uploadedBytes.value
    uploadController.resumeUpload()
  }
}

const showExpirySettings = ref(false)
const toggleExpirySettings = () => {
  showExpirySettings.value = !showExpirySettings.value
}

const showPasswordForm = ref(false)
const showFormPassword = ref(false)
const showPasswordCopySuccess = ref(false)
const passwordInput = ref(null)
const passwordConfirmInput = ref(null)

const openPasswordForm = () => {
  shareFormPassword.value = sharePassword.value
  shareFormPasswordConfirm.value = sharePasswordConfirm.value
  passwordFormErrors.value = {}
  showPasswordCopySuccess.value = false
  showFormPassword.value = false
  showPasswordForm.value = true
}

const passwordProtected = computed(() => {
  return (
    sharePassword.value.length > 0 &&
    sharePasswordConfirm.value.length > 0 &&
    sharePassword.value === sharePasswordConfirm.value
  )
})

const setPassword = () => {
  passwordFormErrors.value.password = null
  passwordFormErrors.value.passwordConfirm = null

  if (shareFormPassword.value.length === 0) {
    passwordFormErrors.value.password = t.value('uploader.password_required')
    passwordInput.value.focus()
    return
  }

  if (shareFormPasswordConfirm.value.length === 0) {
    passwordFormErrors.value.passwordConfirm = t.value('uploader.password_confirmation_required')
    passwordConfirmInput.value.focus()
    return
  }

  if (shareFormPassword.value !== shareFormPasswordConfirm.value) {
    passwordFormErrors.value.passwordConfirm = t.value('uploader.password_mismatch')
    passwordConfirmInput.value.focus()
    return
  }

  sharePassword.value = shareFormPassword.value
  sharePasswordConfirm.value = shareFormPasswordConfirm.value
  showPasswordForm.value = false
}

const generateSharePassword = () => {
  const password = generatePassword()
  shareFormPassword.value = password
  shareFormPasswordConfirm.value = password
  showPasswordCopySuccess.value = false
  passwordFormErrors.value.password = null
  passwordFormErrors.value.passwordConfirm = null
  // Show it, otherwise the user can't see what was made
  showFormPassword.value = true
}

const copySharePassword = async () => {
  if (!shareFormPassword.value) return
  try {
    await navigator.clipboard.writeText(shareFormPassword.value)
    showPasswordCopySuccess.value = true
    setTimeout(() => {
      showPasswordCopySuccess.value = false
    }, 2000)
  } catch (e) {
    toast.error(t.value('uploader.copy_password_failed'))
  }
}

const removePassword = () => {
  sharePassword.value = ''
  sharePasswordConfirm.value = ''
  passwordFormErrors.value.password = null
  passwordFormErrors.value.passwordConfirm = null
  shareFormPassword.value = ''
  shareFormPasswordConfirm.value = ''
  showFormPassword.value = false
  showPasswordForm.value = false
}

const handleDragOver = (e) => {
  e.preventDefault()
  e.stopPropagation()
  dropBoxAddActiveClass()
}

const handleDragLeave = (e) => {
  e.preventDefault()
  e.stopPropagation()
  dropBoxRemoveActiveClass(e)
}

const dropBoxAddActiveClass = () => {
  dropzone.value.classList.add('active')
}

const dropBoxRemoveActiveClass = (e) => {
  if (e == null) {
    dropzone.value.classList.remove('active')
  } else if (!dropzone.value.contains(e.relatedTarget)) {
    dropzone.value.classList.remove('active')
  }
}

const handleDropzoneClick = (e) => {
  if (e.target === dropzone.value) {
    showFilePicker()
  }
}


const fileTree = computed(() => filesByDirectory(uploadBasket.value))
</script>

<template>
  <div class="upload-form">
    <template v-if="!currentlyUploading">
      <div class="buttons">
        <button type="button" class="upload-files block text-large" @click="showFilePicker">
          <FilePlus aria-hidden="true" />
          {{ replacing ? $t('uploader.choose_file') : $t('Add Files') }}
        </button>
        <button type="button" class="upload-folder block text-large secondary" @click="showFolderPicker" v-if="!replacing">
          <FolderPlus aria-hidden="true" />
          {{ $t('Add Folders') }}
        </button>
      </div>
      <div class="max-size-label" :class="{ exceeded: shareSizeAfterUpload > maxShareSize }">
        {{ niceFileSize(shareSizeAfterUpload) }} / {{ niceFileSize(maxShareSize) }}
      </div>
    </template>
    <div v-else class="progress-bar-container">
      <div class="progress-bar-text">
        <template v-if="uploadProgress < 100">
          <strong>{{ Math.round(uploadProgress) }}%</strong>
          <div class="progress-stats">
            <span>{{ niceFileSize(Math.round(uploadSpeed)) }}/s</span>
            <span>{{ timeRemainingText }} {{ t('uploader.time_remaining_text', 'remaining') }}</span>
            <span v-if="currentFileName">{{ currentFileIndex }} / {{ totalFiles }}</span>
          </div>
        </template>
        <span v-else>{{ $t('Processing uploaded files') }}</span>
      </div>
      <button
        v-if="uploadProgress < 100 || isPaused"
        type="button"
        class="pause-button"
        :aria-label="pauseLabel"
        :title="pauseLabel"
        @click="togglePause"
      >
        <Play v-if="isPaused" aria-hidden="true" />
        <Pause v-else aria-hidden="true" />
      </button>
      <div
        class="progress-bar"
        role="progressbar"
        :aria-label="$t('uploader.upload', 'Upload')"
        :aria-valuenow="Math.round(uploadProgress)"
      >
        <div class="progress-bar-fill" :style="{ width: `${uploadProgress}%` }"></div>
      </div>
    </div>
  </div>
  <!-- A share that already exists keeps its own expiry, recipients, message and password -->
  <div class="expiry-settings-container" v-if="!addingToShare">
    <button type="button" class="expiry-label" :aria-expanded="showExpirySettings" @click="toggleExpirySettings">
      <Clock9 aria-hidden="true" />
      {{ $t('uploader.expiry_label', { value: expiryValue, unit: t('uploader.expiry_unit.' + expiryUnit, { value: Number(expiryValue) }) }) }}
      <ChevronDown aria-hidden="true" />
    </button>
    <div class="expiry-settings" :class="{ visible: showExpirySettings }" :inert="!showExpirySettings">
      <ExpiryPicker v-model:value="expiryValue" v-model:unit="expiryUnit" :max-days="maxExpiryDays()" />
    </div>
  </div>
  <div class="upload-basket-details pt-2" v-if="!addingToShare || replacing">
    <div class="recipients" v-if="!store.isGuest() && !addingToShare">
      <button type="button" class="uploader-add-recipient" @click="addRecipient">
        <Plus aria-hidden="true" />
        {{ $t('Add Recipient') }}
      </button>
      <div class="recipient-list">
        <template v-if="recipients.length > 0">
          <Recipient
            v-for="recipient in recipients"
            :key="recipient.id"
            :recipient="recipient"
            @remove="removeRecipient"
            :ref="`recipient-${recipient.email}`"
          />
        </template>
        <template v-else>
          <div class="recipient-list-empty">{{ $t("We'll provide you with a link instead.") }}</div>
        </template>
      </div>
    </div>

    <div class="input-container mb-0">
      <input
        type="text"
        v-model="shareName"
        :placeholder="$t('Share Name')"
        :aria-label="$t('Share Name')"
        required
        :class="{ error: errors.shareName }"
        class="mb-0"
        id="share-name"
        name="share-name"
        autocomplete="share-name"
        v-if="!store.isGuest()"
      />
      <div class="error-message" v-if="errors.shareName">
        {{ errors.shareName }}
      </div>
    </div>

    <div class="input-container mt-0 mb-0" v-if="!addingToShare">
      <textarea
        ref="shareDescriptionField"
        v-model="shareDescription"
        :placeholder="$t('Message to share recipients (optional)')"
        :aria-label="$t('Message to share recipients (optional)')"
        :class="{ error: errors.shareDescription }"
        rows="1"
        class="mt-0 mb-0 share-message"
        v-if="!store.isGuest()"
      />
      <div class="error-message" v-if="errors.shareDescription">
        {{ errors.shareDescription }}
      </div>
    </div>
  </div>
  <div class="upload-basket">
    <div
      class="basket-items dropzone"
      @drop="handleDrop"
      @dragenter="handleDragOver"
      @dragover.prevent.stop
      @dragleave="handleDragLeave($event)"
      @click="handleDropzoneClick"
      ref="dropzone"
    >
      <template v-if="uploadBasket.length > 0">
        <directory-item 
          :structure="fileTree"
          :is-root="true" 
          @remove-file="removeFile"
          :is-uploading="currentlyUploading"
          :current-uploading-file="currentFilePath"
          :current-file-progress="currentFileProgress"
          :completed-files="completedFiles"
          :active-uploads="activeUploads"
        />
      </template>

      <div class="upload-basket-empty" v-else>
        <div class="upload-basket-empty-text">
          <CircleSlash2 />
          {{ $t('No files added yet') }}
        </div>
      </div>
    </div>
  </div>

  <div class="upload-button-container">
    <div class="container-fluid">
      <div class="row align-items-center">
        <div class="col d-flex align-items-center justify-content-end">
          <button
            class="upload-button block"
            :disabled="uploadBasket.length === 0 || currentlyUploading"
            @click="uploadFiles"
            :class="{ uploading: currentlyUploading }"
          >
            <div class="loader" v-if="currentlyUploading">
              <Loader />
            </div>
            <Upload v-else />
            <template v-if="uploadBasket.length > 0 && currentlyUploading">
              {{ $t('uploading.files', 'Uploading {value} files', { value: uploadBasket.length }) }}
            </template>
            <template v-if="uploadBasket.length > 0 && !currentlyUploading">
              <template v-if="replacing">{{ $t('settings.myShares.replace_file') }}</template>
              <template v-else-if="addingToShare">
                {{ $t('uploader.add_to_share', { value: uploadBasket.length }) }}
              </template>
              <template v-else>
                {{ $t('upload.files', 'Upload {value} files', { value: uploadBasket.length }) }}
              </template>
            </template>
            <template v-if="uploadBasket.length === 0">{{ $t('uploader.upload', 'Upload') }}</template>
          </button>
        </div>

        <div class="ps-0 col-auto" v-if="!addingToShare">
          <button
            type="button" class="icon-only secondary" @click="openPasswordForm" aria-haspopup="dialog"
            :aria-label="$t('settings.title.share.password_protect')"
            :title="$t('settings.title.share.password_protect')"
          >
            <Lock v-if="passwordProtected" />
            <LockOpen v-else />
          </button>
        </div>
      </div>
    </div>
  </div>

  <input
    type="file"
    @change="handleFileSelect"
    style="display: none"
    webkitdirectory
    directory
    ref="fileInput"
    :multiple="!replacing"
  />
  <div class="sharePanel" :class="{ visible: sharePanelVisible }" :inert="!sharePanelVisible">
    <div class="sharePanel-content">
      <button type="button" class="sharePanel-close" :aria-label="$t('settings.close')" @click="sharePanelVisible = false">
        <X />
      </button>
      <div class="sharePanel-title">{{ $t('Share URL') }}</div>
      <div class="sharePanel-url">
        {{ shareUrl }}
        <button class="sharePanel-copy-button icon-only" :aria-label="$t('settings.myShares.copy_link')" @click="copyShareUrl">
          <Check v-if="showCopySuccess" />
          <Copy v-else />
        </button>
      </div>
    </div>
  </div>

  <SlideUpSheet
    v-if="!addingToShare"
    v-model:open="showPasswordForm"
    :description="$t('settings.share.password_protect_description')"
    teleport-to="body"
  >
    <template #title><Lock aria-hidden="true" />{{ $t('settings.title.share.password_protect') }}</template>
    <form class="sheet-form" id="share-password-form" novalidate @submit.prevent="setPassword">
      <div>
        <label for="edit_share_password">{{ $t('settings.share.password') }}</label>
        <div class="password-input-group">
          <input
            id="edit_share_password"
            ref="passwordInput"
            v-model="shareFormPassword"
            :type="showFormPassword ? 'text' : 'password'"
            :aria-invalid="!!passwordFormErrors.password"
            :aria-describedby="passwordFormErrors.password ? 'share-password-error' : undefined"
            autocomplete="new-password"
            required
            data-autofocus
            @input="passwordFormErrors = {}; showPasswordCopySuccess = false"
          />
          <div class="password-input-actions">
            <button
              type="button"
              @click="showFormPassword = !showFormPassword"
              :title="showFormPassword ? $t('uploader.hide_password') : $t('uploader.show_password')"
              :aria-label="showFormPassword ? $t('uploader.hide_password') : $t('uploader.show_password')"
            >
              <EyeOff v-if="showFormPassword" />
              <Eye v-else />
            </button>
            <button
              type="button"
              @click="copySharePassword"
              :disabled="!shareFormPassword"
              :title="$t('uploader.copy_password')"
              :aria-label="$t('uploader.copy_password')"
            >
              <Check v-if="showPasswordCopySuccess" />
              <Copy v-else />
            </button>
          </div>
        </div>
        <span v-if="passwordFormErrors.password" class="field-error" id="share-password-error" role="alert">
          {{ passwordFormErrors.password }}
        </span>
      </div>
      <div>
        <label for="edit_share_password_confirm">{{ $t('settings.share.password_confirm') }}</label>
        <input
          id="edit_share_password_confirm"
          ref="passwordConfirmInput"
          v-model="shareFormPasswordConfirm"
          :type="showFormPassword ? 'text' : 'password'"
          :aria-invalid="!!passwordFormErrors.passwordConfirm"
          :aria-describedby="passwordFormErrors.passwordConfirm ? 'share-confirm-error' : undefined"
          autocomplete="new-password"
          required
          @input="passwordFormErrors.passwordConfirm = null"
        />
        <span v-if="passwordFormErrors.passwordConfirm" class="field-error" id="share-confirm-error" role="alert">
          {{ passwordFormErrors.passwordConfirm }}
        </span>
      </div>
      <div class="password-tools">
        <button type="button" @click="generateSharePassword">
          <Dices aria-hidden="true" />{{ $t('uploader.generate_password') }}
        </button>
        <button v-if="passwordProtected" type="button" class="remove-password" @click="removePassword">
          <LockOpen aria-hidden="true" />{{ $t('settings.share.remove_password') }}
        </button>
      </div>
    </form>
    <template #footer-end>
      <button type="submit" form="share-password-form">
        <Lock aria-hidden="true" />{{ $t('button.share.password_protect') }}
      </button>
      <button type="button" class="secondary" @click="showPasswordForm = false">
        <CircleX aria-hidden="true" />{{ $t('settings.cancel') }}
      </button>
    </template>
  </SlideUpSheet>

  <!-- Interrupted Upload Panel -->
  <div
    class="user-form-overlay interrupted-upload-panel"
    :inert="!showInterruptedUploadPanel"
    :class="{ active: showInterruptedUploadPanel }"
    @click="(e) => !e.target.closest('.user-form') && dismissInterruptedUploadPanel()"
  >
    <div class="user-form">
      <h2>
        <RotateCcw />
        {{ $t('uploader.interrupted_upload.title', 'Interrupted Upload Detected') }}
      </h2>

      <div class="interrupted-upload-content">
        <p>
          {{ $t('uploader.interrupted_upload.description', 'It looks like you had an upload in progress that was interrupted.') }}
        </p>

        <div class="interrupted-upload-details" v-if="interruptedUploadInfo">
          <div class="detail-row">
            <strong>{{ $t('uploader.interrupted_upload.files', 'Files') }}:</strong>
            <span>{{ interruptedUploadInfo.fileCount }}</span>
          </div>
          <div class="detail-row">
            <strong>{{ $t('uploader.interrupted_upload.total_size', 'Total Size') }}:</strong>
            <span>{{ niceFileSize(interruptedUploadInfo.totalSize) }}</span>
          </div>
          <div class="detail-row" v-if="interruptedUploadInfo.shareName">
            <strong>{{ $t('uploader.interrupted_upload.share_name', 'Share Name') }}:</strong>
            <span>{{ interruptedUploadInfo.shareName }}</span>
          </div>
        </div>

        <div class="interrupted-upload-instructions">
          <p>
            <strong>{{ $t('uploader.interrupted_upload.how_to_resume', 'To resume your upload:') }}</strong>
          </p>
          <ol>
            <li>{{ $t('uploader.interrupted_upload.step1', 'Select the same files you were uploading before') }}</li>
            <li>{{ $t('uploader.interrupted_upload.step2', 'Click Upload - the upload will automatically continue from where it left off') }}</li>
          </ol>
          <p class="note">
            {{ $t('uploader.interrupted_upload.note', 'Note: For resume to work, the files must be identical to the ones you were uploading (same name, size, and content).') }}
          </p>
        </div>
      </div>

      <div class="button-bar">
        <button @click="dismissInterruptedUploadPanel">
          <Check />
          {{ $t('uploader.interrupted_upload.got_it', 'Got it') }}
        </button>
        <button class="secondary" @click="dismissAndClearInterruptedUpload">
          <X />
          {{ $t('uploader.interrupted_upload.start_fresh', 'Start Fresh') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">

@mixin blur-background($blur-amount) {
  backdrop-filter: blur($blur-amount);
}

@mixin flex-row {
  display: flex;
  flex-direction: row;
  align-items: center;
}

@mixin flex-column {
  display: flex;
  flex-direction: column;
  align-items: center;
}


.sharePanel {
  button.sharePanel-close {
    width: 32px;
    height: 32px;
    margin: 0;
    background: transparent;
  }

  .sharePanel-content .sharePanel-url {
    height: auto;
    gap: 8px;
    overflow-wrap: anywhere;
    button { flex: none; }
  }
}

.sheet-form {
  .password-input-group {
    position: relative;
    input { padding-right: 88px; }
  }

  .password-input-actions {
    position: absolute;
    inset: 0 6px 0 auto;
    display: flex;
    align-items: center;
    gap: 2px;
  }

  .password-tools {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 4px 12px;
  }

  .password-input-actions button, .password-tools button {
    margin: 0;
    padding: 0 8px;
    width: auto;
    min-height: 36px;
    height: auto;
    gap: 7px;
    font-size: 14px;
    font-weight: 500;
    line-height: 1.3;
    border-radius: 8px;
    color: var(--link-color);
    background: transparent;

    svg { flex: none; width: 17px; height: 17px; margin: 0; }
    &:disabled { opacity: 0.45; }
    &:hover, &:focus-visible { background: color-mix(in srgb, currentColor 9%, transparent); }
    &.remove-password { color: var(--color-danger); }
  }

  .password-input-group .password-input-actions button {
    width: 36px;
    color: var(--input-text-color);
  }
}

.user-form-overlay {
  border-radius: var(--panel-border-radius) var(--panel-border-radius) 0 0;
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background: var(--overlay-background-color);
  @include blur-background(10px);
  z-index: 230;
  opacity: 0;
  pointer-events: none;
  transition: all 0.3s ease;

  h2 {
    margin-bottom: 10px;
    font-size: 24px;
    color: var(--panel-text-color);
    display: flex;
    align-items: center;
    justify-content: center;

    svg {
      width: 24px;
      height: 24px;
      margin-right: 10px;
    }
  }

  .user-form {
    position: absolute;
    bottom: 0;
    left: 50%;
    transform: translate(-50%, 100%);
    width: min(500px, 100vw);
    max-height: 100%;
    overflow-y: auto;
    background: var(--panel-background-color);
    color: var(--panel-text-color);
    padding: 20px;
    border-radius: var(--panel-border-radius) var(--panel-border-radius) 0 0;
    box-shadow: 0 0 100px 0 rgba(0, 0, 0, 0.5);
    @include flex-column;
    align-items: flex-start;
    justify-content: flex-start;
    gap: 10px;
    transition: all 0.3s ease;

    button {
      display: block;
      width: 100%;
    }

  }

  &.active {
    opacity: 1;
    pointer-events: auto;

    .user-form {
      transform: translate(-50%, 0%);
    }
  }
}

// Interrupted upload panel specific styles
.interrupted-upload-panel {
  .user-form {
    max-width: min(550px, 100vw);
  }

  h2 {
    justify-content: flex-start;
  }

  .interrupted-upload-content {
    width: 100%;
    text-align: left;

    p {
      margin: 0 0 12px 0;
      line-height: 1.5;
    }

    .interrupted-upload-details {
      background: var(--panel-item-background-color);
      border-radius: 8px;
      padding: 12px 16px;
      margin-bottom: 16px;

      .detail-row {
        display: flex;
        justify-content: space-between;
        padding: 4px 0;

        strong {
          color: var(--panel-text-color);
          opacity: 0.8;
        }

        span {
          color: var(--panel-text-color);
        }
      }
    }

    .interrupted-upload-instructions {
      ol {
        margin: 8px 0 12px 0;
        padding-left: 20px;

        li {
          margin: 6px 0;
          line-height: 1.4;
        }
      }

      .note {
        font-size: 0.9em;
        opacity: 0.7;
        font-style: italic;
        margin-bottom: 0;
      }
    }
  }

  .button-bar {
    width: 100%;
    display: flex;
    gap: 10px;
  }
}
</style>
