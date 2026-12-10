<script setup>
import { ref, onMounted, defineExpose, inject, computed, nextTick, watch } from 'vue'
import {
  Settings,
  Tag,
  Share2,
  Send,
  AtSign,
  Fingerprint,
  MessageCircleQuestion,
  ShieldCheck,
  ShieldBan,
  Eye,
  EyeOff,
  Plus,
  Trash,
  ExternalLink,
  Database,
  Download,
  Loader2,
  Key,
  AlertTriangle,
  CircleAlert,
  ArrowUpRight
} from 'lucide-vue-next'
import {
  getSettingsByGroup,
  saveSettingsById,
  getAuthProviders,
  bulkUpdateAuthProviders,
  getAvailableProviderTypes,
  deleteAuthProvider,
  getCallbackUrl,
  getBackups,
  createBackup,
  downloadBackup,
  deleteBackup,
  getProxyStatus,
  getLicenceStatus,
  refreshLicence,
  sendTestEmail
} from '../../api'
import HelpTip from '../helpTip.vue'

import { useToast } from 'vue-toastification'
import { sanitizeSvg } from '../../lib/sanitize'
import { mapSettings } from '../../utils'
import { notifySettingsChanged } from '../../composables/useSetting'
import { useConfirmDialog } from '../../composables/useConfirmDialog'

import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'
import SectionTabs from './SectionTabs.vue'
import { vPanelShow } from './panelShow'
import { useSectionTabs } from '../../composables/useSectionTabs'

const { t } = useTranslate()

const showHelpTip = inject('showHelpTip')
const activateNewProviderForm = ref(false)
const newProviderType = ref(null)
const availableProviderTypes = ref([])
const toast = useToast()
const confirmDialog = useConfirmDialog()
const onLocalhost = ref(false)
const proxyStatus = ref(null)

const settings = ref({
  application_name: '',
  application_url: '',
  login_message: '',
  default_expiry_time: '',
  max_expiry_time: '',
  max_share_size: '',
  max_share_size_unit: '',
  allow_file_replacement: '1',
  upload_parallel_connections: '4',
  clean_files_after_days: '',
  share_url_mode: 'haiku',
  share_url_pattern: '******',
  emails_share_downloaded_enabled: '',
  smtp_host: '',
  smtp_port: '',
  smtp_encryption: 'tls',
  smtp_username: '',
  smtp_password: '',
  smtp_sender_name: '',
  smtp_sender_address: '',
  mail_transport: 'smtp',
  mail_graph_tenant_id: '',
  mail_graph_client_id: '',
  mail_graph_client_secret: '',
  mail_graph_sender: '',
  login_page_mode: 'all',
  self_registration_enabled: false,
  self_registration_allow_any_domain: true,
  self_registration_allowed_domains: '',
  mfa_required_for: 'none',
  passkey_login_enabled: false,
  trusted_proxies: '',
  licence: ''
})

// Pattern presets for share URL generation
const patternPresets = [
  { id: 'shortcode', name: 'Shortcode (6 chars)', pattern: '******' },
  { id: 'random16', name: 'Random (16 chars)', pattern: '****************' },
  { id: 'uuid', name: 'UUID-style', pattern: 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX' },
  { id: 'hex8', name: 'Hex (8 chars)', pattern: 'XXXXXXXX' },
  { id: 'custom', name: 'Custom', pattern: '' }
]

const selectedPreset = ref('shortcode')
const patternPreview = ref('')

// Generate a preview of the pattern
const generatePatternPreview = () => {
  const pattern = settings.value.share_url_pattern
  if (!pattern) {
    patternPreview.value = ''
    return
  }
  
  // Client-side pattern preview generation
  let result = ''
  const length = pattern.length
  let i = 0
  
  const DIGITS = '0123456789'
  const UPPERCASE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
  const LOWERCASE = 'abcdefghijklmnopqrstuvwxyz'
  const HEX = '0123456789ABCDEF'
  const ALPHANUMERIC = DIGITS + UPPERCASE + LOWERCASE
  
  const randomChar = (charset) => charset[Math.floor(Math.random() * charset.length)]
  
  const expandRange = (start, end) => {
    const chars = []
    const startCode = start.charCodeAt(0)
    const endCode = end.charCodeAt(0)
    const [from, to] = startCode <= endCode ? [startCode, endCode] : [endCode, startCode]
    for (let c = from; c <= to; c++) {
      chars.push(String.fromCharCode(c))
    }
    return chars
  }
  
  const expandCharClass = (content) => {
    const chars = []
    let j = 0
    while (j < content.length) {
      const ch = content[j]
      if (ch === '\\' && j + 1 < content.length) {
        chars.push(content[j + 1])
        j += 2
        continue
      }
      if (j + 2 < content.length && content[j + 1] === '-') {
        const rangeChars = expandRange(ch, content[j + 2])
        chars.push(...rangeChars)
        j += 3
        continue
      }
      chars.push(ch)
      j++
    }
    return [...new Set(chars)]
  }
  
  while (i < length) {
    const char = pattern[i]
    
    // Handle escape sequences
    if (char === '\\' && i + 1 < length) {
      const nextChar = pattern[i + 1]
      if (['#', 'A', 'a', '*', 'X', '\\'].includes(nextChar)) {
        result += nextChar
        i += 2
        continue
      }
      result += char
      i++
      continue
    }
    
    // Handle character classes [...]
    if (char === '[') {
      const closePos = pattern.indexOf(']', i + 1)
      if (closePos !== -1) {
        const classContent = pattern.substring(i + 1, closePos)
        const chars = expandCharClass(classContent)
        if (chars.length > 0) {
          result += randomChar(chars.join(''))
        }
        i = closePos + 1
        continue
      }
      result += char
      i++
      continue
    }
    
    // Handle special tokens
    if (char === '#') {
      result += randomChar(DIGITS)
      i++
      continue
    }
    if (char === 'A') {
      result += randomChar(UPPERCASE)
      i++
      continue
    }
    if (char === 'a') {
      result += randomChar(LOWERCASE)
      i++
      continue
    }
    if (char === '*') {
      result += randomChar(ALPHANUMERIC)
      i++
      continue
    }
    if (char === 'X') {
      result += randomChar(HEX)
      i++
      continue
    }
    
    // Literal character
    result += char
    i++
  }
  
  patternPreview.value = result
}

// Watch for pattern changes to update preview
watch(() => settings.value.share_url_pattern, () => {
  generatePatternPreview()
  // Update selected preset to 'custom' if pattern doesn't match any preset
  const matchingPreset = patternPresets.find(p => p.pattern === settings.value.share_url_pattern)
  if (matchingPreset) {
    selectedPreset.value = matchingPreset.id
  } else {
    selectedPreset.value = 'custom'
  }
})

// Handle preset selection
const handlePresetChange = () => {
  const preset = patternPresets.find(p => p.id === selectedPreset.value)
  if (preset && preset.pattern) {
    settings.value.share_url_pattern = preset.pattern
  }
  generatePatternPreview()
}

const settingsLoaded = ref(false)
const saving = ref(false)
const authProviders = ref([])

// Backup state
const backups = ref([])
const backupsLoading = ref(false)
const backupCreating = ref(false)
const backupDownloading = ref(null)
const backupDeleting = ref(null)

const emit = defineEmits(['navItemClicked'])

const sectionTabs = computed(() => [
  { key: 'general', icon: Settings, label: t.value('settings.system.general') },
  { key: 'shares', icon: Share2, label: t.value('settings.system.shares') },
  { key: 'emails', icon: Send, label: t.value('settings.system.emails') },
  { key: 'smtp', icon: AtSign, label: t.value('settings.system.smtp') },
  { key: 'auth', icon: Fingerprint, label: t.value('settings.system.auth') },
  { key: 'backups', icon: Database, label: t.value('settings.system.backups.title') },
  { key: 'licence', icon: Key, label: t.value('settings.system.licence.title') }
])
const { activeSection, selectSection } = useSectionTabs('system', sectionTabs)

onMounted(async () => {
  await loadSettings()
  await loadAuthProviders()
  await loadBackups()
  await loadProxyStatus()
  await loadLicenceStatus()
  onLocalhost.value = window.location.hostname === 'localhost'
})

// How the last licence fetch from erugo.app went. The key itself never comes
// down: it is a secret setting, handled like the SMTP password.
const licenceStatus = ref(null)
const checkingLicence = ref(false)

const loadLicenceStatus = async () => {
  try {
    licenceStatus.value = await getLicenceStatus()
  } catch (error) {
    console.error(error)
  }
}

const checkLicenceNow = async () => {
  checkingLicence.value = true
  try {
    licenceStatus.value = await refreshLicence()
  } catch (error) {
    toast.error(t.value('settings.system.licence.check_failed'))
    console.error(error)
  } finally {
    checkingLicence.value = false
  }
}

const licenceDate = (value) => {
  return value ? new Date(value).toLocaleDateString(undefined, { dateStyle: 'long' }) : ''
}

const licenceDateTime = (value) => {
  return value ? new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : ''
}

const licenceKeyInput = ref('')
const editingLicenceKey = ref(false)
const savingLicence = ref(false)

const cancelLicenceKey = () => {
  editingLicenceKey.value = false
  licenceKeyInput.value = ''
}

// The licence card saves by itself, apart from the page's Save button: the
// server tries a new key against erugo.app straight away and the card then
// shows how that went.
const saveLicenceKey = async () => {
  const value = licenceKeyInput.value.trim()
  if (!value) return

  savingLicence.value = true
  try {
    await saveSettingsById({}, [{ key: 'licence_key', value }])
    await loadLicenceStatus()
    cancelLicenceKey()
  } catch (error) {
    toast.error(t.value('settings.failedToSaveSettings'))
    console.error(error)
  } finally {
    savingLicence.value = false
  }
}

const removeLicence = async () => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.system.licence.remove'),
    message: t.value('settings.system.licence.remove_confirmation'),
    okText: t.value('settings.system.licence.remove'),
    cancelText: t.value('settings.system.licence.cancel')
  })
  if (!confirmed) return

  try {
    await saveSettingsById({}, [{ key: 'licence_key', value: '', clear: true }])
    await loadLicenceStatus()
    cancelLicenceKey()
  } catch (error) {
    toast.error(t.value('settings.failedToSaveSettings'))
    console.error(error)
  }
}

