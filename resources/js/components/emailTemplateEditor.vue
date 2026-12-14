<script setup>
import { computed, ref, watch, onDeactivated, nextTick, toRaw } from 'vue'
import { Eye, LayoutTemplate, Send, Monitor, Smartphone, Undo2, Redo2, LoaderCircle, Mail } from 'lucide-vue-next'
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
  dirty: Boolean,
  subjectOnly: Boolean
})
const draft = defineModel({ type: Object, required: true })
const { t } = useTranslate()
const label = (key, params) => t.value('settings.emailTemplates.designer.' + key, params)
const toast = useToast()
const dialog = useConfirmDialog()
const preview = ref(null)
const mobile = ref(false)
const scenarios = computed(() => props.info.conditions.filter(key => key !== 'message'))
const scenario = ref(scenarios.value.at(-1) || null)
const busy = ref('')
const legacyDirty = computed(() => !draft.value.design && props.dirty)
const past = ref([])
const future = ref([])
const snapshot = computed(() => JSON.stringify(draft.value))
let restoring = false
watch(snapshot, (_, previous) => {
  if (restoring) return
  past.value.push(previous)
  if (past.value.length > 60) past.value.shift()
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
  const { id, subject, design } = draft.value
  try {
    const result = await sampleEmailTemplate({
      id, subject,
      ...(!props.dirty ? { saved: true } : props.subjectOnly ? { subjectOnly: true } : { design }),
      scenario: variant,
      fallback: props.globals['settings.email_template_fallback_text']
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
        <Mail />
        <strong>{{ $t(emailTemplateKey(info.name)) }}</strong>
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
      <button type="button" :disabled="!!busy || legacyDirty" @click="preview ? preview = null : sample()">
        <LoaderCircle v-if="busy === 'preview'" class="spin" /><LayoutTemplate v-else-if="preview" /><Eye v-else />
        {{ label(preview ? 'design' : 'preview') }}
      </button>
      <button type="button" class="send" :disabled="!!busy || legacyDirty" @click="sample(true)">
        <LoaderCircle v-if="busy === 'test'" class="spin" /><Send v-else />
        {{ label('test') }}
      </button>
    </header>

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
      <EmailBlockDesigner v-if="draft.design" v-model="draft" :info="info" :globals="globals" />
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
.tools button, .notice button {
  background: transparent;
  color: inherit;
  margin: 0;
  border-radius: 8px;
  height: 35px;
  font-size: 13px;
  gap: 7px;
  padding: 0 12px;
  border: 1px solid var(--sp-card-line);
  &:hover { background: var(--sp-card-hover); }
  &.send, &[aria-pressed=true] { color: var(--sp-accent); background: var(--sp-accent-soft); border-color: var(--sp-accent-line); }
  &:disabled { opacity: .4; }
}
.history {
  gap: 2px;
  button { width: 32px; border: 0; }
}
.notice { flex-wrap: wrap; span { flex: 1 1 270px; } }
.preview-caption { justify-content: space-between; font-size: 13px; overflow-wrap: anywhere; span { color: var(--sp-card-muted); } }
.sample {
  select {
    background: var(--input-background-color);
    color: var(--input-text-color);
    border: 1px solid var(--input-border-color);
    font: inherit;
    padding: 5px 10px;
    border-radius: 8px;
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
  .tools > button { padding: 0 8px; }
}
</style>
