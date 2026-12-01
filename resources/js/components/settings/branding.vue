<script setup>
import { ref, onMounted, watch, defineExpose, onBeforeUnmount, computed } from 'vue'
import {
  Pipette,
  Image,
  X,
  Dice5,
  Images,
  FileDown,
  Trash,
  FileUp,
  Clock8,
  RotateCcw,
  Upload,
  Info,
  LayoutPanelLeft
} from 'lucide-vue-next'
import injectThemeVariables from '../../lib/injectThemeVariables'
import ButtonWithMenu from '../buttonWithMenu.vue'

import {
  getSettingsByGroup,
  saveSettingsById,
  saveLogo,
  resetLogo,
  saveFavicon,
  deleteFavicon,
  resetFavicon,
  getFaviconStatus,
  getBackgroundImages,
  saveBackgroundImage,
  deleteBackgroundImage,
  getThemes,
  setActiveTheme,
  getActiveTheme,
  deleteTheme,
  installCustomTheme
} from '../../api'
import FileInput from '../fileInput.vue'
import { useToast } from 'vue-toastification'
import { niceFileName, mapSettings } from '../../utils'
import { useConfirmDialog } from '../../composables/useConfirmDialog'

import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'
import LayoutPicker from './LayoutPicker.vue'
import { useUploadLayout } from '../../composables/useUploadLayout'
import SectionTabs from './SectionTabs.vue'
import { vPanelShow } from './panelShow'
import { useSectionTabs } from '../../composables/useSectionTabs'

const { t } = useTranslate()
const toast = useToast()
const confirmDialog = useConfirmDialog()
const themeEditor = ref(null)
const showThemeEditor = ref(false)

const settings = ref({
  logo: null,
  logo_width: '',
  css_primary_color: '',
  css_secondary_color: '',
  css_accent_color: '',
  css_accent_color_light: '',
  use_my_backgrounds: false,
  show_powered_by: true,
  application_name: '',
  background_slideshow_speed: '',
  upload_layout: 'left',
  upload_show_my_shares: false
})

const { setAdminDefaults } = useUploadLayout()

const faviconStatus = ref({
  has_custom_favicon: false,
  filename: null
})
const pendingFavicon = ref(null)  // File waiting to be uploaded on save

const newBackgroundImage = ref(null)
const backgroundImages = ref([])

const settingsLoaded = ref(false)
const saving = ref(false)
const logoTimestamp = ref(Date.now())
const faviconTimestamp = ref(Date.now())

// Kept so the settings shell's listener stays valid; tabs update the URL directly
defineEmits(['navItemClicked'])

// Tabs. Each section keeps the id it had before, so old links still land.
const tabs = computed(() => [
  {
    key: 'backgrounds',
    panel: 'background-images',
    icon: Images,
    label: t.value('settings.branding.tabs.backgrounds')
  },
  { key: 'logo', panel: 'logo-settings', icon: Image, label: t.value('settings.branding.tabs.logo') },
  {
    key: 'themes',
    panel: 'ui-colours',
    aliases: ['install-custom-theme'],
    icon: Pipette,
    label: t.value('settings.branding.tabs.themes')
  },
  {
    key: 'layout',
    panel: 'upload-layout',
    icon: LayoutPanelLeft,
    label: t.value('settings.branding.tabs.layout')
  },
  {
    key: 'attribution',
    panel: 'other-ui-settings',
    icon: Dice5,
    label: t.value('settings.branding.tabs.attribution')
  }
])
const { activeSection: activeTab, selectSection: selectTab } = useSectionTabs('branding', tabs)

onMounted(async () => {
  await loadSettings()
})

const loadingSettings = ref(false)
const loadSettings = async () => {
  loadingSettings.value = true
  try {
    const loadedSettings = mapSettings(await getSettingsByGroup('ui.*'))
    // Use the logo setting value as a string to show in the input
    // This is just for display - when saving, we only save if it's a File object
    settings.value = {
      ...loadedSettings,
      // If logo is a string from DB, keep it for display. If it's null/empty, set to null
      // If user has selected a File object, that takes precedence
      logo: settings.value.logo instanceof File ? settings.value.logo : (loadedSettings.logo || null)
    }

    settingsLoaded.value = true
  } catch (error) {
    toast.error('Failed to load settings')
    console.error(error)
  } finally {
    loadingSettings.value = false
  }

  loadBackgroundImages()
  loadThemes()
  loadFaviconStatus()
}

const loadFaviconStatus = async () => {
  try {
    faviconStatus.value = await getFaviconStatus()
  } catch (error) {
    console.error('Failed to load favicon status', error)
  }
}

const themes = ref(null)
const activeTheme = ref(null)
const loadThemes = async () => {
  themes.value = await getThemes()
}

const groupedThemes = computed(() => {
  if (!themes.value) {
    return {}
  }
  return themes.value.reduce((acc, theme) => {
    acc[theme.category] = acc[theme.category] || []
    acc[theme.category].push(theme)
    return acc
  }, {})
})

// Track object URLs for local file previews
const logoObjectUrl = ref(null)
const faviconObjectUrl = ref(null)

// Watch for logo file changes to create/revoke object URLs
watch(() => settings.value.logo, (newVal, oldVal) => {
  // Revoke old URL if it exists
  if (logoObjectUrl.value) {
    URL.revokeObjectURL(logoObjectUrl.value)
    logoObjectUrl.value = null
  }
  // Create new URL if new value is a File
  if (newVal instanceof File) {
    logoObjectUrl.value = URL.createObjectURL(newVal)
  }
}, { immediate: true })

// Watch for favicon file changes to create/revoke object URLs
watch(pendingFavicon, (newVal, oldVal) => {
  // Revoke old URL if it exists
  if (faviconObjectUrl.value) {
    URL.revokeObjectURL(faviconObjectUrl.value)
    faviconObjectUrl.value = null
  }
  // Create new URL if new value is a File
  if (newVal instanceof File) {
    faviconObjectUrl.value = URL.createObjectURL(newVal)
  }
}, { immediate: true })

const logoPreview = computed(() => {
  // If user has selected a new file, show local preview
  if (settings.value.logo instanceof File && logoObjectUrl.value) {
    return {
      url: logoObjectUrl.value,
      filename: settings.value.logo.name
    }
  }
  // Otherwise show current server logo
  return {
    url: `/images/logo.png?t=${logoTimestamp.value}`
  }
})

