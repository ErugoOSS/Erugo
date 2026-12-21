<script setup>
import { store, emitter } from '../store'
import {
  Settings,
  Users as UsersIcon,
  UserPlus,
  Save,
  Palette,
  User,
  Boxes,
  Plus,
  Trash2,
  Mail,
  HelpCircle,
  BarChart3,
  FolderOpen,
  RefreshCw,
  Info,
  Share2,
  ArrowLeftRight,
  ArrowLeft,
  Menu,
  X
} from 'lucide-vue-next'
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import Users from './settings/users.vue'
import BrandingSettings from './settings/branding.vue'
import SystemSettings from './settings/system.vue'
import SystemStats from './settings/systemStats.vue'
import EmailTemplates from './settings/emailTemplates.vue'
import MyProfile from './settings/myProfile.vue'
import MyShares from './settings/myShares.vue'
import MyReverseShares from './settings/myReverseShares.vue'
import AllShares from './settings/allShares.vue'
import MyLiveshares from './settings/myLiveshares.vue'
import AllLiveshares from './settings/allLiveshares.vue'
import About from './settings/about.vue'
import IosAppLinks from './settings/IosAppLinks.vue'
import iosAppIcon from '../assets/ios-app/erugo-ios-icon.png'
import { getMyProfile } from '../api'
import RowMenu from './settings/RowMenu.vue'
import BusyButton from './busyButton.vue'
import { holdBusy } from '../composables/useBusy'
import {
  updateSettingsUrl,
  buildSettingsPath,
  closeSettings,
  getReturnPath
} from '../composables/useSettingsNavigation'
import { setPageTitle } from '../pageTitle'

import { useTranslate } from '@tolgee/vue'

const { t } = useTranslate()

//settings panels
const usersPanel = ref(null)
const systemStats = ref(null)
const brandingSettings = ref(null)
const systemSettings = ref(null)
const emailTemplates = ref(null)
const myProfilePanel = ref(null)
const backupPanel = computed(() => systemSettings.value?.backupPanel)
const mySharesPanel = ref(null)
const allSharesPanel = ref(null)
const myLivesharesPanel = ref(null)
const allLivesharesPanel = ref(null)
const mainScroller = ref(null)

const liveshareOwners = ref([])
const selectedLiveshareOwnerId = ref(null)
const mobileNavOpen = ref(false)
const menuToggle = ref(null)
const desktop = window.matchMedia('(min-width: 851px)')
const closeMobileNav = () => { mobileNavOpen.value = false }
onMounted(() => desktop.addEventListener('change', closeMobileNav))
onBeforeUnmount(() => desktop.removeEventListener('change', closeMobileNav))
const profile = ref(null)

const logoUrl = `/images/logo.png?t=${Date.now()}`

const LIVESHARE_TABS = ['myLiveshares', 'allLiveshares']
// Keep in step with the items marked admin in navGroups below
const ADMIN_TABS = ['stats', 'branding', 'system', 'emailTemplates', 'users', 'allShares', 'allLiveshares']

// Track active tab
const activeTab = ref(null)

const getInitialTab = () => {
  if (store.isRestricted()) {
    return store.livesharesAvailable() ? 'myLiveshares' : 'myProfile'
  }
  return 'myShares'
}

const canOpenTab = (tab) => {
  if (!tab) return false
  if (ADMIN_TABS.includes(tab) && !store.isAdmin()) return false
  if (LIVESHARE_TABS.includes(tab) && !store.livesharesAvailable()) return false
  if (store.isRestricted() && ['myShares', 'myReverseShares', 'about'].includes(tab)) return false
  if (tab === 'myReverseShares' && !store.reverseSharesAvailable()) return false
  return true
}

/**
 * Show a tab. Tabs the user can't open (a stale or hand-typed URL, say) fall
 * back to their default tab, and the address bar is corrected to match.
 * @param {string|null} tab
 * @param {{ updateUrl?: boolean, replace?: boolean }} options
 */
