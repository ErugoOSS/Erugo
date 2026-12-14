<script>
// Shared by every sheet on the page: which are open, oldest first, and what
// the page's own overflow was before the first one stopped it scrolling.
const openSheets = []
let pageOverflow = ''
</script>

<script setup>
// A panel that slides up from the bottom of the screen over a blurred
// backdrop. It is meant to replace the `.user-form-overlay` + `.user-form`
// markup and CSS that several settings pages each carry a copy of.
//
// Small panel, the same look as `.user-form` (500px wide, title centred,
// full-width buttons):
//
//   <SlideUpSheet v-model:open="editing" :title="$t('...')">
//     <template #title><UserPlus /> {{ $t('...') }}</template>
//     ...fields...
//     <div class="button-bar">...buttons...</div>
//   </SlideUpSheet>
//
// Large sheet, for a form that needs room (about 980px wide, with a header,
// a body that scrolls and a footer bar that stays put):
//
//   <SlideUpSheet
//     v-model:open="editing"
//     size="large"
//     eyebrow="NTFY"
//     :title="$t('...')"
//     :description="$t('...')"
//     :before-close="() => !saving"
//   >
//     ...the form...
//     <template #footer-start>...something on the left...</template>
//     <template #footer-end>...buttons on the right...</template>
//   </SlideUpSheet>
//
// Props
//   open         shown or not. Use v-model:open.
//   size         "default" (the small panel) or "large".
//   eyebrow      a short line above the title, shown in capitals. Large only.
//   title        the heading. The dialog is labelled by it.
//   description  a line under the title.
//   flush        no padding round the body, for content with its own layout.
//   showClose    the round close button. On by default for "large" and off
//                for "default", which has always relied on its own buttons.
//   closeLabel   the close button's name for screen readers. "Close" if unset.
//   beforeClose  called with "overlay", "escape" or "button" before the sheet
//                closes itself. Return false (or a promise of false) to keep
//                it open, while saving for example.
//   teleportTo   a CSS selector to move the sheet to, for when it sits inside
//                something that clips it or that it can't cover. In place if
//                unset.
//
// Slots
//   default       the body.
//   title         in place of the title text, for an icon beside it.
//   footer-start  left of the footer bar.
//   footer-end    right of the footer bar, where the buttons go.
//   footer        the whole footer, in place of the two above.
//
// Events
//   update:open  false when the sheet closes itself.
//   close        the same moment, with why: "overlay", "escape" or "button".
//
// Setting `open` to false from the parent closes it without asking
// beforeClose and without a close event.
//
// It closes on a click outside, on Escape and on its close button. Focus
// moves into it when it opens (to the first element marked `autofocus` or
// `data-autofocus`, else the sheet itself), Tab stays inside it, and focus
// goes back to whatever opened it when it closes.
import { ref, computed, watch, nextTick, onBeforeUnmount, useId, useSlots } from 'vue'
import { X } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  size: { type: String, default: 'default' },
  eyebrow: { type: String, default: '' },
  title: { type: String, default: '' },
  description: { type: String, default: '' },
  flush: { type: Boolean, default: false },
  showClose: { type: Boolean, default: null },
  closeLabel: { type: String, default: '' },
  beforeClose: { type: Function, default: null },
  teleportTo: { type: String, default: null }
})

const emit = defineEmits(['update:open', 'close'])

const { t } = useTranslate()
const slots = useSlots()
const uid = useId()
const titleId = `sheet-title-${uid}`
const descriptionId = `sheet-description-${uid}`

const panel = ref(null)
const hasClose = computed(() => (props.showClose === null ? props.size === 'large' : props.showClose))
const hasFooter = computed(() => !!(slots.footer || slots['footer-start'] || slots['footer-end']))

let opener = null
let pressedOnOverlay = false
let closing = false

const requestClose = async (reason) => {
  if (!props.open || closing) return
  closing = true
  try {
    if (props.beforeClose && (await props.beforeClose(reason)) === false) return
    emit('update:open', false)
    emit('close', reason)
  } finally {
    closing = false
  }
}

// A click counts as "outside" only if it both started and ended on the
// backdrop. Dragging to select text in a field and letting go outside the
// sheet must not close it.
const overlayPressed = (event) => {
  pressedOnOverlay = event.target === event.currentTarget
}
const overlayClicked = (event) => {
  if (pressedOnOverlay && event.target === event.currentTarget) requestClose('overlay')
  pressedOnOverlay = false
}

const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])'

const focusable = () =>
  [...(panel.value?.querySelectorAll(FOCUSABLE) || [])].filter(
    (el) => el.tabIndex >= 0 && el.getClientRects().length > 0 && !el.closest('[inert]')
  )

