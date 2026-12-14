<script setup>
import { computed, ref, nextTick, watch } from 'vue'
import EditorSwap from './EditorSwap.vue'
import EditorSelect from './EditorSelect.vue'
import { useTranslate } from '@tolgee/vue'
import {
  AlignCenter, AlignLeft, AlignRight, ArrowDown, ArrowUp, Braces, ChevronDown, ChevronRight,
  Copy, GripVertical, Heading2, Image, Info, LayoutGrid, LockKeyhole, Minus, MoveVertical,
  Pilcrow, Plus, Search, Type, Trash2, X, Link, RotateCcw
} from 'lucide-vue-next'
import EmailText from './EmailText.vue'
import RichTextBlock from './RichTextBlock.vue'
import { richTypes } from './richText'

const draft = defineModel({ type: Object, required: true })
const fallback = defineModel('fallback', { type: String })
const emit = defineEmits(['editBase', 'history', 'typing'])
const props = defineProps({
  info: Object, globals: Object, base: Object, isBase: Boolean, palette: Array, logo: String
})
const { t } = useTranslate()
const label = key => t.value('settings.emailTemplates.designer.' + key)
const tools = computed(() => ({
  heading: Heading2, text: Type, note: Pilcrow, callout: Info, divider: Minus, spacer: MoveVertical, image: Image,
  logo: Image, ...(props.isBase ? { signature: Link } : {})
}))
const design = computed(() => draft.value.design)
const blocks = computed(() => design.value.blocks)
const baseAccent = computed(() => props.base.accent === 'theme' ? props.palette[0] : props.base.accent)
const accent = computed(() => props.isBase || design.value.accent === 'inherit' ? baseAccent.value : design.value.accent)
const target = ref('header')
const boundary = computed(() => props.base.blocks.findIndex(item => item.type === 'body'))
const zones = computed(() => [
  { key: 'header', editable: props.isBase, items: props.base.blocks.slice(0, boundary.value), start: 0 },
  { key: 'body', editable: !props.isBase, items: props.isBase ? [] : blocks.value, start: 0 },
  { key: 'footer', editable: props.isBase, items: props.base.blocks.slice(boundary.value + 1), start: boundary.value + 1 }
])
const selected = ref(null)
const blockAt = index => index === 'header' ? design.value.header : blocks.value[index]
const block = computed(() => blockAt(selected.value))
const editingTitle = computed(() => selected.value === 'header')
const locked = computed(() => ['action', 'code'].includes(block.value?.type))
const subject = ref(null)
const field = ref(null)
const alternate = ref(null)
const editingAlternate = ref(false)
const showVariables = ref(false)
const optionsExpanded = ref(false)
const search = ref('')
const scope = ref(props.isBase ? 'global' : 'specific')
const examples = computed(() => ({ ...props.info.examples, ...props.globals }))
const action = computed(() => blocks.value.some(item => item.type === 'action'))
const title = computed(() => label(block.value?.type))
const rich = computed(() => richTypes.includes(block.value?.type))
const hasText = computed(() => block.value?.text != null)
const insertTarget = computed(() => hasText.value ? (editingAlternate.value ? alternate.value : field.value) : subject.value)
const groups = computed(() => {
  const normalise = value => value.toLowerCase().replace(/[_.\s]+/g, '')
  const filter = normalise(search.value)
  return [
    ...(props.isBase ? [] : [['specific', props.info.examples]]),
    ['global', props.globals]
  ].map(([key, values]) => ({
    key, items: Object.entries(values).filter(([name, sample]) =>
      (hasText.value || name !== 'code') && normalise(name + ' ' + sample).includes(filter)
    )
  }))
})
const inspector = ref(null)
const canvases = {}
const editors = new WeakMap()
const keys = new WeakMap()
let nextKey = 0
const blockKey = item => {
  if (!keys.has(item)) keys.set(item, ++nextKey)
  return keys.get(item)
}
const register = (item, el) => {
  if (el) editors.set(item, el)
  else editors.delete(item)
}
const updateText = (item, content) => {
  if (item.text !== content.text) emit('typing', item)
  item.text = content.text
  if (content.runs) item.runs = content.runs
  else delete item.runs
}
const revealInspector = async () => {
  await nextTick()
  const panel = inspector.value
  if (!panel) return
  panel.scrollTop = 0
  if (panel.getBoundingClientRect().top < 0) panel.scrollIntoView({ block: 'start' })
}
const chooseZone = key => {
  target.value = key
  select(null)
  revealInspector()
}
const activate = index => {
  if (selected.value !== index) select(index)
}
const select = async (index, focus = false, isNew = false) => {
  selected.value = index
  if (props.isBase && index != null) target.value = index < boundary.value ? 'header' : 'footer'
  editingAlternate.value = false
  showVariables.value = false
  search.value = ''
  await nextTick()
  if (focus && rich.value) editors.get(block.value)?.focus(isNew)
  if (focus && field.value) {
    field.value.focus({ preventScroll: true })
    if (isNew) field.value.select()
    else field.value.setSelectionRange(field.value.value.length, field.value.value.length)
  }
  if (index !== null && inspector.value) {
    inspector.value.scrollTop = 0
    if (!rich.value) revealInspector()
  }
}
watch(design, () => select(null))
watch(showVariables, open => {
  if (open) revealInspector()
})
const history = async (direction, position) => {
  const index = selected.value
  const type = block.value?.type
  emit('history', direction)
  await nextTick()
  const item = blockAt(index)
  if (item && item.type === type) {
    await select(index)
    editors.get(item)?.focus(false, position)
  }
}
const insert = async name => {
  if (props.isBase && !hasText.value) {
    add('text', target.value === 'header' ? boundary.value : blocks.value.length, '{{ ' + name + ' }}')
    return
  }
  if (rich.value) {
    editors.get(block.value)?.insert('{{ ' + name + ' }}')
    return
  }
  const input = insertTarget.value
  if (!input) return
  const token = '{{ ' + name + ' }}'
  input.setRangeText(token, input.selectionStart, input.selectionEnd, 'end')
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
  input.focus()
}

