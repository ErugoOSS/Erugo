<script setup>
import { ref, onMounted, onUnmounted, computed, watch } from 'vue'
import { niceFileSize, timeUntilExpiration, getApiUrl } from '../utils'
import {
  HeartCrack,
  TrendingDown,
  FileX,
  Loader2,
  AlertTriangle,
  Lock,
  Folder,
  Download,
  LayoutGrid,
  List,
  ChevronRight,
  ChevronLeft,
  X,
  Play,
  Files,
  HardDrive,
  Clock,
  User
} from 'lucide-vue-next'
import { getFileIcon } from './liveshare/fileHelpers'
import { getShare } from '../api'
import { domError } from '../domData'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'

const { t } = useTranslate()

const apiUrl = getApiUrl()
const toast = useToast()
const share = ref(null)
const shareExpired = ref(false)
const downloadLimitReached = ref(false)
const shareNotFound = ref(false)

// ── Pending-state polling & ETA ──────────────────────────────────────────
const BYTES_PER_SECOND = 10 * 1024 * 1024 // conservative 10 MB/s estimate

const shareIsPending = computed(() => share.value?.status === 'pending')
const shareIsFailed  = computed(() => share.value?.status === 'failed')

// Reactive "now" ticked every second so countdown re-computes automatically
const now = ref(Date.now())
let tickInterval  = null
let pollInterval  = null

const pendingSince = computed(() => {
  if (!share.value?.updated_at) return now.value
  return new Date(share.value.updated_at).getTime()
})

const estimatedMs = computed(() =>
  Math.max(5000, ((share.value?.size ?? 0) / BYTES_PER_SECOND) * 1000)
)

const elapsedMs = computed(() => Math.max(0, now.value - pendingSince.value))

const remainingSeconds = computed(() =>
  Math.ceil(Math.max(0, estimatedMs.value - elapsedMs.value) / 1000)
)

const progressPercent = computed(() =>
  Math.min(100, (elapsedMs.value / estimatedMs.value) * 100)
)

const isOverdue = computed(() => elapsedMs.value >= estimatedMs.value)

const startPendingMode = () => {
  now.value = Date.now()
  tickInterval = setInterval(() => { now.value = Date.now() }, 1000)
  pollInterval = setInterval(pollStatus, 3000)
}

const stopPendingMode = () => {
  clearInterval(tickInterval)
  clearInterval(pollInterval)
  tickInterval = null
  pollInterval = null
}

const pollStatus = async () => {
  try {
    const updated = await getShare(props.downloadShareCode, password.value || null)
    if (updated.status !== 'pending') {
      share.value = updated
      stopPendingMode()
      if (updated.status === 'ready') {
        toast.success(t.value('share.processing.ready_toast'))
      }
    }
  } catch (_) {
    // ignore transient poll errors
  }
}

//define props
const props = defineProps({
  downloadShareCode: {
    type: String,
    required: true
  }
})

onMounted(() => {
  fetchShare()
  setTimeout(() => {
    const urlParams = new URLSearchParams(window.location.search)
    const errorMessage = urlParams.get('error')

    if (errorMessage) {
      if (errorMessage == 'password_required') {
        toast.error(t.value('share.download.password_required'))
      } else if (errorMessage == 'invalid_password') {
        toast.error(t.value('share.download.invalid_password'))
      } else if (errorMessage == 'too_many_attempts') {
        toast.error(t.value('share.download.too_many_attempts'))
      }
    }
  }, 100)
})

onUnmounted(() => {
  stopPendingMode()
})

const showShare = (loaded) => {
  share.value = loaded
  document.title = loaded.locked ? t.value('share.passwordProtected') : loaded.name
  if (loaded.status === 'pending') {
    startPendingMode()
  }
}

const fetchShare = async () => {
  try {
    showShare(await getShare(props.downloadShareCode))
  } catch (error) {
    console.log('error', error)
    if (error.message == 'Download limit reached') {
      downloadLimitReached.value = true
    } else if (error.message == 'Share expired') {
      shareExpired.value = true
    } else if (error.message == 'Share not found') {
      shareNotFound.value = true
    }
  }
}

const downloadFiles = () => {
  const downloadUrl = `${apiUrl}/api/shares/${props.downloadShareCode}/download`
  window.location.href = downloadUrl
}

const splitFullName = (fullName) => {
  if (!fullName) {
    return 'creator'
  }
  const nameParts = fullName.split(' ')
  return nameParts[0]
}

const password = ref('')
const error = ref(null)
const unlocking = ref(false)

