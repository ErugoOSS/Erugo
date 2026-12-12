<script setup>
import { formatLocale } from '../../lib/languages'
import { computed, ref, useId } from 'vue'
import {
  BadgeCheck, ChevronDown, FolderOpen, KeyRound, MailCheck, ShieldAlert, ShieldCheck,
  ShieldOff, Trash2, UserPen, UserRound, TriangleAlert
} from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import {
  activateUser, deleteUser, forceResetPassword, resendActivation, resetUserTwoFactor, revokeUserApiTokens
} from '../../api'
import { store } from '../../store'
import { niceFileSize } from '../../utils'
import { userRole } from '../../lib/userList'
import { useConfirmDialog } from '../../composables/useConfirmDialog'
import { useSettingsNavigation } from '../../composables/useSettingsNavigation'
import { niceShortDate } from '../liveshare/fileHelpers'
import RowMenu from './RowMenu.vue'

const props = defineProps({ user: { type: Object, required: true } })
const emit = defineEmits(['edit', 'view-shares', 'refresh'])
const { t } = useTranslate()
const toast = useToast()
const dialog = useConfirmDialog()
const { navigateTo } = useSettingsNavigation()
const expanded = ref(false)
const detailsId = useId()
const working = ref(false)
const self = computed(() => props.user.id === store.userId)
const role = computed(() => userRole(props.user))
const stats = computed(() => props.user.share_stats)
const needsTwoFactor = computed(() => props.user.two_factor_required && !props.user.two_factor_enabled)
const initials = computed(() => (props.user.name || props.user.email || '?')
  .trim().split(/\s+/).slice(0, 2).map(part => Array.from(part)[0]).join('').toUpperCase())

const label = (key, args) => t.value(`settings.users.${key}`, args)

// Confirm against the account that was selected, even if the list refreshes.
const perform = async ({ title, message, submit, success, failure, requiredText }) => {
  if (working.value) return
  const { id, name, email, api_tokens_count: count } = props.user
  const confirmed = await dialog.show({
    title: label(title),
    message: label(message, { name, email, count }),
    okText: label(title),
    cancelText: t.value('settings.cancel'),
    requiredText
  })
  if (!confirmed || working.value) return
  working.value = true
  try {
    await submit(id)
    toast.success(label(success, { name, email }))
    emit('refresh')
  } catch {
    toast.error(label(failure))
  } finally {
    working.value = false
  }
}

const activate = () => perform({
  title: 'activate', message: 'confirm_activate', submit: activateUser,
  success: 'activate_success', failure: 'activate_failed'
})

const primary = computed(() => {
  if (self.value) {
    return { label: t.value('settings.title.myProfile'), icon: UserRound, action: () => navigateTo('myProfile') }
  }
  if (!props.user.active) return { label: label('activate'), icon: BadgeCheck, action: activate }
  return { label: label('edit'), icon: UserPen, action: () => emit('edit') }
})

const menuItems = computed(() => {
  const user = props.user
  return [
    !self.value && !user.active && {
      key: 'edit', label: label('edit'), icon: UserPen, action: () => emit('edit')
    },
    !user.active && {
      key: 'resend', label: label('resend_activation'), icon: MailCheck,
      action: () => perform({
        title: 'resend_activation', message: 'confirm_resend', submit: resendActivation,
        success: 'resend_activation_success', failure: 'resend_activation_failed'
      })
    },
    !self.value && {
      key: 'password', label: label('force_reset_password'), icon: KeyRound,
      action: () => perform({
        title: 'force_reset_password', message: 'confirm_force_reset_password', submit: forceResetPassword,
        success: 'force_reset_password_success', failure: 'force_reset_password_failed'
      })
    },
    !self.value && user.two_factor_enabled && {
      key: 'two-factor', label: label('reset_two_factor'), icon: ShieldOff,
      action: () => perform({
        title: 'reset_two_factor', message: user.two_factor_required ? 'confirm_reset_two_factor_required' : 'confirm_reset_two_factor',
        submit: resetUserTwoFactor, success: 'reset_two_factor_success', failure: 'reset_two_factor_failed'
      })
    },
    user.api_tokens_count > 0 && {
      key: 'tokens', label: label('revoke_api_tokens'), icon: KeyRound,
      action: () => perform({
        title: 'revoke_api_tokens', message: 'confirm_revoke_api_tokens', submit: revokeUserApiTokens,
        success: 'revoke_api_tokens_success', failure: 'revoke_api_tokens_failed'
      })
    },
    !self.value && {
      key: 'delete', label: label('delete_user'), icon: Trash2, divider: true, danger: true,
      action: () => perform({
        title: 'delete_user', message: 'confirm_delete', submit: deleteUser, requiredText: 'DELETE',
        success: 'user_deleted_successfully', failure: 'failed_to_delete_user'
      })
    }
  ].filter(Boolean)
})
</script>