const setActiveTab = (tab, options = {}) => {
  const { updateUrl = true, replace = false } = options

  if (!canOpenTab(tab)) {
    const fallback = getInitialTab()
    activeTab.value = fallback
    updateSettingsUrl(fallback, true)
    return
  }

  activeTab.value = tab
  mobileNavOpen.value = false

  if (updateUrl) {
    updateSettingsUrl(tab, replace)
  }

  nextTick(() => {
    mainScroller.value?.scrollTo({ top: 0 })
  })
}

const handleNavItemClicked = async (item, options = {}) => {
  const { skipUrlUpdate = false } = options

  // Pages split into tabs open the tab that holds this item first
  emitter.emit('settingsShowSection', { tab: activeTab.value, id: item })
  await nextTick()

  const scroller = mainScroller.value
  const element = document.getElementById(item)
  // The tab this item sits under, on pages that have them
  const section = element?.closest('[data-section]')?.dataset.section || null
  if (element && scroller && element.offsetParent !== null) {
    // A whole section is already in view under its tab, so just go to the top
    const isSection = section === item && element.closest('[data-section]').getAttribute('role') === 'tabpanel'
    const top = isSection
      ? 0
      : element.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop - 24
    scroller.scrollTo({
      top: Math.max(top, 0),
      behavior: 'smooth'
    })
  }

  // Put the section in the address bar too, so the link can be shared
  if (activeTab.value && !skipUrlUpdate) {
    const path =
      section && section !== item
        ? buildSettingsPath(activeTab.value, section, item)
        : buildSettingsPath(activeTab.value, item)
    updateSettingsUrl(path, true)
  }
}

defineExpose({
  setActiveTab,
  handleNavItemClicked
})

// The sidebar, in the order the design groups it. Icons stay as they were.
const navGroups = computed(() => {
  const admin = store.isAdmin()
  const restricted = store.isRestricted()
  const liveshares = store.livesharesAvailable()

  return [
    {
      key: 'personal',
      label: t.value('settings.nav.personal'),
      items: [
        { tab: 'myShares', icon: Boxes, show: !restricted },
        { tab: 'myReverseShares', icon: ArrowLeftRight, show: !restricted && store.reverseSharesAvailable() },
        { tab: 'myLiveshares', icon: Share2, show: liveshares },
        { tab: 'myProfile', icon: User, show: true }
      ]
    },
    {
      key: 'administration',
      label: t.value('settings.nav.administration'),
      items: [
        { tab: 'allShares', icon: FolderOpen, show: admin },
        { tab: 'allLiveshares', icon: Share2, show: admin && liveshares },
        { tab: 'users', icon: UsersIcon, show: admin }
      ]
    },
    {
      key: 'configuration',
      label: t.value('settings.nav.configuration'),
      items: [
        { tab: 'system', icon: Settings, show: admin },
        { tab: 'branding', icon: Palette, show: admin },
        { tab: 'emailTemplates', icon: Mail, show: admin }
      ]
    },
    {
      key: 'system',
      label: t.value('settings.nav.system'),
      items: [
        { tab: 'stats', icon: BarChart3, show: admin },
        { tab: 'about', icon: Info, show: !restricted }
      ]
    }
  ]
    .map((group) => ({ ...group, items: group.items.filter((item) => item.show) }))
    .filter((group) => group.items.length > 0)
})

const tabTitle = (tab) => tab ? t.value(`settings.title.${tab}`) : ''
const tabDescription = (tab) => tab ? t.value(`settings.description.${tab}`) : ''

const pageTitle = computed(() => tabTitle(activeTab.value))
const pageDescription = computed(() => tabDescription(activeTab.value))

// Pages with a tab bar keep their buttons at the top as you scroll. The tab
// bar leaves room for them at its end, so it needs to know how wide they are.
const stickyTabPages = ['system', 'branding', 'emailTemplates', 'myProfile', 'stats']
const hasStickyTabs = computed(() => stickyTabPages.includes(activeTab.value))
const actionsWidth = ref(0)
const actionsObserver = new ResizeObserver(([entry]) => {
  actionsWidth.value = Math.ceil(entry.borderBoxSize?.[0]?.inlineSize ?? entry.target.offsetWidth)
})
// Each page has its own buttons, and while one page slides out the next is
// already in, so only follow buttons as they arrive
let observedActions = null
const setHeaderActions = (el) => {
  if (!el || el === observedActions) return
  if (observedActions) actionsObserver.unobserve(observedActions)
  observedActions = el
  actionsObserver.observe(el)
}

