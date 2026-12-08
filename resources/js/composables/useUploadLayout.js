import { reactive, computed } from 'vue'
import { domData } from '../domData'
import { store } from '../store'
import { getMyProfile, saveMyPreferences } from '../api'

// Where the upload panel sits on the main page. The admin sets the default in
// Branding; each user can pick their own in My Profile. Must match
// App\Support\UploadLayout::LAYOUTS.
export const UPLOAD_LAYOUTS = ['left', 'right', 'center', 'docked_left', 'docked_right']

const DEFAULT_LAYOUT = 'left'

const validLayout = (value) => (UPLOAD_LAYOUTS.includes(value) ? value : null)

const settings = domData()

const state = reactive({
  adminLayout: validLayout(settings.upload_layout) ?? DEFAULT_LAYOUT,
  adminShowMyShares: settings.upload_show_my_shares === true,
  // null means "use the admin's default"
  userLayout: null,
  userShowMyShares: null,
  loadedForUser: null
})

// A copy of the user's choice is kept in the browser so a reload doesn't
// draw the admin's layout first and then jump once the profile arrives.
const cacheKey = (userId) => `erugo.uploadLayout.${userId}`

const readCache = (userId) => {
  try {
    return JSON.parse(localStorage.getItem(cacheKey(userId)) || 'null')
  } catch {
    return null
  }
}

const writeCache = (userId, prefs) => {
  try {
    localStorage.setItem(cacheKey(userId), JSON.stringify(prefs))
  } catch {
    // private window or storage switched off: the profile load still works
  }
}

const applyUserPrefs = (prefs) => {
  state.userLayout = validLayout(prefs?.upload_layout)
  state.userShowMyShares = typeof prefs?.upload_show_my_shares === 'boolean' ? prefs.upload_show_my_shares : null
}

const signedInUser = () => (store.isLoggedIn() && !store.isGuest() ? store.userId : null)

const layout = computed(() => (signedInUser() !== null && state.userLayout) || state.adminLayout)

const showMyShares = computed(() => {
  if (signedInUser() !== null && state.userShowMyShares !== null) {
    return state.userShowMyShares
  }
  return state.adminShowMyShares
})

/**
 * Load the signed-in user's own choices. Called when someone signs in; does
 * nothing for guests or when they're already loaded.
 */
const loadUserPreferences = async () => {
  const userId = signedInUser()
  if (userId === null) {
    applyUserPrefs(null)
    state.loadedForUser = null
    return
  }
  if (state.loadedForUser === userId) return

  applyUserPrefs(readCache(userId))
  state.loadedForUser = userId

  try {
    const user = await getMyProfile()
    const prefs = {
      upload_layout: user.upload_layout ?? null,
      upload_show_my_shares: user.upload_show_my_shares ?? null
    }
    // They may have signed out while the profile loaded
    if (signedInUser() !== userId) return
    applyUserPrefs(prefs)
    writeCache(userId, prefs)
  } catch (error) {
    console.error('[uploadLayout] could not load preferences', error)
  }
}

const forgetUserPreferences = () => {
  applyUserPrefs(null)
  state.loadedForUser = null
}

/**
 * Save the signed-in user's choices. Pass null for either to go back to the
 * admin's default.
 */
const saveUserPreferences = async ({ upload_layout, upload_show_my_shares }) => {
  const saved = await saveMyPreferences({ upload_layout, upload_show_my_shares })
  applyUserPrefs(saved)
  if (signedInUser() !== null) {
    writeCache(signedInUser(), saved)
  }
  return saved
}

/**
 * Branding calls this after the admin saves, so their own page follows at once.
 */
const setAdminDefaults = ({ upload_layout, upload_show_my_shares }) => {
  if (validLayout(upload_layout)) state.adminLayout = upload_layout
  if (typeof upload_show_my_shares === 'boolean') state.adminShowMyShares = upload_show_my_shares
}

export function useUploadLayout() {
  return {
    state,
    layout,
    showMyShares,
    loadUserPreferences,
    forgetUserPreferences,
    saveUserPreferences,
    setAdminDefaults
  }
}
