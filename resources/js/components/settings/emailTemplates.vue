<script setup>
import { ref, onMounted, defineExpose, computed } from 'vue'
import { Check, X, Mail } from 'lucide-vue-next'
import { getEmailTemplates, updateEmailTemplates, getSettingById, saveSettingsById } from '../../api'

import { useToast } from 'vue-toastification'

import { emailTemplateKey } from '../../lib/languages'
import { useTranslate } from '@tolgee/vue'
import SettingsLoading from './SettingsLoading.vue'
import SectionTabs from './SectionTabs.vue'
import { vPanelShow } from './panelShow'
import { useSectionTabs } from '../../composables/useSectionTabs'
import SettingsField from './SettingsField.vue'
import SettingsGroup from './SettingsGroup.vue'
import EmailTemplateEditor from '../emailTemplateEditor.vue'

const { t } = useTranslate()

const toast = useToast()

const emailTemplates = ref([])
const originalTemplates = ref({}) // Store original state for dirty checking
const fallbackText = ref('')
const originalFallbackText = ref('')

defineEmits(['navItemClicked'])

const templatesLoaded = ref(false)

onMounted(async () => {
  try {
    const templates = await getEmailTemplates()
    templates.forEach((template) => {
      const templateData = {
        name: emailTemplateKey(template.name),
        id: template.id,
        content: template.content,
        variables: template.variables,
        subject: template.subject,
        requiredVariables: template.requiredVariables || []
      }
      emailTemplates.value.push(templateData)
      // Store original state for dirty checking
      originalTemplates.value[template.id] = JSON.stringify({
        subject: template.subject,
        variables: template.variables
      })
    })
  } catch (error) {
    console.error(error)
    toast.error(t.value('settings.emailTemplates.error_loading_templates'))
  }

  try {
    const text = await getSettingById('email_template_fallback_text')
    fallbackText.value = text.value
    originalFallbackText.value = text.value
  } catch (error) {
    console.error(error)
  }

  templatesLoaded.value = true
})

// Check if a template is dirty (has unsaved changes)
const isTemplateDirty = (template) => {
  const current = JSON.stringify({
    subject: template.subject,
    variables: template.variables
  })
  return current !== originalTemplates.value[template.id]
}

// Check if a specific variable is valid (non-empty string)
const isVariableValid = (template, variableName) => {
  if (variableName === 'subject') {
    return template.subject && template.subject.trim() !== ''
  }
  return template.variables[variableName] && template.variables[variableName].trim() !== ''
}

// Validate a single template - returns array of invalid required variable names
const getTemplateErrors = (template) => {
  const errors = []
  for (const varName of template.requiredVariables || []) {
    if (!isVariableValid(template, varName)) {
      errors.push(varName)
    }
  }
  return errors
}

// Check if template is valid (all required variables have values)
const isTemplateValid = (template) => {
  return getTemplateErrors(template).length === 0
}

const saveEmailTemplates = async () => {
  if (!templatesLoaded.value) return
  // Get dirty templates only
  const dirtyTemplates = emailTemplates.value.filter(isTemplateDirty)
  
  // Validate dirty templates before saving
  const invalidTemplates = []
  for (const template of dirtyTemplates) {
    const errors = getTemplateErrors(template)
    if (errors.length > 0) {
      invalidTemplates.push({ template, errors })
    }
  }
  
  if (invalidTemplates.length > 0) {
    // Show error for each invalid template
    for (const { template, errors } of invalidTemplates) {
      const errorFields = errors.join(', ')
      toast.error(t.value('settings.emailTemplates.validation_error', { 
        template: template.name, 
        fields: errorFields 
      }))
    }
    return
  }
  
  // Save dirty templates
  if (dirtyTemplates.length > 0) {
    try {
      await updateEmailTemplates(dirtyTemplates)
      // Update original state after successful save
      for (const template of dirtyTemplates) {
        originalTemplates.value[template.id] = JSON.stringify({
          subject: template.subject,
          variables: template.variables
        })
      }
      toast.success(t.value('settings.emailTemplates.success'))
    } catch (error) {
      console.error(error)
      toast.error(t.value('settings.emailTemplates.error_saving_templates'))
    }
  }
  
  // Save fallback text if changed
  const fallbackChanged = fallbackText.value !== originalFallbackText.value
  if (fallbackChanged) {
    try {
      await saveSettingsById({ email_template_fallback_text: fallbackText.value })
      originalFallbackText.value = fallbackText.value
      if (!dirtyTemplates.length) toast.success(t.value('settings.emailTemplates.success'))
    } catch (error) {
      console.error(error)
      toast.error(t.value('settings.emailTemplates.error_saving_fallback'))
    }
  }
  
  if (!dirtyTemplates.length && !fallbackChanged) {
    toast.info(t.value('settings.emailTemplates.no_changes'))
  }
}