// The badge at the top of the licence card and, when something needs the
// admin's attention, the box under it.
const licenceView = computed(() => {
  const status = licenceStatus.value
  if (!status) return null

  const say = (key) => t.value('settings.system.licence.' + key)

  if (status.mode === 'none') {
    return { tone: 'neutral', badge: say('badge_none'), alert: null }
  }

  if (status.mode === 'manual') {
    return {
      tone: 'neutral',
      badge: say('badge_manual'),
      alert: { kind: 'manual', title: say('manual_title'), text: say('manual') }
    }
  }

  // erugo.app turned the key down, as opposed to not being reachable.
  if (['invalid_key', 'revoked', 'lapsed'].includes(status.error)) {
    return {
      tone: 'error',
      badge: say('badge_action'),
      alert: {
        kind: status.error,
        title: say('title_' + status.error),
        text: status.message || say('refused'),
        account: say('open_account')
      }
    }
  }

  if (status.has_licence && status.domain_matches === false) {
    return {
      tone: 'error',
      badge: say('badge_action'),
      alert: {
        kind: 'wrong_domain',
        title: say('wrong_domain_title'),
        text: say('wrong_domain'),
        hint: say('wrong_domain_hint'),
        account: say('update_domain')
      }
    }
  }

  if (status.error) {
    return {
      tone: 'warning',
      badge: say('badge_check_failed'),
      alert: {
        kind: status.error,
        title: say(status.error === 'unreachable' ? 'title_unreachable' : 'title_unavailable'),
        text: say(status.has_licence ? 'retrying_kept' : 'retrying')
      }
    }
  }

  return status.has_licence
    ? { tone: 'ok', badge: say('badge_active'), alert: null }
    : { tone: 'neutral', badge: say('badge_none'), alert: null }
})

const licenceDetails = computed(() => {
  const status = licenceStatus.value
  if (!status || status.mode !== 'key') return []

  const say = (key) => t.value('settings.system.licence.' + key)
  const rows = []

  // A wrong domain is shown in the box above, next to this server's own.
  if (status.domain && status.domain_matches !== false) {
    rows.push({ label: say('row_domain'), value: status.domain })
  }
  if (status.has_licence && status.expires_at) {
    rows.push({ label: say('row_expires'), value: licenceDate(status.expires_at), note: say('expires_note') })
  }
  if (status.has_licence && status.paid_until) {
    rows.push({ label: say('row_paid_until'), value: licenceDate(status.paid_until) })
  }
  if (status.checked_at) {
    rows.push({ label: say('row_checked'), value: licenceDateTime(status.checked_at) })
  }

  return rows
})

const loadProxyStatus = async () => {
  try {
    proxyStatus.value = await getProxyStatus()
  } catch (error) {
    console.error(error)
  }
}

const trustDetectedProxy = () => {
  const peer = proxyStatus.value?.observed_peer
  if (!peer) {
    return
  }

  const existing = (settings.value.trusted_proxies || '')
    .split(',')
    .map((entry) => entry.trim())
    .filter((entry) => entry.length)

  if (!existing.includes(peer)) {
    existing.push(peer)
  }

  settings.value.trusted_proxies = existing.join(',')
}

// The "Send test email" button. It uses the saved settings, so it says
// nothing about changes that haven't been saved yet.
const testEmail = ref({ sending: false, ok: null, summary: '', detail: '' })

const handleSendTestEmail = async () => {
  testEmail.value = { sending: true, ok: null, summary: '', detail: '' }
  try {
    const data = await sendTestEmail()
    const summary = t.value('settings.system.mail_test.sent', { email: data.to })
    testEmail.value = { sending: false, ok: true, summary, detail: '' }
    toast.success(summary)
  } catch (error) {
    const key = error.code ? 'settings.system.mail_test.errors.' + error.code : null
    const translated = key ? t.value(key) : ''
    const summary = translated && translated !== key ? translated : t.value('settings.system.mail_test.failed')
    testEmail.value = { sending: false, ok: false, summary, detail: error.message || '' }
    toast.error(summary)
  }
}

const usesMicrosoftGraph = computed(() => settings.value.mail_transport === 'microsoft_graph')

// Secret settings (the server marks them with is_set) never come down with a
// value. We only send one back if the admin typed a new value or asked to
// clear it. Shape: { smtp_password: { isSet: true, clear: false } }
const secretSettings = ref({})

const loadingSettings = ref(false)
const loadSettings = async () => {
  loadingSettings.value = true
  try {
    // Two independent requests, so a slow server only makes us wait once
    const [systemSettings, uiSettings] = await Promise.all([
      getSettingsByGroup('system.*'),
      getSettingsByGroup('ui.*')
    ])

    secretSettings.value = {}
    for (const setting of [...systemSettings, ...uiSettings]) {
      if ('is_set' in setting) {
        secretSettings.value[setting.key] = { isSet: !!setting.is_set, clear: false }
      }
    }

    settings.value = {
      ...mapSettings(systemSettings),
      ...mapSettings(uiSettings)
    }

    settingsLoaded.value = true
  } catch (error) {
    toast.error(t.value('settings.failedToLoadSettings'))
    console.error(error)
  } finally {
    // If loading failed, settingsLoaded stays false and the outline stays up,
    // so nobody can save a form of blank values over the real settings
    loadingSettings.value = false
  }
}

const loadAuthProviders = async () => {
  try {
    authProviders.value = await getAuthProviders()
    authProviders.value.forEach((authProvider) => {
      Object.keys(authProvider.provider_config).forEach((configKey) => {
        hideSecrets.value[`${authProvider.id}_${configKey}`] = mightBeSecret(configKey)
      })
    })
  } catch (error) {
    console.error(error)
  }
}

// Backup methods
const loadBackups = async () => {
  backupsLoading.value = true
  try {
    const data = await getBackups()
    backups.value = data.backups || []
  } catch (error) {
    console.error('Failed to load backups:', error)
    toast.error(t.value('settings.system.backups.load_failed'))
  } finally {
    backupsLoading.value = false
  }
}

const handleCreateBackup = async () => {
  backupCreating.value = true
  try {
    const data = await createBackup()
    toast.success(t.value('settings.system.backups.create_success'))
    await loadBackups()
  } catch (error) {
    console.error('Failed to create backup:', error)
    toast.error(t.value('settings.system.backups.create_failed'))
  } finally {
    backupCreating.value = false
  }
}

const handleDownloadBackup = async (filename) => {
  backupDownloading.value = filename
  try {
    await downloadBackup(filename)
    toast.success(t.value('settings.system.backups.download_success'))
  } catch (error) {
    console.error('Failed to download backup:', error)
    toast.error(t.value('settings.system.backups.download_failed'))
  } finally {
    backupDownloading.value = null
  }
}

const handleDeleteBackup = async (filename) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.system.backups.delete'),
    message: t.value('settings.system.backups.delete_confirmation'),
    okText: t.value('settings.system.backups.delete'),
    cancelText: t.value('settings.close')
  })

  if (!confirmed) {
    return
  }
  
  backupDeleting.value = filename
  try {
    await deleteBackup(filename)
    toast.success(t.value('settings.system.backups.delete_success'))
    await loadBackups()
  } catch (error) {
    console.error('Failed to delete backup:', error)
    toast.error(t.value('settings.system.backups.delete_failed'))
  } finally {
    backupDeleting.value = null
  }
}

const formatBackupDate = (dateString) => {
  const date = new Date(dateString)
  return new Intl.DateTimeFormat(undefined, {
    dateStyle: 'medium',
    timeStyle: 'short'
  }).format(date)
}

const saveAuthProviders = async () => {
  console.log('saving auth providers')
  saving.value = true
  try {
    await bulkUpdateAuthProviders(authProviders.value)
    saving.value = false
    if (!onLocalhost.value) {
      await loadAuthProviders()
    }
    return true
  } catch (error) {
    saving.value = false
    toast.error(t.value('settings.failedToSaveAuthProviders'))
    console.error(error)
    return false
  }
}

const saveSettings = async () => {
  console.log('saving settings')

  if (!shareSettingsLookOk()) {
    return
  }

  //check if settings.application_url ends with a / and remove it if it does
  if (settings.value.application_url.endsWith('/')) {
    settings.value.application_url = settings.value.application_url.slice(0, -1)
  }

  // Leave secrets out unless the admin typed a new value or asked to clear one.
  const toSave = { ...settings.value }
  const secretUpdates = []
  for (const [key, state] of Object.entries(secretSettings.value)) {
    const typed = toSave[key]
    delete toSave[key]
    if (typed !== undefined && typed !== null && typed !== '') {
      secretUpdates.push({ key, value: typed + '' })
    } else if (state.clear) {
      secretUpdates.push({ key, value: '', clear: true })
    }
  }

  saving.value = true
  try {
    await saveSettingsById(toSave, secretUpdates)

    const providersSaved = await saveAuthProviders()

    saving.value = false
    if (providersSaved) {
      toast.success(t.value('settings.settingsSavedSuccessfully'))
    }
    await loadSettings()
    await loadLicenceStatus()
    
    // Notify other components that settings have changed
    notifySettingsChanged()
  } catch (error) {
    saving.value = false
    // The server says why a save was refused (for example a bad tenant ID
    // or a secret that has to be entered again), so show that too.
    const reason = error?.message && error.message !== 'undefined' ? ' ' + error.message : ''
    toast.error(t.value('settings.failedToSaveSettings') + reason)
    console.error(error)
  }
}

const shareSettingsLookOk = () => {
  return true
}

