<script setup>
import { ref, onMounted, onUnmounted, computed, watch } from 'vue'
import { niceFileSize, timeUntilExpiration, getApiUrl } from '../utils'
import {
  HeartCrack,
  TrendingDown,
  FileX,
  Loader2,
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
  User,
  Check,
  Minus,
  ShieldCheck
} from 'lucide-vue-next'
import { getFileIcon } from './liveshare/fileHelpers'
import { getShare, requestShareAccessCode, verifyShareAccessCode } from '../api'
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

//define props
const props = defineProps({
  downloadShareCode: {
    type: String,
    required: true
  }
})

// ── Shares only their recipients can download ─────────────────────────────

// The token that shows this browser belongs to a recipient: from the link in
// their email (?r=), or from a code they typed in. Kept for this tab only.
const accessKey = `erugo-share-access:${props.downloadShareCode}`
const access = ref(sessionStorage.getItem(accessKey) || '')
watch(access, (value) => (value ? sessionStorage.setItem(accessKey, value) : sessionStorage.removeItem(accessKey)))

const takeAccessFromLink = () => {
  const url = new URL(window.location.href)
  const fromLink = url.searchParams.get('r')
  if (!fromLink) return
  access.value = fromLink
  // Out of the address bar, so it isn't copied or bookmarked along with the link
  url.searchParams.delete('r')
  window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash)
}

// Only a share waiting for a recipient's proof says recipient_verified: false
const needsRecipientProof = computed(() => share.value?.locked && share.value.recipient_verified === false)

const recipientEmail = ref('')
const recipientCode = ref('')
const codeSent = ref(false)
const recipientError = ref(null)
const recipientBusy = ref(false)

const sendRecipientCode = async () => {
  if (!recipientEmail.value.trim()) {
    recipientError.value = t.value('share.recipients.email_required')
    return
  }
  recipientBusy.value = true
  recipientError.value = null
  try {
    await requestShareAccessCode(props.downloadShareCode, recipientEmail.value.trim())
    codeSent.value = true
    recipientCode.value = ''
  } catch (e) {
    recipientError.value = t.value('share.recipients.send_failed')
  } finally {
    recipientBusy.value = false
  }
}

const verifyRecipientCode = async () => {
  if (!recipientCode.value.trim()) {
    recipientError.value = t.value('share.recipients.code_required')
    return
  }
  recipientBusy.value = true
  recipientError.value = null
  try {
    access.value = await verifyShareAccessCode(props.downloadShareCode, recipientEmail.value.trim(), recipientCode.value.trim())
    await fetchShare()
  } catch (e) {
    recipientError.value = t.value('share.recipients.invalid_code')
  } finally {
    recipientBusy.value = false
  }
}

const useAnotherAddress = () => {
  codeSent.value = false
  recipientCode.value = ''
  recipientError.value = null
}

onMounted(() => {
  takeAccessFromLink()
  fetchShare()
  setTimeout(() => {
    const urlParams = new URLSearchParams(window.location.search)
    const errorMessage = urlParams.get('error')

    if (errorMessage) {
      if (errorMessage == 'verification_required') {
        toast.error(t.value('share.recipients.verification_required'))
      } else if (errorMessage == 'password_required') {
        toast.error(t.value('share.download.password_required'))
      } else if (errorMessage == 'invalid_password') {
        toast.error(t.value('share.download.invalid_password'))
      } else if (errorMessage == 'too_many_attempts') {
        toast.error(t.value('share.download.too_many_attempts'))
      }
    }
  }, 100)
})

const showShare = (loaded) => {
  share.value = loaded
  // A token the server no longer takes (recipient removed, or it ran out)
  if (needsRecipientProof.value) access.value = ''
  document.title = !loaded.locked
    ? loaded.name
    : t.value(needsRecipientProof.value ? 'share.recipients.title' : 'share.passwordProtected')
}