// A protected share arrives locked, with no name or files. Sending the right
// password gets the full share back.
const unlockShare = async () => {
  if (!password.value) {
    error.value = t.value('share.download.password_required_short')
    return
  }
  unlocking.value = true
  error.value = null
  try {
    showShare(await getShare(props.downloadShareCode, password.value))
  } catch (e) {
    if (e.message == 'Invalid password') {
      error.value = t.value('share.download.invalid_password')
    } else if (e.message == 'Download limit reached') {
      share.value = null
      downloadLimitReached.value = true
    } else if (e.message == 'Share expired') {
      share.value = null
      shareExpired.value = true
    } else if (e.message == 'Share not found') {
      share.value = null
      shareNotFound.value = true
    } else {
      toast.error(e.message)
    }
  } finally {
    unlocking.value = false
  }
}

const downloadPasswordProtectedFiles = () => {
  //is the password filled in?
  if (!password.value) {
    toast.error(t.value('share.download.password_required'))
    error.value = t.value('share.download.password_required_short')
    return
  }

  //create a form and submit it
  const form = document.createElement('form')
  form.action = `${apiUrl}/api/shares/${props.downloadShareCode}/download`
  form.method = 'POST'

  //add the password input
  const passwordInput = document.createElement('input')
  passwordInput.type = 'password'
  passwordInput.name = 'password'
  passwordInput.value = password.value
  form.appendChild(passwordInput)

  // Add the form to the document body - THIS LINE IS CRUCIAL
  document.body.appendChild(form)

  // Submit the form
  form.submit()
  setTimeout(() => document.body.removeChild(form), 0)
}

// ── Browsing the files ───────────────────────────────────────────────────

const downloadsDisabled = computed(() => shareIsPending.value || shareIsFailed.value)

// Folder being looked at, as the path files carry in full_path ('' is the top)
const currentPath = ref('')

const pathParts = computed(() => (currentPath.value ? currentPath.value.split('/') : []))

const openFolder = (path) => {
  currentPath.value = path
}

const filesUnder = (path) =>
  (share.value?.files || []).filter((file) => {
    const dir = file.full_path || ''
    return dir === path || dir.startsWith(path + '/')
  })

// Folders directly inside the current one, with how much is in each
const folders = computed(() => {
  const prefix = currentPath.value ? currentPath.value + '/' : ''
  const found = new Map()
  for (const file of share.value?.files || []) {
    const dir = file.full_path || ''
    if (!dir || (prefix && !dir.startsWith(prefix)) || dir === currentPath.value) continue
    const name = dir.slice(prefix.length).split('/')[0]
    if (!name) continue
    if (!found.has(name)) {
      found.set(name, { name, path: prefix + name, count: 0, size: 0, cover: null })
    }
    const folder = found.get(name)
    folder.count++
    folder.size += file.size || 0
    if (!folder.cover && file.thumbnail_url) folder.cover = file
  }
  return [...found.values()].sort((a, b) => a.name.localeCompare(b.name))
})

const files = computed(() => (share.value?.files || []).filter((file) => (file.full_path || '') === currentPath.value))

// Thumbnails that failed to load fall back to the file type icon
const failedThumbs = ref(new Set())

const onThumbError = (file) => {
  failedThumbs.value = new Set([...failedThumbs.value, file.id])
}

const hasThumb = (file) => !!file?.thumbnail_url && !failedThumbs.value.has(file.id)

// thumbnail_url may already carry the token for a protected share
const thumbSrc = (file, size) =>
  `${apiUrl}${file.thumbnail_url}${file.thumbnail_url.includes('?') ? '&' : '?'}size=${size}`

const isVideo = (file) => (file.type || '').startsWith('video/')

const extension = (file) => {
  const parts = (file.name || '').split('.')
  return parts.length > 1 ? parts.pop().toUpperCase() : ''
}

// Grid when there's something to look at, list otherwise, unless the visitor
// has picked one before.
const VIEW_KEY = 'erugo.downloadView'
const chosenView = ref(null)
try {
  const saved = localStorage.getItem(VIEW_KEY)
  if (saved === 'grid' || saved === 'list') chosenView.value = saved
} catch {
  // storage switched off
}

const view = computed(() => {
  if (chosenView.value) return chosenView.value
  return (share.value?.files || []).some((file) => file.thumbnail_url) ? 'grid' : 'list'
})

const setView = (value) => {
  chosenView.value = value
  try {
    localStorage.setItem(VIEW_KEY, value)
  } catch {
    // storage switched off
  }
}

