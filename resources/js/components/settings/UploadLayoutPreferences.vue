<script setup>
// A user's own choice of upload page layout, in My Profile. Saved as soon as
// it changes. "Default" follows whatever the admin picks in Branding.
import { ref, computed, onMounted } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import SettingsField from './SettingsField.vue'
import LayoutPicker from './LayoutPicker.vue'
import { useUploadLayout } from '../../composables/useUploadLayout'

const { t } = useTranslate()
const toast = useToast()
const { state, loadUserPreferences, saveUserPreferences } = useUploadLayout()

const saving = ref(false)

onMounted(() => {
  loadUserPreferences()
})

// '' = default, 'on', 'off'
const sharesChoice = computed(() => {
  if (state.userShowMyShares === null) return ''
  return state.userShowMyShares ? 'on' : 'off'
})

const sharesShownInDrawing = computed(() =>
  state.userShowMyShares === null ? state.adminShowMyShares : state.userShowMyShares
)

const save = async (changes) => {
  const previous = { upload_layout: state.userLayout, upload_show_my_shares: state.userShowMyShares }
  saving.value = true
  try {
    await saveUserPreferences({ ...previous, ...changes })
    toast.success(t.value('upload_layout.saved'))
  } catch (error) {
    console.error(error)
    toast.error(t.value('upload_layout.save_failed'))
  } finally {
    saving.value = false
  }
}

const setLayout = (value) => save({ upload_layout: value })

const setShares = (value) => {
  save({ upload_show_my_shares: value === '' ? null : value === 'on' })
}

const adminLayoutLabel = computed(() => t.value(`upload_layout.layouts.${state.adminLayout}`))
const adminSharesLabel = computed(() =>
  state.adminShowMyShares ? t.value('upload_layout.shares_on') : t.value('upload_layout.shares_off')
)
</script>

<template>
  <div class="sp-card-body layout-picker" :aria-busy="saving">
    <h3>{{ $t('upload_layout.title') }}</h3>
    <LayoutPicker
      :model-value="state.userLayout"
      allow-default
      :default-layout="state.adminLayout"
      :show-shares="sharesShownInDrawing"
      name="my-upload-layout"
      @update:model-value="setLayout"
    />
  </div>
  <SettingsField
    id="my_upload_show_my_shares" type="select" :label="$t('upload_layout.show_my_shares')"
    :model-value="sharesChoice" @update:model-value="setShares" :disabled="saving"
    :hint="$t('upload_layout.profile_note', { layout: adminLayoutLabel })"
  >
    <option value="">{{ $t('upload_layout.shares_default', { value: adminSharesLabel }) }}</option>
    <option value="on">{{ $t('upload_layout.shares_on') }}</option>
    <option value="off">{{ $t('upload_layout.shares_off') }}</option>
  </SettingsField>
</template>

<style scoped>
.layout-picker {
  border-bottom: 1px solid var(--sp-card-line);
}
.layout-picker h3 {
  font-size: 14px;
  font-weight: 500;
  margin-bottom: 12px;
}
</style>
