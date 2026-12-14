<script setup>
import { ref, onMounted, watch } from 'vue'

import { getBackgroundImages } from '../../api'
import { domData } from '../../domData'
import { store } from '../../store'
import { randomIndex, slideshowDelayMs } from '../../lib/backgroundSlideshow'

const VIDEO_EXTENSIONS = ['mp4', 'webm']

const slideshowSpeed = ref(30)
const useMyBackgrounds = ref(false)
const backgroundFiles = ref([])
const interval = ref(null)
const currentBackgroundIndex = ref(0)
const backgroundsEl = ref(null)

// Settings covers the whole screen, so a video background behind it is never
// seen. Leaving it playing under the settings page's backdrop blur makes the
// browser redraw the blur every frame, and on macOS the video can flash
// through over the settings page. Pause it while settings is open.
const syncVideoPlayback = () => {
  const videos = backgroundsEl.value?.querySelectorAll('video') || []
  for (const video of videos) {
    if (store.settingsOpen) {
      video.pause()
    } else if (video.paused) {
      video.play().catch(() => {})
    }
  }
}

watch(
  () => [store.settingsOpen, currentBackgroundIndex.value, backgroundFiles.value],
  syncVideoPlayback,
  { flush: 'post' }
)

const isVideo = (filename) => {
  const extension = filename.split('.').pop().toLowerCase()
  return VIDEO_EXTENSIONS.includes(extension)
}

const isActive = (index) => {
  return index === currentBackgroundIndex.value
}

onMounted(() => {
  slideshowSpeed.value = domData().background_slideshow_speed
  useMyBackgrounds.value = domData().use_my_backgrounds
  
  if (useMyBackgrounds.value) {
    //remove the interval if it exists
    if (interval.value) {
      clearInterval(interval.value)
    }
    const delay = slideshowDelayMs(slideshowSpeed.value)
    if (delay !== null) {
      interval.value = setInterval(changeBackground, delay)
    }
    getBackgroundImages().then((data) => {
      backgroundFiles.value = data.files
      currentBackgroundIndex.value = randomIndex(data.files.length)
    })
  }
})

const changeBackground = () => {
  if (!useMyBackgrounds.value || backgroundFiles.value.length === 0) {
    return
  }
  //randomly select a background image
  currentBackgroundIndex.value = randomIndex(backgroundFiles.value.length)
}
</script>
<template>
  <div class="backgrounds" v-if="!useMyBackgrounds">
    <div
      class="backgrounds-item active"
      :style="{
        backgroundImage: `url(/images/default-background.jpg)`
      }"
    ></div>
  </div>

  <div class="backgrounds" v-else ref="backgroundsEl">
    <template v-for="(file, index) in backgroundFiles" :key="file">
      <!-- Video backgrounds - only render when active -->
      <div 
        v-if="isVideo(file) && isActive(index)" 
        class="backgrounds-item backgrounds-item-video active"
      >
        <video
          :autoplay="!store.settingsOpen"
          loop
          muted
          playsinline
          :src="`/backgrounds/${file}`"
        ></video>
      </div>
      <!-- Image backgrounds - always in DOM, toggle active class -->
      <div
        v-else-if="!isVideo(file)"
        class="backgrounds-item"
        :class="{ active: isActive(index) }"
        :style="{ backgroundImage: `url(/backgrounds/${file})` }"
      ></div>
    </template>
  </div>
</template>