// One file. A protected share POSTs its password in a form so it stays out
// of the URL.
const downloadFile = (file) => {
  if (downloadsDisabled.value) return
  const filePath = file.full_path ? `${file.full_path}/${file.name}` : file.name
  const url = `${apiUrl}/api/shares/${props.downloadShareCode}/download/file/${encodeURIComponent(filePath)}`

  if (!share.value.password_protected) {
    window.location.href = url
    return
  }

  const form = document.createElement('form')
  form.action = url
  form.method = 'POST'
  const passwordInput = document.createElement('input')
  passwordInput.type = 'hidden'
  passwordInput.name = 'password'
  passwordInput.value = password.value
  form.appendChild(passwordInput)
  document.body.appendChild(form)
  form.submit()
  setTimeout(() => document.body.removeChild(form), 0)
}

const downloadAll = () => {
  if (share.value.password_protected) {
    downloadPasswordProtectedFiles()
  } else {
    downloadFiles()
  }
}

// ── Preview ──────────────────────────────────────────────────────────────

// Files in the current folder that have a picture to show
const previewable = computed(() => files.value.filter(hasThumb))

const previewFile = ref(null)
const previewLoading = ref(false)

const previewIndex = computed(() => previewable.value.findIndex((file) => file.id === previewFile.value?.id))

const openFile = (file) => {
  if (hasThumb(file)) {
    previewLoading.value = true
    previewFile.value = file
  } else {
    downloadFile(file)
  }
}

const closePreview = () => {
  previewFile.value = null
}

const stepPreview = (by) => {
  const list = previewable.value
  if (list.length < 2 || previewIndex.value === -1) return
  previewLoading.value = true
  previewFile.value = list[(previewIndex.value + by + list.length) % list.length]
}

const onPreviewError = () => {
  previewLoading.value = false
  if (previewFile.value) onThumbError(previewFile.value)
  closePreview()
}

const onKeydown = (event) => {
  if (!previewFile.value) return
  if (event.key === 'Escape') closePreview()
  if (event.key === 'ArrowRight') stepPreview(1)
  if (event.key === 'ArrowLeft') stepPreview(-1)
}

watch(previewFile, (file) => {
  if (file) {
    window.addEventListener('keydown', onKeydown)
  } else {
    window.removeEventListener('keydown', onKeydown)
  }
})

