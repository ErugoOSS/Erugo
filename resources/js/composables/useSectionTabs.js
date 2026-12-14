import { ref, computed, unref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { emitter } from '../store'
import { buildSettingsPath, readSettingsLocation, updateSettingsUrl } from './useSettingsNavigation'

/**
 * One-section-at-a-time tabs for a settings page (System, My Account, ...).
 *
 * Each section's wrapper carries `data-section="<key>"`, so a link to any
 * element inside a section (e.g. /settings/system/self_registration) opens
 * the tab that holds it. The selected tab is kept in the address bar.
 *
 * With `scroll: true` every section stays on the page and the tabs jump to
 * them instead, highlighting whichever section is at the top as you scroll.
 *
 * @param {string} tab - the settings page, e.g. 'system'
 * @param {Array|import('vue').Ref<Array>} sections - [{ key, label, icon?, panel?, aliases? }]
 *   `panel` and `aliases` are other ids that lead to the section, such as the
 *   ids older links used
 * @param {{ scroll?: boolean }} options
 */
export function useSectionTabs(tab, sections, { scroll = false } = {}) {
  const selected = ref(null)
  let pendingId = null
  let retryTimer = null
  let scroller = null
  let followScroll = true
  let followTimer = null

  const keys = () => (unref(sections) || []).map((section) => section.key)

  const activeSection = computed(() => {
    const available = keys()
    return available.includes(selected.value) ? selected.value : available[0] || null
  })

  // Work out which section an id belongs to: either a section key, or the id
  // of something inside one.
  const resolve = (id) => {
    if (!id) return null
    const match = (unref(sections) || []).find(
      (section) => section.key === id || section.panel === id || section.aliases?.includes(id)
    )
    if (match) return match.key
    const element = document.getElementById(id)
    return element?.closest('[data-section]')?.dataset.section || null
  }

  // How much of the top of the page the stuck tab bar covers
  const barHeight = () => document.querySelector('.settings-page .sp-tabs-wrap')?.offsetHeight || 0

  // Scroll mode: bring an element (a section, or something inside one) to the
  // top of the settings page, just under the tab bar
  const scrollTo = (id) => {
    const element = document.getElementById(id) || document.querySelector(`[data-section="${id}"]`)
    const main = element?.closest('.sp-main')
    if (!element || !main) return
    const top =
      element.getBoundingClientRect().top - main.getBoundingClientRect().top + main.scrollTop - barHeight() - 20
    // Don't let the highlight flick through each section on the way there
    followScroll = false
    clearTimeout(followTimer)
    followTimer = setTimeout(() => (followScroll = true), 800)
    main.scrollTo({ top: Math.max(top, 0), behavior: 'smooth' })
  }

  // Scroll mode: highlight the last section whose top has reached the top of
  // the page, or the last one once the page can't scroll any further
  const onScroll = () => {
    if (!followScroll || !scroller) return
    const limit = scroller.getBoundingClientRect().top + barHeight() + 100
    const atBottom = scroller.scrollTop + scroller.clientHeight >= scroller.scrollHeight - 2
    let current = null
    let currentTop = null
    for (const key of keys()) {
      const element = document.querySelector(`[data-section="${key}"]`)
      if (!element || element.offsetParent === null) continue
      const top = element.getBoundingClientRect().top
      // Storage and Shares sit side by side on desktop. Keep the chosen tab
      // while both cards are at the same scroll position.
      if (!current || atBottom || (top <= limit && (top !== currentTop || key === selected.value))) {
        current = key
        currentTop = top
      }
    }
    if (current) selected.value = current
  }

  const stopRetry = () => {
    clearTimeout(retryTimer)
    retryTimer = null
  }

  // Sections that load their data first may not be in the page yet, so keep
  // trying for a few seconds before giving up. Scroll mode also has to wait
  // for the section itself to be drawn before it can scroll to it.
  const show = (id, attempts = 50, retried = false) => {
    stopRetry()
    const key = resolve(id)
    const ready = key && (!scroll || document.querySelector(`[data-section="${key}"]`)?.offsetParent)
    if (ready) {
      selected.value = key
      pendingId = null
      if (scroll) {
        scrollTo(id)
      } else if (retried && id !== key) {
        // Something inside a section turned up late, after the settings
        // shell had already tried to scroll to it, so scroll to it here
        nextTick(() => scrollTo(id))
      }
      return key
    }
    pendingId = id
    if (attempts > 0) {
      retryTimer = setTimeout(() => show(id, attempts - 1, true), 100)
    }
    return null
  }

  const selectSection = (key, { updateUrl = true } = {}) => {
    if (!keys().includes(key)) return
    stopRetry()
    pendingId = null
    selected.value = key
    if (updateUrl) {
      updateSettingsUrl(buildSettingsPath(tab, key), true)
    }
    if (scroll) scrollTo(key)
  }

  // Open the section a link names straight away, then find the item inside
  // it, which may not have loaded yet
  const open = ({ section, subSection }) => {
    const key = resolve(section)
    if (key && !scroll) selected.value = key
    if (subSection) {
      show(subSection)
    } else if (section) {
      show(section)
    }
  }

  const handleSettingsNavigate = ({ tab: target, section, subSection }) => {
    if (target !== tab) return
    open({ section, subSection })
  }

  // settings.vue does its own scrolling after this, so only switch tabs here.
  // If the item hasn't loaded yet, leave any retry for it running.
  const handleShowSection = ({ tab: target, id }) => {
    if (target !== tab || scroll) return
    const key = resolve(id)
    if (!key) return
    stopRetry()
    pendingId = null
    selected.value = key
  }

  // Sections that come from the server (email templates) can arrive late
  watch(
    () => keys().join('|'),
    () => {
      if (pendingId) show(pendingId)
    }
  )

  onMounted(() => {
    emitter.on('settingsNavigate', handleSettingsNavigate)
    emitter.on('settingsShowSection', handleShowSection)
    if (scroll) {
      scroller = document.querySelector('.settings-page .sp-main')
      scroller?.addEventListener('scroll', onScroll, { passive: true })
    }
    const location = readSettingsLocation()
    if (location?.tab === tab) open(location)
  })

  onBeforeUnmount(() => {
    stopRetry()
    clearTimeout(followTimer)
    scroller?.removeEventListener('scroll', onScroll)
    emitter.off('settingsNavigate', handleSettingsNavigate)
    emitter.off('settingsShowSection', handleShowSection)
  })

  return { activeSection, selectSection }
}

export default useSectionTabs
