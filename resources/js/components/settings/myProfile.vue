<script setup>
import { ref, onMounted, defineExpose, nextTick, computed, watch } from 'vue'
import { getMyProfile, updateMyProfile, getAvailableAuthProviders, unlinkProvider, getNotificationChannels } from '../../api'
import { User, CircleX, UserRoundCheck, UserRoundPen, Fingerprint, Link, Unlink, ShieldCheck, LayoutPanelLeft, KeyRound, Bell } from 'lucide-vue-next'
import { useToast } from 'vue-toastification'
import { sanitizeSvg } from '../../lib/sanitize'
import { store } from '../../store'

import { useTranslate } from '@tolgee/vue'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import SettingsField from './SettingsField.vue'
import SettingsGroup from './SettingsGroup.vue'
import SettingsLoading from './SettingsLoading.vue'
import SlideUpSheet from '../SlideUpSheet.vue'
import BusyButton from '../busyButton.vue'
import { useBusy } from '../../composables/useBusy'
import SectionTabs from './SectionTabs.vue'
import TwoFactorSettings from './TwoFactorSettings.vue'
import ApiTokenSettings from './ApiTokenSettings.vue'
import UploadLayoutPreferences from './UploadLayoutPreferences.vue'
import NotificationChannels from './NotificationChannels.vue'
import { useSetting } from '../../composables/useSetting'
import { vPanelShow } from './panelShow'
import { useSectionTabs } from '../../composables/useSectionTabs'

const { t } = useTranslate()
const confirmDialog = useConfirmDialog()

const toast = useToast()
const profile = ref(null)
const passwordOpen = ref(false)
const emptyPassword = () => ({ current_password: '', password: '', password_confirmation: '' })
const password = ref(emptyPassword())
const passwordErrors = ref({})
const passwordFields = ['current_password', 'password', 'password_confirmation']
watch(passwordOpen, (open) => {
  if (!open) {
    password.value = emptyPassword()
    passwordErrors.value = {}
  }
})
const errors = ref({})
const { busy: savingPassword, run: runSavePassword } = useBusy()
const availableAuthProviders = ref([])
const providersLoaded = ref(false)

// Changing the email needs the current password, so ask for it once the
// email field differs from the saved one.
const savedEmail = ref('')
const emailPassword = ref('')
const emailChanging = computed(
  () => !!profile.value && (profile.value.email || '').trim().toLowerCase() !== savedEmail.value
)
const firstError = (e) => (Array.isArray(e) ? e[0] : e)

// Notification channels are for admins, and for everyone else unless an admin
// has turned them off. Restricted users have no shares to be told about.
const { value: userChannelsEnabled } = useSetting('notification_channels_user_enabled', 'system.notifications', true)
// Someone who set channels up before they were turned off still gets the
// tab, so they can see why nothing is sent and delete what they have.
const hasLeftoverChannels = ref(false)
watch(
  userChannelsEnabled,
  async (enabled) => {
    if (enabled !== false || store.isAdmin() || store.isRestricted()) return
    try {
      hasLeftoverChannels.value = (await getNotificationChannels('user')).channels.length > 0
    } catch (error) {
      // No tab, then. There is nothing here the user needs to be told about.
    }
  },
  { immediate: true }
)
const showNotifications = computed(
  () =>
    !store.isRestricted() &&
    (store.isAdmin() || userChannelsEnabled.value !== false || hasLeftoverChannels.value)
)

onMounted(async () => {
  await loadEverything()
  if (store.autoShowProfileEdit) {
    passwordOpen.value = true
    store.autoShowProfileEdit = false
  }
})

const loadEverything = async () => {
  await loadProfile()
  nextTick(async () => {
    await loadAvailableAuthProviders()
  })
}

const loadProfile = async () => {
  profile.value = await getMyProfile()
  savedEmail.value = (profile.value.email || '').toLowerCase()
}

