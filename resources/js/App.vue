<script setup>
import { ref, onMounted, onUnmounted, nextTick, watch, watchEffect, computed } from 'vue'


//components
import LanguageSelector from './components/languageSelector.vue'
import Uploader from './components/uploader.vue'
import Downloader from './components/downloader.vue'
import Auth from './components/auth.vue'
import Settings from './components/settings.vue'
import Setup from './components/setup.vue'
import ThankGuestForUpload from './components/thankGuestForUpload.vue'
import ReverseInvite from './components/reverseInvite.vue'
import Background from './components/layout/background.vue'
import ConfirmDialog from './components/ConfirmDialog.vue'
import CommandPalette from './components/CommandPalette.vue'
import LiveshareWorkspace from './components/liveshare/workspace.vue'
import LiveshareInviteAccept from './components/liveshare/inviteAccept.vue'
import AppPasskey from './components/AppPasskey.vue'
import SideShares from './components/layout/sideShares.vue'

//3rd party
import { LogOut, Settings as SettingsIcon, MailPlus } from 'lucide-vue-next'
import { TolgeeProvider } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'

//1st party
import { domData, domError, domSuccess } from './domData'
import { emitter, store } from './store'
import { logout } from './api'
import {
  isSettingsRoute,
  readSettingsLocation,
  migrateLegacySettingsHash,
  openSettings as openSettingsRoute,
  closeSettings
} from './composables/useSettingsNavigation'
import { useUploadLayout } from './composables/useUploadLayout'


//use
const { t } = useTranslate()

//static data
const logoTimestamp = ref(Date.now())
const logoUrl = computed(() => `/images/logo.png?t=${logoTimestamp.value}`)
const allowReverseShares = ref(false)
const logoWidth = ref(0)
const showPoweredBy = ref(false)
const setupNeeded = ref(false)

//reactive data
const auth = ref(null)
const downloadShareCode = ref('')
const downloadSignInRequested = ref(false)
const showingDownloadSignIn = computed(() =>
  store.mode === 'download' && downloadSignInRequested.value && !store.isLoggedIn()
)
const requestDownloadSignIn = () => {
  downloadSignInRequested.value = true
  // A stale tab can have a valid access JWT but a different refresh cookie.
  // Clear only local credentials, not the other browser session's cookie.
  store.setMultiple({ admin: false, loggedIn: false, jwt: '', jwtExpires: null })
  store.finishAuthCheck()
}
watch(() => store.loggedIn, (loggedIn) => {
  if (loggedIn) downloadSignInRequested.value = false
})
const settingsPanel = ref(null)
const toast = useToast()
const reverseInvite = ref(null)

// Where the upload panel sits. Pages that use the same panel-and-logo frame
// follow it too, so a share's download page matches the upload page.
const { layout: uploadLayout, showMyShares, loadUserPreferences, forgetUserPreferences } = useUploadLayout()
const LAYOUT_MODES = ['upload', 'download', 'thank_guest_for_upload']

watchEffect(() => {
  if (LAYOUT_MODES.includes(store.mode)) {
    document.body.dataset.uploadLayout = uploadLayout.value
  } else {
    delete document.body.dataset.uploadLayout
  }

  // The download page has thumbnails to show, so its panel is wider
  if (store.mode === 'download') {
    document.body.dataset.widePanel = 'true'
  } else {
    delete document.body.dataset.widePanel
  }
})

const showSideShares = computed(
  () =>
    store.mode === 'upload' &&
    store.isLoggedIn() &&
    !store.isGuest() &&
    !store.isRestricted() &&
    showMyShares.value &&
    uploadLayout.value !== 'center'
)

watch(
  () => [store.loggedIn, store.userId, store.guest],
  ([loggedIn]) => {
    if (loggedIn) {
      loadUserPreferences()
    } else {
      forgetUserPreferences()
    }
  },
  { immediate: true }
)

