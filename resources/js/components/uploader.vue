<script setup>
import { ref, computed, onMounted, watch, nextTick } from 'vue'
import {
  CircleSlash2,
  FilePlus,
  FolderPlus,
  Upload,
  Trash,
  Copy,
  X,
  Loader,
  Check,
  Plus,
  Pause,
  Play,
  Clock9,
  Lock,
  LockOpen,
  RotateCcw,
  Eye,
  EyeOff,
  Dices
} from 'lucide-vue-next'
import { generatePassword, niceFileSize, niceFileType, niceTime, simpleUUID } from '../utils'
import { getHealth, getMyProfile, uploadFilesInChunks, logout, getActiveReverseShareUploadSettings } from '../api'
import Recipient from './recipient.vue'
import { uploadController } from '../store'
import { domData } from '../domData'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { store, emitter } from '../store'
import DirectoryItem from './directory-item.vue'
const { t } = useTranslate()
const toast = useToast()
const fileInput = ref(null)
const sharePanelVisible = ref(false)
const shareUrl = ref('')
const currentlyUploading = ref(false)
const pendingFinalization = ref(null)
const retryFinalization = async () => {
  const retry = pendingFinalization.value
  if (!retry || currentlyUploading.value) return
  currentlyUploading.value = true
  try { await retry() } catch (error) {
    pendingFinalization.value = error.retryFinalization || null
    currentlyUploading.value = false
    alert(error.message)
  }
}
const uploadBasket = ref([])
const maxShareSize = ref(0)
const uploadProgress = ref(0)
const uploadedBytes = ref(0)
const totalBytes = ref(0)
const shareName = ref('')
const shareDescription = ref('')
const downloadSpeedLimitKbps = ref(0)
const activeReverseShareUpload = ref(false)
const PENDING_REVERSE_INVITE_KEY = 'erugo_pending_reverse_invite_id'
const pendingReverseInvite = ref(sessionStorage.getItem(PENDING_REVERSE_INVITE_KEY))
const activeReverseShareInviteId = ref(null)
const reverseUploadSpeedLimitKbps = ref(0)
const speedLimitOptions = [
  { value: 0, label: 'Unlimited' },
  { value: 1000, label: '1 Mbps' },
  { value: 2000, label: '2 Mbps' },
  { value: 5000, label: '5 Mbps' },
  { value: 10000, label: '10 Mbps' },
  { value: 20000, label: '20 Mbps' },
  { value: 25000, label: '25 Mbps' },
  { value: 50000, label: '50 Mbps' },
  { value: 75000, label: '75 Mbps' },
  { value: 100000, label: '100 Mbps' },
  { value: 200000, label: '200 Mbps' },
  { value: 500000, label: '500 Mbps' },
  { value: 1000000, label: '1 Gbps' }
]
const reverseUploadSpeedLabel = computed(() => {
  if (!reverseUploadSpeedLimitKbps.value) return t.value('custom_bandwidth.unlimited')
  return `${reverseUploadSpeedLimitKbps.value / 1000} Mbps`
})

const refreshReverseShareUploadSettings = async (waitForPending = false) => {
  const pendingInviteId = sessionStorage.getItem(PENDING_REVERSE_INVITE_KEY)
  pendingReverseInvite.value = pendingInviteId
  if (!pendingInviteId && !store.isGuest()) {
    activeReverseShareUpload.value = false
    activeReverseShareInviteId.value = null
    reverseUploadSpeedLimitKbps.value = 0
    return null
  }
  const attempts = waitForPending && pendingInviteId ? 20 : 1
  let latest = null

  for (let attempt = 0; attempt < attempts; attempt++) {
    latest = await getActiveReverseShareUploadSettings(pendingInviteId)
    activeReverseShareUpload.value = Boolean(latest?.active)
    activeReverseShareInviteId.value = latest?.invite_id ? Number(latest.invite_id) : null
    reverseUploadSpeedLimitKbps.value = Number(latest?.upload_speed_limit_kbps || 0)

    if (activeReverseShareUpload.value) return latest
    if (!latest?.pending_invite) {
      if (waitForPending) throw new Error('Reverse-share invitation is invalid or no longer active. Reopen the invitation link.')
      return latest
    }

    await new Promise((resolve) => setTimeout(resolve, 250))
  }

  if (latest?.pending_invite) {
    throw new Error('Reverse-share invitation acceptance is still pending. Please retry in a moment.')
  }

  return latest
}