const loadAvailableAuthProviders = async () => {
  let providers = await getAvailableAuthProviders()
  if (profile.value.linked_accounts.length > 0) {
    availableAuthProviders.value = providers.map((p) => {
      return {
        ...p,
        is_linked: profile.value.linked_accounts.some((ap) => ap.id === p.id)
      }
    })
  } else {
    availableAuthProviders.value = providers
  }
  providersLoaded.value = true
}

const canSave = computed(() => !!profile.value?.email?.trim() && !!profile.value?.name?.trim())
const saveUser = async () => {
  if (!canSave.value) return
  errors.value = {}

  if (emailChanging.value && !emailPassword.value) {
    errors.value.current_password = t.value('settings.users.current_password_required')
  }

  if (Object.keys(errors.value).length > 0) {
    toast.error(t.value('settings.users.profile_errors'))
    return
  }

  try {
    const profileData = {
      name: profile.value.name,
      email: profile.value.email
    }
    if (emailChanging.value) {
      profileData.current_password = emailPassword.value
    }
    const updatedUser = await updateMyProfile(profileData)
    profile.value = updatedUser
    savedEmail.value = (updatedUser.email || '').toLowerCase()
    emailPassword.value = ''
    toast.success(t.value('settings.users.profile_updated'))
  } catch (error) {
    toast.error(t.value('settings.users.profile_update_failed'))
    errors.value = error?.data?.errors || {}
  }
}

const savePassword = () => runSavePassword(async () => {
  const draft = password.value
  passwordErrors.value = {}
  if (draft.password !== draft.password_confirmation) {
    passwordErrors.value.password_confirmation = t.value('settings.users.password_confirmation_mismatch')
    return
  }
  try {
    await updateMyProfile({ ...draft })
    // A password change shouldn't overwrite a pending name or email edit.
    emailPassword.value = ''
    passwordOpen.value = false
    toast.success(t.value('settings.users.password_updated'))
  } catch (error) {
    passwordErrors.value = error?.data?.errors || {}
    toast.error(t.value('settings.users.password_update_failed'))
  }
})

defineEmits(['navItemClicked'])

const sectionTabs = computed(() => [
  { key: 'my_account', icon: User, label: t.value('settings.title.myProfile') },
  { key: 'two_factor', icon: ShieldCheck, label: t.value('settings.title.two_factor') },
  { key: 'linked_accounts', icon: Link, label: t.value('settings.title.linked_accounts') },
  { key: 'api_tokens', icon: KeyRound, label: t.value('settings.title.api_tokens') },
  // Restricted users never see the upload page
  ...(store.isRestricted()
    ? []
    : [{ key: 'upload_layout', icon: LayoutPanelLeft, label: t.value('upload_layout.profile_tab') }]),
  ...(showNotifications.value
    ? [{ key: 'notifications', icon: Bell, label: t.value('notification_channels.title') }]
    : [])
])
const { activeSection, selectSection } = useSectionTabs('myProfile', sectionTabs)
defineExpose({ saveUser, activeSection, canSave })

const handleLinkProvider = async (provider) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.account.create_link'),
    message: t.value('settings.users.link_provider_confirm'),
    okText: t.value('settings.account.create_link'),
    cancelText: t.value('settings.cancel')
  })
  if (confirmed) {
    try {
      window.location.href = `/auth/provider/${provider.id}/link`
    } catch (error) {
      console.error('Failed to link provider', error)
    }
  }
}

const handleUnlinkProvider = async (provider) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.account.unlink'),
    message: t.value('settings.users.unlink_provider_confirm'),
    okText: t.value('settings.account.unlink'),
    cancelText: t.value('settings.cancel')
  })
  if (confirmed) {
    try {
      await unlinkProvider(provider.id)
      toast.success(t.value('settings.users.provider_unlinked'))
      await loadEverything()
    } catch (error) {
      if (error.code === 'CANNOT_UNLINK_ONLY_AUTH') {
        toast.error(t.value('settings.users.provider_unlink_only_method'))
      } else {
        toast.error(t.value('settings.users.provider_unlink_failed'))
      }
    }
  }
}
</script>