const handleNavItemClicked = (item) => {
  emit('navItemClicked', item)
}

//define exposed methods
defineExpose({
  saveSettings
})

const mightBeSecret = (key) => {
  return /secret|token|password|key/.test(key)
}

// Placeholder for a secret field that has a value saved on the server.
const secretPlaceholder = (isSet) => {
  return isSet ? t.value('settings.system.secret_saved_placeholder') : ''
}

const toggleClearSecret = (key) => {
  const state = secretSettings.value[key]
  if (!state) return
  state.clear = !state.clear
  if (state.clear) {
    settings.value[key] = ''
  }
}

const hideSecrets = ref({})

const togglePasswordVisibility = (authProvider, configKey) => {
  hideSecrets.value[`${authProvider.id}_${configKey}`] = !hideSecrets.value[`${authProvider.id}_${configKey}`]
}

const newProviderButton = ref(null)

const handleNewProviderButtonClicked = async () => {
  //if the new provider type is not set, show the form
  if (!newProviderType.value) {
    availableProviderTypes.value = await getAvailableProviderTypes()
    activateNewProviderForm.value = true
  } else {
    const uuid = generateUUID()
    const newProvider = {
      name: newProviderType.value.name,
      description: newProviderType.value.description,
      icon: newProviderType.value.icon,
      class: newProviderType.value.class,
      provider_config: newProviderType.value.provider_config,
      uuid: uuid,
      enabled: false,
      editing: true,
      callback_url: await handleGetCallbackUrl(uuid)
    }
    authProviders.value.push(newProvider)
    newProviderType.value = null
    activateNewProviderForm.value = false
    await nextTick()
    handleNavItemClicked('new-provider')
  }
}

const handleGetCallbackUrl = async (uuid) => {
  const callbackUrl = await getCallbackUrl(uuid)
  return callbackUrl
}

const generateUUID = () => {
  //are we in a secure context?
  if (typeof window !== 'undefined' && window.crypto) {
    return window.crypto.randomUUID()
  }
  //fallback to a simple uuid
  return uuidv4()
}

const uuidv4 = () => {
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
    var r = (Math.random() * 16) | 0,
      v = c == 'x' ? r : (r & 0x3) | 0x8
    return v.toString(16)
  })
}

const disableNewProviderButton = computed(() => {
  return activateNewProviderForm.value && !newProviderType.value
})