const add = (type, index, text) => {
  if (blocks.value.length >= 60) return
  optionsExpanded.value = false
  const item = { type }
  if (type === 'image') Object.assign(item, { url: '', width: 240, text: '' })
  else if (type === 'logo') item.width = 150
  else if (type === 'signature') Object.assign(item, { text: '{{ settings.application_name }}', align: 'center' })
  else if (type === 'spacer') item.height = 24
  else if (type !== 'divider') item.text = text ?? label(type)
  blocks.value.splice(index, 0, item)
  select(index, true, true)
}
const append = type => {
  if (editingTitle.value) return add(type, 0)
  const index = block.value ? selected.value + 1 : props.isBase
    ? (target.value === 'header' ? boundary.value : blocks.value.length)
    : blocks.value.findIndex(item => item.type === 'action')
  add(type, index === -1 ? blocks.value.length : index)
}
const move = (from, to) => {
  if (to < 0 || to >= blocks.value.length || from === to) return
  const [item] = blocks.value.splice(from, 1)
  blocks.value.splice(to, 0, item)
  select(to)
}
const duplicate = () => {
  if (locked.value || blocks.value.length >= 60) return
  blocks.value.splice(selected.value + 1, 0, JSON.parse(JSON.stringify(block.value)))
  select(selected.value + 1)
}
const remove = () => {
  if (locked.value) return
  blocks.value.splice(selected.value, 1)
  select(null)
}

// Only accept a drag started in this editor. Never read HTML or URLs from the drop.
const drag = ref(null)
const line = ref(null)
const start = (event, item) => {
  drag.value = item
  event.dataTransfer.effectAllowed = typeof item === 'number' ? 'move' : 'copy'
  event.dataTransfer.setData('text/plain', String(item))
}
const insertionIndex = clientY => {
  const footer = props.isBase && clientY > canvases.footer.getBoundingClientRect().top - 70
  const zone = props.isBase ? zones.value[footer ? 2 : 0] : zones.value[1]
  const rows = [...canvases[zone.key].children]
  const index = rows.findIndex(row => {
    const rect = row.getBoundingClientRect()
    return clientY < rect.top + rect.height / 2
  })
  return zone.start + (index === -1 ? rows.length : index)
}
const over = event => {
  if (drag.value === null) return
  event.preventDefault()
  line.value = insertionIndex(event.clientY)
}
const clear = () => { drag.value = line.value = null }
const drop = event => {
  const item = drag.value
  if (item === null) return
  // A quick drag can end beyond the last dragover event.
  const index = insertionIndex(event.clientY)
  clear()
  if (typeof item === 'number') move(item, index > item ? index - 1 : index)
  else add(item, index)
}

const alignment = item => item.align || (['title', 'image', 'action', 'code', 'logo', 'signature'].includes(item.type) ? 'center' : 'left')
const color = item => item.type === 'signature' ? baseAccent.value : item.color || (item.type === 'note' ? '#64748b' : '#1e293b')
const validImage = url => /^https:\/\/[^\s{}]+$/i.test(url)
</script>