const sectionTabs = computed(() => [
  { key: 'baseTemplate', label: t.value('settings.emailTemplates.baseTemplate') },
  ...emailTemplates.value.map((template) => ({ key: template.id, label: t.value(template.name) }))
])
const { activeSection, selectSection } = useSectionTabs('emailTemplates', sectionTabs)

// Format variable name for display
const formatVariableName = (name) => {
  return name.replace(/_/g, ' ').replace(/\b\w/g, (char) => char.toUpperCase())
}

//define exposed methods
defineExpose({
  canSave: templatesLoaded,
  saveEmailTemplates
})
</script>
<template>
  <div class="container-fluid">
    <SectionTabs :model-value="activeSection" :tabs="sectionTabs" @update:model-value="selectSection" />
    <SettingsLoading :ready="templatesLoaded" variant="profile" :rows="5">
      <div class="sp-sections">
        <div class="sp-section" v-panel-show="activeSection === 'baseTemplate'" data-section="baseTemplate" role="tabpanel" id="sp-panel-baseTemplate" aria-labelledby="sp-tab-baseTemplate">
          <SettingsGroup id="baseTemplate" :title="$t('settings.emailTemplates.baseTemplate')" :icon="Mail" :help="$t('settings.emailTemplates.baseTemplateDescription')">
            <SettingsField
              id="baseTemplateFallbackText" v-model="fallbackText" type="textarea" rows="3"
              :label="$t('settings.emailTemplates.sections.fallbackText')"
              :help="$t('settings.emailTemplates.sections.fallbackTextDescription')"
            />
          </SettingsGroup>
        </div>

        <div
          v-for="(template, index) in emailTemplates" :key="template.id" class="sp-section"
          v-panel-show="activeSection === template.id" :data-section="template.id"
          role="tabpanel" :id="`sp-panel-${template.id}`" :aria-labelledby="`sp-tab-${template.id}`"
        >
          <SettingsGroup :id="template.id" :title="$t(template.name)" :icon="Mail">
            <EmailTemplateEditor v-model="emailTemplates[index]" />
            <div v-if="template.requiredVariables.length" class="required-fields">
              <strong>{{ $t('settings.emailTemplates.requiredFields') }}</strong>
              <ul>
                <li v-for="name in template.requiredVariables" :key="name">
                  <Check v-if="isVariableValid(template, name)" class="valid" />
                  <X v-else class="invalid" />
                  {{ formatVariableName(name) }}
                </li>
              </ul>
            </div>
          </SettingsGroup>
        </div>
      </div>
    </SettingsLoading>
  </div>
</template>

<style scoped lang="scss">
.required-fields {
  border-top: 1px solid var(--sp-card-line);
  padding: 16px var(--group-pad);
  font-size: 13px;
  ul, li, & {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 18px;
  }
  ul { list-style: none; padding: 0; margin: 0; }
  li { gap: 5px; }
  svg { width: 15px; height: 15px; }
  .valid { color: var(--color-success, #22c55e); }
  .invalid { color: var(--color-danger, #ef4444); }
}
</style>
