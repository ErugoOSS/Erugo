<script setup>
import { ref, computed, onMounted } from 'vue'
import { getUsers, createUser, deleteUser, updateUser, forceResetPassword, activateUser, resendActivation, resetUserTwoFactor, revokeUserApiTokens } from '../../api'
import { UserPen, Trash, UserPlus, CircleX, UserRoundCheck, FolderOpen, KeyRound, BadgeCheck, MailCheck, UserCog, Search, Users as UsersIcon, ShieldCheck, ShieldOff } from 'lucide-vue-next'
import { store } from '../../store'
import { useToast } from 'vue-toastification'
import { niceDate } from '../../utils'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import { useSetting } from '../../composables/useSetting'

import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'
import BusyButton from '../busyButton.vue'
import { useBusy } from '../../composables/useBusy'

const { t } = useTranslate()

const emit = defineEmits(['viewUserShares'])

const toast = useToast()
const confirmDialog = useConfirmDialog()
const users = ref([])
const errors = ref({})

// Subscribe to self_registration_enabled setting - auto-updates when settings change
const { value: selfRegistrationEnabled } = useSetting('self_registration_enabled', 'system.auth', false)

const newUser = ref({})
const editUser = ref({})

const { busy: savingUser, run: runSaveUser } = useBusy()
const { busy: resettingPassword, run: runResetPassword } = useBusy()

onMounted(async () => {
  loadUsers()
  newUser.value = getEmptyUser()
})

const loaded = ref(false)
const search = ref('')
const roleFilter = ref('all')
const statusFilter = ref('all')

const loadingUsers = ref(false)
const loadUsers = () => {
  loadingUsers.value = true
  return getUsers()
    .then((data) => {
      users.value = data.users
    })
    .catch((error) => {
      console.error(error)
      toast.error(t.value('settings.load_failed'))
    })
    .finally(() => {
      loadingUsers.value = false
      loaded.value = true
    })
}

const userRole = (user) => {
  if (user.admin) return 'admin'
  if (user.is_guest) return 'guest'
  if (user.is_restricted) return 'restricted'
  return 'user'
}

const roleLabel = (user) => t.value(`settings.users.${userRole(user)}`)

const initials = (user) =>
  (user.name || user.email || '?')
    .trim()
    .split(/\s+/)
    .map((part) => part[0])
    .slice(0, 2)
    .join('')
    .toUpperCase()

const visibleUsers = computed(() => {
  const query = search.value.trim().toLowerCase()
  return users.value.filter((user) => {
    if (roleFilter.value !== 'all' && userRole(user) !== roleFilter.value) return false
    if (statusFilter.value === 'active' && !user.active) return false
    if (statusFilter.value === 'inactive' && user.active) return false
    if (!query) return true
    return `${user.name || ''} ${user.email || ''}`.toLowerCase().includes(query)
  })
})

const handleDeleteUserClick = async (id) => {
  if (id === store.userId) {
    toast.error(t.value('settings.users.cannot_delete_yourself'))
    return
  }

  const confirmed = await confirmDialog.show({
    title: t.value('settings.users.delete'),
    message: t.value('confirm_delete_user'),
    okText: t.value('settings.users.delete'),
    cancelText: t.value('settings.close')
  })

  if (confirmed) {
    deleteUser(id).then(
      (data) => {
        loadUsers()
        toast.success(t.value('settings.users.user_deleted_successfully'))
      },
      (error) => {
        toast.error(t.value('settings.users.failed_to_delete_user'))
      }
    )
  }
}

const handleEditUserClick = (user) => {
  editUser.value = user
  editUser.value.admin = user.admin == 1
  editUser.value.must_change_password = user.must_change_password == 1
  editUserFormActive.value = true
}

const addUser = () => {
  newUserFormActive.value = true
}

//expose addUser to parent
defineExpose({
  addUser
})

const newUserFormActive = ref(false)

const newUserFormClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    newUserFormActive.value = false
  }
}

const editUserFormActive = ref(false)

const editUserFormClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    editUserFormActive.value = false
  }
}

const resetPasswordFormActive = ref(false)
const resetPasswordUser = ref(null)

// The Manage sheet lists everything an admin can do to one user. Picking an
// option closes it and carries on as the old row buttons did.
const manageUser = ref(null)
const manageFormActive = ref(false)

const handleManageClick = (user) => {
  manageUser.value = user
  manageFormActive.value = true
}

const manageFormClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    manageFormActive.value = false
  }
}

const fromManage = (action) => {
  const user = manageUser.value
  manageFormActive.value = false
  if (user) {
    action(user)
  }
}

const resetPasswordFormClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    resetPasswordFormActive.value = false
    resetPasswordUser.value = null
  }
}

const saveUser = () => {
  errors.value = {}

  if (newUserFormActive.value) {
    return createUser(newUser.value).then(
      (data) => {
        loadUsers()
        newUserFormActive.value = false
        newUser.value = getEmptyUser()
        toast.success(t.value('settings.users.user_created_successfully'))
      },
      (error) => {
        errors.value = error.data.errors
        toast.error(t.value('settings.users.failed_to_create_user'))
      }
    )
  } else if (editUserFormActive.value) {
    return updateUser(editUser.value).then(
      (data) => {
        loadUsers()
        editUserFormActive.value = false
        editUser.value = getEmptyUser()
        toast.success(t.value('settings.users.user_updated_successfully'))
      },
      (error) => {
        errors.value = error.data.errors
        toast.error(t.value('settings.users.failed_to_update_user'))
      }
    )
  }
}

const getEmptyUser = () => {
  return {
    email: '',
    password: '',
    password_confirmation: '',
    name: '',
    admin: false,
    must_change_password: false
  }
}

// Self-registered accounts stay inactive until their email is verified.
// Older versions didn't enforce that, so after an upgrade some people can't
// log in. An admin can activate them here or send them a new code.
const handleActivateUser = async (user) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.users.activate'),
    message: t.value('settings.users.confirm_activate', { name: user.name, email: user.email }),
    okText: t.value('settings.users.activate'),
    cancelText: t.value('settings.close')
  })

  if (!confirmed) return

  activateUser(user.id).then(
    () => {
      loadUsers()
      toast.success(t.value('settings.users.activate_success'))
    },
    () => {
      toast.error(t.value('settings.users.activate_failed'))
    }
  )
}

const handleResendActivation = (user) => {
  resendActivation(user.id).then(
    () => {
      toast.success(t.value('settings.users.resend_activation_success', { email: user.email }))
    },
    () => {
      toast.error(t.value('settings.users.resend_activation_failed'))
    }
  )
}

const handleViewUserShares = (user) => {
  emit('viewUserShares', user)
}

// For someone who lost their phone and their recovery codes.
const handleResetTwoFactor = async (user) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.users.reset_two_factor'),
    message: t.value(
      user.two_factor_required ? 'settings.users.confirm_reset_two_factor_required' : 'settings.users.confirm_reset_two_factor',
      { name: user.name, email: user.email }
    ),
    okText: t.value('settings.users.reset_two_factor'),
    cancelText: t.value('settings.close')
  })

  if (!confirmed) return

  resetUserTwoFactor(user.id).then(
    () => {
      loadUsers()
      toast.success(t.value('settings.users.reset_two_factor_success', { name: user.name }))
    },
    () => {
      toast.error(t.value('settings.users.reset_two_factor_failed'))
    }
  )
}

// For a token that leaked, when its owner can't revoke it themselves.
const handleRevokeApiTokens = async (user) => {
  const confirmed = await confirmDialog.show({
    title: t.value('settings.users.revoke_api_tokens'),
    message: t.value('settings.users.confirm_revoke_api_tokens', { name: user.name, email: user.email, count: user.api_tokens_count }),
    okText: t.value('settings.users.revoke_api_tokens'),
    cancelText: t.value('settings.close')
  })

  if (!confirmed) return

  revokeUserApiTokens(user.id).then(
    () => {
      loadUsers()
      toast.success(t.value('settings.users.revoke_api_tokens_success', { name: user.name }))
    },
    () => {
      toast.error(t.value('settings.users.revoke_api_tokens_failed'))
    }
  )
}

const handleForceResetPassword = (user) => {
  if (user.id === store.userId) {
    toast.error(t.value('settings.users.force_reset_password_failed'))
    return
  }

  resetPasswordUser.value = user
  resetPasswordFormActive.value = true
}

const confirmForceResetPassword = () => {
  if (!resetPasswordUser.value) return

  return forceResetPassword(resetPasswordUser.value.id).then(
    (data) => {
      loadUsers()
      toast.success(t.value('settings.users.force_reset_password_success'))
      resetPasswordFormActive.value = false
      resetPasswordUser.value = null
    },
    (error) => {
      toast.error(t.value('settings.users.force_reset_password_failed'))
    }
  )
}
</script>

