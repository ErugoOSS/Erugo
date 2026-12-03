<script setup>
import { ref, onMounted, defineEmits } from 'vue'
import { getUsers, createUser, deleteUser, updateUser, forceResetPassword, activateUser, resendActivation } from '../../api'
import { UserPen, Trash, UserPlus, CircleX, UserRoundCheck, FolderOpen, KeyRound, BadgeCheck, MailCheck, UserCog } from 'lucide-vue-next'
import { store } from '../../store'
import { useToast } from 'vue-toastification'
import { niceDate } from '../../utils'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import { useSetting } from '../../composables/useSetting'

import { useTranslate } from '@tolgee/vue'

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

onMounted(async () => {
  loadUsers()
  newUser.value = getEmptyUser()
})

const loadUsers = () => {
  getUsers().then((data) => {
    users.value = data.users
  })
}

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
    createUser(newUser.value).then(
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
    updateUser(editUser.value).then(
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

const handleForceResetPassword = (user) => {
  if (user.id === store.userId) {
    toast.error(t.value('settings.users.cannot_force_reset_own_password'))
    return
  }

  resetPasswordUser.value = user
  resetPasswordFormActive.value = true
}

const confirmForceResetPassword = () => {
  if (!resetPasswordUser.value) return

  forceResetPassword(resetPasswordUser.value.id).then(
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
  <div>
    <table>
      <thead>
        <tr>
          <th>{{ $t('settings.users.id') }}</th>
          <th>{{ $t('settings.users.email') }}</th>
          <th>{{ $t('settings.users.name') }}</th>
          <th>{{ $t('settings.users.account') }}</th>
          <th>{{ $t('settings.users.status') }}</th>
          <th>{{ $t('settings.users.created') }}</th>
          <th>{{ $t('settings.users.actions') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="user in users" :key="user.id">
          <td width="1" style="white-space: nowrap">{{ user.id }}</td>
          <td>
            {{ user.email }}
            <div class="tags" v-if="user.id === store.userId || user.admin || user.must_change_password">
              <span v-if="user.id === store.userId" class="you-tag">{{ $t('settings.users.you') }}</span>
              <span v-if="user.admin" class="admin-tag">{{ $t('settings.users.admin') }}</span>
              <span v-if="user.must_change_password" class="must-change-password-tag">
                {{ $t('settings.users.must_change_password') }}
              </span>
            </div>
          </td>
          <td>{{ user.name }}</td>
          <td>
            <template v-if="user.admin">
              {{ $t('settings.users.admin') }}
            </template>
            <template v-else-if="user.is_guest">
              {{ $t('settings.users.guest') }}
            </template>
            <template v-else-if="user.is_restricted">
              {{ $t('settings.users.restricted') }}
            </template>
            <template v-else>
              {{ $t('settings.users.user') }}
            </template>
          </td>
          <td>
            <span class="status" :class="user.active ? 'status-active' : 'status-inactive'">
              {{ user.active ? $t('settings.users.active') : $t('settings.users.not_activated') }}
            </span>
          </td>
          <td>{{ niceDate(user.created_at) }}</td>
          <td width="1" style="white-space: nowrap">
            <button class="secondary" @click="handleManageClick(user)">
              <UserCog />
              {{ $t('settings.users.manage') }}
            </button>
          </td>
        </tr>
      </tbody>
    </table>
  </div>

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
        <button @click="saveUser">
          <UserPlus />
          {{ $t('settings.users.add') }}
        </button>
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
        <button @click="saveUser">
          <UserRoundCheck />
          {{ $t('settings.users.save_changes') }}
        </button>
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
        {{ $t('settings.users.confirm_force_reset_password', { name: resetPasswordUser.name }) }}
      </p>
      <div class="button-bar">
        <button @click="confirmForceResetPassword">
          <KeyRound />
          {{ $t('settings.users.force_reset_password') }}
        </button>
        <button class="secondary close-button" @click="resetPasswordFormActive = false; resetPasswordUser = null">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.tags {
  display: flex;
  gap: 5px;
  margin-top: 5px;
}
.you-tag {
  display: inline-block;
  background: var(--primary-button-background-color);
  color: var(--primary-button-text-color);
  font-size: 12px;
  padding: 2px 5px;
  border-radius: 5px;
  transform: translateY(-1px);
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

.admin-tag {
  display: inline-block;
  background: var(--secondary-button-background-color);
  color: var(--secondary-button-text-color);
  font-size: 12px;
  padding: 2px 5px;
  border-radius: 5px;
  transform: translateY(-1px);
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
