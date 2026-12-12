<script setup>
// The main uploader, sliding in from the side of the screen, for putting
// files into a share that already exists. It is the same uploader as on the
// upload page, so it has the same progress, speed and time left, pause,
// folders and drag and drop. Only the parts that set up a new share (expiry,
// recipients, message, password) are left out.
//
//   <ShareFilesUploader :share="share" mode="add" @close="share = null" @done="reload" />
//
// Props
//   share  the share the files go into. Shown while set; set it to null to
//          close the panel.
//   mode   "add" puts the files beside the share's own. "replace" swaps a
//          single-file share's file for one new file.
//
// Events
//   close  the panel wants to close. It won't ask while files are uploading.
//   done   the files are in, with the share as the server now has it.
import { ref, watch, nextTick, onBeforeUnmount, useId } from 'vue'
import { X } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { shareTitle } from '../lib/shareList'
import Uploader from './uploader.vue'

const props = defineProps({
  share: { type: Object, default: null },
  mode: { type: String, default: 'add' }
})

const emit = defineEmits(['close', 'done'])

const { t } = useTranslate()
const toast = useToast()
const titleId = `share-files-title-${useId()}`

const panel = ref(null)
const open = ref(false)
// Kept while the panel slides out, after the parent has let go of the share
const shownShare = ref(null)
const shownMode = ref('add')
const uploading = ref(false)
// It comes in from the side the uploader sits on
const side = ref('left')

let opener = null
let pageOverflow = ''

const sideFromLayout = () => {
  const layout = document.body.dataset.uploadLayout
  return layout === 'right' || layout === 'docked_right' ? 'right' : 'left'
}

const requestClose = () => {
  if (uploading.value) return
  emit('close')
}

const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'

// Tab goes round inside the panel instead of out to the page behind it
const keepTabInside = (event) => {
  if (event.key !== 'Tab') return
  const items = [...(panel.value?.querySelectorAll(FOCUSABLE) || [])].filter((el) => el.getClientRects().length > 0)
  if (items.length === 0) {
    event.preventDefault()
    return
  }
  const first = items[0]
  const last = items[items.length - 1]
  const active = document.activeElement
  if (event.shiftKey && (active === first || active === panel.value)) {
    event.preventDefault()
    last.focus()
  } else if (!event.shiftKey && active === last) {
    event.preventDefault()
    first.focus()
  }
}

const onDocumentKeydown = (event) => {
  if (event.key !== 'Escape' || event.defaultPrevented) return
  event.preventDefault()
  requestClose()
}

// A click counts as outside only if it started and ended on the backdrop
let pressedOnOverlay = false
const overlayPressed = (event) => {
  pressedOnOverlay = event.target === event.currentTarget
}
const overlayClicked = (event) => {
  if (pressedOnOverlay && event.target === event.currentTarget) requestClose()
  pressedOnOverlay = false
}

const attach = async () => {
  opener = document.activeElement
  pageOverflow = document.body.style.overflow
  document.body.style.overflow = 'hidden'
  document.addEventListener('keydown', onDocumentKeydown)
  await nextTick()
  panel.value?.focus({ preventScroll: true })
}

const detach = () => {
  document.removeEventListener('keydown', onDocumentKeydown)
  document.body.style.overflow = pageOverflow
  if (opener && document.contains(opener)) opener.focus({ preventScroll: true })
  opener = null
}

watch(
  () => props.share,
  (share) => {
    if (share) {
      shownShare.value = share
      shownMode.value = props.mode
      side.value = sideFromLayout()
      uploading.value = false
      if (!open.value) {
        open.value = true
        attach()
      }
    } else if (open.value) {
      open.value = false
      detach()
    }
  },
  { immediate: true }
)

onBeforeUnmount(() => {
  if (open.value) detach()
})

const uploadDone = (share) => {
  toast.success(
    shownMode.value === 'replace' ? t.value('settings.myShares.file_replaced') : t.value('settings.myShares.files_added')
  )
  uploading.value = false
  emit('done', share)
  emit('close')
}
</script>

