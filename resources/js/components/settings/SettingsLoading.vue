<script setup>
import { ref, watch, onBeforeUnmount } from 'vue'

// Wraps part of a settings page while its data loads.
//
// - Before the first load finishes (`ready` false) it shows a shimmering
//   outline of the content, shaped by `variant`.
// - When the data is reloaded later (`loading` true), the content stays put,
//   dims, and a spinner sits over it, so filters and refreshes don't make the
//   page jump.
//
// Both wait `delay` before showing, so a fast server never shows them. Once
// one has appeared it stays for at least `minDuration`, so a response that
// lands just after the delay doesn't blink it on and off. The outline
// crossfades into the content when it goes.
const props = defineProps({
  ready: {
    type: Boolean,
    default: true
  },
  loading: {
    type: Boolean,
    default: false
  },
  // table: a list card. form: a settings card with its help panel.
  // cards: a row of figures and two panels (System Stats). profile: one form card.
  variant: {
    type: String,
    default: 'table'
  },
  rows: {
    type: Number,
    default: 5
  },
  // Settings requests take 300-450ms on a healthy server. Waiting past that
  // means a normal load just fades in and only a slow one gets the outline.
  delay: {
    type: Number,
    default: 500
  },
  minDuration: {
    type: Number,
    default: 400
  }
})

// What's on screen. This lags `ready` while the outline sits out its minimum.
const contentShown = ref(props.ready)
const showSkeleton = ref(false)
const showOverlay = ref(false)
let skeletonTimer = null
let overlayTimer = null
let skeletonShownAt = 0
let overlayShownAt = 0

const timeLeft = (shownAt) => Math.max(0, shownAt + props.minDuration - Date.now())

watch(
  () => props.ready,
  (ready) => {
    clearTimeout(skeletonTimer)
    if (ready) {
      if (showSkeleton.value) {
        skeletonTimer = setTimeout(() => (contentShown.value = true), timeLeft(skeletonShownAt))
      } else {
        contentShown.value = true
      }
    } else {
      contentShown.value = false
      if (!showSkeleton.value) {
        skeletonTimer = setTimeout(() => {
          showSkeleton.value = true
          skeletonShownAt = Date.now()
        }, props.delay)
      }
    }
  },
  { immediate: true }
)

// Reset only once the outline has faded out, or it would vanish mid-fade
const skeletonGone = () => {
  if (contentShown.value) showSkeleton.value = false
}

watch(
  () => props.ready && props.loading,
  (busy) => {
    clearTimeout(overlayTimer)
    if (busy) {
      if (!showOverlay.value) {
        overlayTimer = setTimeout(() => {
          showOverlay.value = true
          overlayShownAt = Date.now()
        }, props.delay)
      }
    } else if (showOverlay.value) {
      overlayTimer = setTimeout(() => (showOverlay.value = false), timeLeft(overlayShownAt))
    }
  },
  { immediate: true }
)

onBeforeUnmount(() => {
  clearTimeout(skeletonTimer)
  clearTimeout(overlayTimer)
})

// Varying widths so the outline reads as text rather than a grid of bars
const widths = [72, 54, 64, 46, 58, 68, 50]
const width = (index, offset = 0) => `${widths[(index + offset) % widths.length]}%`
</script>

<template>
  <div class="sp-loading-stack">
    <Transition name="sp-swap" @after-leave="skeletonGone">
      <div v-if="!contentShown" class="sp-loading" :aria-busy="true">
        <span class="sp-visually-hidden" role="status">{{ $t('settings.loading_content') }}</span>

        <template v-if="showSkeleton">
          <!-- A list card: toolbar, header row, rows -->
          <div v-if="variant === 'table'" class="sp-card sp-skeleton-card" aria-hidden="true">
            <div class="sp-skeleton-toolbar">
              <span class="sp-skeleton" style="width: 260px; height: 34px"></span>
              <span class="sp-skeleton" style="width: 140px; height: 34px"></span>
            </div>
            <div class="sp-skeleton-head">
              <span v-for="col in 4" :key="col" class="sp-skeleton" :style="{ width: width(col) }"></span>
            </div>
            <div v-for="row in rows" :key="row" class="sp-skeleton-row">
              <span class="sp-skeleton sp-skeleton-icon"></span>
              <span class="sp-skeleton-lines">
                <span class="sp-skeleton" :style="{ width: width(row) }"></span>
                <span class="sp-skeleton short" :style="{ width: width(row, 3) }"></span>
              </span>
              <span class="sp-skeleton" :style="{ width: width(row, 1) }"></span>
              <span class="sp-skeleton" :style="{ width: width(row, 2) }"></span>
              <span class="sp-skeleton sp-skeleton-button"></span>
            </div>
          </div>

          <!-- A settings card with its help panel beside it -->
          <div v-else-if="variant === 'form' || variant === 'profile'" class="sp-skeleton-form" aria-hidden="true">
            <div class="sp-card sp-skeleton-card">
              <span class="sp-skeleton title" style="width: 34%"></span>
              <div v-for="row in rows" :key="row" class="sp-skeleton-field">
                <span class="sp-skeleton short" :style="{ width: width(row, 2) }" style="max-width: 160px"></span>
                <span class="sp-skeleton input"></span>
              </div>
            </div>
            <div v-if="variant === 'form'" class="sp-card sp-skeleton-card sp-skeleton-help">
              <span class="sp-skeleton title" style="width: 45%"></span>
              <span v-for="line in 5" :key="line" class="sp-skeleton" :style="{ width: width(line) }"></span>
            </div>
          </div>

          <!-- Figures across the top, then two panels -->
          <div v-else-if="variant === 'cards'" aria-hidden="true">
            <div class="sp-skeleton-tiles">
              <div v-for="tile in 4" :key="tile" class="sp-card sp-skeleton-card">
                <span class="sp-skeleton short" style="width: 55%"></span>
                <span class="sp-skeleton figure"></span>
                <span class="sp-skeleton short" style="width: 70%"></span>
              </div>
            </div>
            <div class="sp-skeleton-panels">
              <div v-for="panel in 2" :key="panel" class="sp-card sp-skeleton-card">
                <span class="sp-skeleton title" style="width: 40%"></span>
                <span class="sp-skeleton short" style="width: 60%"></span>
                <span class="sp-skeleton bar"></span>
                <span v-for="line in 3" :key="line" class="sp-skeleton" :style="{ width: width(line + panel) }"></span>
              </div>
            </div>
          </div>
        </template>
      </div>

      <div v-else class="sp-loading-region" :class="{ 'is-loading': showOverlay }" :aria-busy="loading">
        <slot />
        <Transition name="sp-fade">
          <div v-if="showOverlay" class="sp-loading-overlay" role="status">
            <span class="sp-loading-spinner" aria-hidden="true"></span>
            <span class="sp-visually-hidden">{{ $t('settings.loading_content') }}</span>
          </div>
        </Transition>
      </div>
    </Transition>
  </div>
</template>
