<script setup>
import { computed, ref, watch, onDeactivated, onBeforeUnmount, nextTick, toRaw } from 'vue'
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
let previewRequest = 0
const closePreview = () => {
  // An old response mustn't reopen this editor after a tab switch.
  previewRequest++
  if (busy.value === 'preview') busy.value = ''
  preview.value = null
}
watch(sampleInfo, () => {
  scenario.value = scenarios.value.at(-1) || null
  if (legacyDirty.value) closePreview()
  else if (preview.value) sample()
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
  const request = previewRequest
  const templateId = sampleInfo.value.id
  const variants = scenarios.value
  try {
    const result = await sampleEmailTemplate({
      ...props.sampleDraft,
      base: props.base,
      scenario: variant,
      fallback: fallback.value
    }, send)
    if (send) toast.success(label('sent', { email: result.recipient }))
    else if (request === previewRequest) {
      scenario.value = variant
      // Swap the subject, scenario choices and email together once ready.
      preview.value = { ...result, templateId, variants, variant }
    }
  } catch (error) {
    if (!send && request !== previewRequest) return
    if (!send && preview.value && preview.value.templateId !== templateId) closePreview()
    if (error.status === 422) toast.error(error.message)
    else toast.error(label(error.status === 429 ? 'rateLimit' : send ? 'sendFailed' : 'previewFailed'))
  } finally {
    if (send || request === previewRequest) busy.value = ''
  }
}
onDeactivated(closePreview)
onBeforeUnmount(closePreview)
watch(() => props.globals['settings.email_template_fallback_text'], closePreview)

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
      <div v-else class="history devices" :class="{ mobile }">
        <button v-for="(icon, i) in [Monitor, Smartphone]" :key="i" type="button"
          :aria-label="label(i ? 'mobile' : 'desktop')" :title="label(i ? 'mobile' : 'desktop')"
          :aria-pressed="mobile === !!i" @click="mobile = !!i"><component :is="icon" /></button>
      </div>
      <div class="sp-actions">
        <button type="button" class="mode-toggle" :disabled="!!busy || legacyDirty"
          :aria-busy="busy === 'preview'" @click="preview ? closePreview() : sample()">
          <span :aria-hidden="!!preview">
            <LoaderCircle v-if="busy === 'preview'" class="spin" /><Eye v-else /> {{ label('preview') }}
          </span>
          <span :aria-hidden="!preview">
            <LoaderCircle v-if="busy === 'preview'" class="spin" /><LayoutTemplate v-else /> {{ label('design') }}
          </span>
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
    <div class="mode-stage" :aria-busy="busy === 'preview'">
      <Transition name="mode" @before-leave="el => el.inert = true">
        <div v-if="preview" :key="preview.templateId" class="sample">
          <div class="preview-caption">
            <strong>{{ preview.subject }}</strong>
            <span>{{ label('sample') }}</span>
            <select v-if="preview.variants.length" :aria-label="label('sample')" :disabled="!!busy"
              :value="preview.variant || ''" @change="sample(false, $event.target.value || null)">
              <option v-for="key in preview.variants" :key="key" :value="key">{{ label(key) }}</option>
            </select>
          </div>
          <div class="preview-stage">
            <div class="screen" :class="{ mobile }">
              <Transition name="sp-swap" @before-leave="el => el.inert = true">
                <iframe :key="preview.variant" :title="label('preview')"
                  sandbox="" tabindex="-1" referrerpolicy="no-referrer" :srcdoc="previewDocument" />
              </Transition>
            </div>
          </div>
        </div>
      </Transition>
      <div class="design-view" :aria-hidden="!!preview" :inert="!!busy || !!preview">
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
    </div>
  </section>
</template>

<style scoped lang="scss">
.designer {
  --group-pad: 20px;
  --editor-ease: cubic-bezier(.22, .8, .3, 1);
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
.devices {
  position: relative;
  &::before {
    content: '';
    position: absolute;
    inset: 0 auto 0 0;
    width: 32px;
    border-radius: min(9px, var(--button-border-radius));
    background: var(--sp-accent-soft);
  }
  &.mobile::before { transform: translateX(calc(100% + 2px)); }
  button { position: relative; }
  button[aria-pressed=true] { background: transparent; }
}
// Both labels size the same grid cell, so translated text never moves the
// device buttons or wraps the toolbar when the mode changes.
.tools .mode-toggle {
  display: grid;
  place-items: center;
  &[aria-busy=true] {
    background: var(--primary-button-background-color);
    color: var(--primary-button-text-color);
  }
  span {
    grid-area: 1 / 1;
    display: flex;
    align-items: center;
    gap: 8px;
    &[aria-hidden=true] { opacity: 0; }
  }
}
// The design always sizes the page. A temporary drop in height while swapping
// views would clamp the settings scroller, even if it lasted just one frame.
.mode-stage {
  position: relative;
  min-height: min(480px, 70vh);
}
.sample {
  position: absolute;
  inset: 0;
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  grid-template-rows: auto minmax(0, 1fr);
}
.design-view[aria-hidden=true] { visibility: hidden; opacity: 0; }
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
}
.preview-stage {
  overflow: clip;
  border-radius: 0 0 var(--sp-radius) var(--sp-radius);
  background: var(--panel-background-color);
}
.screen {
  position: relative;
  width: 100%;
  height: 100%;
  max-width: 100%;
  margin: 0 auto;
  &.mobile {
    width: 375px;
    box-shadow: 0 0 0 1px var(--sp-card-line), 0 6px 24px color-mix(in srgb, var(--sp-text) 9%, transparent);
  }
  iframe { display: block; width: 100%; height: 100%; border: 0; }
}
@media (prefers-reduced-motion: no-preference) {
  .design-view, .mode-enter-active, .mode-leave-active { transition: opacity 160ms ease, visibility 160ms; }
  .mode-enter-from, .mode-leave-to { opacity: 0; }
  .screen { transition: width 300ms var(--editor-ease), box-shadow 220ms ease; }
  .devices::before { transition: transform 220ms var(--editor-ease); }
  .devices button { transition: color 160ms ease, background 160ms ease; }
  .mode-toggle span { transition: opacity 150ms ease; }
  .history { animation: tools-in 200ms var(--editor-ease); }
}
@media (prefers-reduced-motion: reduce) {
  .mode-leave-active { visibility: hidden; }
}
@keyframes tools-in { from { opacity: 0; } }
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