// The page sliding out is taken out of the layout so the new one can take its
// place. It's pinned where it was on screen, since the new page starts at the
// top and the scroll position resets.
const pinLeavingPage = (el) => {
  const scrolled = mainScroller.value?.scrollTop || 0
  const { offsetTop, offsetLeft, offsetWidth } = el
  Object.assign(el.style, {
    position: 'absolute',
    top: `${offsetTop - scrolled}px`,
    left: `${offsetLeft}px`,
    width: `${offsetWidth}px`
  })
}

// Side nav: one highlight that slides to whichever page is open
const navEl = ref(null)
watch(mobileNavOpen, (open) => {
  if (!store.settingsOpen || desktop.matches) return
  const target = open ? navEl.value?.querySelector('.sp-nav-item.active') : menuToggle.value
  target?.focus({ preventScroll: !open })
}, { flush: 'post' })
const navIndicator = ref(null)
const navAnimate = ref(false)
const placeNavIndicator = () => {
  const active = navEl.value?.querySelector('.sp-nav-item.active')
  if (!active) {
    navIndicator.value = null
    return
  }
  navIndicator.value = {
    transform: `translate(${active.offsetLeft}px, ${active.offsetTop}px)`,
    width: `${active.offsetWidth}px`,
    height: `${active.offsetHeight}px`
  }
}
watch([activeTab, navGroups], placeNavIndicator, { flush: 'post' })
let navObserver = null
onMounted(() => {
  placeNavIndicator()
  // Put it in place first, then let it move
  requestAnimationFrame(() => (navAnimate.value = true))
  navObserver = new ResizeObserver(placeNavIndicator)
  if (navEl.value) navObserver.observe(navEl.value)
})
onBeforeUnmount(() => {
  actionsObserver.disconnect()
  navObserver?.disconnect()
})

const backLabel = computed(() =>
  getReturnPath() === '/' ? t.value('settings.nav.back_to_upload') : t.value('settings.nav.back')
)

const initials = computed(() => {
  const name = (profile.value?.name || '').trim()
  if (!name) return '?'
  return name
    .split(/\s+/)
    .map((part) => part[0])
    .slice(0, 2)
    .join('')
    .toUpperCase()
})

const roleLabel = computed(() => {
  if (store.isAdmin()) return t.value('settings.users.admin')
  if (store.isRestricted()) return t.value('settings.users.restricted')
  return t.value('settings.users.user')
})

const loadProfile = async () => {
  try {
    profile.value = await getMyProfile()
  } catch (error) {
    profile.value = null
  }
}

// Keep the browser tab title and the sidebar's name in step with what's open
watch(
  () => [store.settingsOpen, activeTab.value],
  ([open, tab], [wasOpen] = []) => {
    if (open) {
      setPageTitle(`${t.value('settings.nav.settings')} - ${tabTitle(tab)}`)
      if (!wasOpen) {
        loadProfile()
      }
    } else if (wasOpen) {
      mobileNavOpen.value = false
    }
  }
)

const leaveSettings = () => {
  closeSettings()
}

// Which page's save is running, so its button can show a spinner. Keyed by
// tab so moving to another page mid-save doesn't leave that page's button busy.
const savingTab = ref(null)

const runSave = async (tab, save) => {
  if (savingTab.value === tab) return
  savingTab.value = tab
  const started = Date.now()
  try {
    await save()
  } finally {
    await holdBusy(started)
    if (savingTab.value === tab) {
      savingTab.value = null
    }
  }
}

const createShare = () => {
  closeSettings()
}

// The request form lives in App.vue, next to the uploader that also opens it.
const requestFiles = () => {
  emitter.emit('openReverseShareInvite')
}