onUnmounted(() => window.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div class="download-panel-content">
    <template v-if="share && share.locked">
      <div class="password-input-container">
        <div class="lock-badge"><Lock /></div>
        <h1>{{ $t('share.passwordProtected') }}</h1>
        <p class="text-center">{{ $t('share.download.password_required') }}</p>
        <div class="input-container">
          <input
            type="password"
            v-model="password"
            :placeholder="$t('settings.share.password')"
            :class="{ error: error }"
            @keyup.enter="unlockShare"
          />
          <div class="error-message" v-if="error">
            {{ error }}
          </div>
        </div>
        <button class="download-button mt-3" :disabled="unlocking" @click="unlockShare">
          {{ $t('share.download.unlock', 'Unlock') }}
        </button>
      </div>
    </template>

    <template v-else-if="share">
      <header class="share-head">
        <h1>{{ share.name }}</h1>
        <div class="share-facts">
          <span class="fact"><User />{{ $t('share.from', 'From {name}', { name: share.user.name }) }}</span>
          <span class="fact">
            <Files />{{ $t('share.contains.count', '{value} files', { value: share.file_count }) }}
          </span>
          <span class="fact"><HardDrive />{{ niceFileSize(share.size) }}</span>
          <span class="fact">
            <Clock />
            <template v-if="!share.expires_at">{{ $t('share.never_expires', 'Never expires') }}</template>
            <template v-else>
              {{
                $t('share.expires.in', {
                  days: timeUntilExpiration(share.expires_at).days,
                  hours: timeUntilExpiration(share.expires_at).hours,
                  minutes: timeUntilExpiration(share.expires_at).minutes
                })
              }}
            </template>
          </span>
        </div>
      </header>

      <!-- Pending: zip is being built -->
      <div class="processing-banner" v-if="shareIsPending">
        <div class="processing-banner-header">
          <Loader2 class="processing-spinner" />
          <span>{{ $t('share.processing.title') }}</span>
        </div>
        <p class="processing-eta" v-if="!isOverdue">
          {{ $t('share.processing.eta', { seconds: remainingSeconds }) }}
        </p>
        <p class="processing-eta overdue" v-else>
          {{ $t('share.processing.overdue') }}
        </p>
        <div class="processing-progress-track">
          <div class="processing-progress-fill" :style="{ width: progressPercent + '%' }"></div>
        </div>
      </div>

      <!-- Failed: zip creation failed -->
      <div class="processing-banner failed" v-if="shareIsFailed">
        <div class="processing-banner-header">
          <AlertTriangle class="processing-failed-icon" />
          <span>{{ $t('share.processing.failed_title') }}</span>
        </div>
        <p class="processing-eta">{{ $t('share.processing.failed_message') }}</p>
      </div>

      <div class="share-message" v-if="share.description">
        <h6>{{ $t('message.from', { name: splitFullName(share.user.name) }) }}</h6>
        <div class="message">{{ share.description }}</div>
      </div>

      <div class="browser-bar">
        <nav class="crumbs" :aria-label="$t('share.browse.path', 'Folder path')">
          <button class="crumb" :class="{ current: !pathParts.length }" @click="openFolder('')">
            {{ $t('share.browse.all_files', 'All files') }}
          </button>
          <template v-for="(part, index) in pathParts" :key="index">
            <ChevronRight class="crumb-sep" />
            <button
              class="crumb"
              :class="{ current: index === pathParts.length - 1 }"
              @click="openFolder(pathParts.slice(0, index + 1).join('/'))"
            >
              {{ part }}
            </button>
          </template>
        </nav>
        <div class="view-toggle" role="group" :aria-label="$t('share.browse.view', 'View')">
          <button
            :class="{ active: view === 'grid' }"
            :aria-pressed="view === 'grid'"
            :title="$t('share.browse.grid', 'Grid')"
            @click="setView('grid')"
          >
            <LayoutGrid />
          </button>
          <button
            :class="{ active: view === 'list' }"
            :aria-pressed="view === 'list'"
            :title="$t('share.browse.list', 'List')"
            @click="setView('list')"
          >
            <List />
          </button>
        </div>
      </div>

      <div class="browser" :class="{ 'is-disabled': downloadsDisabled }">
        <!-- Grid -->
        <div class="file-grid" v-if="view === 'grid'">
          <button class="tile tile-folder" v-for="folder in folders" :key="'d:' + folder.path" @click="openFolder(folder.path)">
            <div class="tile-preview">
              <img
                v-if="folder.cover && hasThumb(folder.cover)"
                :src="thumbSrc(folder.cover, 'medium')"
                alt=""
                loading="lazy"
                @error="onThumbError(folder.cover)"
              />
              <div class="folder-badge"><Folder /></div>
            </div>
            <div class="tile-name" :title="folder.name">{{ folder.name }}</div>
            <div class="tile-sub">
              {{ $t('share.contains.count', '{value} files', { value: folder.count }) }}
            </div>
          </button>

          <div class="tile" v-for="file in files" :key="file.id">
            <button class="tile-preview" :title="file.name" @click="openFile(file)">
              <img
                v-if="hasThumb(file)"
                :src="thumbSrc(file, 'medium')"
                :alt="file.name"
                loading="lazy"
                @error="onThumbError(file)"
              />
              <div class="tile-icon" v-else>
                <component :is="getFileIcon(file.type)" />
                <span v-if="extension(file)">{{ extension(file) }}</span>
              </div>
              <div class="play-badge" v-if="isVideo(file) && hasThumb(file)"><Play /></div>
            </button>
            <button
              class="tile-download"
              v-if="!downloadsDisabled"
              :title="$t('share.browse.download_file', 'Download {name}', { name: file.name })"
              :aria-label="$t('share.browse.download_file', 'Download {name}', { name: file.name })"
              @click="downloadFile(file)"
            >
              <Download />
            </button>
            <div class="tile-name" :title="file.name">{{ file.name }}</div>
            <div class="tile-sub">{{ niceFileSize(file.size) }}</div>
          </div>
        </div>

        <!-- List -->
        <div class="file-list" v-else>
          <button class="file-row file-row-folder" v-for="folder in folders" :key="'d:' + folder.path" @click="openFolder(folder.path)">
            <div class="row-thumb"><Folder /></div>
            <div class="row-text">
              <div class="row-name">{{ folder.name }}</div>
              <div class="row-sub">
                {{ $t('share.contains.count', '{value} files', { value: folder.count }) }} · {{ niceFileSize(folder.size) }}
              </div>
            </div>
            <ChevronRight class="row-chevron" />
          </button>

          <div class="file-row" v-for="file in files" :key="file.id">
            <button class="row-main" :title="file.name" @click="openFile(file)">
              <div class="row-thumb">
                <img
                  v-if="hasThumb(file)"
                  :src="thumbSrc(file, 'small')"
                  alt=""
                  loading="lazy"
                  @error="onThumbError(file)"
                />
                <component :is="getFileIcon(file.type)" v-else />
              </div>
              <div class="row-text">
                <div class="row-name">{{ file.name }}</div>
                <div class="row-sub">
                  {{ niceFileSize(file.size) }}<template v-if="extension(file)"> · {{ extension(file) }}</template>
                </div>
              </div>
            </button>
            <button
              class="row-download"
              v-if="!downloadsDisabled"
              :title="$t('share.browse.download_file', 'Download {name}', { name: file.name })"
              :aria-label="$t('share.browse.download_file', 'Download {name}', { name: file.name })"
              @click="downloadFile(file)"
            >
              <Download />
            </button>
          </div>
        </div>
      </div>

      <div class="download-button-container">
        <button
          class="download-button"
          :class="{ 'download-button-disabled': downloadsDisabled }"
          :disabled="downloadsDisabled"
          @click="downloadAll"
        >
          <Download />
          {{ $t('download.files', 'Download {value} files', { value: share.file_count }) }}
        </button>
      </div>

      <!-- Preview -->
      <Teleport to="body">
        <div class="share-preview" v-if="previewFile" role="dialog" aria-modal="true" @click.self="closePreview">
          <div class="preview-bar">
            <div class="preview-title">
              <div class="preview-name">{{ previewFile.name }}</div>
              <div class="preview-sub">
                {{ niceFileSize(previewFile.size) }}
                <template v-if="previewable.length > 1"> · {{ previewIndex + 1 }} / {{ previewable.length }}</template>
              </div>
            </div>
            <button class="preview-download" v-if="!downloadsDisabled" @click="downloadFile(previewFile)">
              <Download />
              {{ $t('share.browse.download', 'Download') }}
            </button>
            <button
              class="preview-icon"
              :title="$t('share.browse.close', 'Close')"
              :aria-label="$t('share.browse.close', 'Close')"
              @click="closePreview"
            >
              <X />
            </button>
          </div>
          <div class="preview-stage" @click.self="closePreview">
            <button
              class="preview-icon preview-step"
              v-if="previewable.length > 1"
              :title="$t('share.browse.previous', 'Previous')"
              :aria-label="$t('share.browse.previous', 'Previous')"
              @click="stepPreview(-1)"
            >
              <ChevronLeft />
            </button>
            <div class="preview-frame" @click.self="closePreview">
              <Loader2 class="preview-spinner" v-if="previewLoading" />
              <img
                :key="previewFile.id"
                :src="thumbSrc(previewFile, 'large')"
                :alt="previewFile.name"
                :class="{ loading: previewLoading }"
                @load="previewLoading = false"
                @error="onPreviewError"
              />
            </div>
            <button
              class="preview-icon preview-step"
              v-if="previewable.length > 1"
              :title="$t('share.browse.next', 'Next')"
              :aria-label="$t('share.browse.next', 'Next')"
              @click="stepPreview(1)"
            >
              <ChevronRight />
            </button>
          </div>
          <p class="preview-note" v-if="isVideo(previewFile)">
            {{ $t('share.browse.video_note', 'This is a still from the video. Download it to watch.') }}
          </p>
        </div>
      </Teleport>
    </template>

    <template v-else>
      <template v-if="shareExpired">
        <h1>
          <HeartCrack />
          {{ $t('share.expired') }}
        </h1>
        <p>{{ $t('share.expired.message') }}</p>
      </template>
      <template v-else-if="downloadLimitReached">
        <h1>
          <TrendingDown />
          {{ $t('share.download_limit_reached') }}
        </h1>
        <p>
          {{ $t('share.download_limit_reached.message') }}
        </p>
      </template>
      <template v-else-if="shareNotFound">
        <div class="my-5">
          <FileX />
        </div>
        <h1>
          {{ $t('share.not_found') }}
        </h1>
      </template>
      <h1 v-else>{{ $t('share.data_loading') }}</h1>
    </template>
  </div>
</template>
<style lang="scss" scoped>
// Buttons on this page start from nothing: the global button style is the
// big primary one.
@mixin plain-button {
  background: none;
  color: inherit;
  height: auto;
  width: auto;
  padding: 0;
  margin: 0;
  border-radius: 0;
  font: inherit;
  text-align: left;

  &:hover {
    background: none;
    color: inherit;
  }

  &:focus {
    outline: none;
  }

  &:focus-visible {
    outline: 2px solid var(--input-border-color-focus);
    outline-offset: 2px;
  }
}

// The look follows the settings pages (styles/_settings.scss): a plain panel,
// thin lines, soft accent tints, and the theme's gradient kept for the main
// button. Theme backgrounds may be gradients, so they only go in `background`;
// lines and tints are mixed from the text and link colours, which are plain.
.download-panel-content {
  --dl-muted: color-mix(in srgb, var(--panel-text-color) 62%, transparent);
  --dl-line: color-mix(in srgb, var(--panel-text-color) 13%, transparent);
  --dl-hover: color-mix(in srgb, var(--panel-text-color) 5%, transparent);
  --dl-tile: color-mix(in srgb, var(--panel-text-color) 6%, transparent);
  --dl-accent: var(--link-color);
  --dl-accent-soft: color-mix(in srgb, var(--link-color) 12%, transparent);
  --dl-accent-line: color-mix(in srgb, var(--link-color) 30%, transparent);

  color: var(--panel-text-color);
  min-height: 0;
  overflow: hidden;
  padding-top: 0;
  justify-content: flex-start;
}

// ── Header ─────────────────────────────────────────────────────────────────

.share-head {
  width: 100%;
  padding: 30px 28px 20px;
  flex-shrink: 0;

  h1 {
    color: var(--panel-text-color);
    font-size: 28px;
    font-weight: 650;
    letter-spacing: -0.6px;
    line-height: 1.15;
    margin: 0 0 14px;
    overflow-wrap: anywhere;
  }
}

.share-facts {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.fact {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  border-radius: 7px;
  border: 1px solid var(--dl-line);
  font-size: 12.5px;
  line-height: 1.4;
  color: var(--dl-muted);

  svg {
    width: 13px;
    height: 13px;
    flex-shrink: 0;
  }
}

.share-message {
  flex-shrink: 0;
  max-height: 30%;
  overflow-y: auto;
  margin: 0 28px 16px;
  align-self: stretch;
  padding: 14px 18px;
  border: 1px solid var(--dl-accent-line);
  border-radius: 10px;
  background: var(--dl-accent-soft);

  h6 {
    font-size: 12px;
    font-weight: 600;
    color: var(--dl-accent);
    margin: 0 0 4px;
  }

  .message {
    font-size: 14px;
    line-height: 1.55;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }
}

// ── Path and view switch ───────────────────────────────────────────────────

.browser-bar {
  width: 100%;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 28px;
  border-top: 1px solid var(--dl-line);
  border-bottom: 1px solid var(--dl-line);
}

.crumbs {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 2px;
  font-size: 0.85rem;
}

.crumb {
  @include plain-button;
  max-width: 160px;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  color: var(--dl-muted);
  cursor: pointer;

  &:hover {
    color: var(--panel-text-color);
  }

  &.current {
    color: var(--panel-text-color);
    font-weight: 600;
    cursor: default;
  }
}

.crumb-sep {
  width: 14px;
  height: 14px;
  opacity: 0.4;
  flex-shrink: 0;
}

.view-toggle {
  display: flex;
  flex-shrink: 0;
  padding: 2px;
  gap: 2px;
  border: 1px solid var(--dl-line);
  border-radius: 8px;

  button {
    @include plain-button;
    width: 30px;
    height: 26px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 6px;
    opacity: 0.55;
    cursor: pointer;

    svg {
      width: 15px;
      height: 15px;
      margin: 0;
    }

    &:hover {
      opacity: 1;
    }

    &.active {
      background: var(--dl-accent-soft);
      color: var(--dl-accent);
      opacity: 1;
    }
  }
}

// ── Files ──────────────────────────────────────────────────────────────────

.browser {
  width: 100%;
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 20px 28px;
}

.file-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: 18px 14px;
}

.tile {
  position: relative;
  min-width: 0;
}

button.tile {
  @include plain-button;
  display: block;
  cursor: pointer;
}

.tile-preview {
  @include plain-button;
  position: relative;
  display: block;
  width: 100%;
  aspect-ratio: 1;
  border-radius: 10px;
  overflow: hidden;
  border: 1px solid var(--dl-line);
  background: var(--dl-tile);
  cursor: pointer;

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
    transition: transform 0.25s ease;
  }
}