onMounted(() => {
  // Old #settings/... links become /settings/... before anything reads the path
  migrateLegacySettingsHash()

  // If the sign-in check never answers, fall back to the login form
  if (store.authPending) {
    setTimeout(() => store.finishAuthCheck(), 15000)
  }

  allowReverseShares.value = domData().allow_reverse_shares
  logoWidth.value = domData().logo_width
  showPoweredBy.value = domData().show_powered_by
  setupNeeded.value = domData().setup_needed

  if (domError().length > 0) {
    console.log('error', domError())
    nextTick(() => {
      toast.error(domError())
    })
  }

  if (domSuccess().length > 0) {
    nextTick(() => {
      console.log('domSuccess', domSuccess())
      toast.success(domSuccess())
      if (domSuccess() == 'Account linked successfully') {
        openSettingsRoute('myProfile.linked_accounts')
      }
    })
  }

  if (setupNeeded.value) {
    store.setMode('setup')
    return
  }

  //figure out which mode the application is in
  setMode()

  //register events
  emitter.on('showPasswordResetForm', () => {
    openSettingsRoute('myProfile')
    nextTick(() => {
      nextTick(() => {
        emitter.emit('profileEditActive')
      })
    })
  })

  // Register settings navigation event listener
  emitter.on('settingsNavigate', handleSettingsNavigate)

  // Back and forward move between settings pages, and in and out of settings
  window.addEventListener('popstate', handlePopState)

  // Open settings if the page was loaded at /settings/...
  // Delay slightly to ensure user is logged in and settings panel is available
  setTimeout(() => {
    checkSettingsDeepLink()
  }, 100)
})

onUnmounted(() => {
  window.removeEventListener('popstate', handlePopState)
})

const setMode = () => {
  if (window.location.pathname === '/auth/app-passkey') {
    // Opened by the mobile app in a browser sheet, to use a passkey
    store.setMode('app_passkey')
    setPageTitle('Two-factor authentication')
  } else if (window.location.pathname === '/auth/app-passkey/sign-in') {
    // The same, to sign in with just a passkey
    store.setMode('app_passkey')
    setPageTitle('Sign in with a passkey')
  } else if (isSettingsRoute()) {
    // Landed straight on /settings: the upload page sits underneath, so
    // closing settings (or logging in first) leaves you somewhere useful.
    store.setMode('upload')
    setPageTitle('Create Share')
  } else if (window.location.pathname.startsWith('/liveshares/invite/')) {
    store.setMode('invite')
    const parts = window.location.pathname.split('/')
    store.setInviteToken(parts[parts.length - 1])
    setPageTitle('Liveshare Invite')
  } else if (window.location.pathname.startsWith('/liveshares/')) {
    store.setMode('liveshare')
    store.setLiveshareCode(window.location.pathname.split('/').pop())
    setPageTitle('Liveshare')
  } else if (window.location.pathname.includes('shares')) {
    store.setMode('download')
    downloadShareCode.value = window.location.pathname.split('/').pop()
    setPageTitle('Download Share')
  } else {
    store.setMode('upload')
    setPageTitle('Create Share')
  }
}

const setPageTitle = (title) => {
  let currentTitle = document.title
  document.title = `${currentTitle} - ${title}`
}

const handleLogoutClick = () => {
  if (store.isGuest()) {
    const confirm = window.confirm(t.value('auth.confirm_end_guest_session'))
    if (!confirm) {
      return
    }
  }

  logout()
}

const openSettings = () => {
  openSettingsRoute()
}

const openReverseShareInvite = () => {
  reverseInvite.value.showReverseInviteForm()
}

/**
 * Handle settings navigation from the composable
 * @param {{ tab: string, section: string|null, subSection: string|null, skipUrlUpdate?: boolean }} navigation
 */
const handleSettingsNavigate = (navigation) => {
  const { tab, section, subSection, skipUrlUpdate = false } = navigation

  // Guests have no settings
  if (store.isGuest()) {
    if (isSettingsRoute()) {
      closeSettings()
    }
    return
  }

  // Open settings
  store.setSettingsOpen(true)

  // Wait for settings panel to be ready, then navigate
  nextTick(() => {
    if (!settingsPanel.value) {
      console.warn('[App] Settings panel not available')
      return
    }

    // Set the active tab (skip URL update if requested). With no tab, the
    // panel picks the default for this user and corrects the URL.
    settingsPanel.value.setActiveTab(tab, {
      updateUrl: !skipUrlUpdate || !tab,
      replace: skipUrlUpdate
    })

    // If there's a section or sub-section to scroll to, do it after a short delay
    // to allow the tab content to render
    if (section || subSection) {
      setTimeout(() => {
        // Prefer sub-section if available, otherwise use section
        const scrollTarget = subSection || section
        settingsPanel.value.handleNavItemClicked(scrollTarget, { skipUrlUpdate })
      }, 300)
    }
  })
}

