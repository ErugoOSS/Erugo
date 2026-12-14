<script setup>
import { ref, onMounted, computed } from 'vue'
import { Mail } from 'lucide-vue-next'
import { getEmailTemplates, updateEmailTemplates, saveSettingsById } from '../../api'
import { useToast } from 'vue-toastification'
import { emailTemplateKey } from '../../lib/languages'
import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'
import SectionTabs from './SectionTabs.vue'
import { useSectionTabs } from '../../composables/useSectionTabs'
import SettingsField from './SettingsField.vue'
import SettingsGroup from './SettingsGroup.vue'
import EmailTemplateEditor from '../emailTemplateEditor.vue'

defineEmits(['navItemClicked'])
const { t } = useTranslate()
const toast = useToast()
const templates = ref([])
const drafts = ref({})
const originals = ref({})
const globals = ref({})
const recipient = ref('')
const fallbackKey = 'settings.email_template_fallback_text'
const savedFallback = ref('')
const loaded = ref(false)
const isDirty = id => JSON.stringify(drafts.value[id]) !== originals.value[id]
const subjectOnly = draft => draft.design && JSON.stringify({
  ...draft, subject: JSON.parse(originals.value[draft.id]).subject
}) === originals.value[draft.id]
const dirty = computed(() => templates.value.filter(({ id }) => isDirty(id)))
const fallbackChanged = computed(() => globals.value[fallbackKey] !== savedFallback.value)
const canSave = computed(() => loaded.value && templates.value.length > 0 && (dirty.value.length > 0 || fallbackChanged.value))

onMounted(async () => {
  try {
    const data = await getEmailTemplates()
    globals.value = data.globals
    recipient.value = data.testRecipient
    savedFallback.value = data.globals[fallbackKey]
    for (const { id, subject, design, content, variables } of data.templates) {
      const draft = design ? { id, subject, design } : { id, subject, content, variables }
      originals.value[id] = JSON.stringify(draft)
      drafts.value[id] = JSON.parse(originals.value[id])
    }
    templates.value = data.templates
  } catch {
    toast.error(t.value('settings.emailTemplates.error_loading_templates'))
  } finally {
    loaded.value = true
  }
})

const sectionTabs = computed(() => [
  ...templates.value.map(({ id, name }) => ({
    key: id,
    label: t.value(emailTemplateKey(name)) + (isDirty(id) ? ' •' : ''),
    aliases: ['subject', 'header', 'action-text', 'action-url', 'content'].map(field => field + '-' + id)
  })),
  { key: 'baseTemplate', label: t.value('settings.emailTemplates.baseTemplate') + (fallbackChanged.value ? ' •' : '') }
])
const { activeSection, selectSection } = useSectionTabs('emailTemplates', sectionTabs)
const active = computed(() => templates.value.find(({ id }) => id === activeSection.value))

const saveEmailTemplates = async () => {
  if (!canSave.value) return
  const changes = dirty.value.map(({ id }) => JSON.parse(JSON.stringify(drafts.value[id])))
  const fallback = globals.value[fallbackKey]
  const saveFallback = fallbackChanged.value
  if (changes.length) {
    try {
      await updateEmailTemplates(changes.map(change => subjectOnly(change)
        ? { id: change.id, subject: change.subject, subjectOnly: true }
        : change))
      for (const change of changes) originals.value[change.id] = JSON.stringify(change)
    } catch (error) {
      if (error.id) selectSection(error.id)
      toast.error(error.status === 422 ? error.message : t.value('settings.emailTemplates.error_saving_templates'))
      return
    }
  }
  if (saveFallback) {
    try {
      await saveSettingsById({ email_template_fallback_text: fallback })
      savedFallback.value = fallback
    } catch {
      toast.error(t.value('settings.emailTemplates.error_saving_fallback'))
      return
    }
  }
  toast.success(t.value('settings.emailTemplates.success'))
}

defineExpose({ canSave, saveEmailTemplates })
</script>

<template>
  <div class="container-fluid">
    <SectionTabs :model-value="activeSection" :tabs="sectionTabs" @update:model-value="selectSection" />
    <SettingsLoading :ready="loaded" variant="profile" :rows="5">
      <div v-if="!templates.length" role="alert">{{ $t('settings.emailTemplates.error_loading_templates') }}</div>
      <div v-else :data-section="activeSection" role="tabpanel" :id="`sp-panel-${activeSection}`" :aria-labelledby="`sp-tab-${activeSection}`">
        <SettingsGroup v-if="!active" id="baseTemplate" :title="$t('settings.emailTemplates.baseTemplate')" :icon="Mail" :help="$t('settings.emailTemplates.baseTemplateDescription')">
          <SettingsField
            id="baseTemplateFallbackText" v-model="globals[fallbackKey]" type="textarea" rows="3" maxlength="4000"
            :label="$t('settings.emailTemplates.sections.fallbackText')"
            :help="$t('settings.emailTemplates.sections.fallbackTextDescription')"
          />
        </SettingsGroup>
        <KeepAlive>
          <EmailTemplateEditor
            v-if="active" :key="active.id" :id="active.id" v-model="drafts[active.id]"
            :info="active" :recipient="recipient" :globals="globals" :dirty="isDirty(active.id)"
            :subject-only="!!subjectOnly(drafts[active.id])"
          />
        </KeepAlive>
      </div>
    </SettingsLoading>
  </div>
</template>
