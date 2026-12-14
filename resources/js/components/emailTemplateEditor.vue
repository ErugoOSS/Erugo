<script setup>
import SettingsField from './settings/SettingsField.vue'

const template = defineModel({ type: Object, required: true })
const setVariable = (key, value) => {
  template.value = { ...template.value, variables: { ...template.value.variables, [key]: value } }
}
</script>

<template>
  <SettingsField
    :id="`subject-${template.id}`" :label="$t('settings.emailTemplates.sections.subject')"
    :model-value="template.subject" @update:model-value="template = { ...template, subject: $event }"
  />
  <SettingsField
    :id="`header-${template.id}`" :label="$t('settings.emailTemplates.sections.header')"
    :model-value="template.variables.header" @update:model-value="setVariable('header', $event)"
  />
  <SettingsField
    :id="`action-text-${template.id}`" :label="$t('settings.emailTemplates.sections.action_text')"
    :model-value="template.variables.action_text" @update:model-value="setVariable('action_text', $event)"
  />
  <SettingsField
    :id="`action-url-${template.id}`" :label="$t('settings.emailTemplates.sections.action_url')"
    :model-value="template.variables.action_url" readonly
  />
  <SettingsField
    :id="`content-${template.id}`" :label="$t('settings.emailTemplates.sections.content')" type="textarea" rows="9"
    :model-value="template.variables.content" @update:model-value="setVariable('content', $event)"
  />
</template>