const faviconPreview = computed(() => {
  // If user has selected a new file, show local preview
  if (pendingFavicon.value instanceof File && faviconObjectUrl.value) {
    return {
      url: faviconObjectUrl.value,
      filename: pendingFavicon.value.name
    }
  }
  // Otherwise show current server favicon
  return {
    url: `/api/favicon?t=${faviconTimestamp.value}`,
    filename: faviconStatus.value.has_custom_favicon ? faviconStatus.value.filename : 'icon.svg'
  }
})

watch(themes, () => {
  themes.value.forEach((theme) => {
    if (theme.active) {
      activeTheme.value = theme
    }
  })
})

watch(activeTheme, () => {
  injectThemeVariables('body', activeTheme.value.theme)
})

const loadBackgroundImages = async () => {
  getBackgroundImages().then((data) => {
    backgroundImages.value = data.files
  })
}

const saveSettings = async () => {
  console.log('saving settings')
  saving.value = true
  try {
    // Upload logo if user selected a new file
    if (settings.value.logo instanceof File) {
      await saveLogo(settings.value.logo).catch((error) => {
        // Logo and favicon share error codes but not limits, so tell them apart.
        error.upload = 'logo'
        throw error
      })
      logoTimestamp.value = Date.now()
      // Update the logo in the browser by forcing a cache refresh
      updateBrowserLogo()
      // Clear the File object after successful upload
      settings.value.logo = settings.value.logo.name
    }

    // Upload favicon if user selected a new file
    if (pendingFavicon.value instanceof File) {
      await saveFavicon(pendingFavicon.value)
      faviconTimestamp.value = Date.now()
      // Update the favicon in the browser
      updateBrowserFavicon()
      // Clear pending and reload status
      pendingFavicon.value = null
      loadFaviconStatus()
    }

    // Don't save logo setting if it's just a string (from DB) - only save if it's a File object
    const settingsToSave = { ...settings.value }
    if (!(settingsToSave.logo instanceof File)) {
      delete settingsToSave.logo
    }

    await saveSettingsById(settingsToSave)

    await setActiveTheme(activeTheme.value.name)

    applySettingsWithoutRefresh()
    setAdminDefaults(settings.value)
    loadThemes()

    saving.value = false
    toast.success(t.value('settings.branding.settings_saved'))
  } catch (error) {
    saving.value = false
    // Use error code for specific translated message, fallback to generic
    const errorKey = error.code
      ? `settings.branding.errors.${error.upload === 'logo' ? 'logo.' : ''}${error.code}`
      : 'settings.branding.failed_to_save_settings'
    toast.error(t.value(errorKey, t.value('settings.branding.failed_to_save_settings')))
    console.error(error)
  }
}

const sanitizeCssColor = (value) => {
  if (typeof value !== 'string') return '#000000'
  const v = value.trim()
  if (
    /^#[0-9a-fA-F]{3,8}$/.test(v) ||
    /^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(\s*,\s*[\d.]+)?\s*\)$/.test(v) ||
    /^hsla?\(\s*\d+\s*,\s*\d+%\s*,\s*\d+%(\s*,\s*[\d.]+)?\s*\)$/.test(v)
  ) {
    return v
  }
  return '#000000'
}

const applyCssVariables = (colors) => {
  const css = `
      :root {
        --primary-color: ${sanitizeCssColor(colors.primary)};
        --secondary-color: ${sanitizeCssColor(colors.secondary)};
        --accent-color: ${sanitizeCssColor(colors.accent)};
        --accent-color-light: ${sanitizeCssColor(colors.accentLight)};
      }`
  let styleTag = document.getElementById('erugo-css-variables')
  if (!styleTag) {
    styleTag = document.createElement('style')
    styleTag.id = 'erugo-css-variables'
    document.head.appendChild(styleTag)
  }
  styleTag.textContent = css
}

const applySettingsWithoutRefresh = () => {
  applyCssVariables({
    primary: settings.value.css_primary_color,
    secondary: settings.value.css_secondary_color,
    accent: settings.value.css_accent_color,
    accentLight: settings.value.css_accent_color_light,
  })

  //update the logo width
  const logo = document.getElementById('logo')
  if (logo) {
    logo.style.width = `${settings.value.logo_width}`
  }
}

//watch newBackgroundImage and upload it to the server
watch(newBackgroundImage, async () => {
  if (newBackgroundImage.value) {
    saveBackgroundImage(newBackgroundImage.value)
      .then((data) => {
        loadBackgroundImages()
        newBackgroundImage.value = null
        toast.success('Background image uploaded successfully')
      })
      .catch((error) => {
        toast.error('Failed to upload background image')
      })
  }
})

// No auto-upload for favicon - it's saved with other settings in saveSettings()

const handleDeleteFavicon = async () => {
  const reallyDelete = confirm(t.value('settings.branding.confirm_delete_favicon'))
  if (!reallyDelete) {
    return
  }
  deleteFavicon()
    .then((data) => {
      faviconTimestamp.value = Date.now()
      loadFaviconStatus()
      toast.success(t.value('settings.branding.favicon_deleted'))
      // Update the favicon in the browser
      updateBrowserFavicon()
    })
    .catch((error) => {
      toast.error(t.value('settings.branding.favicon_delete_failed'))
    })
}

const handleResetLogo = async () => {
  const reallyReset = await confirmDialog.show({
    title: t.value('settings.branding.confirm'),
    message: t.value('settings.branding.confirm_reset_logo'),
    okText: t.value('settings.branding.reset'),
    cancelText: t.value('settings.close')
  })
  if (!reallyReset) {
    return
  }
  resetLogo()
    .then((data) => {
      logoTimestamp.value = Date.now()
      settings.value.logo = 'erugo-logo.png' // Show default logo filename in input
      toast.success(t.value('settings.branding.logo_reset_success'))
      // Update the logo in the browser by forcing a refresh
      updateBrowserLogo()
    })
    .catch((error) => {
      toast.error(t.value('settings.branding.logo_reset_failed'))
    })
}

const handleResetFavicon = async () => {
  const reallyReset = await confirmDialog.show({
    title: t.value('settings.branding.confirm'),
    message: t.value('settings.branding.confirm_reset_favicon'),
    okText: t.value('settings.branding.reset'),
    cancelText: t.value('settings.close')
  })
  if (!reallyReset) {
    return
  }
  resetFavicon()
    .then((data) => {
      faviconTimestamp.value = Date.now()
      loadFaviconStatus()
      toast.success(t.value('settings.branding.favicon_reset_success'))
      // Update the favicon in the browser
      updateBrowserFavicon()
    })
    .catch((error) => {
      toast.error(t.value('settings.branding.favicon_reset_failed'))
    })
}