.tile:hover .tile-preview img {
  transform: scale(1.04);
}

.tile-icon {
  width: 100%;
  height: 100%;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 10px;
  background: var(--dl-accent-soft);
  color: var(--dl-accent);

  svg {
    width: 32px;
    height: 32px;
    margin: 0;
    stroke-width: 1.5;
  }

  span {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 0.06em;
  }
}

.folder-badge {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;

  background: var(--dl-accent-soft);
  color: var(--dl-accent);

  svg {
    width: 36px;
    height: 36px;
    margin: 0;
    stroke-width: 1.5;
  }
}

// Over a cover picture the folder icon moves to a corner
.tile-folder img + .folder-badge {
  inset: auto auto 8px 8px;
  width: 30px;
  height: 30px;
  border-radius: 8px;
  background: rgba(0, 0, 0, 0.55);
  color: #fff;

  svg {
    width: 16px;
    height: 16px;
    opacity: 1;
  }
}

.play-badge {
  position: absolute;
  left: 8px;
  bottom: 8px;
  width: 26px;
  height: 26px;
  border-radius: 50%;
  background: rgba(0, 0, 0, 0.55);
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;

  svg {
    width: 12px;
    height: 12px;
    margin: 0 0 0 1px;
    fill: currentColor;
  }
}

