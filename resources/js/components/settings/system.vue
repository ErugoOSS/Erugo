<script setup>
import { ref, onMounted, defineExpose, computed, watch } from 'vue'
import {
  Settings,
  AppWindow, Languages, Network, CalendarClock, CloudUpload, Link2, RefreshCw,
  Mail, Server, KeyRound, LogIn, UserPlus, ShieldCheck,
  Share2,
  Send,
  AtSign,
  Fingerprint,
  Database,
  Key,
  AlertTriangle,
  CircleAlert,
  ArrowUpRight,
  Bell,
  Loader2
} from 'lucide-vue-next'
import {
  getSettingsByGroup,
  saveSettingsById,
  getProxyStatus,
  getLicenceStatus,
  refreshLicence,
  sendTestEmail
} from '../../api'

import { useToast } from 'vue-toastification'
import { mapSettings } from '../../utils'
import { updateList } from '../../lib/settingsList'
import { languages, formatLocale } from '../../lib/languages'
import { notifySettingsChanged } from '../../composables/useSetting'
import { useConfirmDialog } from '../../composables/useConfirmDialog'

import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'
import DatabaseBackups from './DatabaseBackups.vue'
import SettingsGroup from './SettingsGroup.vue'
import SettingsField from './SettingsField.vue'
import SectionTabs from './SectionTabs.vue'
import NotificationChannels from './NotificationChannels.vue'
import AuthProviders from './AuthProviders.vue'
import { vPanelShow } from './panelShow'
import { useSectionTabs } from '../../composables/useSectionTabs'

const { t } = useTranslate()

const toast = useToast()
const confirmDialog = useConfirmDialog()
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
  api_tokens_enabled: true,
  notification_channels_user_enabled: true,
  notification_channels_allow_private: false,
  trusted_proxies: '',
  licence: ''
})