const updateBrowserLogo = () => {
  const logo = document.getElementById('logo')
  if (logo) {
    logo.src = `/images/logo.png?t=${Date.now()}`
  }
}

const updateBrowserFavicon = () => {
  // Find existing favicon link or create one
  let link = document.querySelector("link[rel~='icon']")
  if (!link) {
    link = document.createElement('link')
    link.rel = 'icon'
    document.head.appendChild(link)
  }
  // Add timestamp to bust cache
  link.href = `/api/favicon?t=${Date.now()}`
}

watch(backgroundImages, () => {
  if (backgroundImages.value.length === 0) {
    settings.value.use_my_backgrounds = false
  }
})

const handleDeleteBackgroundImage = (file) => {
  const reallyDelete = confirm('Are you sure you want to delete this background image?')
  if (!reallyDelete) {
    return
  }
  deleteBackgroundImage(file)
    .then((data) => {
      loadBackgroundImages()
      toast.success('Background image deleted successfully')
    })
    .catch((error) => {
      toast.error('Failed to delete background image')
    })
}

const BACKGROUND_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'video/mp4', 'video/webm']
const BACKGROUND_ACCEPT = BACKGROUND_TYPES.join(', ')
const LOGO_TYPES = ['image/png', 'image/svg+xml']
const LOGO_ACCEPT = LOGO_TYPES.join(', ')

const draggingBackground = ref(false)
const logoInput = ref(null)
const faviconInput = ref(null)

// Picking a background uploads it straight away (see the watch on newBackgroundImage)
const onBackgroundPicked = (event) => {
  const file = event.target.files?.[0]
  if (file) {
    newBackgroundImage.value = file
  }
  event.target.value = ''
}

const onBackgroundDrop = (event) => {
  draggingBackground.value = false
  const file = event.dataTransfer?.files?.[0]
  if (!file) return
  if (!BACKGROUND_TYPES.includes(file.type)) {
    toast.error(t.value('settings.branding.unsupported_file'))
    return
  }
  newBackgroundImage.value = file
}

// Logo and favicon files wait for the page's Save button, as before
const onLogoPicked = (event) => {
  const file = event.target.files?.[0]
  if (file) {
    settings.value.logo = file
  }
  event.target.value = ''
}

const onFaviconPicked = (event) => {
  const file = event.target.files?.[0]
  if (file) {
    pendingFavicon.value = file
  }
  event.target.value = ''
}

const setUseMyBackgrounds = (value) => {
  settings.value.use_my_backgrounds = value
}

const isVideo = (filename) => ['mp4', 'webm'].includes(String(filename).split('.').pop().toLowerCase())

const logoWidthPx = computed(() => {
  const width = Number(settings.value.logo_width)
  if (!Number.isFinite(width) || width <= 0) return 100
  return Math.min(Math.max(width, 50), 500)
})

// The preview is a scaled-down upload page
const PREVIEW_SCALE = 0.32

const previewBackground = computed(() => {
  if (settings.value.use_my_backgrounds && backgroundImages.value.length > 0) {
    const file = backgroundImages.value[0]
    return { url: `/backgrounds/${file}`, video: isVideo(file) }
  }
  return { url: '/images/default-background.jpg', video: false }
})

const previewSiteName = computed(() => settings.value.application_name || 'Erugo')

// Theme cards show each theme's own colours, falling back to the current ones
const themeSwatch = (theme) => {
  const data = theme?.theme || {}
  return {
    page: { background: data.panel?.background || 'var(--panel-background-color)' },
    card: {
      background: data.uploader?.background || 'var(--uploader-background-color)',
      color: data.uploader?.text || 'var(--uploader-text-color)'
    },
    button: { background: data.buttons?.primary?.default?.background || 'var(--primary-button-background-color)' }
  }
}

const isSelectedTheme = (theme) => activeTheme.value?.name === theme.name

const selectTheme = (theme) => {
  activeTheme.value = theme
}

onBeforeUnmount(async () => {
  // Clean up object URLs to prevent memory leaks
  if (logoObjectUrl.value) {
    URL.revokeObjectURL(logoObjectUrl.value)
  }
  if (faviconObjectUrl.value) {
    URL.revokeObjectURL(faviconObjectUrl.value)
  }
  
  const activeTheme = await getActiveTheme()
  if (activeTheme) {
    injectThemeVariables('body', activeTheme.theme)
  }
})

