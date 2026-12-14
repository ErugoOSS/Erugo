<script setup>
import { ref, onMounted, computed, watch } from 'vue'
import { PanelsTopLeft } from 'lucide-vue-next'
import { getEmailTemplates, updateEmailTemplates, saveSettingsById } from '../../api'
import { useToast } from 'vue-toastification'
import { emailTemplateKey } from '../../lib/languages'
import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'
import SectionTabs from './SectionTabs.vue'
import { useSectionTabs } from '../../composables/useSectionTabs'
import EmailTemplateEditor from '../emailTemplateEditor.vue'
import { vAutoHeight } from '../email/autoHeight'
import { MOTION, DISTANCE, reduceMotion } from './panelShow'

defineEmits(['navItemClicked'])
const { t } = useTranslate()
const toast = useToast()
const templates = ref([])
const drafts = ref({})
const originals = ref({})
const globals = ref({})
const recipient = ref('')
const palette = ref([])
const logo = ref('')
const sampleId = ref('accountCreatedMail')
const baseId = 'baseTemplate'
const fallbackKey = 'settings.email_template_fallback_text'
const savedFallback = ref('')
const loaded = ref(false)
const isDirty = id => JSON.stringify(drafts.value[id]) !== originals.value[id]
const subjectOnly = draft => draft.id !== baseId && draft.design &&
  JSON.stringify(draft.design) === JSON.stringify(JSON.parse(originals.value[draft.id]).design)
const dirty = computed(() => templates.value.filter(({ id }) => isDirty(id)))
const fallbackChanged = computed(() => globals.value[fallbackKey] !== savedFallback.value)
const canSave = computed(() => loaded.value && templates.value.length > 0 && (dirty.value.length > 0 || fallbackChanged.value))

onMounted(async () => {
  try {
    const data = await getEmailTemplates()
    globals.value = data.globals
    recipient.value = data.testRecipient
    palette.value = data.palette
    logo.value = data.logo
    const base = { id: baseId, design: data.base, examples: {}, conditions: [] }
    savedFallback.value = data.globals[fallbackKey]
    for (const { id, subject, design, starter, content, variables } of [base, ...data.templates]) {
      // Open plain titles as editable blocks without marking the template dirty.
      for (const layout of [design, starter]) {
        if (typeof layout?.header === 'string') layout.header = { type: 'title', text: layout.header }
      }
      const draft = design ? { id, subject, design } : { id, subject, content, variables }
      originals.value[id] = JSON.stringify(draft)
      drafts.value[id] = JSON.parse(originals.value[id])
    }
    templates.value = [base, ...data.templates]
  } catch {
    toast.error(t.value('settings.emailTemplates.error_loading_templates'))
  } finally {
    loaded.value = true
  }
})

const sectionTabs = computed(() => templates.value.map(({ id, name }) => ({
  key: id,
  icon: id === baseId ? PanelsTopLeft : null,
  label: t.value(id === baseId ? 'settings.emailTemplates.baseTemplate' : emailTemplateKey(name)) +
    (isDirty(id) || (id === baseId && fallbackChanged.value) ? ' •' : ''),
  aliases: id === baseId ? ['baseTemplateFallbackText'] :
    ['subject', 'header', 'action-text', 'action-url', 'content'].map(field => field + '-' + id)
})))
const { activeSection, selectSection } = useSectionTabs('emailTemplates', sectionTabs)
const active = computed(() => templates.value.find(({ id }) => id === activeSection.value))
const panel = ref(null)
// Keep only the active editor in the document, including during rapid tab
// changes. SettingsLoading already handles the first entrance.
watch(active, (next, previous, onCleanup) => {
  if (!previous || !next || !panel.value?.animate || reduceMotion()) return
  const backwards = templates.value.indexOf(next) < templates.value.indexOf(previous)
  const animation = panel.value.animate([
    { opacity: 0.25, transform: `translateX(${backwards ? '-' : ''}${DISTANCE})` },
    { opacity: 1, transform: 'none' }
  ], MOTION)
  onCleanup(() => animation.cancel())
}, { flush: 'post' })

const sampleDraft = computed(() => {
  const id = activeSection.value === baseId ? sampleId.value : activeSection.value
  const draft = drafts.value[id]
  if (!draft) return null
  if (!isDirty(id)) return { id, subject: draft.subject, saved: true }
  if (!draft.design) return null
  if (subjectOnly(draft)) return { id, subject: draft.subject, subjectOnly: true }
  return draft
})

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
      <div v-else ref="panel" v-auto-height="activeSection" :data-section="activeSection"
        role="tabpanel" :id="`sp-panel-${activeSection}`" :aria-labelledby="`sp-tab-${activeSection}`">
        <KeepAlive>
          <EmailTemplateEditor
            v-if="active" :key="active.id" :id="active.id" v-model="drafts[active.id]"
            :info="active" :recipient="recipient" :globals="globals" :palette="palette" :logo="logo"
            :base="drafts[baseId].design" :sample-draft="sampleDraft" :templates="templates.slice(1)"
            v-model:sample-id="sampleId" v-model:fallback="globals[fallbackKey]"
            @edit-base="selectSection(baseId)"
          />
        </KeepAlive>
      </div>
    </SettingsLoading>
  </div>
</template>