<template>
  <Teleport to="body">
    <Transition name="share-files" @after-leave="shownShare = null">
      <div v-if="open" class="share-files-overlay" @mousedown="overlayPressed" @click="overlayClicked">
        <div
          ref="panel"
          class="share-files-panel"
          :class="`share-files-panel--${side}`"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          tabindex="-1"
          @keydown="keepTabInside"
        >
          <div class="share-files-header">
            <div class="share-files-heading">
              <p class="share-files-eyebrow">
                {{ shownMode === 'replace' ? $t('settings.myShares.replace_file') : $t('settings.myShares.add_files') }}
              </p>
              <h2 :id="titleId">{{ shareTitle(shownShare) }}</h2>
            </div>
            <button
              type="button"
              class="share-files-close"
              :disabled="uploading"
              :aria-label="$t('settings.close')"
              :title="$t('settings.close')"
              @click="requestClose"
            >
              <X />
            </button>
          </div>

          <div class="share-files-uploader">
            <Uploader
              :key="shownShare.id"
              :target-share="shownShare"
              :target-mode="shownMode"
              @uploading="uploading = $event"
              @done="uploadDone"
            />
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style lang="scss" scoped>
.share-files-overlay {
  position: fixed;
  inset: 0;
  z-index: 230;
  background: var(--overlay-background-color);
  backdrop-filter: blur(10px);
  overscroll-behavior: contain;
}

// Laid out like the docked uploader: full height, 500px wide, against the edge
.share-files-panel {
  position: absolute;
  top: 0;
  bottom: 0;
  left: 0;
  display: flex;
  flex-direction: column;
  width: min(500px, 100%);
  background: var(--panel-background-color);
  color: var(--panel-text-color);
  box-shadow: 0 0 60px rgba(0, 0, 0, 0.25);
  outline: none;

  &--right {
    left: auto;
    right: 0;
  }
}

.share-files-header {
  display: flex;
  align-items: flex-start;
  gap: 15px;
  flex-shrink: 0;
  padding: 20px 20px 0;
  background: var(--uploader-header-background-color);
  color: var(--uploader-header-text-color);
}

.share-files-heading {
  flex: 1;
  min-width: 0;
}

.share-files-eyebrow {
  margin: 0 0 4px;
  font-size: 11px;
  font-weight: 600;
  letter-spacing: 1px;
  text-transform: uppercase;
  color: var(--link-color);
}

h2 {
  margin: 0;
  font-size: 20px;
  font-weight: 600;
  line-height: 1.3;
  overflow-wrap: anywhere;
}

.share-files-close {
  display: grid;
  place-items: center;
  flex-shrink: 0;
  width: 32px;
  height: 32px;
  min-width: 32px;
  margin: 0;
  padding: 0;
  border-radius: 50%;
  background: color-mix(in srgb, var(--panel-text-color) 8%, transparent);
  color: color-mix(in srgb, var(--panel-text-color) 70%, transparent);

  &:hover:not(:disabled),
  &:focus-visible {
    background: color-mix(in srgb, var(--panel-text-color) 15%, transparent);
    color: var(--panel-text-color);
  }

  svg {
    width: 18px;
    height: 18px;
    margin: 0;
  }
}

// What .main gives the uploader on the upload page
.share-files-uploader {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  flex: 1;
  min-height: 0;
  overflow: hidden;

  // Against the edges, as when docked
  :deep(.upload-form),
  :deep(.upload-button-container) {
    border-radius: 0;
  }
}

// Sliding in and out. The backdrop fades while the panel moves.
.share-files-enter-active,
.share-files-leave-active {
  transition: opacity 0.3s ease;

  .share-files-panel {
    transition: transform 0.32s cubic-bezier(0.2, 0.75, 0.25, 1);
  }
}

.share-files-enter-from,
.share-files-leave-to {
  opacity: 0;

  .share-files-panel--left {
    transform: translateX(-100%);
  }

  .share-files-panel--right {
    transform: translateX(100%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .share-files-enter-active,
  .share-files-leave-active {
    transition: none;

    .share-files-panel {
      transition: none;
    }
  }
}
</style>