const handleDeleteAuthProvider = async (id) => {
  if (!confirm(t.value('settings.system.delete_auth_provider_confirmation'))) {
    return
  }

  try {
    await deleteAuthProvider(id)
    toast.success('Auth provider deleted successfully')
    await loadAuthProviders()
  } catch (error) {
    toast.error('Failed to delete auth provider')
    console.error(error)
  }
}
</script>
<template>
  <div class="container-fluid">
    <SectionTabs :model-value="activeSection" :tabs="sectionTabs" @update:model-value="selectSection" />
    <SettingsLoading :ready="settingsLoaded" :loading="loadingSettings" variant="form" :rows="6">
    <div class="sp-sections">
        <div class="row mb-5 sp-section" v-panel-show="activeSection === 'general'" data-section="general" role="tabpanel" id="sp-panel-general" aria-labelledby="sp-tab-general">
          <div class="col-12 col-md-6 pe-0 ps-0 ps-md-3">
            <div class="setting-group" id="general">
              <div class="setting-group-body">
                <div class="setting-group-body-item">
                  <label for="application_name">{{ $t('settings.system.application_name') }}</label>
                  <input type="text" id="application_name" v-model="settings.application_name" />
                </div>

                <div class="setting-group-body-item">
                  <label for="application_url">{{ $t('settings.system.application_url') }}</label>
                  <input type="text" id="application_url" v-model="settings.application_url" />
                </div>

                <div class="setting-group-body-item">
                  <label for="login_message">{{ $t('settings.system.login_message') }}</label>
                  <input
                    type="text"
                    id="login_message"
                    v-model="settings.login_message"
                    placeholder="Login to your account to upload files."
                  />
                </div>

                <div class="setting-group-body-item">
                  <label for="default_language">{{ $t('settings.system.default_language') }}</label>
                  <select id="default_language" v-model="settings.default_language">
                    <!-- English-->
                    <option value="en">{{ t('settings.system.languages.english') }}</option>
                    <!-- German-->
                    <option value="de">{{ t('settings.system.languages.german') }}</option>
                    <!-- French-->
                    <option value="fr">{{ t('settings.system.languages.french') }}</option>
                    <!-- Italian-->
                    <option value="it">{{ t('settings.system.languages.italian') }}</option>
                    <!-- Dutch-->
                    <option value="nl">{{ t('settings.system.languages.dutch') }}</option>
                    <!-- Portuguese-->
                    <option value="pt">{{ t('settings.system.languages.portuguese') }}</option>
                  </select>
                </div>

                <div class="setting-group-body-item mt-3">
                  <div class="checkbox-container">
                    <input type="checkbox" id="show_language_selector" v-model="settings.show_language_selector" />
                    <label for="show_language_selector">{{ $t('settings.system.show_language_selector') }}</label>
                  </div>
                </div>

                <div class="setting-group-body-item">
                  <label for="trusted_proxies">{{ $t('settings.system.trusted_proxies') }}</label>
                  <input
                    type="text"
                    id="trusted_proxies"
                    v-model="settings.trusted_proxies"
                    :placeholder="$t('settings.system.trusted_proxies_placeholder')"
                  />
                  <div class="proxy-warning" v-if="proxyStatus?.untrusted_forwarded_headers">
                    <AlertTriangle />
                    <div>
                      <p>
                        {{
                          t('settings.system.trusted_proxies_untrusted_warning', {
                            peer: proxyStatus.observed_peer
                          })
                        }}
                      </p>
                      <button type="button" @click="trustDetectedProxy">
                        {{
                          t('settings.system.trusted_proxies_trust_detected', {
                            peer: proxyStatus.observed_peer
                          })
                        }}
                      </button>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="d-none d-md-block col ps-0">
            <div class="section-help">
              <h6>{{ $t('settings.system.application_name') }}</h6>
              <p>{{ $t('settings.system.application_name_description') }}</p>

              <h6>{{ $t('settings.system.application_url') }}</h6>
              <p>{{ $t('settings.system.application_url_description') }}</p>

              <h6>{{ $t('settings.system.login_message') }}</h6>
              <p>{{ $t('settings.system.login_message_description') }}</p>

              <h6>{{ $t('settings.system.default_language') }}</h6>
              <p>{{ $t('settings.system.default_language_description') }}</p>

              <h6>{{ $t('settings.system.show_language_selector') }}</h6>
              <p>{{ $t('settings.system.show_language_selector_description') }}</p>

              <h6>{{ $t('settings.system.trusted_proxies') }}</h6>
              <p>{{ $t('settings.system.trusted_proxies_description') }}</p>
            </div>
          </div>
        </div>

        <div class="row mb-5 sp-section" v-panel-show="activeSection === 'shares'" data-section="shares" role="tabpanel" id="sp-panel-shares" aria-labelledby="sp-tab-shares">
          <div class="col-12 col-md-6 pe-0 ps-0 ps-md-3">
            <div class="setting-group" id="shares">
              <div class="setting-group-body">
                <div class="setting-group-body-item">
                  <label for="default_expiry_time">
                    {{ $t('settings.system.default_expiry_time') }}
                    <small>({{ $t('settings.system.days') }})</small>
                  </label>
                  <input type="number" id="default_expiry_time" v-model="settings.default_expiry_time" placeholder="7" />
                </div>
                <div class="setting-group-body-item">
                  <label for="max_expiry_time">
                    {{ $t('settings.system.max_expiry_time') }}
                    <small>({{ $t('settings.system.days') }})</small>
                  </label>
                  <input type="number" id="max_expiry_time" v-model="settings.max_expiry_time" placeholder="∞" />
                </div>
                <div class="setting-group-body-item">
                  <div class="row">
                    <div class="col pe-0">
                      <label for="max_share_size">{{ $t('settings.system.max_share_size') }}</label>
                      <input type="number" id="max_share_size" v-model="settings.max_share_size" />
                    </div>
                    <div class="col-auto ps-1">
                      <label for="max_share_size_unit">&nbsp;</label>
                      <select
                        name="max_share_size_unit"
                        id="max_share_size_unit"
                        v-model="settings.max_share_size_unit"
                      >
                        <option value="MB">MB</option>
                        <option value="GB">GB</option>
                      </select>
                    </div>
                  </div>
                </div>
                <div class="setting-group-body-item">
                  <label for="clean_files_after_days">
                    {{ $t('settings.system.clean_files_after') }}
                    <small>({{ $t('settings.system.days') }})</small>
                  </label>
                  <input
                    type="number"
                    id="clean_files_after_days"
                    v-model="settings.clean_files_after_days"
                    placeholder="30"
                  />
                </div>
                <div class="setting-group-body-item">
                  <label for="upload_parallel_connections">{{ $t('settings.system.upload_parallel_connections') }}</label>
                  <input
                    type="number"
                    id="upload_parallel_connections"
                    v-model="settings.upload_parallel_connections"
                    min="1"
                    max="8"
                    placeholder="4"
                  />
                </div>
                <h6 id="file_replacement" class="mt-3 mb-3">{{ $t('settings.system.file_replacement') }}</h6>
                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input type="checkbox" id="allow_file_replacement_checkbox" :checked="settings.allow_file_replacement == '1'" @change="settings.allow_file_replacement = $event.target.checked ? '1' : '0'" />
                    <label for="allow_file_replacement_checkbox">{{ $t('settings.system.allow_file_replacement') }}</label>
                  </div>
                </div>
                <h6 id="reverse_shares" class="mt-3 mb-3">{{ $t('settings.system.reverse_shares') }}</h6>
                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input type="checkbox" id="allow_reverse_shares" v-model="settings.allow_reverse_shares" />
                    <label for="allow_reverse_shares">{{ $t('settings.system.allow_reverse_shares') }}</label>
                  </div>
                </div>

                <h6 id="share_url_generation" class="mt-3 mb-3">{{ $t('settings.system.share_url_generation') }}</h6>
                <div class="setting-group-body-item">
                  <label for="share_url_mode">{{ $t('settings.system.share_url_mode') }}</label>
                  <select id="share_url_mode" v-model="settings.share_url_mode">
                    <option value="haiku">{{ $t('settings.system.share_url_mode_haiku') }}</option>
                    <option value="pattern">{{ $t('settings.system.share_url_mode_pattern') }}</option>
                  </select>
                </div>

                <div v-if="settings.share_url_mode === 'pattern'" class="pattern-url-settings">
                  <div class="setting-group-body-item">
                    <label for="share_url_preset">{{ $t('settings.system.share_url_preset') }}</label>
                    <select id="share_url_preset" v-model="selectedPreset" @change="handlePresetChange">
                      <option v-for="preset in patternPresets" :key="preset.id" :value="preset.id">
                        {{ preset.name }}
                      </option>
                    </select>
                  </div>
                  <div class="setting-group-body-item">
                    <label for="share_url_pattern">{{ $t('settings.system.share_url_pattern') }}</label>
                    <input
                      type="text"
                      id="share_url_pattern"
                      v-model="settings.share_url_pattern"
                      :placeholder="$t('settings.system.share_url_pattern_placeholder')"
                    />
                  </div>
                  <div class="setting-group-body-item pattern-preview" v-if="settings.share_url_pattern">
                    <label>{{ $t('settings.system.share_url_pattern_preview') }}</label>
                    <div class="preview-box">
                      <code>{{ patternPreview }}</code>
                      <button type="button" class="refresh-preview" @click="generatePatternPreview">
                        ↻
                      </button>
                    </div>
                  </div>
                </div>

              </div>
            </div>
          </div>
          <div class="d-none d-md-block col ps-0">
            <div class="section-help">
              <h6>{{ $t('settings.system.max_expiry_time') }}</h6>
              <p>{{ $t('settings.system.max_expiry_time_description') }}</p>
              <h6>{{ $t('settings.system.max_share_size') }}</h6>
              <p>{{ $t('settings.system.max_share_size_description') }}</p>
              <h6>{{ $t('settings.system.clean_files_after') }}</h6>
              <p>{{ $t('settings.system.clean_files_after_description') }}</p>
              <h6>{{ $t('settings.system.upload_parallel_connections') }}</h6>
              <p>{{ $t('settings.system.upload_parallel_connections_description') }}</p>
              <h6>{{ $t('settings.system.allow_file_replacement') }}</h6>
              <p>{{ $t('settings.system.allow_file_replacement_description') }}</p>
              <h6>{{ $t('settings.system.allow_reverse_shares') }}</h6>
              <p>{{ $t('settings.system.allow_reverse_shares_description') }}</p>
              <h6>{{ $t('settings.system.share_url_mode') }}</h6>
              <p>{{ $t('settings.system.share_url_mode_description') }}</p>
              <div v-if="settings.share_url_mode === 'pattern'">
                <h6>{{ $t('settings.system.share_url_pattern') }}</h6>
                <p>{{ $t('settings.system.share_url_pattern_description') }}</p>
                <div class="pattern-syntax-help">
                  <h6>{{ $t('settings.system.share_url_pattern_syntax') }}</h6>
                  <ul class="syntax-list">
                    <li><code>#</code> {{ $t('settings.system.pattern_token_digit') }}</li>
                    <li><code>A</code> {{ $t('settings.system.pattern_token_uppercase') }}</li>
                    <li><code>a</code> {{ $t('settings.system.pattern_token_lowercase') }}</li>
                    <li><code>*</code> {{ $t('settings.system.pattern_token_alphanumeric') }}</li>
                    <li><code>X</code> {{ $t('settings.system.pattern_token_hex') }}</li>
                    <li><code>[A-Z]</code> {{ $t('settings.system.pattern_token_range') }}</li>
                    <li><code>\#</code> {{ $t('settings.system.pattern_token_escape') }}</li>
                  </ul>
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="row mb-5 sp-section" v-panel-show="activeSection === 'emails'" data-section="emails" role="tabpanel" id="sp-panel-emails" aria-labelledby="sp-tab-emails">
          <div class="col-12 col-md-6 pe-0 ps-0 ps-md-3">
            <div class="setting-group" id="emails">
              <div class="setting-group-body">
                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input
                      type="checkbox"
                      id="emails_share_downloaded_enabled"
                      v-model="settings.emails_share_downloaded_enabled"
                    />
                    <label for="emails_share_downloaded_enabled">
                      {{ $t('settings.system.enable_share_downloaded_emails') }}
                    </label>
                  </div>
                </div>

                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input
                      type="checkbox"
                      id="emails_share_expiry_warning_enabled"
                      v-model="settings.emails_share_expiry_warning_enabled"
                    />
                    <label for="emails_share_expiry_warning_enabled">
                      {{ $t('settings.system.enable_share_expiry_warning_emails') }}
                    </label>
                  </div>
                </div>

                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input
                      type="checkbox"
                      id="emails_share_expired_warning_enabled"
                      v-model="settings.emails_share_expired_warning_enabled"
                    />
                    <label for="emails_share_expired_warning_enabled">
                      {{ $t('settings.system.enable_share_expired_warning_emails') }}
                    </label>
                  </div>
                </div>

                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input
                      type="checkbox"
                      id="emails_share_deletion_warning_enabled"
                      v-model="settings.emails_share_deletion_warning_enabled"
                    />
                    <label for="emails_share_deletion_warning_enabled">
                      {{ $t('settings.system.enable_share_deletion_warning_emails') }}
                    </label>
                  </div>
                </div>

                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input
                      type="checkbox"
                      id="emails_share_deleted_enabled"
                      v-model="settings.emails_share_deleted_enabled"
                    />
                    <label for="emails_share_deleted_enabled">
                      {{ $t('settings.system.enable_share_deleted_emails') }}
                    </label>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="d-none d-md-block col ps-0">
            <div class="section-help">
              <h6>{{ $t('settings.system.enable_share_downloaded_emails') }}</h6>
              <p>{{ $t('settings.system.share_downloaded_emails_description') }}</p>

              <h6>{{ $t('settings.system.enable_share_expiry_warning_emails') }}</h6>
              <p>{{ $t('settings.system.share_expiry_warning_emails_description') }}</p>

              <h6>{{ $t('settings.system.enable_share_expired_warning_emails') }}</h6>
              <p>{{ $t('settings.system.share_expired_warning_emails_description') }}</p>

              <h6>{{ $t('settings.system.enable_share_deletion_warning_emails') }}</h6>
              <p>{{ $t('settings.system.share_deletion_warning_emails_description') }}</p>

              <h6>{{ $t('settings.system.enable_share_deleted_emails') }}</h6>
              <p>{{ $t('settings.system.share_deleted_emails_description') }}</p>
            </div>
          </div>
        </div>

        <div class="row mb-5 sp-section" v-panel-show="activeSection === 'smtp'" data-section="smtp" role="tabpanel" id="sp-panel-smtp" aria-labelledby="sp-tab-smtp">
          <div class="col-12 col-md-6 pe-0 ps-0 ps-md-3">
            <div class="setting-group" id="smtp">
              <div class="setting-group-body">
                <!-- Hidden decoy fields to prevent browser password save prompts -->
                <input type="text" name="prevent_autofill_1" style="display:none" tabindex="-1" autocomplete="off" />
                <input type="password" name="prevent_autofill_2" style="display:none" tabindex="-1" autocomplete="off" />

                <div class="setting-group-body-item">
                  <label for="mail_transport">{{ $t('settings.system.mail_transport') }}</label>
                  <select id="mail_transport" v-model="settings.mail_transport">
                    <option value="smtp">{{ $t('settings.system.mail_transport_smtp') }}</option>
                    <option value="microsoft_graph">{{ $t('settings.system.mail_transport_microsoft_graph') }}</option>
                  </select>
                </div>

                <template v-if="usesMicrosoftGraph">
                <div class="setting-group-body-item">
                  <label for="mail_graph_tenant_id">{{ $t('settings.system.mail_graph_tenant_id') }}</label>
                  <input type="text" id="mail_graph_tenant_id" v-model="settings.mail_graph_tenant_id" autocomplete="off" spellcheck="false" placeholder="00000000-0000-0000-0000-000000000000" />
                </div>
                <div class="setting-group-body-item">
                  <label for="mail_graph_client_id">{{ $t('settings.system.mail_graph_client_id') }}</label>
                  <input type="text" id="mail_graph_client_id" v-model="settings.mail_graph_client_id" autocomplete="off" spellcheck="false" placeholder="00000000-0000-0000-0000-000000000000" />
                </div>
                <div class="setting-group-body-item">
                  <label for="mail_graph_client_secret">{{ $t('settings.system.mail_graph_client_secret') }}</label>
                  <input
                    type="password"
                    id="mail_graph_client_secret"
                    v-model="settings.mail_graph_client_secret"
                    autocomplete="new-password"
                    :placeholder="secretPlaceholder(secretSettings.mail_graph_client_secret?.isSet && !secretSettings.mail_graph_client_secret?.clear)"
                    :disabled="secretSettings.mail_graph_client_secret?.clear"
                  />
                  <p class="help-text" v-if="secretSettings.mail_graph_client_secret?.isSet">
                    <template v-if="secretSettings.mail_graph_client_secret.clear">
                      {{ $t('settings.system.mail_graph_client_secret_will_be_removed') }}
                      <a href="#" @click.prevent="toggleClearSecret('mail_graph_client_secret')">{{ $t('settings.system.secret_keep') }}</a>
                    </template>
                    <a v-else href="#" @click.prevent="toggleClearSecret('mail_graph_client_secret')">{{ $t('settings.system.mail_graph_client_secret_remove') }}</a>
                  </p>
                </div>
                <div class="setting-group-body-item">
                  <label for="mail_graph_sender">{{ $t('settings.system.mail_graph_sender') }}</label>
                  <input type="email" id="mail_graph_sender" v-model="settings.mail_graph_sender" autocomplete="off" placeholder="noreply@contoso.com" />
                </div>
                </template>

                <template v-else>
                <div class="setting-group-body-item">
                  <label for="smtp_host">{{ $t('settings.system.smtp_host') }}</label>
                  <input type="text" id="smtp_host" v-model="settings.smtp_host" />
                </div>
                <div class="setting-group-body-item">
                  <label for="smtp_port">{{ $t('settings.system.smtp_port') }}</label>
                  <input type="number" id="smtp_port" v-model="settings.smtp_port" />
                </div>
                <div class="setting-group-body-item">
                  <label for="smtp_encryption">{{ $t('settings.system.smtp_encryption') }}</label>
                  <select id="smtp_encryption" v-model="settings.smtp_encryption">
                    <option value="tls">TLS</option>
                    <option value="ssl">SSL</option>
                    <option value="">{{ $t('settings.system.smtp_encryption_none') }}</option>
                  </select>
                </div>
                <div class="setting-group-body-item">
                  <label for="smtp_username">{{ $t('settings.system.smtp_username') }}</label>
                  <input type="text" id="smtp_username" v-model="settings.smtp_username" autocomplete="off" />
                </div>
                <div class="setting-group-body-item">
                  <label for="smtp_password">{{ $t('settings.system.smtp_password') }}</label>
                  <input
                    type="password"
                    id="smtp_password"
                    v-model="settings.smtp_password"
                    autocomplete="new-password"
                    :placeholder="secretPlaceholder(secretSettings.smtp_password?.isSet && !secretSettings.smtp_password?.clear)"
                    :disabled="secretSettings.smtp_password?.clear"
                  />
                  <p class="help-text" v-if="secretSettings.smtp_password?.isSet">
                    <template v-if="secretSettings.smtp_password.clear">
                      {{ $t('settings.system.secret_will_be_removed') }}
                      <a href="#" @click.prevent="toggleClearSecret('smtp_password')">{{ $t('settings.system.secret_keep') }}</a>
                    </template>
                    <a v-else href="#" @click.prevent="toggleClearSecret('smtp_password')">{{ $t('settings.system.secret_remove') }}</a>
                  </p>
                </div>
                </template>

                <!-- Microsoft 365 shows the mailbox's own display name, so these are SMTP only. -->
                <template v-if="!usesMicrosoftGraph">
                <div class="setting-group-body-item">
                  <label for="smtp_sender_name">{{ $t('settings.system.smtp_sender_name') }}</label>
                  <input type="text" id="smtp_sender_name" v-model="settings.smtp_sender_name" />
                </div>
                <div class="setting-group-body-item">
                  <label for="smtp_sender_address">{{ $t('settings.system.smtp_sender_address') }}</label>
                  <input type="text" id="smtp_sender_address" v-model="settings.smtp_sender_address" />
                </div>
                </template>

                <div class="setting-group-body-item mail-test">
                  <button type="button" class="mail-test-button" :disabled="testEmail.sending" @click="handleSendTestEmail">
                    <Loader2 v-if="testEmail.sending" class="spinner" />
                    <Send v-else />
                    {{ testEmail.sending ? $t('settings.system.mail_test.sending') : $t('settings.system.mail_test.button') }}
                  </button>
                  <p class="help-text">{{ $t('settings.system.mail_test.description') }}</p>
                  <div
                    v-if="testEmail.ok !== null"
                    class="mail-test-result"
                    :class="testEmail.ok ? 'is-ok' : 'is-error'"
                    role="status"
                  >
                    <p>{{ testEmail.summary }}</p>
                    <p v-if="testEmail.detail" class="mail-test-detail">{{ testEmail.detail }}</p>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="d-none d-md-block col ps-0">
            <div class="section-help">
              <h6>{{ $t('settings.system.mail_transport') }}</h6>
              <p>{{ $t('settings.system.mail_transport_description') }}</p>

              <template v-if="usesMicrosoftGraph">
              <p>
                <a href="https://github.com/ErugoOSS/Erugo/blob/main/docs/microsoft_365_mail.md" target="_blank" rel="noopener noreferrer">
                  {{ $t('settings.system.mail_graph_setup_guide') }}
                </a>
              </p>

              <h6>{{ $t('settings.system.mail_graph_tenant_id') }}</h6>
              <p>{{ $t('settings.system.mail_graph_tenant_id_description') }}</p>

              <h6>{{ $t('settings.system.mail_graph_client_id') }}</h6>
              <p>{{ $t('settings.system.mail_graph_client_id_description') }}</p>

              <h6>{{ $t('settings.system.mail_graph_client_secret') }}</h6>
              <p>{{ $t('settings.system.mail_graph_client_secret_description') }}</p>

              <h6>{{ $t('settings.system.mail_graph_sender') }}</h6>
              <p>{{ $t('settings.system.mail_graph_sender_description') }}</p>
              </template>

              <template v-else>
              <h6>{{ $t('settings.system.smtp_host') }}</h6>
              <p>{{ $t('settings.system.smtp_host_description') }}</p>

              <h6>{{ $t('settings.system.smtp_port') }}</h6>
              <p>{{ $t('settings.system.smtp_port_description') }}</p>

              <h6>{{ $t('settings.system.smtp_encryption') }}</h6>
              <p>{{ $t('settings.system.smtp_encryption_description') }}</p>

              <h6>{{ $t('settings.system.smtp_username') }}</h6>
              <p>{{ $t('settings.system.smtp_username_description') }}</p>

              <h6>{{ $t('settings.system.smtp_password') }}</h6>
              <p>{{ $t('settings.system.smtp_password_description') }}</p>

              <h6>{{ $t('settings.system.smtp_sender_name') }}</h6>
              <p>{{ $t('settings.system.smtp_sender_name_description') }}</p>

              <h6>{{ $t('settings.system.smtp_sender_address') }}</h6>
              <p>{{ $t('settings.system.smtp_sender_address_description') }}</p>
              </template>
            </div>
          </div>
        </div>

        <div class="row mb-5 sp-section" v-panel-show="activeSection === 'auth'" data-section="auth" role="tabpanel" id="sp-panel-auth" aria-labelledby="sp-tab-auth">
          <div class="col-12 col-md-6 pe-0 ps-0 ps-md-3">
            <div class="setting-group" id="auth">
              <svg id="gradientDefs">
                <linearGradient id="icon-gradient">
                  <stop offset="0%" style="stop-color: var(--link-color); stop-opacity: 1" />
                  <stop offset="100%" style="stop-color: var(--link-color-hover); stop-opacity: 1" />
                </linearGradient>
              </svg>

              <div class="setting-group-body">
                <!-- Which ways to sign in the login page shows -->
                <h5 id="login_page_mode" class="mb-3">{{ $t('settings.system.login_page') }}</h5>
                <div class="setting-group-body-item">
                  <label for="login_page_mode_select">{{ $t('settings.system.login_page_mode') }}</label>
                  <select id="login_page_mode_select" v-model="settings.login_page_mode">
                    <option value="all">{{ $t('settings.system.login_page_mode_all') }}</option>
                    <option value="providers_only">{{ $t('settings.system.login_page_mode_providers_only') }}</option>
                    <option value="providers_first">{{ $t('settings.system.login_page_mode_providers_first') }}</option>
                  </select>
                  <p class="help-text">{{ $t('settings.system.login_page_mode_help') }}</p>
                </div>

                <hr class="my-4" />

                <!-- Self Registration Settings -->
                <h5 id="self_registration" class="mb-3">{{ $t('settings.system.self_registration') }}</h5>
                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input
                      type="checkbox"
                      id="self_registration_enabled"
                      v-model="settings.self_registration_enabled"
                    />
                    <label for="self_registration_enabled">
                      {{ $t('settings.system.self_registration_enabled') }}
                    </label>
                  </div>
                </div>

                <div class="self-registration-options" v-if="settings.self_registration_enabled">
                  <div class="setting-group-body-item">
                    <div class="checkbox-container">
                      <input
                        type="checkbox"
                        id="self_registration_allow_any_domain"
                        v-model="settings.self_registration_allow_any_domain"
                      />
                      <label for="self_registration_allow_any_domain">
                        {{ $t('settings.system.self_registration_allow_any_domain') }}
                      </label>
                    </div>
                  </div>

                  <div class="setting-group-body-item" v-if="!settings.self_registration_allow_any_domain">
                    <label for="self_registration_allowed_domains">
                      {{ $t('settings.system.self_registration_allowed_domains') }}
                    </label>
                    <input
                      type="text"
                      id="self_registration_allowed_domains"
                      v-model="settings.self_registration_allowed_domains"
                      :placeholder="$t('settings.system.self_registration_allowed_domains_placeholder')"
                    />
                    <p class="help-text">{{ $t('settings.system.self_registration_allowed_domains_help') }}</p>
                  </div>
                </div>

                <hr class="my-4" />

                <h5 id="two_factor_policy" class="mb-3">{{ $t('settings.system.two_factor_policy') }}</h5>
                <div class="setting-group-body-item">
                  <label for="mfa_required_for">{{ $t('settings.system.two_factor_required_for') }}</label>
                  <select id="mfa_required_for" v-model="settings.mfa_required_for">
                    <option value="none">{{ $t('settings.system.two_factor_required_for_none') }}</option>
                    <option value="admins">{{ $t('settings.system.two_factor_required_for_admins') }}</option>
                    <option value="everyone">{{ $t('settings.system.two_factor_required_for_everyone') }}</option>
                  </select>
                  <p class="help-text">{{ $t('settings.system.two_factor_required_for_help') }}</p>
                </div>
                <div class="setting-group-body-item">
                  <div class="checkbox-container">
                    <input type="checkbox" id="passkey_login_enabled" v-model="settings.passkey_login_enabled" />
                    <label for="passkey_login_enabled">
                      {{ $t('settings.system.passkey_login_enabled') }}
                    </label>
                  </div>
                  <p class="help-text">{{ $t('settings.system.passkey_login_enabled_help') }}</p>
                </div>

                <hr class="my-4" />

                <h5 id="auth_providers" class="mb-4">{{ $t('settings.system.your_auth_providers') }}</h5>
                <div
                  class="setting-group-body-item auth-provider"
                  v-for="authProvider in authProviders"
                  :key="authProvider.id"
                >
                  <HelpTip
                    :id="`auth-provider-${authProvider.id}-help-tip`"
                    :header="$t('settings.help.auth_provider.title')"
                  >
                    <p>{{ authProvider.provider_description }}</p>
                  </HelpTip>

                  <div class="provider-type" :class="{ open: authProvider.editing }">
                    <div class="row w-100 align-items-center">
                      <div class="col-auto">
                        <div class="icon">
                          <Fingerprint v-if="!authProvider.icon" />
                          <svg v-else v-html="sanitizeSvg(authProvider.icon)" class="custom"></svg>
                        </div>
                      </div>
                      <div class="col">
                        <small>{{ authProvider.provider_name }}</small>
                        <h6 @click.stop="showHelpTip($event, `#auth-provider-${authProvider.id}-help-tip`)">
                          {{ authProvider.name }}
                        </h6>
                      </div>
                      <div class="col pe-0" style="font-size: 0.8rem; font-weight: 300">
                        <ShieldCheck v-if="authProvider.enabled" style="margin-top: -2px; width: 15px; height: 15px" />
                        <ShieldBan v-else style="margin-top: -2px; width: 15px; height: 15px" />
                        {{ authProvider.enabled ? $t('settings.system.enabled') : $t('settings.system.disabled') }}
                      </div>
                      <div class="col-auto">
                        <button @click="authProvider.editing = !authProvider.editing">
                          <template v-if="!onLocalhost">
                            {{ $t('settings.provider.edit') }}
                          </template>
                          <template v-else>
                            {{ $t('settings.provider.view') }}
                          </template>
                        </button>
                      </div>
                    </div>
                  </div>
                  <div class="provider-settings" :class="{ open: authProvider.editing }">
                    <div class="setting-group-body">
                      <div class="row align-items-start mb-0">
                        <div class="col">
                          <div class="checkbox-container">
                            <input
                              type="checkbox"
                              :id="`auth_provider_enabled_${authProvider.id}`"
                              v-model="authProvider.enabled"
                              :disabled="onLocalhost"
                            />
                            <label :for="`auth_provider_enabled_${authProvider.id}`">
                              {{ $t('settings.system.auth_provider_enabled') }}
                            </label>
                          </div>
                          <div class="checkbox-container">
                            <input
                              type="checkbox"
                              :id="`auth_provider_allow_registration_${authProvider.id}`"
                              v-model="authProvider.allow_registration"
                              :disabled="onLocalhost"
                            />
                            <label :for="`auth_provider_allow_registration_${authProvider.id}`">
                              {{ $t('settings.system.auth_provider_allow_registration') }}
                            </label>
                          </div>
                        </div>
                        <div class="col-auto" v-if="authProvider.information_url">
                          <a :href="authProvider.information_url" target="_blank" class="provider-info-link">
                            <ExternalLink />
                            {{ t('settings.system_auth_provider_info_link', { name: authProvider.provider_name }) }}
                          </a>
                        </div>
                      </div>

                      <div class="setting-group-body-item">
                        <label :for="`auth_provider_name_${authProvider.id}`">
                          {{ $t('settings.system.auth_provider_name') }}
                        </label>
                        <input
                          type="text"
                          :id="`auth_provider_name_${authProvider.id}`"
                          v-model="authProvider.name"
                          :readonly="onLocalhost"
                        />
                      </div>

                      <div
                        class="setting-group-body-item"
                        v-for="(configValue, configKey) in authProvider.provider_config"
                        :key="configKey"
                      >
                        <label :for="`auth_provider_config_${authProvider.id}_${configKey}`">
                          {{ $t(`settings.system.auth_provider_config_${configKey}`) }}
                        </label>
                        <div class="input-group">
                          <input
                            :type="hideSecrets[`${authProvider.id}_${configKey}`] ? 'password' : 'text'"
                            :id="`auth_provider_config_${authProvider.id}_${configKey}`"
                            v-model="authProvider.provider_config[configKey]"
                            :placeholder="secretPlaceholder(authProvider.secrets_set?.[configKey])"
                            :readonly="onLocalhost"
                          />

                          <button
                            class="icon-only"
                            @click="togglePasswordVisibility(authProvider, configKey)"
                            v-if="mightBeSecret(configKey)"
                          >
                            <Eye v-if="hideSecrets[`${authProvider.id}_${configKey}`]" />
                            <EyeOff v-else />
                          </button>
                        </div>
                      </div>
                      <hr v-if="!onLocalhost" />
                      <div class="setting-group-body-item" v-if="!onLocalhost">
                        <label for="callback_url">{{ $t('settings.system.callback_url') }}</label>
                        <textarea
                          :id="`callback_url_${authProvider.id}`"
                          :value="authProvider.callback_url"
                          readonly
                        ></textarea>
                        <p class="help-text">{{ $t('settings.system.callback_url_description') }}</p>
                      </div>
                      <hr v-if="!onLocalhost" />
                      <a
                        href="#"
                        class="delete-auth-provider"
                        @click.prevent="handleDeleteAuthProvider(authProvider.id)"
                        v-if="authProvider.id && !onLocalhost"
                      >
                        <Trash />
                        {{ $t('settings.system.delete_auth_provider') }}
                      </a>
                    </div>
                  </div>
                </div>
                <div class="setting-group-body-item auth-provider" id="new-provider" v-if="!onLocalhost">
                  <div class="provider-type">
                    <div class="new-provider-form" :class="{ active: activateNewProviderForm }">
                      <select v-model="newProviderType">
                        <option :value="null">{{ $t('settings.system.select_auth_provider') }}</option>
                        <option v-for="provider in availableProviderTypes" :value="provider">
                          {{ provider.name }}
                        </option>
                      </select>
                      <button
                        class="new-provider-button icon-only"
                        @click="handleNewProviderButtonClicked"
                        ref="newProviderButton"
                        :disabled="disableNewProviderButton"
                      >
                        <Plus />
                      </button>
                    </div>
                  </div>
                </div>
                <div class="setting-group-body-item p-3 help-text text-small" id="new-provider" v-else>
                  <p style="font-size: 0.8rem; opacity: 0.5">
                    {{ $t('settings.system.auth_providers_description_localhost') }}
                  </p>
                </div>
              </div>
            </div>
          </div>
          <div class="d-none d-md-block col ps-0">
            <div class="section-help">
              <h6>{{ $t('settings.system.login_page') }}</h6>
              <p>{{ $t('settings.system.login_page_description') }}</p>
              <h6>{{ $t('settings.system.self_registration') }}</h6>
              <p>{{ $t('settings.system.self_registration_description') }}</p>
              <h6>{{ $t('settings.system.self_registration_allowed_domains') }}</h6>
              <p>{{ $t('settings.system.self_registration_allowed_domains_description') }}</p>
              <h6>{{ $t('settings.system.two_factor_policy') }}</h6>
              <p>{{ $t('settings.system.two_factor_policy_description') }}</p>
              <h6>{{ $t('settings.system.passkey_login') }}</h6>
              <p>{{ $t('settings.system.passkey_login_description') }}</p>
              <h6>{{ $t('settings.system.auth_providers') }}</h6>
              <p>{{ $t('settings.system.auth_providers_description') }}</p>
              <h6>{{ $t('settings.system.auth_provider_allow_registration') }}</h6>
              <p>{{ $t('settings.system.auth_provider_allow_registration_description') }}</p>
              <h6>{{ $t('settings.system.provider_trust_warning') }}</h6>
              <p>{{ $t('settings.system.provider_trust_warning_description') }}</p>
            </div>
          </div>
        </div>

        <div class="row mb-5 sp-section" v-panel-show="activeSection === 'backups'" data-section="backups" role="tabpanel" id="sp-panel-backups" aria-labelledby="sp-tab-backups">
          <div class="col-12 col-md-6 pe-0 ps-0 ps-md-3">
            <div class="setting-group" id="backups">
              <div class="setting-group-body">
                <div class="setting-group-body-item">
                  <div class="backup-actions mb-3">
                    <button 
                      @click="handleCreateBackup" 
                      :disabled="backupCreating"
                      class="create-backup-button"
                    >
                      <Loader2 v-if="backupCreating" class="spinner" />
                      <Plus v-else />
                      {{ $t('settings.system.backups.create_backup') }}
                    </button>
                    <button 
                      @click="loadBackups" 
                      :disabled="backupsLoading"
                      class="refresh-backups-button"
                    >
                      <Loader2 v-if="backupsLoading" class="spinner" />
                      {{ $t('settings.system.backups.refresh') }}
                    </button>
                  </div>
                </div>

                <div class="setting-group-body-item">
                  <div v-if="backupsLoading && backups.length === 0" class="backups-loading">
                    <Loader2 class="spinner" />
                    {{ $t('settings.system.backups.loading') }}
                  </div>
                  
                  <div v-else-if="backups.length === 0" class="no-backups">
                    <p>{{ $t('settings.system.backups.no_backups') }}</p>
                  </div>
                  
                  <div v-else class="backups-list">
                    <table class="backups-table">
                      <thead>
                        <tr>
                          <!-- <th>{{ $t('settings.system.backups.filename') }}</th> -->
                          <th>{{ $t('settings.system.backups.created_at') }}</th>
                          <th>{{ $t('settings.system.backups.size') }}</th>
                          <th>{{ $t('settings.system.backups.actions') }}</th>
                        </tr>
                      </thead>
                      <tbody>
                        <tr v-for="backup in backups" :key="backup.filename">
                          <!-- <td class="backup-filename">{{ backup.filename }}</td> -->
                          <td>{{ formatBackupDate(backup.created_at) }}</td>
                          <td>{{ backup.size_formatted }}</td>
                          <td class="backup-actions-cell">
                            <button 
                              @click="handleDownloadBackup(backup.filename)"
                              :disabled="backupDownloading === backup.filename"
                              class="icon-only"
                              :title="$t('settings.system.backups.download')"
                            >
                              <Loader2 v-if="backupDownloading === backup.filename" class="spinner" />
                              <Download v-else />
                            </button>
                            <button 
                              @click="handleDeleteBackup(backup.filename)"
                              :disabled="backupDeleting === backup.filename"
                              class="icon-only delete-button secondary"
                              :title="$t('settings.system.backups.delete')"
                            >
                              <Loader2 v-if="backupDeleting === backup.filename" class="spinner" />
                              <Trash v-else />
                            </button>
                          </td>
                        </tr>
                      </tbody>
                    </table>
                  </div>
                </div>
              </div>
            </div>
          </div>
          <div class="d-none d-md-block col ps-0">
            <div class="section-help">
              <h6>{{ $t('settings.system.backups.title') }}</h6>
              <p>{{ $t('settings.system.backups.description') }}</p>
              <h6>{{ $t('settings.system.backups.auto_backup') }}</h6>
              <p>{{ $t('settings.system.backups.auto_backup_description') }}</p>
            </div>
          </div>
        </div>

        <div class="row mb-5 sp-section" v-panel-show="activeSection === 'licence'" data-section="licence" role="tabpanel" id="sp-panel-licence" aria-labelledby="sp-tab-licence">
          <div class="col-12 col-md-7 pe-0 ps-0 ps-md-3">
            <div class="setting-group licence-card" id="licence" v-if="licenceStatus && licenceView">
              <div class="lc-section">
                <div class="lc-head">
                  <div>
                    <h5>{{ $t('settings.system.licence.heading') }}</h5>
                    <p>{{ $t('settings.system.licence.subtitle') }}</p>
                  </div>
                  <span class="lc-badge" :class="licenceView.tone">{{ licenceView.badge }}</span>
                </div>

                <div class="lc-actions" v-if="licenceStatus.mode === 'none'">
                  <a
                    class="lc-button primary"
                    href="https://erugo.app/erugo-mobile-app/pro-app-licence"
                    target="_blank"
                    rel="noopener noreferrer"
                  >
                    {{ $t('settings.system.licence.learn_more') }}
                    <ArrowUpRight />
                  </a>
                </div>

                <div class="lc-alert" :class="licenceView.tone" v-if="licenceView.alert" role="status">
                  <CircleAlert class="lc-alert-icon" />
                  <div class="lc-alert-body">
                    <h6>{{ licenceView.alert.title }}</h6>
                    <p>{{ licenceView.alert.text }}</p>

                    <div class="lc-domains" v-if="licenceView.alert.kind === 'wrong_domain'">
                      <div>
                        <span>{{ $t('settings.system.licence.row_domain') }}</span>
                        <code>{{ licenceStatus.domain }}</code>
                      </div>
                      <span class="lc-not-equal" aria-hidden="true">≠</span>
                      <div>
                        <span>{{ $t('settings.system.licence.row_server') }}</span>
                        <code>{{ licenceStatus.host }}</code>
                      </div>
                    </div>

                    <div class="lc-actions" v-if="licenceStatus.mode === 'key'">
                      <a
                        v-if="licenceView.alert.account"
                        class="lc-button primary"
                        :href="licenceStatus.account_url"
                        target="_blank"
                        rel="noopener noreferrer"
                      >
                        {{ licenceView.alert.account }}
                        <ArrowUpRight />
                      </a>
                      <button type="button" class="lc-button" :disabled="checkingLicence" @click="checkLicenceNow">
                        {{ checkingLicence ? $t('settings.system.licence.checking') : $t('settings.system.licence.check_again') }}
                      </button>
                    </div>

                    <p class="lc-hint" v-if="licenceView.alert.hint">{{ licenceView.alert.hint }}</p>
                  </div>
                </div>
              </div>

              <div class="lc-section" v-if="licenceDetails.length">
                <h6>{{ $t('settings.system.licence.details') }}</h6>
                <dl class="lc-details">
                  <div v-for="row in licenceDetails" :key="row.label">
                    <dt>{{ row.label }}</dt>
                    <dd>{{ row.value }}</dd>
                    <dd class="lc-detail-note" v-if="row.note">{{ row.note }}</dd>
                  </div>
                </dl>
              </div>

              <div class="lc-section">
                <div class="lc-key">
                  <div>
                    <h6>{{ $t('settings.system.licence.label') }}</h6>
                    <p class="lc-key-state" :class="{ saved: licenceStatus.mode === 'key' }">
                      {{ licenceStatus.mode === 'key' ? $t('settings.system.licence.key_saved') : $t('settings.system.licence.key_none') }}
                    </p>
                  </div>
                  <button
                    type="button"
                    class="lc-button"
                    v-if="licenceStatus.mode !== 'none' && !editingLicenceKey"
                    @click="editingLicenceKey = true"
                  >
                    {{ licenceStatus.mode === 'key' ? $t('settings.system.licence.replace_key') : $t('settings.system.licence.add_key') }}
                  </button>
                </div>

                <form
                  class="lc-key-form"
                  v-if="licenceStatus.mode === 'none' || editingLicenceKey"
                  @submit.prevent="saveLicenceKey"
                >
                  <input
                    type="text"
                    id="licence_key"
                    v-model="licenceKeyInput"
                    autocomplete="off"
                    spellcheck="false"
                    :aria-label="$t('settings.system.licence.label')"
                    :placeholder="$t('settings.system.licence.placeholder')"
                  />
                  <div class="lc-actions">
                    <button type="submit" class="lc-button primary" :disabled="savingLicence || !licenceKeyInput.trim()">
                      {{ savingLicence ? $t('settings.system.licence.saving') : $t('settings.system.licence.save_key') }}
                    </button>
                    <button type="button" class="lc-button" v-if="editingLicenceKey" @click="cancelLicenceKey">
                      {{ $t('settings.system.licence.cancel') }}
                    </button>
                  </div>
                </form>
              </div>

              <div class="lc-footer" v-if="licenceStatus.mode !== 'none'">
                <span>
                  <template v-if="licenceStatus.mode === 'key'">
                    {{ $t('settings.system.licence.auto_check') }}
                    <a href="#" v-if="!licenceView.alert" @click.prevent="checkLicenceNow">
                      {{ checkingLicence ? $t('settings.system.licence.checking') : $t('settings.system.licence.check_now') }}
                    </a>
                  </template>
                </span>
                <a href="#" class="lc-remove" @click.prevent="removeLicence">{{ $t('settings.system.licence.remove') }}</a>
              </div>
            </div>
          </div>
          <div class="d-none d-md-block col ps-0">
            <div class="section-help">
              <h6>{{ $t('settings.system.licence.title') }}</h6>
              <p>{{ $t('settings.system.licence.description') }}</p>
              <p>{{ $t('settings.system.licence.description_key') }}</p>
              <p><a href="https://erugo.app/erugo-mobile-app/pro-app-licence" target="_blank" rel="noopener noreferrer">{{ $t('settings.system.licence.learn_more') }}</a></p>
            </div>
          </div>
        </div>
    </div>
    </SettingsLoading>
  </div>
