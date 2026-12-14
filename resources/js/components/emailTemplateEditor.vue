<script setup>
import { computed, ref, watch, onDeactivated, nextTick, toRaw } from 'vue'
import { Eye, LayoutTemplate, Send, Monitor, Smartphone, Undo2, Redo2, LoaderCircle, Mail, PanelsTopLeft } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { useConfirmDialog } from '../composables/useConfirmDialog'
import { emailTemplateKey } from '../lib/languages'
import { sampleEmailTemplate } from '../api'
import SettingsField from './settings/SettingsField.vue'
import EmailBlockDesigner from './email/EmailBlockDesigner.vue'

const props = defineProps({
  info: { type: Object, required: true },
  recipient: String,
  globals: Object,
  base: Object,
  palette: Array,
  logo: String,
  sampleDraft: Object,
  templates: Array
})
const draft = defineModel({ type: Object, required: true })
const sampleId = defineModel('sampleId', { type: String })
const fallback = defineModel('fallback', { type: String })
defineEmits(['editBase'])
const isBase = computed(() => props.info.id === 'baseTemplate')
const { t } = useTranslate()
const label = (key, params) => t.value('settings.emailTemplates.designer.' + key, params)
const toast = useToast()
const dialog = useConfirmDialog()
const preview = ref(null)
const mobile = ref(false)
const sampleInfo = computed(() => isBase.value ? props.templates.find(item => item.id === sampleId.value) : props.info)
const scenarios = computed(() => sampleInfo.value.conditions.filter(key => key !== 'message'))
const scenario = ref(scenarios.value.at(-1) || null)
const busy = ref('')
const legacyDirty = computed(() => !props.sampleDraft)
watch(sampleInfo, () => {
  scenario.value = scenarios.value.at(-1) || null
  const refresh = !!preview.value
  preview.value = null
  if (refresh) sample()
})
const past = ref([])
const future = ref([])
const snapshot = computed(() => JSON.stringify(draft.value))
let restoring = false
// A burst of typing in the same paragraph should take one undo. A separate
// formatting, move or insert operation still gets its own undo step.
let typing = null
let lastParagraph = null
let lastEdit = 0
const noteTyping = block => { typing = block }
watch(snapshot, (_, previous) => {
  if (restoring) return
  const now = Date.now()
  if (!typing || typing !== lastParagraph || now - lastEdit > 600) {
    past.value.push(previous)
    if (past.value.length > 60) past.value.shift()
  }
  lastEdit = now
  lastParagraph = typing
  typing = null
  future.value = []
})

const restore = async (from, to) => {
  if (!from.length) return
  restoring = true
  to.push(snapshot.value)
  draft.value = JSON.parse(from.pop())
  await nextTick()
  restoring = false
}
const useBlocks = async () => {
  if (!await dialog.show({
    title: label('useBlocks'), message: label('replaceLegacy'),
    okText: label('useBlocks'), cancelText: t.value('settings.cancel')
  })) return
  const { id, subject } = draft.value
  draft.value = { id, subject, design: structuredClone(toRaw(props.info.starter)) }
}

const sample = async (send = false, variant = scenario.value) => {
  if (busy.value || legacyDirty.value) return
  if (send && !await dialog.show({
    title: label('test'), message: label('confirm', { email: props.recipient }),
    okText: label('test'), cancelText: t.value('settings.cancel')
  })) return

  busy.value = send ? 'test' : 'preview'
  try {
    const result = await sampleEmailTemplate({
      ...props.sampleDraft,
      base: props.base,
      scenario: variant,
      fallback: fallback.value
    }, send)
    if (send) toast.success(label('sent', { email: result.recipient }))
    else {
      scenario.value = variant
      preview.value = result
    }
  } catch (error) {
    if (error.status === 422) toast.error(error.message)
    else toast.error(label(error.status === 429 ? 'rateLimit' : send ? 'sendFailed' : 'previewFailed'))
  } finally {
    busy.value = ''
  }
}
onDeactivated(() => { preview.value = null })
watch(() => props.globals['settings.email_template_fallback_text'], () => { preview.value = null })

// No scripts, forms, external styles, navigation or shared origin in the preview.
const previewDocument = computed(() => {
  const policy = "default-src 'none'; style-src 'unsafe-inline'; img-src https:; base-uri 'none'; form-action 'none'"
  return preview.value.html.replace('<head>', `<head><meta http-equiv="Content-Security-Policy" content="${policy}"><meta name="referrer" content="no-referrer"><style>a{pointer-events:none}</style>`)
})
</script>