// Tab goes round inside the sheet instead of out to the page behind it.
const keepTabInside = (event) => {
  if (event.key !== 'Tab') return
  const items = focusable()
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

// Escape closes only the newest sheet, and the page behind stays still until
// the last one has gone.
const onDocumentKeydown = (event) => {
  if (event.key !== 'Escape' || event.defaultPrevented) return
  if (openSheets[openSheets.length - 1] !== uid) return
  event.preventDefault()
  requestClose('escape')
}

const attach = async () => {
  opener = document.activeElement
  if (openSheets.length === 0) {
    pageOverflow = document.body.style.overflow
    document.body.style.overflow = 'hidden'
  }
  openSheets.push(uid)
  document.addEventListener('keydown', onDocumentKeydown)

  await nextTick()
  const target = panel.value?.querySelector('[autofocus], [data-autofocus]') || panel.value
  target?.focus({ preventScroll: true })
}

const detach = () => {
  const index = openSheets.indexOf(uid)
  if (index === -1) return
  openSheets.splice(index, 1)
  document.removeEventListener('keydown', onDocumentKeydown)
  if (openSheets.length === 0) {
    document.body.style.overflow = pageOverflow
  }
  // Back to the button that opened it, if it is still there.
  if (opener && document.contains(opener)) opener.focus({ preventScroll: true })
  opener = null
}

watch(
  () => props.open,
  (open) => (open ? attach() : detach()),
  { immediate: true }
)

onBeforeUnmount(detach)
</script>

<template>
  <Teleport :to="teleportTo || 'body'" :disabled="!teleportTo">
    <Transition name="sheet">
      <div
        v-if="open"
        class="sheet-overlay"
        :class="`sheet-overlay--${size}`"
        @mousedown="overlayPressed"
        @click="overlayClicked"
      >
        <div
          ref="panel"
          class="sheet"
          :class="[`sheet--${size}`, { 'sheet--flush': flush }]"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="titleId"
          :aria-describedby="description ? descriptionId : undefined"
          tabindex="-1"
          @keydown="keepTabInside"
        >
          <div class="sheet-handle" aria-hidden="true" v-if="size === 'large'"></div>

          <div class="sheet-header">
            <div class="sheet-heading">
              <p class="sheet-eyebrow" v-if="eyebrow && size === 'large'">{{ eyebrow }}</p>
              <h2 :id="titleId">
                <slot name="title">{{ title }}</slot>
              </h2>
              <p class="sheet-description" :id="descriptionId" v-if="description">{{ description }}</p>
            </div>
            <button
              v-if="hasClose"
              type="button"
              class="sheet-close"
              :aria-label="closeLabel || t('settings.close')"
              :title="closeLabel || t('settings.close')"
              @click="requestClose('button')"
            >
              <X />
            </button>
          </div>

          <div class="sheet-body">
            <slot />
          </div>

          <div class="sheet-footer" v-if="hasFooter">
            <slot name="footer">
              <div class="sheet-footer-start"><slot name="footer-start" /></div>
              <div class="sheet-footer-end"><slot name="footer-end" /></div>
            </slot>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style lang="scss" scoped>
.sheet-overlay {
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  z-index: 230;
  border-radius: 10px 10px 0 0;
  background: var(--overlay-background-color);
  backdrop-filter: blur(10px);
  overscroll-behavior: contain;
}

.sheet {
  --sheet-line: color-mix(in srgb, var(--panel-text-color) 13%, transparent);

  position: absolute;
  bottom: 0;
  left: 50%;
  transform: translate(-50%, 0);
  display: flex;
  flex-direction: column;
  max-height: 100%;
  background: var(--panel-background-color);
  color: var(--panel-text-color);
  outline: none;
}

// Sliding in and out. The backdrop fades while the sheet moves.
.sheet-enter-active,
.sheet-leave-active {
  transition: opacity 0.3s ease;

  .sheet {
    transition: transform 0.3s ease;
  }

  .sheet--large {
    transition: transform 0.32s cubic-bezier(0.2, 0.75, 0.25, 1);
  }
}

.sheet-enter-from,
.sheet-leave-to {
  opacity: 0;

  .sheet {
    transform: translate(-50%, 100%);
  }
}

@media (prefers-reduced-motion: reduce) {
  .sheet-enter-active,
  .sheet-leave-active {
    transition: none;

    .sheet {
      transition: none;
    }
  }
}

// ---------------------------------------------------------------------------
// Small forms and confirmations
// ---------------------------------------------------------------------------
.sheet--default {
  width: min(500px, 100%);
  padding: 20px 20px max(20px, env(safe-area-inset-bottom));
  gap: 14px;
  overflow-y: auto;
  overscroll-behavior: contain;
  border-radius: 18px 18px 0 0;
  box-shadow: 0 -16px 70px rgba(0, 0, 0, 0.18);

  .sheet-header:has(.sheet-close) { padding-inline: 34px; }

  h2 {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 10px;
    margin: 0;
    font-size: 22px;
    font-weight: 600;
    text-align: center;
    overflow-wrap: anywhere;
    color: var(--panel-text-color);

    :deep(svg) {
      flex: none;
      width: 22px;
      height: 22px;
      margin: 0;
    }
  }

  .sheet-description {
    margin: 10px 0 0;
    overflow-wrap: anywhere;
    font-size: 14px;
    line-height: 1.55;
    color: color-mix(in srgb, var(--panel-text-color) 80%, transparent);
  }

  .sheet-close {
    position: absolute;
    top: 16px;
    right: 16px;
  }

  .sheet-body {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: flex-start;
    gap: 10px;
    width: 100%;

    &:empty { display: none; }
    :deep(button) { width: 100%; }
  }

  // Laid out like the `.button-bar` these panels end with today.
  .sheet-footer {
    display: flex;
    gap: 10px;
    width: 100%;
  }

  .sheet-footer-start:empty {
    display: none;
  }

  .sheet-footer-start,
  .sheet-footer-end {
    display: flex;
    flex: 1;
    min-width: 0;
    gap: 10px;
  }

  .sheet-footer :deep(button) {
    display: inline-flex;
    flex: 1 1 0;
    gap: 8px;
    margin: 0;
    padding: 10px;
    min-width: 0;
    min-height: var(--button-height);
    height: auto;
    line-height: 1.25;
    overflow-wrap: anywhere;
  }

  .sheet-footer :deep(button svg) {
    flex: none;
    width: 18px;
    height: 18px;
    margin: 0;
  }

  // Give long translated actions more room before wrapping the label.
  @media (max-width: 420px) {
    .sheet-footer-end {
      flex-wrap: wrap;
      :deep(button) { flex-basis: max-content; }
    }
  }

  &.sheet--flush {
    padding: 0;
  }
}

// ---------------------------------------------------------------------------
// The large sheet
// ---------------------------------------------------------------------------
.sheet--large {
  width: min(980px, calc(100% - 48px));
  height: min(780px, 90%);
  max-height: 90%;
  overflow: hidden;
  border: 1px solid var(--sheet-line);
  border-bottom: 0;
  border-radius: 22px 22px 0 0;
  box-shadow: 0 -20px 90px rgba(0, 0, 0, 0.18);

  .sheet-handle {
    flex-shrink: 0;
    width: 40px;
    height: 4px;
    margin: 12px auto 0;
    border-radius: 4px;
    background: color-mix(in srgb, var(--panel-text-color) 22%, transparent);
  }

  .sheet-header {
    display: flex;
    align-items: flex-start;
    gap: 15px;
    flex-shrink: 0;
    padding: 24px 32px;
    border-bottom: 1px solid var(--sheet-line);
  }

  .sheet-heading {
    flex: 1;
    min-width: 0;
  }

  .sheet-eyebrow {
    margin: 0 0 6px;
    font-size: 11px;
    font-weight: 600;
    letter-spacing: 1px;
    text-transform: uppercase;
    color: var(--link-color);
  }

  h2 {
    margin: 0;
    font-size: 25px;
    font-weight: 600;
    line-height: 1.2;
    color: var(--panel-text-color);
    overflow-wrap: anywhere;
  }

  .sheet-description {
    margin: 8px 0 0;
    font-size: 14px;
    color: color-mix(in srgb, var(--panel-text-color) 65%, transparent);
  }

  .sheet-body {
    flex: 1;
    min-height: 0;
    padding: 24px 32px 28px;
    overflow-y: auto;
    overscroll-behavior: contain;
  }

  &.sheet--flush .sheet-body {
    padding: 0;
  }

  .sheet-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-shrink: 0;
    padding: 20px 32px max(20px, env(safe-area-inset-bottom));
    border-top: 1px solid var(--sheet-line);
    background: color-mix(in srgb, var(--panel-text-color) 4%, var(--panel-background-color));
  }

  .sheet-footer-start,
  .sheet-footer-end {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
  }

  .sheet-footer-end {
    margin-left: auto;
  }

  .sheet-footer :deep(button) {
    margin: 0;
    white-space: nowrap;
  }
}

.sheet-close {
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

  &:hover,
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

// On a phone the large sheet takes the whole width, and the footer lets its
// buttons drop to a second line.
@media (max-width: 700px) {
  .sheet--large {
    width: 100%;
    height: 94%;
    max-height: 94%;
    border-left: 0;
    border-right: 0;
    border-radius: 18px 18px 0 0;

    .sheet-header {
      padding: 18px 20px;
    }

    h2 {
      font-size: 21px;
    }

    .sheet-body {
      padding: 20px 20px 24px;
    }

    .sheet-footer {
      flex-wrap: wrap;
      padding: 16px 20px max(16px, env(safe-area-inset-bottom));
    }

    .sheet-footer-end {
      flex-wrap: wrap;
      justify-content: flex-end;
    }
  }
}
</style>
