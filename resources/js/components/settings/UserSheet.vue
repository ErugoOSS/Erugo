<script setup>
import { computed, ref, watch } from 'vue'
import { Check, CircleX, ShieldCheck, UserPen, UserPlus } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { createUser, updateUser } from '../../api'
import { useBusy } from '../../composables/useBusy'
import { userDraft } from '../../lib/userList'
import BusyButton from '../busyButton.vue'
import SlideUpSheet from '../SlideUpSheet.vue'

const props = defineProps({ user: { type: Object, default: null } })
const emit = defineEmits(['close', 'saved'])
const { t } = useTranslate()
const toast = useToast()
const { busy: saving, run } = useBusy()

const draft = ref(userDraft())
const errors = ref({})
const editing = computed(() => draft.value.id != null)
const title = computed(() => t.value(editing.value ? 'settings.users.edit_user' : 'settings.users.add'))
const canSave = computed(() => {
  const { name, email, admin } = draft.value
  if (!name || !email || !props.user) return false
  return !editing.value || name !== props.user.name || email !== props.user.email || admin !== props.user.admin
})

watch(() => props.user, (user) => {
  if (!user) return
  draft.value = userDraft(user)
  errors.value = {}
}, { immediate: true })

const save = () => run(async () => {
  if (!canSave.value) return
  errors.value = {}
  try {
    if (editing.value) await updateUser(draft.value)
    else await createUser(draft.value)
    toast.success(t.value(editing.value ? 'settings.users.user_updated_successfully' : 'settings.users.user_created_successfully'))
    emit('saved')
    emit('close')
  } catch (error) {
    errors.value = error.data?.errors ?? {}
    toast.error(t.value(editing.value ? 'settings.users.failed_to_update_user' : 'settings.users.failed_to_create_user'))
  }
})
</script>

<template>
  <SlideUpSheet
    :open="!!user"
    :title="title"
    :description="editing ? user?.email : $t('settings.users.add_user_description')"
    :before-close="() => !saving"
    @close="emit('close')"
  >
    <template #title>
      <UserPen v-if="editing" aria-hidden="true" /><UserPlus v-else aria-hidden="true" />
      {{ title }}
    </template>
    <form id="account-form" class="sheet-form" @submit.prevent="save">
      <label>
        {{ $t('settings.users.name') }}
        <input
          v-model.trim="draft.name"
          type="text"
          autocomplete="off"
          data-autofocus
          maxlength="255"
          required
          :disabled="saving"
          :aria-invalid="!!errors.name"
          @input="errors.name = null"
        />
        <span v-if="errors.name" class="field-error" role="alert">{{ errors.name[0] }}</span>
      </label>
      <label>
        {{ $t('settings.users.email') }}
        <input
          v-model.trim="draft.email"
          type="email"
          autocomplete="off"
          required
          :disabled="saving"
          :aria-invalid="!!errors.email"
          @input="errors.email = null"
        />
        <span v-if="errors.email" class="field-error" role="alert">{{ errors.email[0] }}</span>
      </label>
      <label class="privileges">
        <ShieldCheck aria-hidden="true" />
        <span>
          {{ $t('settings.users.admin') }}
          <small>{{ $t('settings.users.admin_help_text_2') }}</small>
        </span>
        <input v-model="draft.admin" type="checkbox" :disabled="saving" />
      </label>
    </form>
    <template #footer-end>
      <BusyButton
        class="account-action"
        form="account-form"
        type="submit"
        :busy="saving"
        :busy-label="$t('settings.button.saving')"
        :disabled="!canSave"
      >
        <template #icon><Check v-if="editing" /><UserPlus v-else /></template>
        {{ $t(editing ? 'settings.users.save_changes' : 'settings.users.add') }}
      </BusyButton>
      <button type="button" class="account-action secondary close-button" :disabled="saving" @click="emit('close')">
        <CircleX />
        {{ $t('settings.cancel') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style lang="scss" scoped>
.account-action {
  min-height: var(--button-height);
  height: auto;
  padding: 8px;
  line-height: 1.25;
}

.privileges {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 14px;
  border-radius: 10px;
  background: var(--panel-item-background-color);
  color: var(--panel-item-text-color);
  cursor: pointer;

  svg { width: 19px; height: 19px; }
  small {
    display: block;
    margin-top: 3px;
    font-size: 13px;
    font-weight: 400;
    opacity: .8;
  }

  input {
    width: 20px;
    height: 20px;
    flex: none;
    margin: 0 0 0 auto;
    cursor: pointer;
  }
}
</style>