const createLiveshare = () => {
  myLivesharesPanel.value.openCreateForm()
}

const handlePruneExpiredShares = () => {
  mySharesPanel.value.handlePruneExpiredShares()
}

const goToHelp = () => {
  window.open('https://erugo.app/docs/', '_blank')
}

const handleViewUserShares = async (user) => {
  setActiveTab('allShares')
  // Wait for the All shares panel to mount before setting its filter
  await nextTick()
  allSharesPanel.value?.setUserFilter(user.id)
}

const handleLiveshareOwnerFilterChange = (event) => {
  const value = event.target.value
  selectedLiveshareOwnerId.value = value ? Number(value) : null
  if (allLivesharesPanel.value) {
    allLivesharesPanel.value.setOwnerFilter(selectedLiveshareOwnerId.value)
  }
}

const onKeydown = (event) => {
  if (event.key === 'Escape' && mobileNavOpen.value) {
    mobileNavOpen.value = false
  }
}
</script>

<template>
  <div
    class="settings-page"
    :class="{ active: store.settingsOpen, 'nav-open': mobileNavOpen }"
    :aria-hidden="!store.settingsOpen"
    @keydown="onKeydown"
  >
    <aside class="sp-sidebar" :aria-label="$t('settings.nav.settings')">
      <div class="sp-sidebar-top">
        <a class="sp-brand" href="/" @click.prevent="leaveSettings">
          <img :src="logoUrl" alt="Erugo" />
        </a>
        <button class="sp-sidebar-close" type="button" :aria-label="$t('settings.nav.close_menu')" @click="mobileNavOpen = false">
          <X />
        </button>
      </div>
      <button class="sp-back" type="button" @click="leaveSettings">
        <ArrowLeft />
        {{ backLabel }}
      </button>

      <nav
        ref="navEl"
        class="sp-nav"
        :class="{ 'has-indicator': navIndicator }"
        :aria-label="$t('settings.nav.settings')"
      >
        <!-- One highlight that slides to whichever page is open -->
        <span
          v-if="navIndicator"
          class="sp-nav-indicator"
          :class="{ animate: navAnimate }"
          :style="navIndicator"
          aria-hidden="true"
        ></span>
        <template v-for="group in navGroups" :key="group.key">
          <div class="sp-nav-group">{{ group.label }}</div>
          <a
            v-for="item in group.items"
            :key="item.tab"
            :href="`/settings/${item.tab}`"
            class="sp-nav-item"
            :class="{ active: activeTab === item.tab }"
            :aria-current="activeTab === item.tab ? 'page' : undefined"
            @click.prevent="setActiveTab(item.tab)"
          >
            <component :is="item.icon" />
            <span>{{ tabTitle(item.tab) }}</span>
          </a>
        </template>
      </nav>

      <div class="sp-sidebar-foot">
        <span class="sp-avatar" aria-hidden="true">{{ initials }}</span>
        <div class="sp-who">
          <strong>{{ profile?.name || '' }}</strong>
          <small>{{ roleLabel }}</small>
        </div>
        <button
          class="sp-icon-button"
          type="button"
          :title="$t('settings.nav.help')"
          :aria-label="$t('settings.nav.help')"
          @click="goToHelp"
        >
          <HelpCircle />
        </button>
      </div>
    </aside>

    <div class="sp-backdrop" @click="mobileNavOpen = false"></div>

    <main class="sp-main" ref="mainScroller" :inert="mobileNavOpen">
      <aside
        v-if="activeTab === 'myShares' || activeTab === 'myProfile'"
        class="sp-app-banner"
        :aria-label="$t('settings.about.ios_app.title')"
      >
        <div class="sp-main-inner">
          <div class="sp-app-summary">
            <img :src="iosAppIcon" alt="" width="44" height="44" />
            <div>
              <strong>{{ $t('settings.about.ios_app.app_name') }}</strong>
              <span>{{ $t('settings.about.ios_app.tagline') }}</span>
            </div>
          </div>
          <IosAppLinks />
        </div>
      </aside>

      <div class="sp-main-inner" :style="{ '--sp-actions-space': hasStickyTabs && actionsWidth ? `${actionsWidth + 20}px` : null }">
        <button
          ref="menuToggle"
          class="sp-menu-toggle secondary"
          type="button"
          :aria-expanded="mobileNavOpen"
          @click="mobileNavOpen = !mobileNavOpen"
        >
          <Menu />
          {{ $t('settings.nav.menu') }}
        </button>

        <!-- Moving to another page: this one slides up and out as the new one
             comes in from below -->
        <Transition name="sp-page" @before-leave="pinLeavingPage">
          <div class="sp-page" :key="activeTab" :class="{ 'sp-form-page': ['system', 'myProfile', 'emailTemplates'].includes(activeTab) }">
          <div class="sp-breadcrumb">
            <span>{{ $t('settings.nav.settings') }}</span>
            <span aria-hidden="true">/</span>
            <span class="current">{{ pageTitle }}</span>
          </div>

          <header class="sp-header">
            <div class="sp-header-text">
              <h1>{{ pageTitle }}</h1>
              <p v-if="pageDescription">{{ pageDescription }}</p>
            </div>
          </header>

          <!-- Beside the header. On pages with a tab bar these stick to the top
               of the page with it -->
          <div
            :ref="setHeaderActions"
            class="sp-header-actions"
            :class="{ 'is-sticky': hasStickyTabs }"
          >
            <template v-if="activeTab === 'stats'">
              <BusyButton type="button" class="secondary" :busy="systemStats?.loading" :disabled="!systemStats || systemStats.loading" @click="systemStats.refreshStats()">
                <template #icon><RefreshCw aria-hidden="true" /></template>
                {{ $t('settings.stats.refresh') }}
              </BusyButton>
            </template>
            <template v-else-if="activeTab === 'branding'">
              <BusyButton
                :busy="savingTab === 'branding'"
                :disabled="!brandingSettings?.canSave"
                :busy-label="$t('settings.button.saving')"
                @click="runSave('branding', () => brandingSettings.saveSettings())"
              >
                <template #icon><Save /></template>
                {{ $t('settings.users.save_changes') }}
              </BusyButton>
            </template>
            <template v-else-if="activeTab === 'system' && systemSettings?.activeSection === 'backups'">
              <button
                type="button" class="secondary icon-only"
                :aria-label="$t('settings.system.backups.refresh')" :title="$t('settings.system.backups.refresh')"
                :disabled="!backupPanel || backupPanel.busy" @click="backupPanel.refresh()"
              >
                <RefreshCw :class="{ 'backup-refreshing': backupPanel?.loading }" aria-hidden="true" />
              </button>
              <BusyButton
                type="button" :busy="backupPanel?.creating"
                :disabled="!backupPanel || backupPanel.busy" @click="backupPanel.create()"
              >
                <template #icon><Plus aria-hidden="true" /></template>
                {{ $t('settings.system.backups.create_backup') }}
              </BusyButton>
            </template>
            <template v-else-if="activeTab === 'system'">
              <BusyButton
                :busy="savingTab === 'system'"
                :disabled="!systemSettings?.canSave"
                :busy-label="$t('settings.button.saving')"
                @click="runSave('system', () => systemSettings.saveSettings())"
              >
                <template #icon><Save /></template>
                {{ $t('settings.users.save_changes') }}
              </BusyButton>
            </template>
            <template v-else-if="activeTab === 'emailTemplates'">
              <BusyButton
                :busy="savingTab === 'emailTemplates'"
                :disabled="!emailTemplates?.canSave"
                :busy-label="$t('settings.button.saving')"
                @click="runSave('emailTemplates', () => emailTemplates.saveEmailTemplates())"
              >
                <template #icon><Save /></template>
                {{ $t('settings.users.save_changes') }}
              </BusyButton>
            </template>
            <template v-else-if="activeTab === 'users'">
              <button @click="usersPanel.addUser">
                <UserPlus />
                {{ $t('settings.button.users.add') }}
              </button>
            </template>
            <template v-else-if="activeTab === 'myProfile' && myProfilePanel?.activeSection === 'my_account'">
              <BusyButton
                :disabled="!myProfilePanel.canSave"
                :busy="savingTab === 'myProfile'"
                :busy-label="$t('settings.button.saving')"
                @click="runSave('myProfile', () => myProfilePanel.saveUser())"
              >
                <template #icon><Save /></template>
                {{ $t('settings.users.save_changes') }}
              </BusyButton>
            </template>
            <template v-else-if="activeTab === 'myShares'">
              <button @click="createShare">
                <Plus />
                {{ $t('settings.button.myShares.create') }}
              </button>
              <RowMenu
                :label="$t('settings.table.more_actions')"
                :items="[{
                  icon: Trash2,
                  label: t('settings.button.myShares.pruneExpired'),
                  action: handlePruneExpiredShares,
                  danger: true
                }]"
              />
            </template>
            <template v-else-if="activeTab === 'myReverseShares'">
              <button @click="requestFiles">
                <Plus />
                {{ $t('settings.button.myReverseShares.create') }}
              </button>
            </template>
            <template v-else-if="activeTab === 'myLiveshares'">
              <button @click="createLiveshare">
                <Plus />
                {{ $t('settings.button.myLiveshares.create') }}
              </button>
            </template>
            <template v-else-if="activeTab === 'allLiveshares'">
              <select
                id="liveshare-owner-filter"
                class="sp-select"
                :aria-label="$t('settings.liveshares.allUsers')"
                @change="handleLiveshareOwnerFilterChange"
                :value="selectedLiveshareOwnerId || ''"
              >
                <option value="">{{ $t('settings.liveshares.allUsers') }}</option>
                <option v-for="owner in liveshareOwners" :key="owner.id" :value="owner.id">
                  {{ owner.name }} ({{ owner.email }})
                </option>
              </select>
            </template>
          </div>

          <!-- Tabs mount only while settings is open, so each visit loads fresh data -->
          <div v-if="store.settingsOpen" class="sp-content" :class="`sp-content--${activeTab}`">
            <SystemStats
              v-if="activeTab === 'stats'"
              key="stats"
              ref="systemStats"
              @navItemClicked="handleNavItemClicked"
            />
            <BrandingSettings
              v-else-if="activeTab === 'branding'"
              key="branding"
              ref="brandingSettings"
              @navItemClicked="handleNavItemClicked"
            />
            <SystemSettings
              v-else-if="activeTab === 'system'"
              key="system"
              ref="systemSettings"
              @navItemClicked="handleNavItemClicked"
            />
            <EmailTemplates
              v-else-if="activeTab === 'emailTemplates'"
              key="emailTemplates"
              ref="emailTemplates"
              @navItemClicked="handleNavItemClicked"
            />
            <Users
              v-else-if="activeTab === 'users'"
              key="users"
              ref="usersPanel"
              @viewUserShares="handleViewUserShares"
            />
            <AllShares v-else-if="activeTab === 'allShares'" key="allShares" ref="allSharesPanel" />
            <MyProfile
              v-else-if="activeTab === 'myProfile'"
              key="myProfile"
              ref="myProfilePanel"
              @navItemClicked="handleNavItemClicked"
            />
            <MyShares v-else-if="activeTab === 'myShares'" key="myShares" ref="mySharesPanel" />
            <MyReverseShares v-else-if="activeTab === 'myReverseShares'" key="myReverseShares" />
            <MyLiveshares
              v-else-if="activeTab === 'myLiveshares' && store.livesharesAvailable()"
              key="myLiveshares"
              ref="myLivesharesPanel"
            />
            <AllLiveshares
              v-else-if="activeTab === 'allLiveshares' && store.livesharesAvailable()"
              key="allLiveshares"
              ref="allLivesharesPanel"
              @ownersLoaded="liveshareOwners = $event"
            />
            <About v-else-if="activeTab === 'about'" key="about" @navItemClicked="handleNavItemClicked" />
          </div>
          </div>
        </Transition>
      </div>
    </main>
  </div>
</template>