<template>
  <SettingsLoading :ready="!!profile" variant="profile" :rows="3">
  <div v-if="profile">
    <SectionTabs :model-value="activeSection" :tabs="sectionTabs" @update:model-value="selectSection" />
    <div class="sp-sections">
        <div class="sp-section" v-panel-show="activeSection === 'my_account'" data-section="my_account" role="tabpanel" id="sp-panel-my_account" aria-labelledby="sp-tab-my_account">
          <SettingsGroup id="my_account" :icon="User" :title="$t('settings.account.details')" :help="$t('settings.account.myProfile_description')">
            <SettingsField id="email" :label="$t('settings.account.email')" v-model="profile.email" inputmode="email" autocomplete="email" :error="firstError(errors.email)" @input="errors.email = null" />
            <SettingsField
              v-if="emailChanging" id="email_current_password" type="password" :label="$t('settings.users.current_password')"
              v-model="emailPassword" autocomplete="current-password" :error="firstError(errors?.current_password)"
            />
            <SettingsField id="name" :label="$t('settings.account.name')" v-model="profile.name" autocomplete="name" :error="firstError(errors.name)" @input="errors.name = null" />
            <div class="account-actions">
              <button class="secondary" type="button" @click="passwordOpen = true">
                <UserRoundPen />
                {{ $t('settings.account.change_password') }}
              </button>
            </div>
          </SettingsGroup>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'two_factor'" data-section="two_factor" role="tabpanel" id="sp-panel-two_factor" aria-labelledby="sp-tab-two_factor">
          <SettingsGroup id="two_factor" :icon="ShieldCheck" :title="$t('settings.title.two_factor')">
            <template #help>
              <p>{{ $t('settings.two_factor.description') }}</p>
              <p>{{ $t('settings.two_factor.app_note') }}</p>
            </template>
            <div class="sp-card-body"><TwoFactorSettings /></div>
          </SettingsGroup>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'linked_accounts'" data-section="linked_accounts" role="tabpanel" id="sp-panel-linked_accounts" aria-labelledby="sp-tab-linked_accounts">
          <SettingsGroup id="linked_accounts" :icon="Link" :title="$t('settings.title.linked_accounts')" :help="$t('settings.account.linked_accounts_description')">
            <div class="sp-card-body">
              <div class="linked-accounts" v-if="availableAuthProviders.length > 0 && profile">
                <svg id="gradientDefs">
                  <linearGradient id="icon-gradient">
                    <stop offset="0%" style="stop-color: var(--link-color); stop-opacity: 1" />
                    <stop offset="100%" style="stop-color: var(--link-color-hover); stop-opacity: 1" />
                  </linearGradient>
                </svg>
                <div class="provider" v-for="provider in availableAuthProviders" :key="provider.id">
                  <div class="row w-100 align-items-center">
                    <div class="col-auto">
                      <div class="icon">
                        <Fingerprint v-if="!provider.icon" />
                        <svg v-else v-html="sanitizeSvg(provider.icon)" class="custom"></svg>
                      </div>
                    </div>
                    <div class="col">
                      <small>
                        {{ provider.is_linked ? t('settings.users.linked') : t('settings.users.not_linked') }}
                      </small>
                      <h6>
                        {{ provider.name }}
                      </h6>
                    </div>
                    <div class="col-5">
                      <button class="block" @click="handleLinkProvider(provider)" v-if="!provider.is_linked">
                        <Link />
                        {{ $t('settings.account.create_link') }}
                      </button>
                      <button class="secondary block" @click="handleUnlinkProvider(provider)" v-if="provider.is_linked">
                        <Unlink />
                        {{ $t('settings.account.unlink') }}
                      </button>
                    </div>
                  </div>
                </div>
              </div>
              <p v-else-if="providersLoaded" class="linked-accounts-empty">
                {{ $t('settings.account.no_providers') }}
              </p>
            </div>
          </SettingsGroup>
        </div>

        <div class="sp-section" v-panel-show="activeSection === 'api_tokens'" data-section="api_tokens" role="tabpanel" id="sp-panel-api_tokens" aria-labelledby="sp-tab-api_tokens">
          <SettingsGroup id="api_tokens" :icon="KeyRound" :title="$t('settings.title.api_tokens')">
            <template #help>
              <p>{{ $t('settings.api_tokens.description') }}</p>
              <p>{{ $t('settings.api_tokens.limits_note') }}</p>
              <p>{{ $t('settings.api_tokens.password_note') }}</p>
            </template>
            <div class="sp-card-body"><ApiTokenSettings :email="savedEmail" /></div>
          </SettingsGroup>
        </div>

        <div class="sp-section" v-if="!store.isRestricted()" v-panel-show="activeSection === 'upload_layout'" data-section="upload_layout" role="tabpanel" id="sp-panel-upload_layout" aria-labelledby="sp-tab-upload_layout">
          <SettingsGroup id="upload_layout" :icon="LayoutPanelLeft" :title="$t('upload_layout.profile_tab')" :help="$t('upload_layout.profile_description')">
            <UploadLayoutPreferences />
          </SettingsGroup>
        </div>

        <div class="sp-section" v-if="showNotifications" v-panel-show="activeSection === 'notifications'" data-section="notifications" role="tabpanel" id="sp-panel-notifications" aria-labelledby="sp-tab-notifications">
          <div id="notifications"><NotificationChannels scope="user" /></div>
        </div>
    </div>
  </div>
  </SettingsLoading>

  <SlideUpSheet v-model:open="passwordOpen" :before-close="() => !savingPassword">
    <template #title><UserRoundPen aria-hidden="true" />{{ $t('settings.account.change_password') }}</template>
    <form id="change-password" class="sheet-form" @submit.prevent="savePassword">
      <label v-for="field in passwordFields" :key="field">
        {{ $t('settings.users.' + field) }}
        <input
          type="password"
          v-model="password[field]"
          :autocomplete="field === 'current_password' ? 'current-password' : 'new-password'"
          :data-autofocus="field === 'current_password' ? '' : undefined"
          :minlength="field === 'current_password' ? undefined : 8"
          required
          :disabled="savingPassword"
          :aria-invalid="!!passwordErrors[field]"
          @input="passwordErrors[field] = null"
        />
        <span v-if="passwordErrors[field]" class="field-error" role="alert">{{ firstError(passwordErrors[field]) }}</span>
      </label>
    </form>
    <template #footer-end>
      <BusyButton type="submit" form="change-password" :busy="savingPassword" :busy-label="$t('settings.button.saving')">
        <template #icon><UserRoundCheck aria-hidden="true" /></template>
        {{ $t('settings.users.update_password') }}
      </BusyButton>
      <button type="button" class="secondary" :disabled="savingPassword" @click="passwordOpen = false">
        <CircleX aria-hidden="true" />{{ $t('settings.cancel') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.account-actions {
  margin-inline: var(--group-pad);
  padding-block: 16px;
  border-top: 1px solid var(--sp-card-line);
  display: flex;
  justify-content: flex-end;
  button { margin: 0; }
}

.linked-accounts-empty {
  margin: 0;
  font-size: 14px;
  line-height: 1.5;
  color: var(--sp-card-muted);
}

.provider {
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

.provider {
  background: var(--panel-section-background-color-alt);
  height: 80px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  border-radius: var(--panel-border-radius);

  h6 {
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

#gradientDefs {
  opacity: 0;
  position: absolute;
  top: 0;
  left: 0;
  width: 0;
  height: 0;
}
</style>