const downloadTheme = () => {
  if (!activeTheme.value) {
    toast.error('No theme selected')
    return
  }
  const theme = activeTheme.value.theme
  const blob = new Blob([JSON.stringify(theme, null, 2)], { type: 'application/json' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `${activeTheme.value.name}.json`
  a.click()
  toast.success('Theme downloaded')
}

const customTheme = ref({
  file: null,
  name: ''
})

const handleInstallCustomTheme = async () => {
  if (!customTheme.value.file) {
    toast.error('No theme file selected')
    return
  }

  if (!customTheme.value.name) {
    toast.error('No theme name provided')
    return
  }

  const installedTheme = await installCustomTheme(customTheme.value.name, customTheme.value.file)
  console.log('installedTheme', installedTheme)
  toast.success('Theme installed successfully')
  loadThemes()
}

const handleDeleteTheme = async () => {
  const reallyDelete = await confirmDialog.show({
    title: t.value('settings.branding.confirm'),
    message: t.value('settings.branding.confirm_delete_theme', { name: activeTheme.value?.name }),
    okText: t.value('settings.branding.delete'),
    cancelText: t.value('settings.close')
  })
  if (!reallyDelete) {
    return
  }
  deleteTheme(activeTheme.value.name)
    .then((data) => {
      toast.success(t.value('settings.branding.theme_deleted_successfully'))
      loadThemes()
    })
    .catch((error) => {
      toast.error(t.value('settings.branding.theme_delete_failed'))
    })
}

const backgroundSlideshowSpeedOptions = [
  {
    label: t.value('settings.branding.background_slideshow_speed_3_minutes'),
    value: 180,
    icon: Clock8,
    action: () => {
      settings.value.background_slideshow_speed = 180
    }
  },
  {
    label: t.value('settings.branding.background_slideshow_speed_5_minutes'),
    value: 300,
    icon: Clock8,
    action: () => {
      settings.value.background_slideshow_speed = 300
    }
  },
  {
    label: t.value('settings.branding.background_slideshow_speed_1_hour'),
    value: 3600,
    icon: Clock8,
    action: () => {
      settings.value.background_slideshow_speed = 3600
    }
  },
  {
    label: t.value('settings.branding.background_slideshow_speed_2_hours'),
    value: 7200,
    icon: Clock8,
    action: () => {
      settings.value.background_slideshow_speed = 7200
    }
  },
  {
    label: t.value('settings.branding.background_slideshow_speed_1_day'),
    value: 86400,
    icon: Clock8,
    action: () => {
      settings.value.background_slideshow_speed = 86400
    }
  },
  {
    label: t.value('settings.branding.background_slideshow_speed_off'),
    value: 0,
    icon: Clock8,
    action: () => {
      settings.value.background_slideshow_speed = 0
    }
  }
]

//define exposed methods
defineExpose({
  saveSettings
})
</script>
<template>
  <div class="branding-page">
    <SectionTabs
      :model-value="activeTab"
      :tabs="tabs"
      :label="$t('settings.branding.tabs_label')"
      @update:model-value="selectTab"
    />

    <SettingsLoading :ready="settingsLoaded" :loading="loadingSettings" variant="form" :rows="4">
    <div class="br-layout">
      <div class="br-settings">
        <!-- Backgrounds -->
        <section
          v-panel-show="activeTab === 'backgrounds'"
          id="background-images"
          role="tabpanel"
          aria-labelledby="sp-tab-backgrounds"
        >
          <div class="sp-card">
            <div class="sp-card-body">
              <p class="br-help">{{ $t('settings.branding.backgrounds_intro') }}</p>

              <div class="br-sources" role="radiogroup" :aria-label="$t('settings.branding.background_source')">
                <label class="br-source" :class="{ selected: !settings.use_my_backgrounds }">
                  <input
                    type="radio"
                    name="br-background-source"
                    :checked="!settings.use_my_backgrounds"
                    @change="setUseMyBackgrounds(false)"
                  />
                  <span>
                    <strong>{{ $t('settings.branding.source_default') }}</strong>
                    <small>{{ $t('settings.branding.source_default_description') }}</small>
                  </span>
                </label>
                <label
                  class="br-source"
                  :class="{ selected: settings.use_my_backgrounds, disabled: backgroundImages.length === 0 }"
                >
                  <input
                    type="radio"
                    name="br-background-source"
                    :checked="!!settings.use_my_backgrounds"
                    :disabled="backgroundImages.length === 0"
                    @change="setUseMyBackgrounds(true)"
                  />
                  <span>
                    <strong>{{ $t('settings.branding.use_my_backgrounds') }}</strong>
                    <small>
                      {{
                        backgroundImages.length
                          ? $t('settings.branding.source_mine_description')
                          : $t('settings.branding.source_mine_empty')
                      }}
                    </small>
                  </span>
                </label>
              </div>

              <div class="br-rule"></div>

              <h4 class="br-subtitle">
                {{ $t('settings.branding.your_backgrounds') }}
                <span class="sp-pill small">{{ backgroundImages.length }}</span>
              </h4>

              <label
                class="br-dropzone"
                :class="{ dragging: draggingBackground }"
                @dragover.prevent="draggingBackground = true"
                @dragleave="draggingBackground = false"
                @drop.prevent="onBackgroundDrop"
              >
                <input type="file" class="br-hidden-input" :accept="BACKGROUND_ACCEPT" @change="onBackgroundPicked" />
                <Upload />
                <strong>{{ $t('settings.branding.upload_background') }}</strong>
                <span>{{ $t('settings.branding.upload_background_hint') }}</span>
              </label>

              <ul class="br-gallery" v-if="backgroundImages.length">
                <li v-for="image in backgroundImages" :key="image" class="br-thumb">
                  <img :src="`/api/backgrounds/${image}/thumb`" alt="" loading="lazy" />
                  <span class="br-thumb-name" :title="image">{{ niceFileName(image) }}</span>
                  <button
                    type="button"
                    class="br-thumb-delete"
                    :title="$t('settings.branding.delete_background')"
                    :aria-label="`${$t('settings.branding.delete_background')}: ${image}`"
                    @click="handleDeleteBackgroundImage(image)"
                  >
                    <X />
                  </button>
                </li>
              </ul>
              <p v-else class="br-empty">{{ $t('settings.branding.no_backgrounds') }}</p>

              <div class="br-rule"></div>

              <label class="br-label" for="backgroundSlideshowSpeed">
                {{ $t('settings.branding.background_slideshow_speed') }}
                <small>({{ $t('settings.branding.in_seconds') }})</small>
              </label>
              <div class="input-with-button br-interval">
                <input id="backgroundSlideshowSpeed" type="number" min="0" v-model="settings.background_slideshow_speed" />
                <buttonWithMenu
                  :items="backgroundSlideshowSpeedOptions"
                  :secondary="false"
                  :title="$t('settings.branding.interval_presets')"
                >
                  <template #icon>
                    <Clock8 />
                  </template>
                </buttonWithMenu>
              </div>
              <p class="br-help br-help-after">{{ $t('settings.branding.background_slideshow_speed_description') }}</p>
            </div>
          </div>
        </section>

        <!-- Logo & favicon -->
        <section v-panel-show="activeTab === 'logo'" id="logo-settings" role="tabpanel" aria-labelledby="sp-tab-logo">
          <div class="sp-card">
            <div class="sp-card-body">
              <h3 class="br-card-title">
                {{ $t('settings.branding.logo') }}
              </h3>
              <p class="br-help">{{ $t('settings.branding.logo_description') }}</p>

              <div class="br-logo-tile">
                <img :src="logoPreview.url" :alt="$t('settings.branding.logo')" :style="{ width: `${logoWidthPx}px` }" />
              </div>

              <div class="br-file-row">
                <input
                  ref="logoInput"
                  type="file"
                  class="br-hidden-input"
                  :accept="LOGO_ACCEPT"
                  tabindex="-1"
                  aria-hidden="true"
                  @change="onLogoPicked"
                />
                <div class="br-actions sp-card-actions">
                  <button type="button" class="secondary" @click="logoInput.click()">
                    <FileUp />
                    {{ $t('settings.branding.choose_file') }}
                  </button>
                  <button
                    type="button"
                    class="secondary"
                    :title="$t('settings.branding.reset_logo_to_default')"
                    @click="handleResetLogo"
                  >
                    <RotateCcw />
                    {{ $t('settings.branding.reset') }}
                  </button>
                </div>
                <span v-if="logoPreview.filename" class="br-file-name">
                  <span :title="logoPreview.filename">{{ logoPreview.filename }}</span>
                  <span class="sp-pill warning small">{{ $t('settings.branding.not_saved_yet') }}</span>
                </span>
              </div>

              <div class="br-field">
                <label class="br-label" for="logoWidth">
                  {{ $t('settings.branding.logo_width') }}
                  <small>({{ $t('settings.branding.in_pixels') }})</small>
                </label>
                <input id="logoWidth" class="br-number" type="number" min="50" max="500" v-model="settings.logo_width" />
              </div>
            </div>
          </div>

          <div class="sp-card">
            <div class="sp-card-body">
              <h3 class="br-card-title">
                {{ $t('settings.branding.favicon') }}
              </h3>
              <p class="br-help">{{ $t('settings.branding.favicon_description') }}</p>

              <div class="br-favicon-bar">
                <div class="br-favicon-tab">
                  <img :src="faviconPreview.url" alt="" />
                  <span>{{ previewSiteName }}</span>
                  <X aria-hidden="true" />
                </div>
              </div>

              <div class="br-file-row">
                <input
                  ref="faviconInput"
                  type="file"
                  class="br-hidden-input"
                  :accept="LOGO_ACCEPT"
                  tabindex="-1"
                  aria-hidden="true"
                  @change="onFaviconPicked"
                />
                <div class="br-actions sp-card-actions">
                  <button type="button" class="secondary" @click="faviconInput.click()">
                    <FileUp />
                    {{ $t('settings.branding.choose_file') }}
                  </button>
                  <button
                    type="button"
                    class="secondary"
                    :title="$t('settings.branding.reset_favicon_to_default')"
                    @click="handleResetFavicon"
                  >
                    <RotateCcw />
                    {{ $t('settings.branding.reset') }}
                  </button>
                </div>
                <span v-if="faviconPreview.filename" class="br-file-name">
                  <span :title="faviconPreview.filename">{{ faviconPreview.filename }}</span>
                  <span v-if="pendingFavicon" class="sp-pill warning small">
                    {{ $t('settings.branding.not_saved_yet') }}
                  </span>
                </span>
              </div>
            </div>
          </div>
        </section>

        <!-- Themes -->
        <section v-panel-show="activeTab === 'themes'" id="ui-colours" role="tabpanel" aria-labelledby="sp-tab-themes">
          <div class="sp-card">
            <div class="sp-card-body">
              <h3 class="br-card-title">
                {{ $t('settings.branding.select_theme') }}
              </h3>
              <p class="br-help">{{ $t('settings.branding.theme_description') }}</p>

              <template v-if="settingsLoaded && themes">
                <div v-for="(categoryThemes, category) in groupedThemes" :key="category" class="br-theme-group">
                  <h4 class="br-group-label">{{ category }}</h4>
                  <div class="br-theme-grid">
                    <button
                      v-for="theme in categoryThemes"
                      :key="theme.id"
                      type="button"
                      class="br-theme-card"
                      :class="{ selected: isSelectedTheme(theme) }"
                      :aria-pressed="isSelectedTheme(theme)"
                      @click="selectTheme(theme)"
                    >
                      <span class="br-swatch" :style="themeSwatch(theme).page" aria-hidden="true">
                        <span class="br-swatch-card" :style="themeSwatch(theme).card">
                          <span class="br-swatch-button" :style="themeSwatch(theme).button"></span>
                          <span class="br-swatch-line"></span>
                          <span class="br-swatch-line short"></span>
                        </span>
                      </span>
                      <span class="br-theme-caption">
                        <strong :title="theme.name">{{ theme.name }}</strong>
                        <span v-if="theme.active" class="sp-pill success small">
                          {{ $t('settings.branding.theme_in_use') }}
                        </span>
                      </span>
                    </button>
                  </div>
                </div>

                <div class="br-rule"></div>

                <div class="br-actions sp-card-actions">
                  <button type="button" class="secondary" @click="downloadTheme">
                    <FileDown />
                    {{ $t('settings.branding.download') }} {{ activeTheme?.name }}
                  </button>
                  <button
                    type="button"
                    class="secondary"
                    @click="handleDeleteTheme"
                    :disabled="activeTheme?.active || activeTheme?.bundled"
                  >
                    <Trash />
                    {{ $t('settings.branding.delete') }} {{ activeTheme?.name }}
                  </button>
                </div>
                <p class="br-help br-help-after">
                  {{ $t('settings.branding.download_theme_description') }}
                  <template v-if="activeTheme?.active || activeTheme?.bundled">
                    {{ $t('settings.branding.delete_theme_disabled') }}
                  </template>
                </p>
              </template>
            </div>
          </div>

          <div class="sp-card" id="install-custom-theme">
            <div class="sp-card-body">
              <h3 class="br-card-title">
                {{ $t('settings.branding.install_custom_theme') }}
              </h3>
              <p class="br-help">{{ $t('settings.branding.install_custom_theme_description') }}</p>

              <div class="sp-notice warning br-notice">
                <Info />
                <span>{{ $t('settings.branding.install_custom_theme_description_2') }}</span>
              </div>

              <template v-if="settingsLoaded">
                <div class="br-install-grid">
                  <div>
                    <label class="br-label">{{ $t('settings.branding.theme_file') }}</label>
                    <FileInput v-model="customTheme.file" accept="application/json" />
                  </div>
                  <div>
                    <label class="br-label" for="theme_name">{{ $t('settings.branding.theme_name') }}</label>
                    <input
                      type="text"
                      id="theme_name"
                      v-model="customTheme.name"
                      :placeholder="$t('settings.branding.theme_name_placeholder')"
                    />
                  </div>
                </div>
                <div class="br-actions sp-card-actions">
                  <button type="button" @click="handleInstallCustomTheme">
                    <FileUp />
                    {{ $t('settings.branding.install_theme') }}
                  </button>
                </div>
              </template>
            </div>
          </div>
        </section>

        <!-- Where the upload panel sits -->
        <section
          v-panel-show="activeTab === 'layout'"
          id="upload-layout"
          role="tabpanel"
          aria-labelledby="sp-tab-layout"
        >
          <div class="sp-card">
            <div class="sp-card-body">
              <h3 class="br-card-title">{{ $t('upload_layout.title') }}</h3>
              <p class="br-help">{{ $t('upload_layout.admin_description') }}</p>
              <LayoutPicker
                v-model="settings.upload_layout"
                :show-shares="settings.upload_show_my_shares"
                name="admin-upload-layout"
              />
            </div>
          </div>
          <div class="sp-card">
            <div class="sp-card-body">
              <label class="br-toggle-row" for="uploadShowMyShares">
                <span class="br-toggle-text">
                  <span class="br-card-title">{{ $t('upload_layout.show_my_shares') }}</span>
                  <span class="br-help">{{ $t('upload_layout.show_my_shares_admin_description') }}</span>
                </span>
                <span class="br-switch">
                  <input
                    type="checkbox"
                    id="uploadShowMyShares"
                    role="switch"
                    v-model="settings.upload_show_my_shares"
                  />
                  <span aria-hidden="true"></span>
                </span>
              </label>
            </div>
          </div>
        </section>

        <!-- Attribution -->
        <section
          v-panel-show="activeTab === 'attribution'"
          id="other-ui-settings"
          role="tabpanel"
          aria-labelledby="sp-tab-attribution"
        >
          <div class="sp-card">
            <div class="sp-card-body">
              <label class="br-toggle-row" for="showPoweredBy">
                <span class="br-toggle-text">
                  <span class="br-card-title">
                    {{ $t('settings.branding.show_powered_by') }}
                  </span>
                  <span class="br-help">{{ $t('settings.branding.show_powered_by_description') }}</span>
                </span>
                <span class="br-switch">
                  <input type="checkbox" id="showPoweredBy" role="switch" v-model="settings.show_powered_by" />
                  <span aria-hidden="true"></span>
                </span>
              </label>
            </div>
          </div>
        </section>
      </div>

      <!-- Live preview of the upload page, built from the values above -->
      <aside class="br-preview" :aria-label="$t('settings.branding.live_preview')">
        <div class="br-preview-head">
          <strong>{{ $t('settings.branding.live_preview') }}</strong>
          <span class="sp-pill accent small">{{ $t('settings.branding.preview_upload_page') }}</span>
        </div>

        <div class="br-browser" aria-hidden="true">
          <div class="br-browser-bar">
            <span class="br-browser-dots"><i></i><i></i><i></i></span>
            <span class="br-browser-tab">
              <img :src="faviconPreview.url" alt="" />
              <span>{{ previewSiteName }}</span>
            </span>
          </div>
          <div
            class="br-stage"
            :class="[`br-stage--${settings.upload_layout || 'left'}`, { 'br-stage--shares': settings.upload_show_my_shares }]"
            :style="previewBackground.video ? null : { backgroundImage: `url('${previewBackground.url}')` }"
          >
            <video
              v-if="previewBackground.video"
              :key="previewBackground.url"
              class="br-stage-video"
              :src="previewBackground.url"
              autoplay
              loop
              muted
              playsinline
            ></video>
            <img
              class="br-stage-logo"
              :src="logoPreview.url"
              alt=""
              :style="{ width: `${Math.round(logoWidthPx * PREVIEW_SCALE)}px` }"
            />
            <div class="br-mini-uploader">
              <span class="br-mini-icon"><Upload /></span>
              <span class="br-mini-line"></span>
              <span class="br-mini-line short"></span>
              <span class="br-mini-button">{{ $t('Add Files') }}</span>
              <span class="br-mini-row"></span>
              <span class="br-mini-row"></span>
            </div>
            <div
              class="br-mini-shares"
              v-if="settings.upload_show_my_shares && settings.upload_layout !== 'center'"
            >
              <span class="br-mini-line"></span>
              <span class="br-mini-row"></span>
              <span class="br-mini-row"></span>
              <span class="br-mini-row"></span>
            </div>
            <div class="br-stage-powered" v-if="settings.show_powered_by">
              {{ $t('Powered by') }} <b>Erugo</b>
            </div>
          </div>
        </div>

        <p class="br-preview-note">
          <Info />
          <span>{{ $t('settings.branding.preview_note') }}</span>
        </p>
        <div class="br-preview-summary">
          <span>{{ $t('settings.branding.preview_theme') }}</span>
          <strong>{{ activeTheme?.name }}</strong>
        </div>
      </aside>
    </div>
    </SettingsLoading>
  </div>
</template>

<style lang="scss" scoped>
// Colours all come from theme variables (see styles/_settings.scss for the rules)
.branding-page {
  container: branding / inline-size;
}

// Two columns: settings on the left, preview on the right
.br-layout {
  display: grid;
  grid-template-columns: minmax(0, 1.15fr) minmax(280px, 1fr);
  gap: 32px;
  align-items: start;
}

.br-settings {
  min-width: 0;
}

// Card contents
.br-card-title {
  display: flex;
  align-items: center;
  gap: 10px;
  margin: 0 0 6px;
  font-size: 16px;
  font-weight: 600;
  line-height: 1.35;
  color: var(--sp-card-text);

  svg {
    width: 18px;
    height: 18px;
    color: var(--sp-accent);
  }
}

.br-help {
  display: block;
  margin: 0 0 18px;
  font-size: 13px;
  font-weight: 400;
  line-height: 1.55;
  color: var(--sp-card-muted);
  white-space: pre-line;
}

.br-help-after {
  margin: 10px 0 0;
}

.br-subtitle {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0 0 12px;
  font-size: 14px;
  font-weight: 600;
  color: var(--sp-card-text);
}

.br-label {
  display: block;
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: var(--sp-card-text);

  small {
    font-weight: 400;
    color: var(--sp-card-muted);
  }
}

.br-field {
  margin-top: 22px;
}

.br-rule {
  height: 1px;
  margin: 22px 0;
  background: var(--sp-card-line);
}

.br-empty {
  margin: 12px 0 0;
  font-size: 13px;
  color: var(--sp-card-muted);
}

.br-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}

.br-hidden-input {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: 0;
  padding: 0;
  border: 0;
  opacity: 0;
  overflow: hidden;
  clip-path: inset(50%);
  pointer-events: none;
}

input.br-number {
  width: 160px;
  max-width: 100%;
  margin: 0;
}

// Background source choice
.br-sources {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
  gap: 12px;
}

.br-source {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 14px 12px;
  border: 1px solid var(--sp-card-line);
  border-radius: 8px;
  cursor: pointer;
  color: var(--sp-card-text);

  input[type='radio'] {
    flex-shrink: 0;
    width: 16px;
    height: 16px;
    margin: 2px 0 0;
    padding: 0;
    accent-color: var(--sp-accent);
    cursor: inherit;
  }

  strong {
    display: block;
    font-size: 13px;
    font-weight: 600;
  }

  small {
    display: block;
    margin-top: 3px;
    font-size: 12px;
    line-height: 1.45;
    color: var(--sp-card-muted);
  }

  &:hover {
    background: var(--sp-card-hover);
  }

  &.selected {
    border-color: var(--sp-accent);
    background: var(--sp-accent-soft);
  }

  &.disabled {
    opacity: 0.6;
    cursor: not-allowed;
  }

  &:focus-within {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}

// Background upload and gallery
.br-dropzone {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 6px;
  padding: 24px 16px;
  border: 1px dashed var(--sp-accent-line);
  border-radius: 10px;
  background: var(--sp-accent-soft);
  text-align: center;
  cursor: pointer;
  transition: border-color 150ms ease;

  svg {
    width: 24px;
    height: 24px;
    margin-bottom: 2px;
    color: var(--sp-accent);
  }

  strong {
    font-size: 13px;
    font-weight: 600;
    color: var(--sp-accent);
  }

  span {
    font-size: 12px;
    color: var(--sp-card-muted);
  }

  &:hover,
  &.dragging {
    border-color: var(--sp-accent);
  }

  &:focus-within {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}

.br-gallery {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
  gap: 10px;
  margin: 14px 0 0;
  padding: 0;
  list-style: none;
}

.br-thumb {
  position: relative;
  min-width: 0;
  border: 1px solid var(--sp-card-line);
  border-radius: 8px;
  overflow: hidden;

  img {
    display: block;
    width: 100%;
    aspect-ratio: 16 / 10;
    object-fit: cover;
  }
}

.br-thumb-name {
  display: block;
  padding: 6px 8px;
  font-size: 11px;
  color: var(--sp-card-muted);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.br-thumb-delete {
  all: unset;
  box-sizing: border-box;
  position: absolute;
  top: 6px;
  right: 6px;
  display: inline-grid;
  place-items: center;
  width: 26px;
  height: 26px;
  border-radius: 50%;
  cursor: pointer;
  background: var(--panel-section-background-color);
  color: var(--panel-section-text-color);
  box-shadow: 0 1px 4px rgba(0, 0, 0, 0.2);

  svg {
    width: 14px;
    height: 14px;
  }

  &:hover {
    color: var(--color-danger);
  }

  &:focus-visible {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}

.br-interval {
  max-width: 260px;
  margin-bottom: 0;
}

// Logo and favicon
.br-logo-tile {
  display: grid;
  place-items: center;
  min-height: 130px;
  padding: 20px;
  border: 1px solid var(--sp-card-line);
  border-radius: 10px;
  background: repeating-conic-gradient(
      color-mix(in srgb, var(--panel-section-text-color) 7%, transparent) 0% 25%,
      transparent 0% 50%
    )
    50% / 16px 16px;
  overflow: hidden;

  img {
    display: block;
    max-width: 100%;
    max-height: 160px;
    height: auto;
    object-fit: contain;
  }
}

.br-file-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px 14px;
  margin-top: 14px;
}

.br-file-name {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  max-width: 100%;
  font-size: 12px;
  color: var(--sp-card-muted);

  > span:first-child {
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }
}

.br-favicon-bar {
  padding: 10px 10px 0;
  border: 1px solid var(--sp-card-line);
  border-bottom: 0;
  border-radius: 10px 10px 0 0;
  background: color-mix(in srgb, var(--panel-section-text-color) 6%, transparent);
}

.br-favicon-tab {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 260px;
  max-width: 100%;
  padding: 10px 12px;
  border-radius: 8px 8px 0 0;
  background: var(--input-background-color);
  color: var(--input-text-color);
  font-size: 12px;

  img {
    width: 16px;
    height: 16px;
    object-fit: contain;
    flex-shrink: 0;
  }

  span {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }

  svg {
    width: 12px;
    height: 12px;
    opacity: 0.6;
  }
}

// Themes
.br-theme-group + .br-theme-group {
  margin-top: 20px;
}

.br-group-label {
  margin: 0 0 10px;
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 1px;
  text-transform: uppercase;
  color: var(--sp-card-muted);
}

.br-theme-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(130px, 1fr));
  gap: 12px;
}

.br-theme-card {
  all: unset;
  box-sizing: border-box;
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-width: 0;
  padding: 7px;
  border: 1px solid var(--sp-card-line);
  border-radius: 10px;
  cursor: pointer;
  color: var(--sp-card-text);

  &:hover {
    border-color: var(--sp-accent-line);
  }

  &.selected {
    border-color: var(--sp-accent);
    box-shadow: 0 0 0 1px var(--sp-accent);
  }

  &:focus-visible {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}

.br-swatch {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 76px;
  border-radius: 6px;
  overflow: hidden;
}

.br-swatch-card {
  display: flex;
  flex-direction: column;
  gap: 5px;
  width: 72%;
  padding: 8px;
  border-radius: 5px;
}

.br-swatch-button {
  height: 10px;
  border-radius: 3px;
}

.br-swatch-line {
  width: 80%;
  height: 4px;
  border-radius: 2px;
  background: color-mix(in srgb, currentColor 35%, transparent);

  &.short {
    width: 55%;
  }
}

.br-theme-caption {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  min-width: 0;
  padding: 0 2px 2px;
  font-size: 12px;

  strong {
    min-width: 0;
    font-weight: 600;
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }
}

.br-notice {
  margin-bottom: 18px;
  font-size: 13px;
  color: var(--sp-card-text);
}

.br-install-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 6px 16px;
  margin-bottom: 8px;

  input[type='text'] {
    margin-bottom: 10px;
  }
}

// Attribution toggle
.br-toggle-row {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 20px;
  cursor: pointer;

  .br-help {
    margin: 0;
  }
}

.br-toggle-text {
  min-width: 0;
}

.br-switch {
  position: relative;
  flex-shrink: 0;
  width: 40px;
  height: 24px;
  margin-top: 2px;

  input {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    margin: 0;
    opacity: 0;
    cursor: pointer;
  }

  > span {
    position: absolute;
    inset: 0;
    border-radius: 12px;
    pointer-events: none;
    background: color-mix(in srgb, var(--panel-section-text-color) 25%, transparent);
    transition: background 150ms ease;

    &::after {
      content: '';
      position: absolute;
      top: 3px;
      left: 3px;
      width: 18px;
      height: 18px;
      border-radius: 50%;
      background: var(--panel-section-background-color);
      box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25);
      transition: transform 150ms ease;
    }
  }

  input:checked + span {
    background: var(--checkbox-checked-background-color);

    &::after {
      transform: translateX(16px);
      background: var(--checkbox-checked-check-color);
    }
  }

  input:focus-visible + span {
    outline: 2px solid var(--sp-focus);
    outline-offset: 2px;
  }
}

// Live preview
.br-preview {
  position: sticky;
  // Clear of the tab bar when that's stuck to the top
  top: calc(var(--sp-tabs-stick-space) + var(--sp-tabs-height) + 20px);
  min-width: 0;
}

.br-preview-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 12px;

  strong {
    font-size: 13px;
    font-weight: 600;
    color: var(--sp-text);
  }
}