/**
 * Track if we've already handled the initial deep-link
 */
const deepLinkHandled = ref(false)

/**
 * Open settings if the page was loaded at /settings/...
 */
const checkSettingsDeepLink = () => {
  if (deepLinkHandled.value) return

  const location = readSettingsLocation()
  if (location && store.isLoggedIn()) {
    deepLinkHandled.value = true
    // Skip URL update since we're already at the correct URL
    handleSettingsNavigate({ ...location, skipUrlUpdate: true })
  }
}

/**
 * Keep settings in step with the address bar when the user goes back or forward
 */
const handlePopState = () => {
  const location = readSettingsLocation()
  if (!location) {
    store.setSettingsOpen(false)
    return
  }
  if (store.isLoggedIn()) {
    handleSettingsNavigate({ ...location, skipUrlUpdate: true })
  }
}

// Watch for login state changes to handle deep-links
watch(
  () => store.loggedIn,
  (isLoggedIn) => {
    if (isLoggedIn && !deepLinkHandled.value) {
      // Small delay to ensure settings panel is mounted
      setTimeout(() => {
        checkSettingsDeepLink()
      }, 100)
    }
  }
)
</script>

<template>
  <TolgeeProvider>
    <Background />
    <LanguageSelector />
    <div class="logo-container" v-if="store.mode !== 'setup'">
      <a href="/"><img :src="logoUrl" alt="Erugo" id="logo" :style="{ width: `${logoWidth}px` }" /></a>
    </div>
    <div class="stage" :class="{ 'stage--with-shares': showSideShares }">
      <div class="main" :class="{ 'main--liveshare': store.mode === 'liveshare' }">
        <!-- auth: shows if user is not logged in and the mode is upload or liveshare (not invite -- invite has its own auth) -->
        <Auth
          v-show="!store.isLoggedIn() && !store.authPending && (store.mode === 'upload' || store.mode === 'liveshare' || showingDownloadSignIn)"
          :downloadSignIn="showingDownloadSignIn"
          ref="auth"
        />

        <!-- while the startup sign-in check runs for someone who's probably signed in -->
        <div
          class="auth-pending"
          v-if="store.authPending && !store.isLoggedIn() && (store.mode === 'upload' || store.mode === 'liveshare')"
          role="status"
        >
          <span class="auth-pending-spinner" aria-hidden="true"></span>
          <span class="auth-pending-label">{{ $t('auth.checking_sign_in') }}</span>
        </div>

        <!-- uploader: shows if user is logged in, mode is upload, and not restricted -->
        <Uploader v-if="store.mode === 'upload' && store.isLoggedIn() && !store.isRestricted()" />

        <!-- restricted user landing: shows their liveshares instead of the uploader -->
        <div class="restricted-landing" v-if="store.mode === 'upload' && store.isLoggedIn() && store.isRestricted()">
          <div class="restricted-landing-inner">
            <h2>My Liveshares</h2>
            <p>You have access to the liveshares listed below. Open settings to manage your profile or view your liveshares.</p>
            <button @click="openSettings">
              <SettingsIcon />
              Open My Liveshares
            </button>
          </div>
        </div>

        <!-- downloader -->
        <Downloader
          v-if="store.mode === 'download'"
          v-show="!showingDownloadSignIn"
          :downloadShareCode="downloadShareCode"
          @sign-in="requestDownloadSignIn"
        />
        <button v-if="showingDownloadSignIn" type="button" class="secondary" @click="downloadSignInRequested = false">
          {{ $t('share.back_to_share', 'Back to share') }}
        </button>

        <!-- setup wizard: shows if mode is setup -->
        <Setup v-if="store.mode === 'setup'" />

        <!-- liveshare workspace: shows if mode is liveshare and user is logged in -->
        <LiveshareWorkspace v-if="store.mode === 'liveshare' && store.isLoggedIn()" :liveshareCode="store.liveshareCode" />

        <!-- liveshare invite acceptance page -->
        <LiveshareInviteAccept v-if="store.mode === 'invite'" :token="store.inviteToken" />

        <!-- the mobile app's passkey page -->
        <AppPasskey v-if="store.mode === 'app_passkey'" />

        <!-- thank guest for upload: shows if mode is thank_guest_for_upload -->
        <ThankGuestForUpload v-if="store.mode === 'thank_guest_for_upload'" />
      </div>

      <!-- my shares, in the space beside the upload panel -->
      <SideShares v-if="showSideShares" />
    </div>

    <footer v-if="store.mode !== 'liveshare'">
      <!-- version info: shows if show_powered_by is true -->
      <div class="powered-by" v-if="showPoweredBy">
        {{ $t('Powered by') }}
        <a href="https://erugo.app"><img :src="'/icon.svg'" alt="Erugo" class="erugo-icon" /> Erugo</a>
      </div>
      <!-- main menu: shows if user is logged in -->
      <!-- not on the app's passkey page, which only has the one job -->
      <div class="main-menu" v-if="store.isLoggedIn() && store.mode !== 'app_passkey'">
        <button
          class="reverse-share-invite-button secondary icon-only"
          :title="t('button.reverse_share_invite')"
          @click="openReverseShareInvite"
          v-if="!store.isGuest() && !store.isRestricted() && allowReverseShares"
        >
          <MailPlus />
        </button>

        <button class="settings-button secondary icon-only" @click="openSettings" v-if="!store.isGuest()">
          <SettingsIcon />
        </button>

        <button
          class="logout icon-only secondary"
          @click="handleLogoutClick"
          :title="store.isGuest() ? t('auth.end_guest_session') : t('auth.logout')"
        >
          <LogOut />
        </button>
      </div>
    </footer>

    <!-- settings: load only if user is logged in -->
    <Settings ref="settingsPanel" v-if="store.isLoggedIn()" />

    <!-- reverse invite: load only if reverse shares are allowed and user is logged in and not a guest or restricted -->
    <ReverseInvite ref="reverseInvite" v-if="allowReverseShares && !store.isGuest() && !store.isRestricted() && store.isLoggedIn()" />

    <!-- confirmation dialog: available globally -->
    <ConfirmDialog />

    <!-- command palette: available when logged in -->
    <CommandPalette v-if="store.isLoggedIn()" />
  </TolgeeProvider>