</template>

<style scoped lang="scss">
.mail-test {
  .mail-test-button {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;

    svg {
      width: 1rem;
      height: 1rem;
    }
  }

  .mail-test-result {
    margin-top: 0.5rem;
    padding: 0.5rem 0.75rem;
    border-radius: 6px;
    border-left: 4px solid currentColor;

    p {
      margin: 0;
    }

    &.is-ok {
      color: var(--success-color, #198754);
    }

    &.is-error {
      color: var(--danger-color, #dc3545);
    }

    .mail-test-detail {
      margin-top: 0.25rem;
      font-size: 0.85em;
      opacity: 0.85;
      overflow-wrap: anywhere;
    }
  }
}

.proxy-warning {
  display: flex;
  gap: 8px;
  margin-top: 8px;
  padding: 10px 12px;
  border-radius: var(--panel-border-radius);
  background: var(--panel-section-background-color-alt);
  border-left: 3px solid #e0a300;

  svg {
    flex-shrink: 0;
    width: 18px;
    height: 18px;
    stroke: #e0a300;
  }

  p {
    margin-bottom: 6px;
    font-size: 0.8rem;
    color: var(--panel-text-color-alt);
  }

  button {
    font-size: 0.75rem;
    padding: 4px 8px;
  }
}

.auth-provider {
  margin-bottom: 8px;
  .icon {
    svg {
      width: 2rem;
      height: 2rem;
      stroke: url(#icon-gradient);
      &.custom {
        fill: url(#icon-gradient);
      }
    }
  }
}

.provider-type {
  background: var(--panel-section-background-color-alt);
  height: 80px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  border-radius: var(--panel-border-radius);

  h6 {
    cursor: pointer;
    margin-top: -4px;
  }

  small {
    font-size: 0.7rem;
    color: var(--panel-text-color-alt);
    margin-bottom: 0;
  }

  .checkbox-container {
    margin-top: 25px;
    label {
      margin-bottom: 0;
      font-weight: 400;
    }
  }

  &.open {
    border-bottom-left-radius: 0;
    border-bottom-right-radius: 0;
  }
}

.provider-settings {
  background: var(--panel-section-background-color-alt);
  border-radius: var(--panel-border-radius);
  border-top: 1px solid var(--input-border-color);
  border-top-left-radius: 0;
  border-top-right-radius: 0;
  padding: 1rem;
  padding-top: 0px;
  padding-bottom: 0px;
  margin-bottom: 0px;
  opacity: 0;
  max-height: 0;
  overflow: hidden;
  transition: all 0.5s ease;
  &.open {
    margin-bottom: 10px;
    opacity: 1;
    max-height: 800px;
    padding: 1rem;
  }
}

#gradientDefs {
  opacity: 0;
  position: absolute;
  top: 0;
  left: 0;
  width: 0;
  height: 0;
}

.input-group {
  position: relative;

  button {
    position: absolute;
    right: 5px;
    top: 5px;
    bottom: 0;
    height: 40px;
    width: 40px;
    border-radius: 100% !important;
    svg {
      margin-top: 1px;
    }
  }
}

.new-provider-form {
  position: relative;
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  padding-left: 15px;
  padding-right: 15px;
  select {
    opacity: 0;
    transition: all 0.3s ease;
    margin-top: 10px;
    width: calc(100% - 70px);
    pointer-events: none;
  }
  .new-provider-button {
    position: absolute;
    right: 50%;
    top: 50%;
    transform: translateX(50%) translateY(-50%);
    transition: all 0.3s ease;
    filter: grayscale(100%);
    opacity: 0.4;
  }
  &:hover {
    .new-provider-button {
      filter: grayscale(0%);
      opacity: 1;
    }
  }
  &.active {
    select {
      opacity: 1;
      pointer-events: auto;
    }
    .new-provider-button {
      left: unset;
      right: 12px;
      transform: translateX(0) translateY(-50%);
      filter: grayscale(0%);
      opacity: 1;
    }
  }
}

.delete-auth-provider {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  margin-top: 10px;
  font-size: 0.8rem;
  color: var(--panel-text-color);
  &:hover {
    color: var(--color-danger);
  }
  svg {
    width: 15px;
    height: 15px;
    margin-top: -2px;
  }
}

.provider-info-link {
  display: flex;
  align-items: center;
  gap: 5px;
  svg {
    width: 15px;
    height: 15px;
    margin-top: -2px;
  }
}

.pattern-preview {
  .preview-box {
    display: flex;
    align-items: center;
    gap: 10px;
    background: var(--panel-section-background-color-alt);
    padding: 10px 15px;
    border-radius: var(--panel-border-radius);
    font-family: monospace;
    
    code {
      flex: 1;
      font-size: 1rem;
      word-break: break-all;
    }
    
    .refresh-preview {
      background: transparent;
      border: none;
      cursor: pointer;
      font-size: 1.2rem;
      padding: 5px;
      border-radius: 50%;
      width: 32px;
      height: 32px;
      display: flex;
      align-items: center;
      justify-content: center;
      transition: transform 0.2s ease;
      
      &:hover {
        transform: rotate(180deg);
      }
    }
  }
}

.pattern-syntax-help {
  margin-top: 1rem;
  
  .syntax-list {
    list-style: none;
    padding: 0;
    margin: 0.5rem 0;
    font-size: 0.85rem;
    
    li {
      padding: 4px 0;
      
      code {
        background: var(--panel-section-background-color-alt);
        padding: 2px 6px;
        border-radius: 3px;
        font-family: monospace;
        margin-right: 8px;
      }
    }
  }
}

// Backup styles
.backup-actions {
  display: flex;
  gap: 10px;
  flex-wrap: wrap;
  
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

.backups-loading,
.no-backups {
  padding: 20px;
  text-align: center;
  color: var(--panel-text-color-alt);
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
  
  svg {
    width: 20px;
    height: 20px;
  }
}

.backups-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.9rem;
  
  th, td {
    padding: 10px 12px;
    text-align: left;
    border-bottom: 1px solid var(--input-border-color);
  }
  
  th {
    font-weight: 600;
    color: var(--panel-text-color);
    background: var(--panel-section-background-color-alt);
  }
  
  td {
    color: var(--panel-text-color);
  }
  
  .backup-filename {
    font-family: monospace;
    font-size: 0.85rem;
    word-break: break-all;
  }
  
  .backup-actions-cell {
    white-space: nowrap;
    width: 1px;
    
    button {
      margin-right: 5px;
      
      &.delete-button:hover {
        color: var(--color-danger);
      }
      
      svg {
        width: 16px;
        height: 16px;
      }
    }
  }
}

.spinner {
  animation: spin 1s linear infinite;
}

@keyframes spin {
  from {
    transform: rotate(0deg);
  }
  to {
    transform: rotate(360deg);
  }
}

.licence-card {
  --lc-line: color-mix(in srgb, currentColor 12%, transparent);
  --lc-muted: var(--panel-text-color-alt);
  --lc-ok: #2e9e5b;
  --lc-warning: #b97a00;
  --lc-error: #b3363c;
  --lc-neutral: #7d778a;
  // The other setting groups are flex columns that shrink to their content.
  display: block;
  padding: 0;
  overflow: hidden;

  .ok {
    --lc-tone: var(--lc-ok);
  }

  .warning {
    --lc-tone: var(--lc-warning);
  }

  .error {
    --lc-tone: var(--lc-error);
  }

  .neutral {
    --lc-tone: var(--lc-neutral);
  }

  h5 {
    margin: 0 0 4px;
    font-size: 1.15rem;
    font-weight: 700;
  }

  h6 {
    margin: 0 0 12px;
    font-size: 0.95rem;
    font-weight: 700;
  }

  p {
    margin: 0;
    font-size: 0.85rem;
    color: var(--lc-muted);
  }

  .lc-section {
    padding: 22px 24px;
    border-bottom: 1px solid var(--lc-line);
  }

  .lc-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
  }

  .lc-badge {
    flex-shrink: 0;
    padding: 4px 12px;
    border-radius: 999px;
    font-size: 0.78rem;
    font-weight: 600;
    white-space: nowrap;
    color: var(--lc-tone);
    background: color-mix(in srgb, var(--lc-tone) 10%, transparent);
    border: 1px solid color-mix(in srgb, var(--lc-tone) 25%, transparent);
  }

  .lc-alert {
    display: flex;
    gap: 12px;
    margin-top: 20px;
    padding: 16px 18px;
    border-radius: 12px;
    background: color-mix(in srgb, var(--lc-tone) 5%, transparent);
    border: 1px solid color-mix(in srgb, var(--lc-tone) 25%, transparent);

    h6 {
      margin-bottom: 4px;
      color: var(--lc-tone);
    }
  }

  .lc-alert-icon {
    flex-shrink: 0;
    width: 20px;
    height: 20px;
    margin-top: 1px;
    stroke: var(--lc-tone);
  }

  .lc-alert-body {
    min-width: 0;
  }

  .lc-domains {
    display: flex;
    align-items: flex-end;
    flex-wrap: wrap;
    gap: 6px 22px;
    margin-top: 16px;

    div {
      display: flex;
      flex-direction: column;
      gap: 3px;
      min-width: 0;
    }

    span {
      font-size: 0.78rem;
      color: var(--lc-muted);
    }

    code {
      font-family: 'SF Mono', 'Monaco', 'Inconsolata', 'Roboto Mono', monospace;
      font-size: 0.9rem;
      color: inherit;
      overflow-wrap: anywhere;
    }

    .lc-not-equal {
      font-size: 1rem;
      padding-bottom: 1px;
    }
  }

  .lc-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 16px;
  }

  .lc-hint {
    margin-top: 12px;
    font-size: 0.8rem;
  }

  // Sized here because the app's own buttons are much taller.
  .lc-button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: auto;
    padding: 9px 14px;
    border-radius: 10px;
    font-size: 0.85rem;
    font-weight: 600;
    line-height: 1.2;
    text-decoration: none;
    cursor: pointer;
    color: var(--secondary-button-text-color);
    background: var(--secondary-button-background-color);
    border: 1px solid var(--lc-line);

    &:hover:not(:disabled) {
      color: var(--secondary-button-text-color-hover);
      background: var(--secondary-button-background-color-hover);
    }

    &.primary {
      color: var(--primary-button-text-color);
      background: var(--primary-button-background-color);
      border-color: transparent;

      &:hover:not(:disabled) {
        color: var(--primary-button-text-color-hover);
        background: var(--primary-button-background-color-hover);
      }
    }

    &:disabled {
      opacity: 0.6;
      cursor: default;
    }

    svg {
      width: 15px;
      height: 15px;
    }
  }

  .lc-details {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px 24px;
    margin: 0;

    dt {
      font-size: 0.8rem;
      font-weight: 400;
      color: var(--lc-muted);
    }

    dd {
      margin: 2px 0 0;
      font-size: 0.95rem;
      font-weight: 600;
      overflow-wrap: anywhere;
    }

    .lc-detail-note {
      font-size: 0.78rem;
      font-weight: 400;
      color: var(--lc-muted);
    }
  }

  .lc-key {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;

    h6 {
      margin-bottom: 4px;
    }
  }

  .lc-key-state {
    display: flex;
    align-items: center;
    gap: 8px;

    &::before {
      content: '';
      flex-shrink: 0;
      width: 8px;
      height: 8px;
      border-radius: 50%;
      background: var(--lc-neutral);
    }

    &.saved::before {
      background: var(--lc-ok);
    }
  }

  .lc-key-form {
    margin-top: 14px;

    input {
      width: 100%;
      font-family: 'SF Mono', 'Monaco', 'Inconsolata', 'Roboto Mono', monospace;
      font-size: 0.85rem;
    }

    .lc-actions {
      margin-top: 10px;
    }
  }

  .lc-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 14px 24px;
    font-size: 0.8rem;
    color: var(--lc-muted);
    background: color-mix(in srgb, currentColor 3%, transparent);

    a {
      font-weight: 600;
    }

    .lc-remove {
      color: var(--lc-error);
    }
  }

  // The last section sits against the card's own edge.
  .lc-section:last-child {
    border-bottom: 0;
  }
}
</style>