.br-browser {
  border: 1px solid var(--sp-line);
  border-radius: var(--sp-radius);
  overflow: hidden;
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.06);
}

.br-browser-bar {
  display: flex;
  align-items: flex-end;
  gap: 12px;
  padding: 7px 10px 0;
  background: var(--panel-section-background-color);
  color: var(--panel-section-text-color);
  border-bottom: 1px solid var(--sp-card-line);
}

.br-browser-dots {
  display: flex;
  gap: 5px;
  align-self: center;
  padding-bottom: 7px;

  i {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: color-mix(in srgb, var(--panel-section-text-color) 22%, transparent);
  }
}

.br-browser-tab {
  display: flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  max-width: 170px;
  padding: 6px 10px;
  border-radius: 6px 6px 0 0;
  background: var(--input-background-color);
  color: var(--input-text-color);
  font-size: 11px;

  img {
    width: 13px;
    height: 13px;
    object-fit: contain;
    flex-shrink: 0;
  }

  span {
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
  }
}

.br-stage {
  position: relative;
  display: flex;
  flex-direction: column;
  min-height: 300px;
  aspect-ratio: 4 / 3;
  padding: 14px;
  overflow: hidden;
  background-size: cover;
  background-position: center;
}

.br-stage-video {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.br-stage-logo {
  position: relative;
  display: block;
  max-width: 60%;
  height: auto;
}

.br-mini-uploader {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 7px;
  width: min(62%, 220px);
  margin: auto;
  padding: 14px;
  border-radius: 10px;
  background: var(--uploader-background-color);
  color: var(--uploader-text-color);
  backdrop-filter: blur(8px);
  box-shadow: 0 8px 24px rgba(0, 0, 0, 0.12);
}

.br-mini-icon {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  margin-bottom: 2px;
  border-radius: 50%;
  border: 1px solid color-mix(in srgb, currentColor 35%, transparent);

  svg {
    width: 14px;
    height: 14px;
  }
}

.br-mini-line {
  width: 70%;
  height: 5px;
  border-radius: 3px;
  background: color-mix(in srgb, currentColor 40%, transparent);

  &.short {
    width: 45%;
    opacity: 0.7;
  }
}

.br-mini-button {
  width: 100%;
  margin-top: 4px;
  padding: 6px 4px;
  border-radius: 5px;
  background: var(--primary-button-background-color);
  color: var(--primary-button-text-color);
  font-size: 10px;
  font-weight: 600;
  text-align: center;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.br-mini-row {
  width: 100%;
  height: 16px;
  border-radius: 4px;
  background: var(--uploader-item-background-color);
}

// The preview follows the layout picked in the Layout tab
.br-stage--left .br-mini-uploader {
  margin: 10px auto auto 0;
}

.br-stage--right {
  .br-stage-logo {
    align-self: flex-end;
  }

  .br-mini-uploader {
    margin: 10px 0 auto auto;
  }

  .br-stage-powered {
    align-self: flex-start;
  }
}

.br-stage--center .br-stage-logo {
  align-self: center;
}

.br-stage--docked_left,
.br-stage--docked_right {
  .br-mini-uploader {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 36%;
    margin: 0;
    border-radius: 0;
    justify-content: flex-start;
    padding-top: 22px;
  }

  // The panel is out of the flow now, so keep the badge at the bottom
  .br-stage-powered {
    margin-top: auto;
  }
}

.br-stage--docked_left {
  .br-stage-logo {
    align-self: flex-end;
  }

  .br-mini-uploader {
    left: 0;
  }
}

.br-stage--docked_right {
  .br-mini-uploader {
    right: 0;
  }

  .br-stage-powered {
    align-self: flex-start;
  }
}

// My Shares, in the space the panel leaves
.br-mini-shares {
  position: absolute;
  top: 26%;
  width: 46%;
  display: flex;
  flex-direction: column;
  gap: 5px;
  padding: 10px;
  border-radius: 8px;
  background: var(--uploader-background-color);
  color: var(--uploader-text-color);
  backdrop-filter: blur(8px);

  .br-mini-line {
    width: 40%;
    margin-bottom: 2px;
  }

  .br-mini-row {
    height: 12px;
  }
}

.br-stage--left .br-mini-shares,
.br-stage--docked_left .br-mini-shares {
  right: 14px;
}

.br-stage--right .br-mini-shares,
.br-stage--docked_right .br-mini-shares {
  left: 14px;
}

.br-stage--left.br-stage--shares .br-mini-uploader,
.br-stage--right.br-stage--shares .br-mini-uploader {
  width: 40%;
}

.br-stage-powered {
  position: relative;
  align-self: flex-end;
  padding: 3px 8px;
  border-radius: 999px;
  font-size: 10px;
  background: var(--panel-background-color);
  color: var(--panel-text-color);

  b {
    color: var(--link-color);
    font-weight: 600;
  }
}

.br-preview-note {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin: 14px 2px;
  font-size: 12px;
  line-height: 1.55;
  color: var(--sp-muted);

  svg {
    width: 15px;
    height: 15px;
    margin-top: 2px;
  }
}

.br-preview-summary {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  padding: 12px 2px 0;
  border-top: 1px solid var(--sp-line);
  font-size: 12px;
  color: var(--sp-muted);

  strong {
    font-weight: 600;
    color: var(--sp-text);
    text-align: right;
  }
}

// One column when the content area is narrow (about 1050px of window with the sidebar)
@container branding (max-width: 760px) {
  .br-layout {
    grid-template-columns: minmax(0, 1fr);
    gap: 28px;
  }

  .br-preview {
    position: static;
    max-width: 520px;
  }
}

@container branding (max-width: 480px) {
  .br-stage {
    min-height: 240px;
  }

  .br-interval {
    max-width: none;
  }
}
</style>
