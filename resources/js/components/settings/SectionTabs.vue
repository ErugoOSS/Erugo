<script setup>
import { ref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'

// The tab bar along the top of a settings page. Pair it with useSectionTabs.
//
// tabs: [{ key, label, icon?, panel? }] where `key` names the section it
// shows and `panel` is that section's id, if it isn't `sp-panel-<key>`
//
// The bar sticks to the top of the page once the page header has scrolled
// away, and picks up the page background while it's stuck.
const props = defineProps({
  tabs: {
    type: Array,
    required: true
  },
  modelValue: {
    type: String,
    default: null
  },
  label: {
    type: String,
    default: null
  },
  // Editors can switch documents in place, keeping their shared tools in view.
  preserveScroll: Boolean,
  // Jump links to sections that are all on the page, rather than real tabs
  links: {
    type: Boolean,
    default: false
  }
})

const emit = defineEmits(['update:modelValue'])

const wrap = ref(null)
const sentinel = ref(null)
const bar = ref(null)
const buttons = ref([])

// When the tabs are wider than the page, fade whichever edge has more tabs
// hidden past it
const moreBefore = ref(false)
const moreAfter = ref(false)
const updateOverflow = () => {
  const el = bar.value
  if (!el) return
  moreBefore.value = el.scrollLeft > 1
  moreAfter.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 1
}

// Scroll the bar sideways so the selected tab is showing. Only the bar moves:
// scrollIntoView would scroll the page too.
const revealSelected = () => {
  const el = bar.value
  const index = props.tabs.findIndex((tab) => tab.key === props.modelValue)
  const button = buttons.value[index]
  if (!el || !button) return
  // Leave the selected label clear of the fades on scrollable edges.
  const fade = parseFloat(getComputedStyle(el).getPropertyValue('--tab-fade')) || 0
  const inset = Math.max(0, Math.min(fade, (el.clientWidth - button.offsetWidth) / 2))
  const left = button.getBoundingClientRect().left - el.getBoundingClientRect().left + el.scrollLeft
  const right = left + button.offsetWidth
  if (left < el.scrollLeft + inset) {
    el.scrollLeft = left - inset
  } else if (right > el.scrollLeft + el.clientWidth - inset) {
    el.scrollLeft = right - el.clientWidth + inset
  }
}

// The underline slides from tab to tab. It lives inside the bar so it scrolls
// sideways with the tabs.
const indicator = ref(null)
const indicatorAnimate = ref(false)
const placeIndicator = () => {
  const index = props.tabs.findIndex((tab) => tab.key === props.modelValue)
  const button = buttons.value[index]
  if (!button) {
    indicator.value = null
    return
  }
  indicator.value = {
    transform: `translateX(${button.offsetLeft}px)`,
    width: `${button.offsetWidth}px`
  }
}

// The bar's resting place is just below the sentinel. Once that has scrolled
// past the top of the page, the bar is stuck.
const stuck = ref(false)
let scroller = null
const stickPoint = () => {
  if (!sentinel.value || !wrap.value || !scroller) return null
  const space = parseFloat(getComputedStyle(wrap.value).paddingTop) || 0
  return sentinel.value.getBoundingClientRect().top - space - scroller.getBoundingClientRect().top
}
const updateStuck = () => {
  const point = stickPoint()
  stuck.value = point !== null && scroller.scrollTop > 0 && point <= 0.5
}

let resizeObserver = null
onMounted(() => {
  revealSelected()
  updateOverflow()
  placeIndicator()
  // Put the underline in place first, then let it move
  requestAnimationFrame(() => (indicatorAnimate.value = true))
  // The bar narrows when it sticks, to make room for the page's buttons
  resizeObserver = new ResizeObserver(() => {
    revealSelected()
    updateOverflow()
    placeIndicator()
  })
  resizeObserver.observe(bar.value)
  scroller = wrap.value?.closest('.sp-main')
  scroller?.addEventListener('scroll', updateStuck, { passive: true })
  updateStuck()
})
onBeforeUnmount(() => {
  resizeObserver?.disconnect()
  scroller?.removeEventListener('scroll', updateStuck)
})

watch(
  () => [props.modelValue, props.tabs.map((tab) => tab.label).join('|')],
  async () => {
    await nextTick()
    revealSelected()
    updateOverflow()
    placeIndicator()
  }
)

const select = async (key) => {
  emit('update:modelValue', key)
  // Switching tabs while the bar is stuck: start the new section at the top,
  // just under the bar. Jump links do their own scrolling.
  if (props.links || props.preserveScroll || !stuck.value) return
  await nextTick()
  const point = stickPoint()
  if (point !== null && point < 0) scroller.scrollTop += point
}

const onKeydown = (event, index) => {
  const count = props.tabs.length
  let next = null
  if (event.key === 'ArrowRight') next = (index + 1) % count
  if (event.key === 'ArrowLeft') next = (index - 1 + count) % count
  if (event.key === 'Home') next = 0
  if (event.key === 'End') next = count - 1
  if (next === null) return
  event.preventDefault()
  select(props.tabs[next].key)
  buttons.value[next]?.focus({ preventScroll: props.preserveScroll })
}
</script>

<template>
  <div ref="sentinel" class="sp-tabs-sentinel" aria-hidden="true"></div>
  <div ref="wrap" class="sp-tabs-wrap" :class="{ 'is-stuck': stuck }">
    <component
      :is="links ? 'nav' : 'div'"
      ref="bar"
      class="sp-tabs"
      :class="{ 'more-before': moreBefore, 'more-after': moreAfter, 'has-indicator': indicator }"
      :role="links ? null : 'tablist'"
      :aria-label="label || $t('settings.sections_label')"
      @scroll.passive="updateOverflow"
    >
      <button
        v-for="(tab, index) in tabs"
        :key="tab.key"
        :ref="(el) => (buttons[index] = el)"
        type="button"
        :role="links ? null : 'tab'"
        class="sp-tab"
        :class="{ active: modelValue === tab.key }"
        :id="`sp-tab-${tab.key}`"
        :aria-selected="links ? null : modelValue === tab.key"
        :aria-current="links && modelValue === tab.key ? 'location' : null"
        :aria-controls="links ? null : tab.panel || `sp-panel-${tab.key}`"
        :tabindex="links || modelValue === tab.key ? 0 : -1"
        @click="select(tab.key)"
        @keydown="!links && onKeydown($event, index)"
      >
        <component :is="tab.icon" v-if="tab.icon" />
        {{ tab.label }}
      </button>
      <span
        v-if="indicator"
        class="sp-tabs-indicator"
        :class="{ animate: indicatorAnimate }"
        :style="indicator"
        aria-hidden="true"
      ></span>
    </component>
  </div>
</template>