const cancelReverseInvite = () => {
  sessionStorage.removeItem(PENDING_REVERSE_INVITE_KEY)
  pendingReverseInvite.value = null
  activeReverseShareUpload.value = false
  activeReverseShareInviteId.value = null
  reverseUploadSpeedLimitKbps.value = 0
}

const isPaused = ref(false)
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
const maxExpiryTime = ref(domData().max_expiry_time)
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

  // Check for interrupted upload
  checkForInterruptedUpload()
  try { await refreshReverseShareUploadSettings(true) } catch (error) { console.error(error) }
})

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
        console.log(`Got directory: ${entry.name}`)
        recurseDirectory(entry, entry.name)
        continue
      }

      const file = item.getAsFile()
      if (file) {
        pushFile(file, '')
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

  // Check if the file has path information
  const fileKey = file.fullPath || file.name

  // Check if the file is already in the upload basket using the full path if available
  if (!uploadBasket.value.some((item) => (item.fullPath || item.name) === fileKey)) {
    uploadBasket.value.push(file)

    // If the share name is empty, set it to the top-level directory name or file name
    if (shareName.value === '') {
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
  uploadBasket.value = uploadBasket.value.filter((item) => item.fullPath !== file.fullPath)
}

const totalSize = computed(() => {
  return uploadBasket.value.reduce((acc, file) => acc + file.size, 0)
})

const uploadFiles = async () => {
  if (currentlyUploading.value || pendingFinalization.value) return
  try {
    // Validate the live session first; fetchWithAuth persists a refreshed JWT.
    await getMyProfile()
    await refreshReverseShareUploadSettings(true)
  } catch (error) {
    toast.error(error.message)
    return
  }
  // Another click may have completed its asynchronous preflight first.
  if (currentlyUploading.value) return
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

  if (totalSize.value > maxShareSize.value) {
    alert(`Total size of files is greater than the max share size of ${niceFileSize(maxShareSize.value)}`)
    currentlyUploading.value = false
    return
  }

  // Save upload state to localStorage so we can detect interrupted uploads
  saveUploadState()

  // Dismiss the interrupted upload panel if it's showing (user is resuming)
  showInterruptedUploadPanel.value = false

  await doTusUpload(uploadId)
}

const calculateExpiryDate = () => {
  const now = new Date()
  const expiryDate = new Date(now)
  const currentTimestamp = now.getTime()
  const multiplier = multiplierFromUnit(expiryUnit.value)
  const expiryTimestamp = currentTimestamp + expiryValue.value * multiplier
  expiryDate.setTime(expiryTimestamp)
  return expiryDate
}

const multiplierFromUnit = (unit) => {
  const baseMultiplier = 1000 * 60 * 60 * 24 //1 day in milliseconds
  switch (unit) {
    case 'days':
      return 1 * baseMultiplier
    case 'weeks':
      return 7 * baseMultiplier
    case 'months':
      return 30 * baseMultiplier
    case 'years':
      return 365 * baseMultiplier
    default:
      throw new Error('Invalid expiry unit')
  }
}

const doTusUpload = async (uploadId) => {
  let pageTitleAtStart = document.title

  try {
    await uploadFilesInChunks(
      uploadBasket.value,
      uploadId,
      shareName.value,
      shareDescription.value,
      recipients.value,
      calculateExpiryDate(),
      sharePassword.value,
      sharePasswordConfirm.value,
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
        pendingFinalization.value = null
        document.title = pageTitleAtStart
        // Mark the last file as completed
        if (currentFilePath.value && !completedFiles.value.includes(currentFilePath.value)) {
          completedFiles.value.push(currentFilePath.value)
        }
        // Clear the interrupted upload state on successful completion
        clearUploadState()
        sessionStorage.removeItem(PENDING_REVERSE_INVITE_KEY)
        pendingReverseInvite.value = null
        activeReverseShareUpload.value = false
        activeReverseShareInviteId.value = null
        reverseUploadSpeedLimitKbps.value = 0
        downloadSpeedLimitKbps.value = 0
        if (store.isGuest()) {
          thankGuestForUpload()
        } else {
          showSharePanel(createShareURL(result.data.share.long_id))
          // The My Shares panel beside the uploader picks this up
          emitter.emit('shareCreated', result.data.share)
        }
        uploadBasket.value = []
        shareName.value = ''
        shareDescription.value = ''
        currentlyUploading.value = false
        resetUploadState()
      },
      (error) => {
        pendingFinalization.value = error.retryFinalization || null
        document.title = pageTitleAtStart
        console.error('Upload error:', error)
        alert(`Upload failed: ${error.message}`)
        currentlyUploading.value = false
        resetUploadState()
      },
      {
        downloadSpeedLimitKbps: activeReverseShareUpload.value ? 0 : downloadSpeedLimitKbps.value,
        uploadSpeedLimitKbps: activeReverseShareUpload.value ? reverseUploadSpeedLimitKbps.value : 0,
        reverseShareInviteId: activeReverseShareUpload.value ? activeReverseShareInviteId.value : null
      }
    )
  } catch (error) {
    console.error('Upload error:', error)
    alert(`Upload failed: ${error.message}`)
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
  setTimeout(() => {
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
  }, 1000)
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

const copyShareUrl = () => {
  navigator.clipboard.writeText(shareUrl.value)
  showCopySuccess.value = true
  setTimeout(() => {
    showCopySuccess.value = false
  }, 1000)
}

const removeRecipient = (recipient) => {
  console.log('remove recipient', recipient)
  recipients.value = recipients.value.filter((item) => item.email !== recipient.email)
}

const addRecipient = () => {
  const recipient = {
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

const expiryValueWatchEnabled = ref(true)
watch(expiryValue, () => {
  if (expiryValueWatchEnabled.value) {
    checkExpiryValue()
  }
})

const timeUnitConversions = {
  days: 1,
  weeks: 7,
  months: 30,
  years: 365
}

// Single watch function with cleaner conversion logic
watch(expiryUnit, (newUnit, oldUnit) => {
  // Skip if units are the same
  if (newUnit === oldUnit) return

  // Get the conversion factor between old and new units
  const oldUnitValue = timeUnitConversions[oldUnit]
  const newUnitValue = timeUnitConversions[newUnit]
  const conversionFactor = oldUnitValue / newUnitValue

  // Apply conversion with a minimum value of 1
  const newValue = Math.round(expiryValue.value * conversionFactor)
  expiryValue.value = Math.max(1, newValue)

  // Check if the new value exceeds maximum allowed time
  checkExpiryValue(false)
})

const checkExpiryValue = (showError = true) => {
  if (maxExpiryTime.value == null) {
    return
  }
  const currentTimestamp = new Date().getTime()
  const selectedUnitMultiplier = multiplierFromUnit(expiryUnit.value)
  const expiryTimestamp = currentTimestamp + expiryValue.value * selectedUnitMultiplier

  const maxExpiryTimeStamp = currentTimestamp + maxExpiryTime.value * 1000 * 60 * 60 * 24 //days in milliseconds (this setting is always in days)
  if (expiryTimestamp > maxExpiryTimeStamp) {
    if (showError) {
      toast.error(t.value('uploader.expiry_too_long', { value: maxExpiryTimeInSelectedUnit.value }))
    }
    console.log('max expiry time in selected unit', maxExpiryTimeInSelectedUnit.value)
    setNewExpiryValueWithoutLoop(maxExpiryTimeInSelectedUnit.value)
  }
}

const maxExpiryTimeInSelectedUnit = computed(() => {
  if (maxExpiryTime.value == null) {
    return null
  }
  const maxExpiryTimeInMilliseconds = maxExpiryTime.value * 1000 * 60 * 60 * 24
  const maxExpiryTimeInSelectedUnit = maxExpiryTimeInMilliseconds / multiplierFromUnit(expiryUnit.value)
  return maxExpiryTimeInSelectedUnit
})

const RoundedMaxExpiryTimeInSelectedUnit = computed(() => {
  return Math.max(1, Math.floor(maxExpiryTimeInSelectedUnit.value))
})

const setNewExpiryValueWithoutLoop = (value) => {
  expiryValueWatchEnabled.value = false
  nextTick(() => {
    expiryValue.value = Math.floor(value)
    expiryValueWatchEnabled.value = true
  })
}

const canExpireInWeeks = computed(() => {
  if (maxExpiryTime.value == null) {
    return true
  }
  return maxExpiryTime.value >= 7
})

const canExpireInMonths = computed(() => {
  if (maxExpiryTime.value == null) {
    return true
  }
  return maxExpiryTime.value >= 30
})

const canExpireInYears = computed(() => {
  if (maxExpiryTime.value == null) {
    return true
  }
  return maxExpiryTime.value >= 365
})

const showPasswordForm = ref(false)
const passwordFormClickOutside = (e) => {
  // Only the backdrop itself counts. Checking closest('.user-form') breaks when
  // a button swaps its icon on click: the clicked icon is gone from the page by
  // the time the event gets here, so it looks like a click outside.
  if (e.target === e.currentTarget) {
    showPasswordForm.value = false
  }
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
    return
  }

  if (shareFormPasswordConfirm.value.length === 0) {
    passwordFormErrors.value.passwordConfirm = t.value('uploader.password_confirmation_required')
    return
  }

  if (shareFormPassword.value !== shareFormPasswordConfirm.value) {
    passwordFormErrors.value.passwordConfirm = t.value('uploader.password_mismatch')
    return
  }

  sharePassword.value = shareFormPassword.value
  sharePasswordConfirm.value = shareFormPasswordConfirm.value
  showPasswordForm.value = false
}

const showFormPassword = ref(false)
const showPasswordCopySuccess = ref(false)

const generateSharePassword = () => {
  const password = generatePassword()
  shareFormPassword.value = password
  shareFormPasswordConfirm.value = password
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

const passwordInput = ref(null)
watch(showPasswordForm, (newVal) => {
  if (newVal) {
    passwordInput.value.focus()
  } else {
    showFormPassword.value = false
  }
})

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
  console.log(e)
  if (e.target === dropzone.value) {
    showFilePicker()
  }
}


const filesByDirectory = computed(() => {
  const structure = {}

  uploadBasket.value.forEach((file) => {
    const path = file.path || ''
    const dirs = path ? path.split('/') : ['']

    // Create nested structure
    let current = structure
    for (const dir of dirs) {
      if (dir) {
        if (!current[dir]) {
          current[dir] = { files: [], directories: {} }
        }
        current = current[dir].directories
      }
    }

    // Add file to its directory
    if (path) {
      const parentDir = dirs.reduce((acc, dir, index) => {
        if (index < dirs.length - 1 && dir) {
          return acc[dir].directories
        }
        return acc
      }, structure)

      const lastDir = dirs[dirs.length - 1]
      if (lastDir) {
        parentDir[lastDir].files.push(file)
      }
    } else {
      // Root files
      if (!structure.files) {
        structure.files = []
      }
      structure.files.push(file)
    }
  })

  return structure
})
</script>

<template>
  <div class="upload-form">
    <div class="buttons">
      <button class="upload-files block text-large" @click="showFilePicker">
        <FilePlus />
        {{ $t('Add Files') }}
      </button>
      <button class="upload-folder block text-large secondary" @click="showFolderPicker">
        <FolderPlus />
        {{ $t('Add Folders') }}
      </button>
    </div>
    <div class="max-size-label">{{ niceFileSize(totalSize) }} / {{ niceFileSize(maxShareSize) }}</div>


      <div class="progress-bar-container" :class="{ visible: currentlyUploading }">

        <div class="progress-bar-text">
          <template v-if="uploadProgress < 100">
            <div class="progress-item percentage-text">
              {{ Math.round(uploadProgress) }}%
            </div>
            <div class="progress-item upload-speed-text ">
              {{ niceFileSize(uploadSpeed) }}/s
            </div>
            <div class="progress-item time-remaining-text">
              {{ timeRemainingText }} {{ t('uploader.time_remaining_text', 'remaining') }}
            </div>
            
            <div v-if="currentFileName" class="progress-item file-name-text">
              {{ currentFileIndex }} / {{ totalFiles }}
            </div>
          </template>
          <template v-else>
            {{ $t('Processing uploaded files') }}
          </template>
        </div>

        <div class="progress-bar">
          <div class="progress-bar-fill" :style="{ width: `${uploadProgress}%` }"></div>
        </div>
        <div class="pause-button" @click="togglePause">
          <Pause v-if="!isPaused" />
          <Play v-else />
        </div>
      </div>

  </div>
  <div class="expiry-settings-container">
    <span class="expiry-label" @click="toggleExpirySettings">
      <Clock9 />
      {{ $t('uploader.expiry_label', { value: expiryValue, unit: t('uploader.expiry_unit.' + expiryUnit) }) }}
    </span>
    <div class="expiry-settings" :class="{ visible: showExpirySettings }">
      <input type="number" v-model="expiryValue" />
      <span class="maxValueOverlay" v-if="maxExpiryTimeInSelectedUnit != null">
        {{ t('uploader.expiry_max_value', { value: RoundedMaxExpiryTimeInSelectedUnit }) }}
      </span>
      <select v-model="expiryUnit">
        <option value="days">{{ $t('uploader.expiry_unit.days') }}</option>
        <option value="weeks" v-if="canExpireInWeeks">{{ $t('uploader.expiry_unit.weeks') }}</option>
        <option value="months" v-if="canExpireInMonths">{{ $t('uploader.expiry_unit.months') }}</option>
        <option value="years" v-if="canExpireInYears">{{ $t('uploader.expiry_unit.years') }}</option>
      </select>
    </div>
  </div>
  <div class="input-container bandwidth-limit-setting" v-if="!activeReverseShareUpload && !store.isGuest()">
    <label for="share_download_speed_limit">{{ $t('custom_bandwidth.download_max') }}</label>
    <select id="share_download_speed_limit" v-model.number="downloadSpeedLimitKbps">
      <option v-for="option in speedLimitOptions" :key="option.value" :value="option.value">
        {{ option.value === 0 ? $t('custom_bandwidth.unlimited') : option.label }}
      </option>
    </select>
    <small>{{ $t('custom_bandwidth.download_hint') }}</small>
  </div>

  <div class="input-container bandwidth-limit-setting" v-if="activeReverseShareUpload">
    <label>{{ $t('custom_bandwidth.reverse_speed') }}</label>
    <div class="form-control-static">{{ reverseUploadSpeedLabel }}</div>
    <small>{{ $t('custom_bandwidth.reverse_hint') }}</small>
  </div>

  <div class="input-container" v-if="pendingReverseInvite && !store.isGuest() && !currentlyUploading">
    <small v-if="!activeReverseShareUpload">{{ $t('custom_bandwidth.waiting_invite') }}</small>
    <button type="button" @click="cancelReverseInvite">{{ $t('custom_bandwidth.cancel_invite') }}</button>
  </div>
  <div class="upload-basket-details pt-2">
    <div class="recipients" v-if="!store.isGuest() && !activeReverseShareUpload">
      <div class="button-outside-label uploader-add-recipient">
        <button class="icon-only round" @click="addRecipient">
          <Plus />
        </button>
        <div class="button-outside-label-text">{{ $t('Add Recipient') }}</div>
      </div>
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
          <div class="recipient-list-empty">
            {{ $t('No recipients') }}
            <br />
            <small>{{ $t("We'll provide you with a link instead.") }}</small>
          </div>
        </template>
      </div>
    </div>

    <div class="input-container mb-0">
      <input
        type="text"
        v-model="shareName"
        :placeholder="$t('Share Name')"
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

    <div class="input-container mt-0 mb-0">
      <textarea
        v-model="shareDescription"
        :placeholder="$t('Message to share recipients (optional)')"
        required
        :class="{ error: errors.shareDescription }"
        rows="1"
        class="mt-0 mb-0"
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
          :structure="filesByDirectory" 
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

  <div v-if="pendingFinalization && !currentlyUploading" class="input-container">
    <small>{{ $t('custom_bandwidth.finalization_pending') }}</small>
    <button type="button" @click="retryFinalization">{{ $t('custom_bandwidth.retry_finalization') }}</button>
    <button type="button" @click="pendingFinalization = null">{{ $t('custom_bandwidth.discard_retry') }}</button>
  </div>
  <div class="upload-button-container">
    <div class="container-fluid">
      <div class="row align-items-center">
        <div class="col d-flex align-items-center justify-content-end">
          <button
            class="upload-button block"
            :disabled="uploadBasket.length === 0 || currentlyUploading || !!pendingFinalization"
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
              {{ $t('upload.files', 'Upload {value} files', { value: uploadBasket.length }) }}
            </template>
            <template v-if="uploadBasket.length === 0">{{ $t('No files added yet') }}</template>
          </button>
        </div>

        <div class="ps-0 col-auto">
          <button class="icon-only secondary" @click="showPasswordForm = !showPasswordForm">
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
    multiple
  />
  <div class="sharePanel" :class="{ visible: sharePanelVisible }">
    <div class="sharePanel-content">
      <div class="sharePanel-close" @click="sharePanelVisible = false">
        <X />
      </div>
      <div class="sharePanel-title">{{ $t('Share URL') }}</div>
      <div class="sharePanel-url">
        {{ shareUrl }}
        <button class="sharePanel-copy-button icon-only" @click="copyShareUrl">
          <Check v-if="showCopySuccess" />
          <Copy v-else />
        </button>
      </div>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: showPasswordForm }" @click="passwordFormClickOutside">
    <div class="user-form">
      <h2>
        <Lock />
        {{ $t('settings.title.share.password_protect') }}
      </h2>
      <p>{{ $t('settings.share.password_protect_description') }}</p>
      <div class="input-container">
        <label for="edit_share_password">{{ $t('settings.share.password') }}</label>
        <div class="password-input-group">
          <input
            :type="showFormPassword ? 'text' : 'password'"
            v-model="shareFormPassword"
            id="edit_share_password"
            :placeholder="$t('settings.share.password')"
            required
            :class="{ error: passwordFormErrors.password }"
            @keyup.enter="setPassword"
            ref="passwordInput"
            autocomplete="new-password"
          />
          <div class="password-input-actions">
            <button
              type="button"
              class="icon-only"
              @click="showFormPassword = !showFormPassword"
              :title="showFormPassword ? $t('uploader.hide_password') : $t('uploader.show_password')"
              :aria-label="showFormPassword ? $t('uploader.hide_password') : $t('uploader.show_password')"
            >
              <EyeOff v-if="showFormPassword" />
              <Eye v-else />
            </button>
            <button
              type="button"
              class="icon-only"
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
        <div class="error-message" v-if="passwordFormErrors.password">
          {{ passwordFormErrors.password }}
        </div>
      </div>

      <div class="input-container">
        <label for="edit_share_password_confirm">{{ $t('settings.share.password_confirm') }}</label>
        <input
          :type="showFormPassword ? 'text' : 'password'"
          v-model="shareFormPasswordConfirm"
          id="edit_share_password_confirm"
          :placeholder="$t('settings.share.password_confirm')"
          required
          :class="{ error: passwordFormErrors.passwordConfirm }"
          @keyup.enter="setPassword"
          autocomplete="new-password"
        />

        <div class="error-message" v-if="passwordFormErrors.passwordConfirm">
          {{ passwordFormErrors.passwordConfirm }}
        </div>
      </div>

      <button type="button" class="secondary generate-password-button" @click="generateSharePassword">
        <Dices />
        {{ $t('uploader.generate_password') }}
      </button>

      <div class="button-bar">
        <button @click="setPassword">
          <Lock />
          {{ $t('button.share.password_protect') }}
        </button>
        <button class="secondary close-button" @click="removePassword">
          <LockOpen />
          {{ $t('settings.share.remove_password') }}
        </button>
      </div>
    </div>
  </div>

  <!-- Interrupted Upload Panel -->
  <div
    class="user-form-overlay interrupted-upload-panel"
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

    .password-input-group {
      position: relative;
      width: 100%;

      input {
        padding-right: 86px;
      }

      & + .error-message {
        right: 86px;
      }
    }

    // Sits over the 50px-high input (its bottom margin is left out)
    .password-input-actions {
      position: absolute;
      top: 0;
      right: 10px;
      height: 50px;
      display: flex;
      align-items: center;
      gap: 4px;

      button {
        display: inline-flex;
        width: 30px;
        height: 30px;
        margin: 0;
        border-radius: 100%;

        svg {
          width: 16px;
          height: 16px;
          margin: 0;
        }
      }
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