<template>
  <div class="editor" @dragend="clear">
    <div v-if="!isBase" class="subject">
      <label :for="'subject-' + draft.id">{{ $t('settings.emailTemplates.sections.subject') }}</label>
      <input :id="'subject-' + draft.id" ref="subject" v-model="draft.subject" data-template-part="subject" maxlength="255" required @focus="selected = null" />
      <button type="button" :title="label('insert')" :aria-label="label('insert')" @click="selected = null; showVariables = true"><Braces /></button>
    </div>
    <div class="workspace">
      <div class="email-stage" @click.self="select(null)" @dragenter="over" @dragover="over" @drop.prevent="drop">
        <div class="paper" @click.self="select(null)" :class="{ shared: isBase, dragging: drag !== null }" :style="{ '--accent': accent }">
          <template v-for="zone in zones" :key="zone.key">
            <div v-if="isBase && zone.key === 'body'" class="body-slot" data-template-part="placeholder">
              <div><LockKeyhole /> {{ label('body') }}</div>
              <span></span><span></span><span></span>
              <small class="shared-help">{{ label('sharedHelp') }}</small>
              <small>{{ label('bodyHint') }}</small>
            </div>
            <section v-else-if="zone.editable || zone.items.length" :class="['band', zone.key, { inherited: !zone.editable }]">
              <button v-if="isBase" type="button" class="zone-title" :aria-pressed="target === zone.key"
                @click="chooseZone(zone.key)">
                {{ label(zone.key) }} <Plus />
              </button>
              <button v-else-if="!zone.editable" type="button" class="base-link" @click="$emit('editBase')">
                <LockKeyhole /> {{ label(zone.key) }} · {{ $t('settings.emailTemplates.baseTemplate') }}
              </button>
              <div v-else class="mail-title" :class="{ chosen: editingTitle }"
                :style="{ textAlign: alignment(design.header) }" @click.self="select('header', true)">
                <RichTextBlock data-template-part="title" :key="blockKey(design.header)" :ref="el => register(design.header, el)"
                  :block="design.header" :active="editingTitle" :examples="examples" :color="accent"
                  @activate="activate('header')" @change="updateText(design.header, $event)"
                  @variables="showVariables = true" @history="history" />
              </div>
              <div :ref="el => { canvases[zone.key] = el }" class="rows" :class="{ 'drop-end': zone.editable && line === zone.start + zone.items.length }">
                <div
                  v-for="(item, offset) in zone.items" :key="zone.editable ? blockKey(item) : JSON.stringify(item) + offset"
                  class="row-block"
                  :class="{ chosen: zone.editable && selected === zone.start + offset, before: zone.editable && line === zone.start + offset,
                    moving: zone.editable && drag === zone.start + offset, rich: richTypes.includes(item.type) }"
                  :role="!zone.editable || richTypes.includes(item.type) ? undefined : 'button'"
                  :tabindex="!zone.editable || richTypes.includes(item.type) ? undefined : 0"
                  :aria-label="richTypes.includes(item.type) ? undefined : label(item.type) + ' ' + (item.text || '')"
                  :draggable="zone.editable && !richTypes.includes(item.type)"
                  @click="zone.editable && activate(zone.start + offset)"
                  @keydown.enter.self.prevent="zone.editable && activate(zone.start + offset)"
                  @dragstart="zone.editable && !richTypes.includes(item.type) && start($event, zone.start + offset)"
                  @keydown.alt.up.prevent="zone.editable && move(zone.start + offset, zone.start + offset - 1)"
                  @keydown.alt.down.prevent="zone.editable && move(zone.start + offset, zone.start + offset + 1)"
                >
                  <button v-if="zone.editable" class="grip" type="button" draggable="true" :aria-label="label('move') + ' · ' + label(item.type)"
                    @dragstart.stop="start($event, zone.start + offset)" @click.stop="select(zone.start + offset)">
                    <GripVertical />
                  </button>
                  <span v-if="item.when" class="condition">{{ label(item.when) }}</span>
                  <div class="appearance" :class="item.type" :data-template-part="zone.key === 'body' ? offset : null"
                    :style="{ textAlign: alignment(item), color: color(item), fontWeight: item.bold || item.type === 'heading' ? 700 : 400 }">
                    <RichTextBlock v-if="richTypes.includes(item.type)" :ref="el => register(item, el)" :block="item"
                      :readonly="!zone.editable" :active="zone.editable && selected === zone.start + offset"
                      :examples="examples" :color="color(item)" @activate="zone.editable && activate(zone.start + offset)"
                      @change="updateText(item, $event)" @variables="showVariables = true" @history="history" />
                    <span v-else-if="item.type === 'action'" class="action-button"><EmailText :text="item.text" :examples="examples" /></span>
                    <span v-else-if="item.type === 'code'" class="digits">{{ info.examples.code }}</span>
                    <img v-else-if="item.type === 'logo'" :src="logo" :width="item.width" :alt="label('logo')" draggable="false" />
                    <span v-else-if="item.type === 'image'">
                      <img v-if="validImage(item.url)" :src="item.url" :width="item.width" referrerpolicy="no-referrer" :alt="item.text" draggable="false" />
                      <span v-else class="image-slot"><Image /> {{ label('image') }}</span>
                    </span>
                    <span v-else-if="item.type === 'spacer'" class="space" :style="{ height: item.height + 'px' }"></span>
                    <span v-else-if="item.type === 'divider'" class="rule"></span>
                  </div>
                </div>
              </div>
              <button v-if="isBase && !zone.items.length" type="button" class="empty-band" :class="{ dropping: line === zone.start }" @click="chooseZone(zone.key)">
                <Plus /> {{ label('drop') }}
              </button>
              <div v-if="zone.key === 'body' && action" class="fallback">
                {{ fallback }}
                <span><LockKeyhole /> {{ label('protected') }}</span>
              </div>
            </section>
          </template>
        </div>
      </div>

      <aside ref="inspector" class="panel">
        <EditorSwap :view="selected">
          <div v-if="selected !== null" :key="selected" class="properties">
            <div class="row-tools">
              <strong>{{ title }}</strong>
              <template v-if="block && !editingTitle">
                <button type="button" :title="label('up')" :aria-label="label('up')" :disabled="selected === 0" @click="move(selected, selected - 1)"><ArrowUp /></button>
                <button type="button" :title="label('down')" :aria-label="label('down')" :disabled="selected === blocks.length - 1" @click="move(selected, selected + 1)"><ArrowDown /></button>
                <button v-if="!locked" type="button" :title="label('duplicate')" :aria-label="label('duplicate')" :disabled="blocks.length >= 60" @click="duplicate"><Copy /></button>
                <button v-if="!locked" type="button" :title="$t('settings.users.delete')" :aria-label="$t('settings.users.delete')" @click="remove"><Trash2 /></button>
              </template>
              <button type="button" :title="$t('settings.close')" :aria-label="$t('settings.close')" @click="select(null)"><X /></button>
            </div>
            <template v-if="['image', 'logo'].includes(block?.type)">
              <label v-if="block.type === 'image'">{{ label('source') }}<input v-model="block.url" type="url" placeholder="https://" maxlength="2048" /></label>
              <label>{{ label('width') }} · {{ block.width }} px<input v-model.number="block.width" type="range" min="40" max="540" /></label>
              <label v-if="block.type === 'image'" :for="'text-' + draft.id">{{ label('alt') }}</label>
            </template>
            <label v-if="block?.type === 'spacer'">{{ label('height') }} · {{ block.height }} px<input v-model.number="block.height" type="range" min="8" max="100" /></label>
            <textarea v-if="hasText && !rich" :id="'text-' + draft.id" ref="field" v-model="block.text" :aria-label="title" :rows="block.type === 'action' ? 2 : 4" maxlength="4000" @focus="editingAlternate = false" />
            <label v-if="block?.existingText != null">{{ label('existing') }}
              <input ref="alternate" v-model="block.existingText" maxlength="300" @focus="editingAlternate = true" />
            </label>
            <small v-if="rich">{{ label(editingTitle ? 'titleHint' : 'formatHint') }}</small>
            <div v-if="hasText || block?.type === 'logo'" class="format">
              <template v-if="block">
                <button v-for="(icon, align) in { left: AlignLeft, center: AlignCenter, right: AlignRight }" :key="align"
                  type="button" :aria-pressed="alignment(block) === align" :title="label(align)" :aria-label="label(align)" @click="block.align = align">
                  <component :is="icon" />
                </button>
              </template>
              <button v-if="hasText" type="button" class="insert" :title="label('insert')" :aria-label="label('insert')" @click="showVariables = true"><Braces /><Plus /></button>
            </div>
            <div v-if="rich" class="swatches" role="group" :aria-label="label('palette')">
              <button v-for="hex in palette" :key="hex" type="button" :style="{ background: hex }"
                :aria-label="label('color') + ' ' + hex" :title="label('palette') + ' · ' + hex" @mousedown.prevent @click="editors.get(block)?.apply('color', hex)" />
            </div>
            <small v-if="locked"><LockKeyhole /> {{ label(block.type === 'code' ? 'lockedCode' : 'protected') }}</small>
            <label v-if="block && !editingTitle && !locked && info.conditions.length">{{ label('show') }}
              <EditorSelect>
                <select :value="block.when || ''" @change="$event.target.value ? block.when = $event.target.value : delete block.when">
                  <option value="">{{ label('always') }}</option>
                  <option v-for="key in info.conditions" :key="key" :value="key">{{ label(key) }}</option>
                </select>
              </EditorSelect>
            </label>
          </div>
        </EditorSwap>

        <div class="switcher">
          <button type="button" :aria-pressed="!showVariables" @click="showVariables = false"><LayoutGrid /> {{ label('blocks') }}</button>
          <button type="button" :aria-pressed="showVariables" @click="showVariables = true"><Braces /> {{ label('variables') }}</button>
        </div>
        <EditorSwap :view="showVariables ? 'variables' : optionsExpanded">
          <div v-if="!showVariables">
            <div v-if="isBase" class="palette-intro scopes" :title="label('guide')">
              <button v-for="key in ['header', 'footer']" :key="key" type="button" :aria-pressed="target === key" @click="chooseZone(key)">{{ label(key) }}</button>
            </div>
            <p v-else class="palette-intro guide">{{ label('guide') }}</p>
            <div class="palette">
              <button v-for="(icon, type) in tools" :key="type" type="button" draggable="true" :disabled="blocks.length >= 60"
                @dragstart="start($event, type)" @click="append(type)">
                <img v-if="type === 'logo'" class="logo-icon" :src="logo" alt="" draggable="false" />
                <component v-else :is="icon" /> {{ label(type) }}
              </button>
            </div>
            <button type="button" class="options-toggle" :aria-expanded="optionsExpanded" @click="optionsExpanded = !optionsExpanded">
              <span :style="{ background: accent }"></span>{{ label('options') }} <ChevronDown />
            </button>
            <div class="options" :class="{ expanded: optionsExpanded }">
              <label class="accent">
                {{ label('accent') }}
                <span>{{ accent }}</span>
                <input :value="accent" type="color" @input="design.accent = $event.target.value" />
              </label>
              <div class="swatches" role="group" :aria-label="label('palette')">
                <button v-for="hex in palette" :key="hex" type="button" :style="{ background: hex }"
                  :aria-label="label('accent') + ' ' + hex" :title="label('palette') + ' · ' + hex" @click="design.accent = hex" />
              </div>
              <button type="button" class="inherit" @click="design.accent = isBase ? 'theme' : 'inherit'">
                <RotateCcw /> {{ label(isBase ? 'theme' : 'inherit') }}
              </button>
              <label v-if="isBase" class="fallback-field">
                {{ $t('settings.emailTemplates.sections.fallbackText') }}
                <textarea id="baseTemplateFallbackText" v-model="fallback" rows="4" maxlength="4000" />
              </label>
            </div>
          </div>
          <div v-else class="variables">
            <p class="guide">{{ label('insert') }} · <strong>{{ hasText ? title : isBase ? label(target) : $t('settings.emailTemplates.sections.subject') }}</strong></p>
            <div class="search">
              <Search /><input v-model="search" :placeholder="label('search')" :aria-label="label('search')" type="search" />
            </div>
            <div class="scopes">
              <button v-for="group in groups" :key="group.key" type="button" :aria-pressed="scope === group.key"
                @click="scope = group.key; search = ''">
                {{ label(group.key) }} <span>{{ group.items.length }}</span>
              </button>
            </div>
            <div class="results">
              <div v-for="group in groups" v-show="search || scope === group.key" :key="group.key">
                <strong v-if="search && group.items.length">{{ label(group.key) }}</strong>
                <button v-for="[name, sample] in group.items" :key="name" type="button" @mousedown.prevent @click="insert(name)">
                  <span><code>{{ name }}</code><small>{{ String(sample ?? '') || '—' }}</small></span><ChevronRight />
                </button>
              </div>
              <p v-if="groups.every(group => !group.items.length)" class="guide">{{ label('noResults') }}</p>
            </div>
          </div>
        </EditorSwap>
      </aside>
    </div>
  </div>
</template>

<style scoped lang="scss" src="./designer.scss"></style>