<template>
  <SettingsLoading :ready="loaded" :loading="loadingUsers" variant="table">
  <section class="sp-card users-list">
    <div class="sp-toolbar">
      <label class="sp-search">
        <Search />
        <input
          v-model="search"
          type="search"
          :placeholder="$t('settings.users.search')"
          :aria-label="$t('settings.users.search')"
        />
      </label>
      <div class="sp-filters">
        <select v-model="roleFilter" class="sp-select" :aria-label="$t('settings.users.filter_role')">
          <option value="all">{{ $t('settings.users.all_roles') }}</option>
          <option value="admin">{{ $t('settings.users.admin') }}</option>
          <option value="user">{{ $t('settings.users.user') }}</option>
          <option value="restricted">{{ $t('settings.users.restricted') }}</option>
          <option value="guest">{{ $t('settings.users.guest') }}</option>
        </select>
        <select v-model="statusFilter" class="sp-select" :aria-label="$t('settings.users.filter_status')">
          <option value="all">{{ $t('settings.users.all_statuses') }}</option>
          <option value="active">{{ $t('settings.users.active') }}</option>
          <option value="inactive">{{ $t('settings.users.not_activated') }}</option>
        </select>
      </div>
    </div>

    <div v-if="visibleUsers.length > 0" class="sp-table-scroll">
      <table class="sp-table">
        <thead>
          <tr>
            <th>{{ $t('settings.users.user') }}</th>
            <th>{{ $t('settings.users.account') }}</th>
            <th>{{ $t('settings.users.status') }}</th>
            <th>{{ $t('settings.users.created') }}</th>
            <th class="sp-right">{{ $t('settings.users.actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="user in visibleUsers" :key="user.id">
            <td>
              <div class="sp-identity">
                <span class="user-avatar" aria-hidden="true">{{ initials(user) }}</span>
                <div class="user-text">
                  <div class="sp-name">
                    {{ user.name }}
                    <span v-if="user.id === store.userId" class="sp-pill accent small">{{ $t('settings.users.you') }}</span>
                  </div>
                  <small>
                    {{ user.email }}
                    <span class="user-id" :title="$t('settings.users.id')">#{{ user.id }}</span>
                  </small>
                </div>
              </div>
            </td>
            <td>
              <div class="pills">
                <span class="sp-pill" :class="{ accent: user.admin }">{{ roleLabel(user) }}</span>
                <span v-if="user.two_factor_enabled" class="sp-pill" :title="$t('settings.users.two_factor_on')">
                  <ShieldCheck />
                  {{ $t('settings.users.two_factor_short') }}
                </span>
                <span
                  v-else-if="user.two_factor_required"
                  class="sp-pill warning"
                  :title="$t('settings.users.two_factor_not_set_up_help')"
                >
                  <ShieldCheck />
                  {{ $t('settings.users.two_factor_not_set_up') }}
                </span>
                <span v-if="user.api_tokens_count" class="sp-pill" :title="$t('settings.users.api_tokens_help')">
                  <KeyRound />
                  {{ $t('settings.users.api_tokens_count', { count: user.api_tokens_count }) }}
                </span>
                <span v-if="user.must_change_password" class="sp-pill warning">
                  <KeyRound />
                  {{ $t('settings.users.must_change_password') }}
                </span>
              </div>
            </td>
            <td>
              <span class="sp-pill" :class="user.active ? 'success' : 'warning'">
                {{ user.active ? $t('settings.users.active') : $t('settings.users.not_activated') }}
              </span>
            </td>
            <td class="nowrap">{{ niceDate(user.created_at) }}</td>
            <td class="sp-right">
              <div class="sp-actions">
                <button class="secondary" @click="handleManageClick(user)">
                  <UserCog />
                  {{ $t('settings.users.manage') }}
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-else class="sp-empty">
      <UsersIcon />
      <p>{{ $t('settings.users.no_matches') }}</p>
    </div>

    <div v-if="loaded" class="sp-card-footer">
      <span>{{ $t('settings.users.count', { count: visibleUsers.length }) }}</span>
    </div>
  </section>
  </SettingsLoading>

  <div class="user-form-overlay" :class="{ active: newUserFormActive }" @click="newUserFormClickOutside">
    <div class="user-form">
      <h2>
        <UserPlus />
        {{ $t('settings.users.add') }}
      </h2>
      <p v-html="$t('settings.users.add_user_description')"></p>
      <p v-if="selfRegistrationEnabled">{{ $t('settings.users.add_user_self_registration_tip_on') }}</p>
      <p v-else>{{ $t('settings.users.add_user_self_registration_tip_off') }}</p>
      <div class="input-container">
        <label for="new_user_email">{{ $t('settings.users.email') }}</label>
        <input
          type="email"
          v-model="newUser.email"
          id="new_user_email"
          :placeholder="$t('settings.users.email')"
          required
          :class="{ error: errors.email }"
        />
        <div class="error-message" v-if="errors.email">
          {{ errors.email[0] }}
        </div>
      </div>
      <div class="input-container">
        <label for="new_user_name">{{ $t('settings.users.name') }}</label>
        <input
          type="text"
          v-model="newUser.name"
          id="new_user_name"
          :placeholder="$t('settings.users.name')"
          required
          :class="{ error: errors.name }"
        />
        <div class="error-message" v-if="errors.name">
          {{ errors.name[0] }}
        </div>
      </div>

      <div class="checkbox-container">
        <input type="checkbox" v-model="newUser.admin" id="admin" />
        <label for="admin">{{ $t('settings.users.admin') }}</label>
        <p class="help-text">
          {{ $t('settings.users.admin_help_text') }}
          <br />
          {{ $t('settings.users.admin_help_text_2') }}
        </p>
      </div>

      <div class="button-bar">
        <BusyButton :busy="savingUser" :busy-label="$t('settings.button.saving')" @click="runSaveUser(saveUser)">
          <template #icon><UserPlus /></template>
          {{ $t('settings.users.add') }}
        </BusyButton>
        <button class="secondary close-button" @click="newUserFormActive = false">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: editUserFormActive }" @click="editUserFormClickOutside">
    <div class="user-form">
      <h2>
        <UserPlus />
        {{ $t('settings.title.users.edit', { name: editUser.name }) }}
      </h2>
      <div class="input-container">
        <label for="edit_user_email">{{ $t('settings.users.email') }}</label>
        <input
          type="email"
          v-model="editUser.email"
          id="edit_user_email"
          :placeholder="$t('settings.users.email')"
          required
          :class="{ error: errors.email }"
        />
        <div class="error-message" v-if="errors.email">
          {{ errors.email }}
        </div>
      </div>
      <div class="input-container">
        <label for="edit_user_name">{{ $t('settings.users.name') }}</label>
        <input
          type="text"
          v-model="editUser.name"
          id="edit_user_name"
          :placeholder="$t('settings.users.name')"
          required
          :class="{ error: errors.name }"
        />
        <div class="error-message" v-if="errors.name">
          {{ errors.name }}c
        </div>
      </div>

      <div class="checkbox-container">
        <input type="checkbox" v-model="editUser.admin" id="edit_user_admin" />
        <label for="edit_user_admin">{{ $t('settings.users.admin') }}</label>
        <p class="help-text">
          {{ $t('settings.users.admin_help_text') }}
          <br />
          {{ $t('settings.users.admin_help_text_2') }}
        </p>
      </div>

      <div class="button-bar">
        <BusyButton :busy="savingUser" :busy-label="$t('settings.button.saving')" @click="runSaveUser(saveUser)">
          <template #icon><UserRoundCheck /></template>
          {{ $t('settings.users.save_changes') }}
        </BusyButton>
        <button class="secondary close-button" @click="editUserFormActive = false">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: manageFormActive }" @click="manageFormClickOutside">
    <div class="user-form manage-form">
      <h2>
        <UserCog />
        {{ $t('settings.users.manage') }}
      </h2>
      <p v-if="manageUser" class="manage-user">
        <strong>{{ manageUser.name }}</strong>
        <span>{{ manageUser.email }}</span>
        <span class="status" :class="manageUser.active ? 'status-active' : 'status-inactive'">
          {{ manageUser.active ? $t('settings.users.active') : $t('settings.users.not_activated') }}
        </span>
      </p>
      <template v-if="manageUser">
        <template v-if="!manageUser.active">
          <button @click="fromManage(handleActivateUser)">
            <BadgeCheck />
            {{ $t('settings.users.activate') }}
          </button>
          <button class="secondary" @click="fromManage(handleResendActivation)">
            <MailCheck />
            {{ $t('settings.users.resend_activation') }}
          </button>
        </template>
        <button
          :class="{ secondary: !manageUser.active }"
          :disabled="manageUser.id === store.userId"
          @click="fromManage(handleEditUserClick)"
        >
          <UserPen />
          {{ $t('settings.users.edit') }}
        </button>
        <button
          class="secondary"
          :disabled="manageUser.is_guest || manageUser.is_restricted"
          @click="fromManage(handleViewUserShares)"
        >
          <FolderOpen />
          {{ $t('settings.users.view_shares') }}
        </button>
        <button class="secondary" :disabled="manageUser.id === store.userId" @click="fromManage(handleForceResetPassword)">
          <KeyRound />
          {{ $t('settings.users.force_reset_password') }}
        </button>
        <button
          v-if="manageUser.two_factor_enabled"
          class="secondary"
          :disabled="manageUser.id === store.userId"
          @click="fromManage(handleResetTwoFactor)"
        >
          <ShieldOff />
          {{ $t('settings.users.reset_two_factor') }}
        </button>
        <button v-if="manageUser.api_tokens_count" class="secondary" @click="fromManage(handleRevokeApiTokens)">
          <KeyRound />
          {{ $t('settings.users.revoke_api_tokens') }}
        </button>
        <button class="secondary" :disabled="manageUser.id === store.userId" @click="fromManage((u) => handleDeleteUserClick(u.id))">
          <Trash />
          {{ $t('settings.users.delete') }}
        </button>
      </template>
      <button class="secondary close-button" @click="manageFormActive = false">
        <CircleX />
        {{ $t('settings.close') }}
      </button>
    </div>
  </div>

  <div class="user-form-overlay" :class="{ active: resetPasswordFormActive }" @click="resetPasswordFormClickOutside">
    <div class="user-form">
      <h2>
        <KeyRound />
        {{ $t('settings.users.force_reset_password') }}
      </h2>
      <p v-if="resetPasswordUser">
        {{ $t('settings.users.confirm_force_reset_password', { name: resetPasswordUser.name, email: resetPasswordUser.email }) }}
      </p>
      <div class="button-bar">
        <BusyButton :busy="resettingPassword" @click="runResetPassword(confirmForceResetPassword)">
          <template #icon><KeyRound /></template>
          {{ $t('settings.users.force_reset_password') }}
        </BusyButton>
        <button class="secondary close-button" @click="resetPasswordFormActive = false; resetPasswordUser = null">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.users-list {
  .user-avatar {
    width: 36px;
    height: 36px;
    flex-shrink: 0;
    display: inline-grid;
    place-items: center;
    border-radius: 50%;
    font-size: 12px;
    font-weight: 600;
    background: color-mix(in srgb, var(--link-color) 12%, transparent);
    color: var(--link-color);
  }

  .user-text {
    min-width: 0;
  }

  .user-id {
    opacity: 0.7;
  }

  .pills {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
}

.status {
  display: inline-block;
  font-size: 12px;
  padding: 2px 6px;
  border-radius: 5px;
  white-space: nowrap;
}
.status-active {
  background: var(--secondary-button-background-color);
  color: var(--secondary-button-text-color);
}
.status-inactive {
  background: var(--color-warning, #b45309);
  color: #fff;
}

.manage-user {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 4px;
  margin-bottom: 5px;
}

.user-form-overlay {
  border-radius: 10px 10px 0 0;
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background: var(--overlay-background-color);
  backdrop-filter: blur(10px);
  z-index: 230;
  opacity: 0;
  pointer-events: none;
  transition: all 0.3s ease;

  h2 {
    margin-bottom: 10px;
    font-size: 24px;
    color: var(--panel-text-color);
    display: flex;
    align-items: center;
    justify-content: center;

    svg {
      width: 24px;
      height: 24px;
      margin-right: 10px;
    }
  }
  .user-form {
    position: absolute;
    bottom: 0;
    left: 50%;
    transform: translate(-50%, 100%);
    width: min(500px, 100vw);
    background: var(--panel-background-color);
    color: var(--panel-text-color);
    padding: 20px;
    border-radius: 10px 10px 0 0;
    box-shadow: 0 0 100px 0 rgba(0, 0, 0, 0.5);
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: flex-start;
    gap: 10px;
    transition: all 0.3s ease;
    padding-bottom: 20px;
    button {
      display: block;
      width: 100%;
    }
  }

  &.active {
    opacity: 1;
    pointer-events: auto;
    .user-form {
      transform: translate(-50%, 0%);
    }
  }
}
</style>