<template>
  <li class="user-row" :class="{ expanded }" :aria-busy="working">
    <div class="summary">
      <button
        type="button"
        class="identity"
        :aria-expanded="expanded"
        :aria-controls="expanded ? detailsId : undefined"
        @click="expanded = !expanded"
      >
        <span class="sp-avatar" aria-hidden="true">{{ initials }}</span>
        <span class="identity-text">
          <span class="name">
            <strong :title="user.name">{{ user.name }}</strong>
            <span v-if="self" class="you">{{ label('you') }}</span>
          </span>
          <span class="email">
            <span :title="user.email">{{ user.email }}</span>
            <ChevronDown class="chevron" aria-hidden="true" />
          </span>
        </span>
      </button>

      <div class="status">
        <span class="state" :class="{ active: user.active }">
          {{ user.active ? label('active') : label('not_activated') }}
        </span>
        <span class="date">{{ label('created') }} {{ niceShortDate(user.created_at) }}</span>
      </div>

      <div class="access">
        <div class="role">
          {{ label(role) }}
          <ShieldCheck v-if="user.two_factor_enabled" role="img" :aria-label="label('two_factor_on')" :title="label('two_factor_on')" />
          <ShieldAlert
            v-else-if="needsTwoFactor" class="warning" role="img"
            :aria-label="label('two_factor_not_set_up')" :title="label('two_factor_not_set_up_help')"
          />
          <KeyRound
            v-if="user.api_tokens_count" role="img" :aria-label="label('api_tokens_count', { count: user.api_tokens_count })"
            :title="label('api_tokens_count', { count: user.api_tokens_count })"
          />
          <TriangleAlert
            v-if="user.must_change_password" class="warning" role="img"
            :aria-label="label('must_change_password')" :title="label('must_change_password')"
          />
        </div>
        <button v-if="!user.is_guest && !user.is_restricted" class="view-shares" type="button" @click="emit('view-shares')">
          <FolderOpen aria-hidden="true" />
          {{ label('view_shares') }}
        </button>
      </div>

      <div class="actions" :class="{ single: !menuItems.length }" :inert="working">
        <button
          type="button" class="secondary" :title="primary.label" :aria-label="primary.label"
          :aria-haspopup="self ? undefined : 'dialog'" @click="primary.action()"
        >
          <component :is="primary.icon" aria-hidden="true" />
          <span>{{ primary.label }}</span>
        </button>
        <RowMenu v-if="menuItems.length" :items="menuItems" :label="$t('settings.table.more_actions')" />
      </div>
    </div>

    <Transition name="reveal">
      <div v-if="expanded" :id="detailsId" class="details">
        <div class="details-inner">
          <section>
            <h3>{{ label('share_activity') }}</h3>
            <dl v-if="stats">
              <div>
                <dt>{{ $t('settings.stats.nav.shares') }}</dt>
                <dd>{{ label('share_totals', { total: stats.count, active: stats.active }) }}</dd>
              </div>
              <div>
                <dt>{{ $t('settings.table.downloads') }}</dt>
                <dd>{{ stats.downloads.toLocaleString(formatLocale.value) }}</dd>
              </div>
              <div>
                <dt>{{ label(stats.disk_bytes == null ? 'total_file_size' : 'on_disk') }}</dt>
                <dd>
                  {{ $t('share.files.count', { count: stats.files, value: stats.files }) }}
                  · {{ niceFileSize(stats.disk_bytes ?? stats.file_bytes) }}
                </dd>
              </div>
            </dl>
            <p v-else>{{ $t('settings.load_failed') }}</p>
          </section>
          <section>
            <h3>{{ label('sign_in_access') }} <small>{{ label('id') }} #{{ user.id }}</small></h3>
            <dl>
              <div>
                <dt>{{ label('password_label') }}</dt>
                <dd :class="{ warning: user.must_change_password }">
                  {{ label(user.must_change_password ? 'reset_required' : user.password_set ? 'password_set' : 'not_set') }}
                </dd>
              </div>
              <div>
                <dt>{{ $t('settings.title.two_factor') }}</dt>
                <dd :class="{ warning: needsTwoFactor }">
                  {{ needsTwoFactor ? label('setup_required') : $t(user.two_factor_enabled ? 'settings.system.enabled' : 'settings.system.disabled') }}
                </dd>
              </div>
              <div><dt>{{ $t('settings.title.api_tokens') }}</dt><dd>{{ user.api_tokens_count }}</dd></div>
            </dl>
          </section>
        </div>
      </div>
    </Transition>
  </li>
</template>