const fetchShare = async () => {
  try {
    showShare(await getShare(props.downloadShareCode, null, access.value))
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
    showShare(await getShare(props.downloadShareCode, password.value, access.value))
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

// ── Downloading ──────────────────────────────────────────────────────────

// Hand a download to the browser. An open share uses a plain link, which the
// browser can pick up again if the connection drops. A protected share POSTs
// its password and access token in a form so they stay out of the URL.
const startDownload = (url, fields = {}) => {
  if (!share.value.password_protected && !access.value) {
    const query = new URLSearchParams(fields).toString()
    // A very long list of files wouldn't fit in a URL, so that goes in a form too.
    if (query.length < 1500) {
      window.location.href = query ? `${url}?${query}` : url
      return
    }
  }

  const form = document.createElement('form')
  form.action = url
  form.method = 'POST'
  const values = { ...fields }
  if (share.value.password_protected) values.password = password.value
  if (access.value) values.access = access.value
  for (const [name, value] of Object.entries(values)) {
    const input = document.createElement('input')
    input.type = 'hidden'
    input.name = name
    input.value = value
    form.appendChild(input)
  }
  document.body.appendChild(form)
  form.submit()
  setTimeout(() => document.body.removeChild(form), 0)
}

const downloadUrl = computed(() => `${apiUrl}/api/shares/${props.downloadShareCode}/download`)

// ── Browsing the files ───────────────────────────────────────────────────

// Folder being looked at, as the path files carry in full_path ('' is the top)
const currentPath = ref('')

const pathParts = computed(() => (currentPath.value ? currentPath.value.split('/') : []))

const openFolder = (path) => {
  currentPath.value = path
}

const filesUnder = (path) =>
  (share.value?.files || []).filter((file) => {
    const dir = file.full_path || ''
    return !path || dir === path || dir.startsWith(path + '/')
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

const downloadFile = (file) => {
  const filePath = file.full_path ? `${file.full_path}/${file.name}` : file.name
  startDownload(`${downloadUrl.value}/file/${encodeURIComponent(filePath)}`)
}

const downloadAll = () => startDownload(downloadUrl.value)

// ── Picking files ────────────────────────────────────────────────────────

// Ids of the files ticked. Ticking a folder ticks everything inside it.
const selectedIds = ref(new Set())

const isSelected = (file) => selectedIds.value.has(file.id)

const setSelected = (list, on) => {
  const next = new Set(selectedIds.value)
  for (const file of list) {
    if (on) next.add(file.id)
    else next.delete(file.id)
  }
  selectedIds.value = next
}

// 'all', 'some' or 'none' of these files are ticked
const selectionState = (list) => {
  const picked = list.filter(isSelected).length
  if (picked === 0) return 'none'
  return picked === list.length ? 'all' : 'some'
}

const ariaChecked = (state) => (state === 'all' ? 'true' : state === 'some' ? 'mixed' : 'false')

const toggleFile = (file) => setSelected([file], !isSelected(file))

const toggleFolder = (folder) => {
  const inside = filesUnder(folder.path)
  setSelected(inside, selectionState(inside) !== 'all')
}

// Everything in the folder being looked at, subfolders included
const filesHere = computed(() => filesUnder(currentPath.value))
const hereState = computed(() => selectionState(filesHere.value))

const toggleAllHere = () => setSelected(filesHere.value, hereState.value !== 'all')

const clearSelection = () => {
  selectedIds.value = new Set()
}

const selectedFiles = computed(() => (share.value?.files || []).filter(isSelected))
const selectedSize = computed(() => selectedFiles.value.reduce((total, file) => total + (file.size || 0), 0))

// One file comes down as itself, several as a zip of just those.
const downloadSelected = () => {
  const picked = selectedFiles.value
  if (picked.length === (share.value?.files || []).length) {
    downloadAll()
  } else {
    startDownload(downloadUrl.value, { files: picked.map((file) => file.id).join(',') })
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
    <template v-if="needsRecipientProof">
      <div class="password-input-container">
        <div class="lock-badge"><ShieldCheck /></div>
        <h1>{{ $t('share.recipients.title') }}</h1>
        <template v-if="!codeSent">
          <p class="text-center">{{ $t('share.recipients.explain') }}</p>
          <div class="input-container">
            <input
              type="email"
              v-model="recipientEmail"
              autocomplete="email"
              :placeholder="$t('share.recipients.email')"
              :aria-label="$t('share.recipients.email')"
              :class="{ error: recipientError }"
              @keyup.enter="sendRecipientCode"
            />
            <div class="error-message" v-if="recipientError">{{ recipientError }}</div>
          </div>
          <button class="download-button mt-3" :disabled="recipientBusy" @click="sendRecipientCode">
            {{ $t('share.recipients.send_code') }}
          </button>
        </template>
        <template v-else>
          <p class="text-center">{{ $t('share.recipients.code_sent', { email: recipientEmail.trim() }) }}</p>
          <div class="input-container">
            <input
              type="text"
              v-model="recipientCode"
              inputmode="numeric"
              autocomplete="one-time-code"
              maxlength="6"
              :placeholder="$t('share.recipients.code')"
              :aria-label="$t('share.recipients.code')"
              :class="{ error: recipientError }"
              @keyup.enter="verifyRecipientCode"
            />
            <div class="error-message" v-if="recipientError">{{ recipientError }}</div>
          </div>
          <button class="download-button mt-3" :disabled="recipientBusy" @click="verifyRecipientCode">
            {{ $t('share.recipients.continue') }}
          </button>
          <div class="recipient-links">
            <button class="link-button" :disabled="recipientBusy" @click="sendRecipientCode">
              {{ $t('share.recipients.resend') }}
            </button>
            <button class="link-button" :disabled="recipientBusy" @click="useAnotherAddress">
              {{ $t('share.recipients.other_address') }}
            </button>
          </div>
        </template>
      </div>
    </template>

    <template v-else-if="share && share.locked">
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

      <div class="share-message" v-if="share.description">
        <h6>{{ $t('message.from', { name: splitFullName(share.user.name) }) }}</h6>
        <div class="message">{{ share.description }}</div>
      </div>

      <div class="browser-bar">
        <button
          class="pick pick-all"
          :class="'is-' + hereState"
          role="checkbox"
          :aria-checked="ariaChecked(hereState)"
          :title="hereState === 'all' ? $t('share.browse.select_none', 'Deselect all') : $t('share.browse.select_all', 'Select all')"
          :aria-label="hereState === 'all' ? $t('share.browse.select_none', 'Deselect all') : $t('share.browse.select_all', 'Select all')"
          @click="toggleAllHere"
        >
          <Check v-if="hereState === 'all'" />
          <Minus v-else-if="hereState === 'some'" />
        </button>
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

      <div class="browser" :class="{ 'is-picking': selectedIds.size > 0 }">
        <!-- Grid -->
        <div class="file-grid" v-if="view === 'grid'">
          <div
            class="tile tile-folder"
            :class="'is-' + selectionState(filesUnder(folder.path))"
            v-for="folder in folders"
            :key="'d:' + folder.path"
          >
            <button class="tile-preview" :title="folder.name" @click="openFolder(folder.path)">
              <img
                v-if="folder.cover && hasThumb(folder.cover)"
                :src="thumbSrc(folder.cover, 'medium')"
                alt=""
                loading="lazy"
                @error="onThumbError(folder.cover)"
              />
              <div class="folder-badge"><Folder /></div>
            </button>
            <button
              class="pick tile-pick"
              :class="'is-' + selectionState(filesUnder(folder.path))"
              role="checkbox"
              :aria-checked="ariaChecked(selectionState(filesUnder(folder.path)))"
              :title="$t('share.browse.select_item', 'Select {name}', { name: folder.name })"
              :aria-label="$t('share.browse.select_item', 'Select {name}', { name: folder.name })"
              @click="toggleFolder(folder)"
            >
              <Check v-if="selectionState(filesUnder(folder.path)) === 'all'" />
              <Minus v-else-if="selectionState(filesUnder(folder.path)) === 'some'" />
            </button>
            <div class="tile-name" :title="folder.name">{{ folder.name }}</div>
            <div class="tile-sub">
              {{ $t('share.contains.count', '{value} files', { value: folder.count }) }}
            </div>
          </div>

          <div class="tile" :class="{ 'is-all': isSelected(file) }" v-for="file in files" :key="file.id">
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
              class="pick tile-pick"
              :class="{ 'is-all': isSelected(file) }"
              role="checkbox"
              :aria-checked="isSelected(file) ? 'true' : 'false'"
              :title="$t('share.browse.select_item', 'Select {name}', { name: file.name })"
              :aria-label="$t('share.browse.select_item', 'Select {name}', { name: file.name })"
              @click="toggleFile(file)"
            >
              <Check v-if="isSelected(file)" />
            </button>
            <button
              class="tile-download"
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
          <div class="file-row" v-for="folder in folders" :key="'d:' + folder.path">
            <button
              class="pick row-pick"
              :class="'is-' + selectionState(filesUnder(folder.path))"
              role="checkbox"
              :aria-checked="ariaChecked(selectionState(filesUnder(folder.path)))"
              :title="$t('share.browse.select_item', 'Select {name}', { name: folder.name })"
              :aria-label="$t('share.browse.select_item', 'Select {name}', { name: folder.name })"
              @click="toggleFolder(folder)"
            >
              <Check v-if="selectionState(filesUnder(folder.path)) === 'all'" />
              <Minus v-else-if="selectionState(filesUnder(folder.path)) === 'some'" />
            </button>
            <button class="row-main" :title="folder.name" @click="openFolder(folder.path)">
              <div class="row-thumb"><Folder /></div>
              <div class="row-text">
                <div class="row-name">{{ folder.name }}</div>
                <div class="row-sub">
                  {{ $t('share.contains.count', '{value} files', { value: folder.count }) }} · {{ niceFileSize(folder.size) }}
                </div>
              </div>
              <ChevronRight class="row-chevron" />
            </button>
          </div>

          <div class="file-row" v-for="file in files" :key="file.id">
            <button
              class="pick row-pick"
              :class="{ 'is-all': isSelected(file) }"
              role="checkbox"
              :aria-checked="isSelected(file) ? 'true' : 'false'"
              :title="$t('share.browse.select_item', 'Select {name}', { name: file.name })"
              :aria-label="$t('share.browse.select_item', 'Select {name}', { name: file.name })"
              @click="toggleFile(file)"
            >
              <Check v-if="isSelected(file)" />
            </button>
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
        <template v-if="selectedFiles.length">
          <button class="download-button" @click="downloadSelected">
            <Download />
            {{ $t('download.selected', 'Download {value} selected', { value: selectedFiles.length }) }}
            <span class="download-size">{{ niceFileSize(selectedSize) }}</span>
          </button>
          <button class="clear-selection" @click="clearSelection">
            {{ $t('share.browse.clear_selection', 'Clear') }}
          </button>
        </template>
        <button class="download-button" v-else @click="downloadAll">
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
            <button class="preview-download" @click="downloadFile(previewFile)">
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

// ── Tick boxes ─────────────────────────────────────────────────────────────

.pick {
  @include plain-button;
  width: 20px;
  height: 20px;
  flex-shrink: 0;
  border-radius: 6px;
  border: 1.5px solid color-mix(in srgb, var(--panel-text-color) 40%, transparent);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  cursor: pointer;
  transition: opacity 0.15s ease, border-color 0.15s ease;

  svg {
    width: 14px;
    height: 14px;
    margin: 0;
    stroke-width: 3;
  }

  &:hover {
    border-color: var(--dl-accent);
  }

  &.is-all,
  &.is-some,
  &.is-all:hover,
  &.is-some:hover {
    background: var(--dl-accent);
    border-color: var(--dl-accent);
    color: #fff;
  }
}

// On a picture the box needs its own backing to stay readable
.tile-pick {
  position: absolute;
  top: 8px;
  left: 8px;
  width: 24px;
  height: 24px;
  border-radius: 7px;
  border-color: rgba(255, 255, 255, 0.9);
  background: rgba(0, 0, 0, 0.45);
  color: #fff;
  opacity: 0;

  &:hover {
    background: rgba(0, 0, 0, 0.7);
    border-color: #fff;
    color: #fff;
  }

  &.is-all,
  &.is-some,
  &:focus-visible {
    opacity: 1;
  }

  &.is-all,
  &.is-some,
  &.is-all:hover,
  &.is-some:hover {
    color: #fff;
  }
}

.tile:hover .tile-pick,
.is-picking .tile-pick {
  opacity: 1;
}

@media (hover: none) {
  .tile-pick {
    opacity: 1;
  }
}

.tile.is-all .tile-preview {
  outline: 2px solid var(--dl-accent);
  outline-offset: 2px;
}

.row-pick {
  margin-left: 14px;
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

.row-main {
  @include plain-button;
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 14px;
  padding: 10px 14px 10px 10px;
  cursor: pointer;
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
  align-items: center;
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

.download-size {
  font-weight: 400;
  opacity: 0.8;
  white-space: nowrap;
}

// No room for the size beside the label on a phone
@media (max-width: 480px) {
  .download-size {
    display: none;
  }
}

.clear-selection {
  @include plain-button;
  margin-left: 16px;
  font-size: 14px;
  color: var(--dl-muted);
  cursor: pointer;

  &:hover {
    color: var(--panel-text-color);
    text-decoration: underline;
  }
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

  .recipient-links {
    display: flex;
    gap: 16px;
    margin-top: 14px;
  }

  .link-button {
    background: none;
    border: none;
    padding: 0;
    font-size: 13px;
    color: var(--link-color);
    cursor: pointer;
    box-shadow: none;

    &:hover:not(:disabled) {
      text-decoration: underline;
      background: none;
    }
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
