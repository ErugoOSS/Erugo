<script setup>
import { ref, computed, onMounted } from 'vue'
import { ArrowUpRight, Users as UsersIcon } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { getUsers } from '../../api'
import { useSetting } from '../../composables/useSetting'
import { useSettingsNavigation } from '../../composables/useSettingsNavigation'
import { matchingUsers, normalizeUser } from '../../lib/userList'
import ListToolbar from '../ListToolbar.vue'
import SettingsLoading from './SettingsLoading.vue'
import UserRow from './UserRow.vue'
import UserSheet from './UserSheet.vue'

const emit = defineEmits(['viewUserShares'])
const { t } = useTranslate()
const toast = useToast()
const { navigateTo } = useSettingsNavigation()
const { value: selfRegistrationEnabled, loading: loadingRegistration } =
  useSetting('self_registration_enabled', 'system.auth', false)

const users = ref([])
const loaded = ref(false)
const loading = ref(false)
const failed = ref(false)
const search = ref('')
const role = ref('all')
const status = ref('all')
const editor = ref(null)

let lastRequest = 0
const loadUsers = async () => {
  const request = ++lastRequest
  loading.value = true
  try {
    const data = await getUsers({ includeShareStats: true })
    if (request !== lastRequest) return
    users.value = data.users.map(normalizeUser)
    failed.value = false
  } catch (error) {
    if (request !== lastRequest) return
    failed.value = true
    console.error(error)
    toast.error(t.value('settings.load_failed'))
  } finally {
    if (request === lastRequest) {
      loading.value = false
      loaded.value = true
    }
  }
}

onMounted(loadUsers)

const matches = computed(() => matchingUsers(users.value, role.value, search.value))
const filters = computed(() => {
  const total = matches.value.length
  const active = matches.value.filter(user => user.active).length
  return [
    { key: 'all', label: t.value('settings.users.filter_all'), count: total },
    { key: 'active', label: t.value('settings.stats.users.active'), count: active },
    { key: 'inactive', label: t.value('settings.users.filter_not_activated'), count: total - active }
  ]
})
const visibleUsers = computed(() => status.value === 'all'
  ? matches.value
  : matches.value.filter(user => user.active === (status.value === 'active'))
)
const hasGuests = computed(() => users.value.some(user => user.is_guest))

const clearFilters = () => {
  role.value = 'all'
  status.value = 'all'
  search.value = ''
}

// The page header owns the Add User button.
defineExpose({ addUser: () => { editor.value = {} } })
</script>

<template>
  <UserSheet :user="editor" @close="editor = null" @saved="loadUsers" />
  <SettingsLoading :ready="loaded" :loading="loading" variant="table">
    <section class="sp-card users-list">
      <ListToolbar
        v-model:status="status"
        v-model:search="search"
        :filters="filters"
        :filter-label="$t('settings.users.filter_status')"
        :search-label="$t('settings.users.search')"
      >
        <select v-model="role" class="sp-select" :aria-label="$t('settings.users.filter_role')">
          <option value="all">{{ $t('settings.users.all_roles') }}</option>
          <option value="admin">{{ $t('settings.users.admin') }}</option>
          <option value="user">{{ $t('settings.users.user') }}</option>
          <option value="restricted">{{ $t('settings.users.restricted') }}</option>
          <option v-if="hasGuests || role === 'guest'" value="guest">{{ $t('settings.users.guest') }}</option>
        </select>
      </ListToolbar>
      <div v-if="failed" class="sp-empty">
        <p>{{ $t('settings.load_failed') }}</p>
        <button type="button" class="sp-link-button" @click="loadUsers">{{ $t('settings.myShares.retry') }}</button>
      </div>
      <ul v-else-if="visibleUsers.length" class="user-rows">
        <UserRow
          v-for="user in visibleUsers"
          :key="user.id"
          :user="user"
          @edit="editor = user"
          @view-shares="emit('viewUserShares', user)"
          @refresh="loadUsers"
        />
      </ul>
      <div v-else class="sp-empty">
        <UsersIcon aria-hidden="true" />
        <p>{{ $t('settings.users.no_matches') }}</p>
        <button type="button" class="sp-link-button" @click="clearFilters">{{ $t('settings.myShares.clear_filters') }}</button>
      </div>
      <div class="sp-card-footer">
        <span role="status">{{ $t('settings.users.count', { count: visibleUsers.length }) }}</span>
        <div v-if="!loadingRegistration" class="registration">
          <span>{{ $t(selfRegistrationEnabled ? 'settings.users.self_registration_on' : 'settings.users.self_registration_off') }}</span>
          <button type="button" class="sp-link-button" @click="navigateTo('system.auth.self_registration')">
            {{ $t('settings.users.manage_registration') }}
            <ArrowUpRight aria-hidden="true" />
          </button>
        </div>
      </div>
    </section>
  </SettingsLoading>
</template>

<style scoped lang="scss">
.users-list {
  container-type: inline-size;
  --list-gutter: clamp(16px, 3cqi, 28px);

  .user-rows {
    list-style: none;
    padding: 0;
    margin: 0;
  }

  .sp-card-footer, .registration {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 12px;
  }

  .sp-card-footer {
    gap: 12px;
    padding: 15px var(--list-gutter);
    font-size: 13px;
  }

  .sp-link-button {
    text-decoration: none;
    font-weight: 500;

    &:hover { text-decoration: underline; }
  }
}
</style>