// Pattern presets for share URL generation
const patternPresets = [
  { id: 'shortcode', pattern: '******' },
  { id: 'random16', pattern: '****************' },
  { id: 'uuid', pattern: 'XXXXXXXX-XXXX-XXXX-XXXX-XXXXXXXXXXXX' },
  { id: 'hex8', pattern: 'XXXXXXXX' },
  { id: 'custom', pattern: '' }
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

const backupPanel = ref(null)

const emit = defineEmits(['navItemClicked'])

const label = (key) => t.value(`settings.system.${key}`)
const field = (id) => ({ id, label: label(id), help: label(`${id}_description`) })
const emailEvents = ['share_downloaded', 'share_expiry_warning', 'share_expired_warning', 'share_deletion_warning', 'share_deleted']

const sectionTabs = computed(() => [
  { key: 'general', icon: Settings, label: t.value('settings.system.general') },
  { key: 'shares', icon: Share2, label: t.value('settings.system.shares') },
  { key: 'emails', icon: Send, label: t.value('settings.system.emails') },
  { key: 'smtp', icon: AtSign, label: t.value('settings.system.smtp') },
  { key: 'auth', icon: Fingerprint, label: t.value('settings.system.auth') },
  { key: 'notifications', icon: Bell, label: t.value('notification_channels.admin.tab') },
  { key: 'backups', icon: Database, label: t.value('settings.system.backups.title') },
  { key: 'licence', icon: Key, label: t.value('settings.system.licence.title') }
])
const { activeSection, selectSection } = useSectionTabs('system', sectionTabs)

onMounted(async () => {
  await loadSettings()
  await loadProxyStatus()
  await loadLicenceStatus()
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
  return value ? new Date(value).toLocaleDateString(formatLocale.value, { dateStyle: 'long' }) : ''
}

const licenceDateTime = (value) => {
  return value ? new Date(value).toLocaleString(formatLocale.value, { dateStyle: 'medium', timeStyle: 'short' }) : ''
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

  settings.value.trusted_proxies = updateList(settings.value.trusted_proxies, peer)
}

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

const canSave = computed(() => settingsLoaded.value && !loadingSettings.value && !saving.value)
const saveSettings = async () => {
  if (!canSave.value) return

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

    saving.value = false
    toast.success(t.value('settings.settingsSavedSuccessfully'))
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

//define exposed methods
defineExpose({
  canSave,
  saveSettings,
  activeSection,
  backupPanel
})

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

</script>
<template>
  <div class="container-fluid">
    <SectionTabs :model-value="activeSection" :tabs="sectionTabs" @update:model-value="selectSection" />
    <SettingsLoading :ready="settingsLoaded" :loading="loadingSettings" variant="profile" :rows="6">
    <div class="sp-sections">
        <div class="sp-section" v-panel-show="activeSection === 'general'" data-section="general" role="tabpanel" id="sp-panel-general" aria-labelledby="sp-tab-general">
          <SettingsGroup id="general" :icon="AppWindow" :title="label('groups.application')" field-help>
            <SettingsField v-bind="field('application_name')" v-model="settings.application_name" />
            <SettingsField v-bind="field('application_url')" v-model="settings.application_url" inputmode="url" spellcheck="false" />
            <SettingsField v-bind="field('login_message')" v-model="settings.login_message" :placeholder="label('login_message_placeholder')" />
          </SettingsGroup>

          <SettingsGroup :icon="Languages" :title="label('groups.language')" field-help>
            <SettingsField v-bind="field('default_language')" type="select" v-model="settings.default_language">
              <option v-for="language in languages" :key="language.code" :value="language.code">
                {{ label('languages.' + language.label) }}
              </option>
            </SettingsField>
            <SettingsField v-bind="field('show_language_selector')" type="checkbox" v-model="settings.show_language_selector" />
          </SettingsGroup>

          <SettingsGroup :icon="Network" :title="label('groups.network')" field-help>
            <SettingsField
              v-bind="field('trusted_proxies')"
              type="list"
              v-model="settings.trusted_proxies"
              :placeholder="label('trusted_proxies_placeholder')"
              :hint="label('trusted_proxies_hint')"
              spellcheck="false"
            >
              <template #below v-if="proxyStatus?.untrusted_forwarded_headers">
                <div class="proxy-warning" role="status">
                  <AlertTriangle aria-hidden="true" />
                  <div>
                    <p>{{ $t('settings.system.trusted_proxies_untrusted_warning', { peer: proxyStatus.observed_peer }) }}</p>
                    <button type="button" @click="trustDetectedProxy">
                      {{ $t('settings.system.trusted_proxies_trust_detected', { peer: proxyStatus.observed_peer }) }}
                    </button>
                  </div>
                </div>
              </template>
            </SettingsField>
          </SettingsGroup>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'shares'" data-section="shares" role="tabpanel" id="sp-panel-shares" aria-labelledby="sp-tab-shares">
          <SettingsGroup id="shares" :icon="CalendarClock" :title="label('groups.expiry')" field-help>
            <div class="field-columns">
              <SettingsField v-bind="field('default_expiry_time')" type="number" v-model="settings.default_expiry_time" :unit="label('days')" placeholder="7" />
              <SettingsField v-bind="field('max_expiry_time')" type="number" v-model="settings.max_expiry_time" :unit="label('days')" placeholder="∞" />
              <SettingsField
                id="clean_files_after_days" :label="label('clean_files_after')" :help="label('clean_files_after_description')"
                type="number" v-model="settings.clean_files_after_days" :unit="label('days')" placeholder="30"
              />
            </div>
          </SettingsGroup>

          <SettingsGroup :icon="CloudUpload" :title="label('groups.uploads')" field-help>
            <div class="field-columns paired">
              <SettingsField v-bind="field('max_share_size')" type="number" v-model="settings.max_share_size">
                <template #unit-select>
                  <select id="max_share_size_unit" v-model="settings.max_share_size_unit" :aria-label="label('size_unit')">
                    <option value="MB">MB</option>
                    <option value="GB">GB</option>
                  </select>
                </template>
              </SettingsField>
              <SettingsField
                v-bind="field('upload_parallel_connections')" type="number" v-model="settings.upload_parallel_connections"
                min="1" max="8" placeholder="4" unit="1–8"
              />
            </div>
            <SettingsField
              anchor="file_replacement" id="allow_file_replacement_checkbox" type="checkbox" :label="label('allow_file_replacement')"
              :help="label('allow_file_replacement_description')" v-model="settings.allow_file_replacement" true-value="1" false-value="0"
            />
            <SettingsField anchor="reverse_shares" v-bind="field('allow_reverse_shares')" type="checkbox" v-model="settings.allow_reverse_shares" />
          </SettingsGroup>

          <SettingsGroup id="share_url_generation" :icon="Link2" :title="label('share_url_generation')" field-help>
            <SettingsField v-bind="field('share_url_mode')" type="select" v-model="settings.share_url_mode">
              <option value="haiku">{{ label('share_url_mode_haiku') }}</option>
              <option value="pattern">{{ label('share_url_mode_pattern') }}</option>
            </SettingsField>
            <template v-if="settings.share_url_mode === 'pattern'">
              <SettingsField id="share_url_preset" :label="label('share_url_preset')" type="select" v-model="selectedPreset" @change="handlePresetChange">
                <option v-for="preset in patternPresets" :key="preset.id" :value="preset.id">{{ label('presets.' + preset.id) }}</option>
              </SettingsField>
              <SettingsField v-bind="field('share_url_pattern')" v-model="settings.share_url_pattern" :placeholder="label('share_url_pattern_placeholder')">
                <template #help>
                  <div class="pattern-syntax-help">
                    <strong>{{ label('share_url_pattern_syntax') }}</strong>
                    <ul class="syntax-list">
                      <li><code>#</code> {{ label('pattern_token_digit') }}</li>
                      <li><code>A</code> {{ label('pattern_token_uppercase') }}</li>
                      <li><code>a</code> {{ label('pattern_token_lowercase') }}</li>
                      <li><code>*</code> {{ label('pattern_token_alphanumeric') }}</li>
                      <li><code>X</code> {{ label('pattern_token_hex') }}</li>
                      <li><code>[A-Z]</code> {{ label('pattern_token_range') }}</li>
                      <li><code>\#</code> {{ label('pattern_token_escape') }}</li>
                    </ul>
                  </div>
                </template>
                <template #below v-if="settings.share_url_pattern">
                  <div class="pattern-preview">
                    <span>{{ label('share_url_pattern_preview') }}</span>
                    <div class="preview-box">
                      <code>{{ patternPreview }}</code>
                      <button type="button" class="refresh-preview" :aria-label="label('backups.refresh')" @click="generatePatternPreview">
                        <RefreshCw aria-hidden="true" />
                      </button>
                    </div>
                  </div>
                </template>
              </SettingsField>
            </template>
          </SettingsGroup>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'emails'" data-section="emails" role="tabpanel" id="sp-panel-emails" aria-labelledby="sp-tab-emails">
          <SettingsGroup id="emails" :icon="Mail" :title="label('groups.emails')" field-help>
            <SettingsField
              v-for="event in emailEvents" :key="event" type="checkbox"
              :id="`emails_${event}_enabled`" v-model="settings[`emails_${event}_enabled`]"
              :label="label(`enable_${event}_emails`)" :help="label(`${event}_emails_description`)"
            />
          </SettingsGroup>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'smtp'" data-section="smtp" role="tabpanel" id="sp-panel-smtp" aria-labelledby="sp-tab-smtp">
          <SettingsGroup id="smtp" :icon="Server" :title="label('groups.mail_server')" field-help>
            <SettingsField v-bind="field('mail_transport')" type="select" v-model="settings.mail_transport">
              <option value="smtp">{{ label('mail_transport_smtp') }}</option>
              <option value="microsoft_graph">{{ label('mail_transport_microsoft_graph') }}</option>
              <template #help v-if="usesMicrosoftGraph">
                <a href="https://github.com/ErugoOSS/Erugo/blob/main/docs/microsoft_365_mail.md" target="_blank" rel="noopener noreferrer">
                  {{ label('mail_graph_setup_guide') }}
                </a>
              </template>
            </SettingsField>
            <template v-if="usesMicrosoftGraph">
              <SettingsField
                v-bind="field('mail_graph_tenant_id')" v-model="settings.mail_graph_tenant_id"
                autocomplete="off" spellcheck="false" placeholder="00000000-0000-0000-0000-000000000000"
              />
              <SettingsField
                v-bind="field('mail_graph_client_id')" v-model="settings.mail_graph_client_id"
                autocomplete="off" spellcheck="false" placeholder="00000000-0000-0000-0000-000000000000"
              />
            </template>
            <template v-else>
              <SettingsField v-bind="field('smtp_host')" v-model="settings.smtp_host" />
              <SettingsField v-bind="field('smtp_port')" type="number" v-model="settings.smtp_port" />
              <SettingsField v-bind="field('smtp_encryption')" type="select" v-model="settings.smtp_encryption">
                <option value="tls">TLS</option>
                <option value="ssl">SSL</option>
                <option value="">{{ label('smtp_encryption_none') }}</option>
              </SettingsField>
            </template>
          </SettingsGroup>

          <SettingsGroup :icon="KeyRound" :title="label('groups.credentials')" field-help>
            <!-- Hidden decoy fields to prevent browser password save prompts -->
            <input type="text" name="prevent_autofill_1" style="display:none" tabindex="-1" autocomplete="off" />
            <input type="password" name="prevent_autofill_2" style="display:none" tabindex="-1" autocomplete="off" />
            <SettingsField
              v-if="usesMicrosoftGraph"
              v-bind="field('mail_graph_client_secret')" type="password" v-model="settings.mail_graph_client_secret" autocomplete="new-password"
              :placeholder="secretPlaceholder(secretSettings.mail_graph_client_secret?.isSet && !secretSettings.mail_graph_client_secret?.clear)"
              :disabled="secretSettings.mail_graph_client_secret?.clear"
            >
              <template #below v-if="secretSettings.mail_graph_client_secret?.isSet">
                <template v-if="secretSettings.mail_graph_client_secret.clear">
                  {{ label('mail_graph_client_secret_will_be_removed') }}
                  <button type="button" class="sp-link-button" @click="toggleClearSecret('mail_graph_client_secret')">{{ label('secret_keep') }}</button>
                </template>
                <button v-else type="button" class="sp-link-button" @click="toggleClearSecret('mail_graph_client_secret')">{{ label('mail_graph_client_secret_remove') }}</button>
              </template>
            </SettingsField>
            <template v-else>
            <SettingsField v-bind="field('smtp_username')" v-model="settings.smtp_username" autocomplete="off" />
            <SettingsField
              v-bind="field('smtp_password')" type="password" v-model="settings.smtp_password" autocomplete="new-password"
              :placeholder="secretPlaceholder(secretSettings.smtp_password?.isSet && !secretSettings.smtp_password?.clear)"
              :disabled="secretSettings.smtp_password?.clear"
            >
              <template #below v-if="secretSettings.smtp_password?.isSet">
                <template v-if="secretSettings.smtp_password.clear">
                  {{ label('secret_will_be_removed') }}
                  <button type="button" class="sp-link-button" @click="toggleClearSecret('smtp_password')">{{ label('secret_keep') }}</button>
                </template>
                <button v-else type="button" class="sp-link-button" @click="toggleClearSecret('smtp_password')">{{ label('secret_remove') }}</button>
              </template>
            </SettingsField>
            </template>
          </SettingsGroup>

          <SettingsGroup :icon="Send" :title="label('groups.sender')" field-help>
            <!-- Microsoft 365 shows the mailbox's own display name, so there is no sender name for it. -->
            <SettingsField
              v-if="usesMicrosoftGraph"
              v-bind="field('mail_graph_sender')" type="email" v-model="settings.mail_graph_sender"
              autocomplete="off" placeholder="noreply@contoso.com"
            />
            <template v-else>
              <SettingsField v-bind="field('smtp_sender_name')" v-model="settings.smtp_sender_name" />
              <SettingsField v-bind="field('smtp_sender_address')" v-model="settings.smtp_sender_address" inputmode="email" />
            </template>
            <div class="mail-test">
              <button type="button" :disabled="testEmail.sending" @click="handleSendTestEmail">
                <Loader2 v-if="testEmail.sending" class="spinner" aria-hidden="true" />
                <Send v-else aria-hidden="true" />
                {{ testEmail.sending ? label('mail_test.sending') : label('mail_test.button') }}
              </button>
              <p class="note">{{ label('mail_test.description') }}</p>
              <div v-if="testEmail.ok !== null" class="mail-test-result" :class="testEmail.ok ? 'is-ok' : 'is-error'" role="status">
                <p>{{ testEmail.summary }}</p>
                <p v-if="testEmail.detail" class="mail-test-detail">{{ testEmail.detail }}</p>
              </div>
            </div>
          </SettingsGroup>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'auth'" data-section="auth" role="tabpanel" id="sp-panel-auth" aria-labelledby="sp-tab-auth">
          <SettingsGroup id="auth" :icon="LogIn" :title="label('login_page')" field-help>
            <SettingsField
              id="login_page_mode_select" :label="label('login_page_mode')" type="select" v-model="settings.login_page_mode"
              :help="label('login_page_description')" :hint="label('login_page_mode_help')" anchor="login_page_mode"
            >
              <option value="all">{{ label('login_page_mode_all') }}</option>
              <option value="providers_only">{{ label('login_page_mode_providers_only') }}</option>
              <option value="providers_first">{{ label('login_page_mode_providers_first') }}</option>
            </SettingsField>
          </SettingsGroup>

          <SettingsGroup id="self_registration" :icon="UserPlus" :title="label('self_registration')" field-help>
            <SettingsField
              id="self_registration_enabled" :label="label('self_registration_enabled')" :help="label('self_registration_description')"
              type="checkbox" v-model="settings.self_registration_enabled"
            />
            <template v-if="settings.self_registration_enabled">
              <SettingsField id="self_registration_allow_any_domain" :label="label('self_registration_allow_any_domain')" type="checkbox" v-model="settings.self_registration_allow_any_domain" />
              <SettingsField
                v-if="!settings.self_registration_allow_any_domain"
                v-bind="field('self_registration_allowed_domains')" v-model="settings.self_registration_allowed_domains"
                :placeholder="label('self_registration_allowed_domains_placeholder')" :hint="label('self_registration_allowed_domains_help')"
              />
            </template>
          </SettingsGroup>

          <SettingsGroup id="two_factor_policy" :icon="ShieldCheck" :title="label('groups.security')" field-help>
            <SettingsField
              id="mfa_required_for" type="select" :label="label('two_factor_policy')" v-model="settings.mfa_required_for"
              :help="label('two_factor_policy_description')" :hint="label('two_factor_required_for_help')"
            >
              <option value="none">{{ label('two_factor_required_for_none') }}</option>
              <option value="admins">{{ label('two_factor_required_for_admins') }}</option>
              <option value="everyone">{{ label('two_factor_required_for_everyone') }}</option>
            </SettingsField>
            <SettingsField
              id="passkey_login_enabled" type="checkbox" :label="label('passkey_login_enabled')" v-model="settings.passkey_login_enabled"
              :help="label('passkey_login_description')" :hint="label('passkey_login_enabled_help')"
            />
            <SettingsField
              id="api_tokens_enabled" type="checkbox" :label="label('api_tokens_enabled')" v-model="settings.api_tokens_enabled"
              :help="label('api_tokens_description')" :hint="label('api_tokens_enabled_help')"
            />
          </SettingsGroup>

          <div id="auth_providers"><AuthProviders /></div>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'notifications'" data-section="notifications" role="tabpanel" id="sp-panel-notifications" aria-labelledby="sp-tab-notifications">
          <SettingsGroup id="notifications" :icon="Bell" :title="$t('notification_channels.admin.users_title')" field-help>
            <SettingsField
              id="notification_channels_user_enabled" type="checkbox" v-model="settings.notification_channels_user_enabled"
              :label="$t('notification_channels.admin.user_enabled')" :hint="$t('notification_channels.admin.user_enabled_help')"
              :help="$t('notification_channels.description')"
            />
            <SettingsField
              id="notification_channels_allow_private" type="checkbox" v-model="settings.notification_channels_allow_private"
              :label="$t('notification_channels.admin.allow_private')" :hint="$t('notification_channels.admin.allow_private_help')"
              :help="$t('notification_channels.admin.allow_private_description')"
            />
          </SettingsGroup>
          <div id="instance_channels"><NotificationChannels scope="instance" /></div>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'backups'" data-section="backups" role="tabpanel" id="sp-panel-backups" aria-labelledby="sp-tab-backups">
          <DatabaseBackups ref="backupPanel" :active="activeSection === 'backups'" />
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'licence'" data-section="licence" role="tabpanel" id="sp-panel-licence" aria-labelledby="sp-tab-licence">
          <SettingsGroup id="licence" :icon="Key" :title="label('licence.heading')" v-if="licenceStatus && licenceView">
            <template #help>
              <p>{{ label('licence.description') }}</p>
              <p>{{ label('licence.description_key') }}</p>
              <p><a href="https://erugo.app/erugo-mobile-app/pro-app-licence" target="_blank" rel="noopener noreferrer">{{ label('licence.learn_more') }}</a></p>
            </template>
            <div class="licence-card">
              <div class="lc-section">
                <div class="lc-head">
                  <div>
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
          </SettingsGroup>
        </div>
    </div>
    </SettingsLoading>
  </div>
</template>

<style scoped lang="scss">
.mail-test {
  margin-inline: var(--group-pad);
  padding-block: 16px;
  border-top: 1px solid var(--sp-card-line);

  button {
    display: inline-flex;
    align-items: center;
    gap: 0.5rem;

    svg {
      width: 1rem;
      height: 1rem;
    }

    .spinner {
      animation: spin 1s linear infinite;
    }
  }

  .note {
    margin: 8px 0 0;
    font-size: 13px;
    opacity: 0.75;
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
      color: var(--color-success, #198754);
    }

    &.is-error {
      color: var(--color-danger, #dc3545);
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
      
      color: var(--sp-accent);
      svg { width: 16px; height: 16px; margin: 0; }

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

.licence-card {
  --lc-line: color-mix(in srgb, currentColor 12%, transparent);
  --lc-muted: var(--panel-text-color-alt);
  --lc-ok: #2e9e5b;
  --lc-warning: #b97a00;
  --lc-error: #b3363c;
  --lc-neutral: #7d778a;
  border-radius: 0 0 var(--sp-radius) var(--sp-radius);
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