<style lang="scss" scoped>
.user-row {
  --muted: color-mix(in srgb, var(--sp-card-text) 70%, transparent);
  font-size: 14px;
  line-height: 1.45;
  overflow-wrap: anywhere;

  & + & { border-top: 1px solid var(--sp-card-line); }

  svg { width: 15px; height: 15px; margin: 0; }
  .warning { color: color-mix(in srgb, var(--color-warning, #b45309) 75%, var(--sp-card-text)); }
}

.summary {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 21% 19% 154px;
  align-items: center;
  gap: 16px;
  padding: 23px var(--list-gutter);
}

.identity, .view-shares {
  padding: 0;
  margin: 0;
  height: auto;
  justify-content: flex-start;
  text-align: left;
  line-height: inherit;
  background: none;
  border-radius: 5px;
  color: inherit;
}

.identity {
  min-width: 0;
  gap: 16px;
  &:hover, .expanded & .name { color: var(--sp-accent); }

  .sp-avatar {
    width: 48px;
    height: 48px;
    font-size: 16px;
  }
}

.identity-text, .status, .access {
  display: grid;
  gap: 4px;
  min-width: 0;
  font-weight: 500;
}

.name, .email, .role, .state, .view-shares {
  display: flex;
  gap: 6px;
  align-items: center;
  min-width: 0;
}

.name strong, .email span {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.expanded .name strong, .expanded .email span { white-space: normal; }

.name strong {
  font-size: 16px;
  font-weight: 600;
}

.you {
  padding: 1px 6px;
  border-radius: 5px;
  font-size: 11px;
  background: var(--sp-accent-soft);
  color: var(--sp-accent);
}

.email, .date {
  color: var(--muted);
  font-weight: 400;
  font-size: 13px;
}

.chevron { transition: transform 180ms ease; }
.expanded .chevron { transform: rotate(180deg); }

.state {
  color: color-mix(in srgb, var(--color-warning, #b45309) 75%, var(--sp-card-text));
  gap: 8px;

  &::before {
    content: '';
    width: 8px;
    height: 8px;
    flex: none;
    border-radius: 50%;
    background: currentColor;
  }

  &.active { color: color-mix(in srgb, var(--color-success) 78%, var(--sp-card-text)); }
}

.role {
  flex-wrap: wrap;
  gap: 4px 7px;
  svg { color: var(--muted); }
}

.view-shares {
  color: var(--sp-accent);
  font-size: 13px;
  font-weight: 500;
  min-height: 28px;
  margin-block: -5px;
  justify-self: start;
  &:hover { text-decoration: underline; text-underline-offset: 3px; }
}

.actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  &.single { padding-right: 42px; }
  &[inert] { opacity: 0.6; }

  .secondary {
    min-height: 38px;
    height: auto;
    width: 112px;
    padding: 6px 8px;
    margin: 0;
    font-size: 14px;
    line-height: 1.2;
    font-weight: 500;
    gap: 7px;
    border-radius: 9px;
  }
}

.details {
  display: grid;
  grid-template-rows: 1fr;
}

.details-inner {
  min-height: 0;
  overflow: hidden;
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  background: color-mix(in srgb, var(--sp-card-text) 3%, transparent);
  font-size: 13px;

  section {
    padding: 20px var(--list-gutter);
    & + section { border-left: 1px solid var(--sp-card-line); }
  }

  h3 {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
    font-size: 14px;
    font-weight: 600;
    line-height: 1.4;
    margin: 0 0 10px;

    small { font-size: 12px; font-weight: 400; color: var(--muted); }
  }

  dl, dd { margin: 0; }
  dt { color: var(--muted); font-weight: 400; }
  dd { text-align: right; font-variant-numeric: tabular-nums; }

  dl > div {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 8px 0;
    &:not(:first-child) { border-top: 1px solid var(--sp-card-line); }
  }
}

@container (max-width: 720px) {
  .summary {
    grid-template-columns: minmax(0, 1fr) auto;
    row-gap: 18px;
  }
  .actions { grid-area: 1 / 2; }
  .access { justify-items: end; text-align: right; }
  .view-shares { justify-self: end; }
}

@container (max-width: 565px) {
  .summary {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px 10px;
    padding-block: 18px;
  }

  .identity {
    grid-area: 1 / 1 / 2 / -1;
    width: calc(100% - 86px);
    gap: 12px;
    .sp-avatar { width: 40px; height: 40px; font-size: 14px; }
  }

  .name strong { font-size: 15px; }
  .actions {
    justify-self: end;

    .secondary {
      width: 38px;
      span { display: none; }
      svg { width: 18px; height: 18px; }
    }
  }

  .details-inner {
    grid-template-columns: minmax(0, 1fr);
    section + section {
      border: 0;
      border-top: 1px solid var(--sp-card-line);
    }
  }
}

@media (prefers-reduced-motion: no-preference) {
  .reveal-enter-active, .reveal-leave-active { transition: grid-template-rows 200ms ease, opacity 200ms ease; }
  .reveal-enter-from, .reveal-leave-to { grid-template-rows: 0fr; opacity: 0; }
}
</style>