<template>
  <section class="sp-card designer">
    <header class="tools">
      <div class="identity">
        <PanelsTopLeft v-if="isBase" /><Mail v-else />
        <strong>{{ $t(isBase ? 'settings.emailTemplates.baseTemplate' : emailTemplateKey(info.name)) }}</strong>
      </div>
      <div v-if="!preview" class="history">
        <button type="button" :aria-label="label('undo')" :title="label('undo')" :disabled="!past.length" @click="restore(past, future)"><Undo2 /></button>
        <button type="button" :aria-label="label('redo')" :title="label('redo')" :disabled="!future.length" @click="restore(future, past)"><Redo2 /></button>
      </div>
      <div v-else class="history">
        <button v-for="(icon, i) in [Monitor, Smartphone]" :key="i" type="button"
          :aria-label="label(i ? 'mobile' : 'desktop')" :title="label(i ? 'mobile' : 'desktop')"
          :aria-pressed="mobile === !!i" @click="mobile = !!i"><component :is="icon" /></button>
      </div>
      <div class="sp-actions">
        <button type="button" :disabled="!!busy || legacyDirty" @click="preview ? preview = null : sample()">
          <LoaderCircle v-if="busy === 'preview'" class="spin" /><LayoutTemplate v-else-if="preview" /><Eye v-else />
          {{ label(preview ? 'design' : 'preview') }}
        </button>
        <button type="button" class="secondary" :disabled="!!busy || legacyDirty" @click="sample(true)">
          <LoaderCircle v-if="busy === 'test'" class="spin" /><Send v-else />
          {{ label('test') }}
        </button>
      </div>
    </header>

    <div v-if="isBase" class="base-caption">
      <span>{{ label('sharedHelp') }}</span>
      <label>
        {{ label('sampleEmail') }}
        <select v-model="sampleId" :disabled="!!busy">
          <option v-for="item in templates" :key="item.id" :value="item.id">{{ $t(emailTemplateKey(item.name)) }}</option>
        </select>
      </label>
      <small v-if="legacyDirty">{{ label('legacy') }}</small>
    </div>
    <div v-if="preview" class="sample">
      <div class="preview-caption">
        <strong>{{ preview.subject }}</strong>
        <span>{{ label('sample') }}</span>
        <select v-if="scenarios.length" :aria-label="label('sample')" :disabled="!!busy"
          :value="scenario || ''" @change="sample(false, $event.target.value || null)">
          <option v-for="key in scenarios" :key="key" :value="key">{{ label(key) }}</option>
        </select>
      </div>
      <iframe :title="label('preview')" :class="{ mobile }" sandbox="" tabindex="-1" referrerpolicy="no-referrer" :srcdoc="previewDocument" />
    </div>
    <div v-show="!preview" :inert="!!busy">
      <EmailBlockDesigner v-if="draft.design" v-model="draft" :info="info" :globals="globals" :is-base="isBase"
        :base="base" :palette="palette" :logo="logo" v-model:fallback="fallback"
        @edit-base="$emit('editBase')" @typing="noteTyping"
        @history="$event === 'undo' ? restore(past, future) : restore(future, past)" />
      <div v-else class="legacy">
        <div class="notice">
          <span>{{ label('legacy') }}</span>
          <button type="button" @click="useBlocks">{{ label('useBlocks') }}</button>
        </div>
        <SettingsField :id="'subject-' + draft.id" v-model="draft.subject" :label="$t('settings.emailTemplates.sections.subject')" />
        <SettingsField v-for="key in info.requiredVariables.filter(k => k !== 'subject')" :key="key"
          :id="key + '-' + draft.id" v-model="draft.variables[key]" :label="$t('settings.emailTemplates.sections.' + key)"
          :type="key === 'content' ? 'textarea' : 'text'" rows="10" :readonly="key === 'action_url'" />
      </div>
    </div>
  </section>
</template>

<style scoped lang="scss">
.designer {
  --group-pad: 20px;
  container: designer / inline-size;
  min-width: 0;
  font-size: 14px;
}
.tools, .identity, .history, .notice, .preview-caption {
  display: flex;
  align-items: center;
  gap: 8px;
}
.tools, .preview-caption, .notice {
  padding: 13px var(--group-pad);
  border-bottom: 1px solid var(--sp-card-line);
  flex-wrap: wrap;
}
.identity {
  margin-right: auto;
  font-size: 16px;
  svg { color: var(--sp-accent); }
}
.designer svg { margin: 0; width: 17px; height: 17px; }
.history button, .notice button {
  background: transparent;
  color: inherit;
  margin: 0;
  border-radius: min(9px, var(--button-border-radius));
  height: 35px;
  font-size: 13px;
  gap: 7px;
  padding: 0 12px;
  border: 1px solid var(--sp-card-line);
  &:hover { background: var(--sp-card-hover); }
  &[aria-pressed=true] { color: var(--sp-accent); background: var(--sp-accent-soft); border-color: var(--sp-accent-line); }
  &:disabled { opacity: .4; }
}
.history {
  gap: 2px;
  button { width: 32px; border: 0; }
}
.notice { flex-wrap: wrap; span { flex: 1 1 270px; } }
.preview-caption { justify-content: space-between; font-size: 13px; overflow-wrap: anywhere; span { color: var(--sp-card-muted); } }
.base-caption {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 10px var(--group-pad);
  border-bottom: 1px solid var(--sp-card-line);
  gap: 8px;
  font-size: 13px;
  flex-wrap: wrap;
  span { color: var(--sp-card-muted); flex: 1 1 230px; }
  label { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0; }
}
.sample, .base-caption {
  select {
    margin: 0;
    appearance: auto;
    background: var(--input-background-color);
    color: var(--input-text-color);
    border: 1px solid var(--input-border-color);
    font: inherit;
    padding: 5px 10px;
    border-radius: min(9px, var(--button-border-radius));
    width: auto;
    max-width: 100%;
    height: 34px;
  }
  iframe { display: block; width: 100%; height: max(580px, 68vh); margin: 0 auto; border: 0; border-radius: 0 0 var(--sp-radius) var(--sp-radius); }
  iframe.mobile { max-width: 375px; }
}
.spin { animation: rotate 1s linear infinite; }
@keyframes rotate { to { transform: rotate(360deg); } }
@container designer (max-width: 620px) {
  .tools { padding: 12px; gap: 6px; }
  .identity { flex-basis: 100%; }
  .history { margin-right: auto; }
  .tools .sp-actions { flex-wrap: wrap; gap: 6px; }
  .tools .sp-actions button { padding: 0 8px; }
}
</style>