.tile-download {
  @include plain-button;
  position: absolute;
  top: 8px;
  right: 8px;
  width: 30px;
  height: 30px;
  border-radius: 50%;
  background: rgba(0, 0, 0, 0.55);
  color: #fff;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  opacity: 0;
  transition: opacity 0.15s ease, background 0.15s ease;

  svg {
    width: 15px;
    height: 15px;
    margin: 0;
  }

  &:hover {
    background: rgba(0, 0, 0, 0.8);
    color: #fff;
  }

  &:focus-visible {
    opacity: 1;
  }
}

.tile:hover .tile-download {
  opacity: 1;
}

// No hover on a touch screen, so the button is always there
@media (hover: none) {
  .tile-download {
    opacity: 1;
  }
}

.tile-name {
  margin-top: 8px;
  font-size: 13px;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.tile-sub {
  font-size: 12px;
  color: var(--dl-muted);
}

.file-list {
  display: flex;
  flex-direction: column;
  border: 1px solid var(--dl-line);
  border-radius: var(--panel-border-radius);
  overflow: hidden;
}

.file-row {
  display: flex;
  align-items: center;
  gap: 4px;
  min-width: 0;

  & + .file-row {
    border-top: 1px solid var(--dl-line);
  }

  &:hover {
    background: var(--dl-hover);
  }
}

.row-main,
button.file-row {
  @include plain-button;
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 10px 14px;
  cursor: pointer;
}

button.file-row {
  width: 100%;

  &:hover {
    background: var(--dl-hover);
  }
}

.row-thumb {
  width: 44px;
  height: 44px;
  flex-shrink: 0;
  border-radius: 9px;
  overflow: hidden;
  background: var(--dl-accent-soft);
  color: var(--dl-accent);
  display: flex;
  align-items: center;
  justify-content: center;

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  svg {
    width: 21px;
    height: 21px;
    margin: 0;
  }
}

.row-text {
  flex: 1;
  min-width: 0;
}

.row-name {
  font-size: 14px;
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.row-sub {
  font-size: 12px;
  color: var(--dl-muted);
}

.row-chevron {
  width: 16px;
  height: 16px;
  opacity: 0.4;
  flex-shrink: 0;
}

.row-download {
  @include plain-button;
  width: 34px;
  height: 34px;
  margin-right: 10px;
  flex-shrink: 0;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  opacity: 0.6;

  svg {
    width: 17px;
    height: 17px;
    margin: 0;
  }

  &:hover {
    opacity: 1;
    background: var(--dl-hover);
  }
}

// ── Download everything ────────────────────────────────────────────────────

.download-button-container {
  width: 100%;
  flex-shrink: 0;
  display: flex;
  justify-content: center;
  padding: 16px 28px 0;
  border-top: 1px solid var(--dl-line);

  .download-button {
    gap: 8px;
    margin: 0;

    svg {
      width: 18px;
      height: 18px;
      margin: 0;
    }
  }
}

.download-button-disabled {
  opacity: 0.4;
  cursor: not-allowed;
  pointer-events: none;
}

// ── Password ───────────────────────────────────────────────────────────────

.password-input-container {
  width: 100%;
  max-width: 460px;
  margin: auto;
  display: flex;
  flex-direction: column;
  align-items: center;
  padding: 28px;

  h1 {
    font-size: 24px;
    font-weight: 650;
    letter-spacing: -0.4px;
    margin: 0 0 8px;
  }

  p {
    font-size: 14px;
    color: var(--dl-muted);
    margin: 0 0 20px;
  }

  input {
    width: 100%;
    display: block;
  }
}

.lock-badge {
  width: 52px;
  height: 52px;
  margin-bottom: 18px;
  border-radius: 12px;
  display: grid;
  place-items: center;
  background: var(--dl-accent-soft);
  color: var(--dl-accent);

  svg {
    width: 24px;
    height: 24px;
  }
}

.error-message {
  margin-top: -24px;
}

// ── Pending / failed processing banner ─────────────────────────────────────

.processing-banner {
  align-self: stretch;
  flex-shrink: 0;
  margin: 0 28px 16px;
  padding: 14px 18px;
  border: 1px solid var(--dl-accent-line);
  border-radius: 10px;
  background: var(--dl-accent-soft);

  .processing-spinner {
    color: var(--dl-accent);
  }

  &.failed {
    border-color: color-mix(in srgb, var(--color-danger) 45%, transparent);
    background: color-mix(in srgb, var(--color-danger) 10%, transparent);

    .processing-failed-icon {
      color: var(--color-danger);
    }
  }
}

.processing-banner-header {
  display: flex;
  align-items: center;
  gap: 10px;
  font-weight: 600;
  font-size: 0.95rem;
  margin-bottom: 6px;
}

.processing-spinner {
  width: 18px;
  height: 18px;
  flex-shrink: 0;
  animation: spin 1.2s linear infinite;
}

.processing-failed-icon {
  width: 18px;
  height: 18px;
  flex-shrink: 0;
}

.processing-eta {
  font-size: 0.85rem;
  opacity: 0.8;
  margin: 0 0 10px 28px;

  &.overdue {
    font-style: italic;
  }
}

.processing-progress-track {
  height: 4px;
  background: var(--dl-accent-line);
  border-radius: 2px;
  overflow: hidden;
  margin-left: 28px;
}

.processing-progress-fill {
  height: 100%;
  background: var(--dl-accent);
  border-radius: 2px;
  transition: width 0.8s ease;
}

// ── Preview ────────────────────────────────────────────────────────────────

.share-preview {
  position: fixed;
  inset: 0;
  z-index: 2000;
  display: flex;
  flex-direction: column;
  background: rgba(10, 10, 12, 0.92);
  backdrop-filter: blur(6px);
  color: #fff;
}

.preview-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 14px 16px 14px 22px;
}

.preview-title {
  flex: 1;
  min-width: 0;
}

.preview-name {
  font-weight: 600;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.preview-sub {
  font-size: 0.78rem;
  opacity: 0.6;
}

.preview-download {
  margin: 0;
  gap: 8px;
  flex-shrink: 0;

  svg {
    width: 16px;
    height: 16px;
    margin: 0;
  }
}

.preview-icon {
  @include plain-button;
  width: 40px;
  height: 40px;
  flex-shrink: 0;
  border-radius: 50%;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(255, 255, 255, 0.1);
  color: #fff;
  cursor: pointer;

  svg {
    width: 20px;
    height: 20px;
    margin: 0;
  }

  &:hover {
    background: rgba(255, 255, 255, 0.22);
    color: #fff;
  }

  &:focus-visible {
    outline-color: #fff;
  }
}

.preview-stage {
  flex: 1;
  min-height: 0;
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 0 16px 20px;
}

.preview-frame {
  position: relative;
  flex: 1;
  min-width: 0;
  height: 100%;
  display: flex;
  align-items: center;
  justify-content: center;

  img {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
    border-radius: 6px;
    box-shadow: 0 10px 40px rgba(0, 0, 0, 0.5);
    transition: opacity 0.2s ease;

    &.loading {
      opacity: 0;
    }
  }
}

.preview-spinner {
  position: absolute;
  width: 28px;
  height: 28px;
  opacity: 0.7;
  animation: spin 1.2s linear infinite;
}

.preview-note {
  margin: 0;
  padding: 0 20px 18px;
  text-align: center;
  font-size: 0.8rem;
  opacity: 0.6;
}

@media (max-width: 600px) {
  .preview-stage {
    padding: 0 8px 16px;
    gap: 4px;
  }

  // Step buttons sit over the picture so it gets the full width
  .preview-step {
    position: absolute;
    bottom: 24px;
    z-index: 1;

    &:first-child {
      left: 16px;
    }

    &:last-child {
      right: 16px;
    }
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

@media (prefers-reduced-motion: reduce) {
  .tile-preview img,
  .preview-frame img {
    transition: none;
  }

  .tile:hover .tile-preview img {
    transform: none;
  }
}
</style>
