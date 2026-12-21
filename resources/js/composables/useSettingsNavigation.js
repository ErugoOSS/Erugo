import { emitter, store } from '../store'

/**
 * Settings live at their own route: /settings/<tab>/<section>/<subSection>.
 * Older links used a hash (#settings/<tab>.<section>.<subSection>) on any
 * page. Those still work: they are rewritten to the route on load.
 */
export const SETTINGS_BASE_PATH = '/settings'

/**
 * Valid settings tabs that can be navigated to
 */
const VALID_TABS = [
  'stats',
  'branding',
  'system',
  'emailTemplates',
  'users',
  'allShares',
  'myShares',
  'myReverseShares',
  'myLiveshares',
  'allLiveshares',
  'myProfile',
  'about'
]

// Only reachable when live shares are switched on (ERUGO_LIVESHARES)
const LIVESHARE_TABS = ['myLiveshares', 'allLiveshares']

export const isValidTab = (tab) => {
  if (!tab || !VALID_TABS.includes(tab)) {
    return false
  }
  return store.livesharesAvailable() || !LIVESHARE_TABS.includes(tab)
}

/**
 * Parse a settings path into its components
 * @param {string} path - Path like 'system.auth.self_registration'
 * @returns {{ tab: string, section: string|null, subSection: string|null }}
 */
export function parseSettingsPath(path) {
  if (!path || typeof path !== 'string') {
    return { tab: null, section: null, subSection: null }
  }

  const parts = path.split('.')
  const tab = parts[0] || null
  const section = parts[1] || null
  const subSection = parts[2] || null

  return { tab, section, subSection }
}

/**
 * Build a settings path from components
 * @param {string} tab - The main tab
 * @param {string|null} section - The section within the tab
 * @param {string|null} subSection - The sub-section within the section
 * @returns {string}
 */
export function buildSettingsPath(tab, section = null, subSection = null) {
  let path = tab
  if (section) {
    path += `.${section}`
    if (subSection) {
      path += `.${subSection}`
    }
  }
  return path
}

/**
 * Turn a dotted settings path into a URL, e.g. 'system.auth' -> '/settings/system/auth'
 * @param {string|null} path
 * @returns {string}
 */
export function settingsUrl(path = null) {
  const { tab, section, subSection } = parseSettingsPath(path)
  const parts = [tab, section, subSection].filter(Boolean).map(encodeURIComponent)
  return parts.length ? `${SETTINGS_BASE_PATH}/${parts.join('/')}` : SETTINGS_BASE_PATH
}

/**
 * Is the browser currently on the settings route?
 * @returns {boolean}
 */
export function isSettingsRoute() {
  const path = window.location.pathname
  return path === SETTINGS_BASE_PATH || path.startsWith(`${SETTINGS_BASE_PATH}/`)
}

/**
 * Read the settings tab and section from the current URL.
 * Returns null when not on the settings route. `tab` is null for plain /settings
 * or for a tab that doesn't exist, so the caller can pick a default.
 * @returns {{ tab: string|null, section: string|null, subSection: string|null }|null}
 */
export function readSettingsLocation() {
  if (!isSettingsRoute()) {
    return null
  }

  const rest = window.location.pathname.slice(SETTINGS_BASE_PATH.length).replace(/^\/+|\/+$/g, '')
  const [tab = null, section = null, subSection = null] = rest
    .split('/')
    .filter(Boolean)
    .map((part) => decodeURIComponent(part))

  return {
    tab: isValidTab(tab) ? tab : null,
    section,
    subSection
  }
}

/**
 * Old deep links used #settings/<dotted.path>. Rewrite one to the settings
 * route without adding a history entry. Returns true if it did.
 * @returns {boolean}
 */
export function migrateLegacySettingsHash() {
  const hash = window.location.hash
  if (!hash || !hash.startsWith('#settings')) {
    return false
  }

  const path = hash.replace(/^#settings\/?/, '')
  const parsed = parseSettingsPath(path)
  const target = isValidTab(parsed.tab) ? settingsUrl(path) : SETTINGS_BASE_PATH

  // Remember where the link pointed from, so "Back" returns there
  rememberReturnPath(window.location.pathname + window.location.search)
  window.history.replaceState(null, '', target)
  return true
}

/**
 * Put a settings path in the address bar.
 * @param {string} path - Path like 'system.auth.self_registration'
 * @param {boolean} replace - Whether to replace the current history entry
 */
export function updateSettingsUrl(path, replace = false) {
  const url = settingsUrl(path)
  if (window.location.pathname === url) {
    return
  }

  if (replace) {
    window.history.replaceState(null, '', url)
  } else {
    window.history.pushState(null, '', url)
  }
}

// Where to go when the user leaves settings. Set when settings opens from
// another page; plain '/' when someone lands on /settings directly.
let returnPath = null

const rememberReturnPath = (path) => {
  if (!path || path === SETTINGS_BASE_PATH || path.startsWith(`${SETTINGS_BASE_PATH}/`)) {
    return
  }
  returnPath = path
}

export function getReturnPath() {
  return returnPath || '/'
}

/**
 * Open settings at a path (or the default tab), keeping the page underneath mounted.
 * @param {string|null} path - Dotted settings path, e.g. 'users' or 'system.auth'
 */
export function openSettings(path = null) {
  if (!isSettingsRoute()) {
    rememberReturnPath(window.location.pathname + window.location.search)
  }

  const parsed = parseSettingsPath(path)
  emitter.emit('settingsNavigate', {
    tab: isValidTab(parsed.tab) ? parsed.tab : null,
    section: parsed.section,
    subSection: parsed.subSection,
    path
  })
}

/**
 * Leave settings and go back to the page it was opened from.
 */
export function closeSettings() {
  store.setSettingsOpen(false)
  const target = getReturnPath()
  if (window.location.pathname + window.location.search !== target) {
    window.history.pushState(null, '', target)
  }
}

/**
 * Composable for settings navigation
 * @returns {{ navigateTo: (path: string, options?: { updateUrl?: boolean }) => void }}
 */
export function useSettingsNavigation() {
  /**
   * Navigate to a settings path
   * @param {string} path - Path like 'system.auth.self_registration'
   * @param {Object} options - Navigation options
   * @param {boolean} options.updateUrl - Whether to update the URL (default: true)
   */
  const navigateTo = (path, options = {}) => {
    const { updateUrl = true } = options

    const parsed = parseSettingsPath(path)

    if (!isValidTab(parsed.tab)) {
      console.warn(`[useSettingsNavigation] Invalid tab: ${parsed.tab}`)
      return
    }

    if (!isSettingsRoute()) {
      rememberReturnPath(window.location.pathname + window.location.search)
    }

    emitter.emit('settingsNavigate', {
      tab: parsed.tab,
      section: parsed.section,
      subSection: parsed.subSection,
      path,
      skipUrlUpdate: !updateUrl
    })
  }

  return {
    navigateTo
  }
}

export default useSettingsNavigation