</template>


<style scoped>
/* Shown in place of the login form for a moment while the browser's saved
   sign-in is checked. It fades in late, so a quick answer never shows it. */
.auth-pending {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 14px;
  padding: 40px 20px;
  color: var(--panel-text-color);
  animation: auth-pending-in 0.25s ease 0.4s both;
}

.auth-pending-spinner {
  width: 34px;
  height: 34px;
  border-radius: 50%;
  border: 3px solid color-mix(in srgb, var(--link-color) 18%, transparent);
  border-top-color: var(--link-color);
  animation: auth-pending-spin 0.8s linear infinite;
}

.auth-pending-label {
  font-size: 0.9rem;
  opacity: 0.7;
}

@keyframes auth-pending-in {
  from {
    opacity: 0;
  }
  to {
    opacity: 1;
  }
}

@keyframes auth-pending-spin {
  to {
    transform: rotate(360deg);
  }
}

@media (prefers-reduced-motion: reduce) {
  .auth-pending-spinner {
    animation-duration: 2.4s;
  }
}

.erugo-icon {
  width: 20px;
  height: 20px;
  margin-top: -5px;
  margin-left: -5px;
}

.restricted-landing {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 40px 20px;
}

.restricted-landing-inner {
  text-align: center;
  max-width: 400px;

  h2 {
    font-size: 1.4rem;
    font-weight: 600;
    margin: 0 0 10px 0;
  }

  p {
    font-size: 0.9rem;
    opacity: 0.7;
    margin: 0 0 20px 0;
  }

  button {
    display: inline-flex;
    align-items: center;
    gap: 8px;

    svg {
      width: 16px;
      height: 16px;
    }
  }
}
</style>