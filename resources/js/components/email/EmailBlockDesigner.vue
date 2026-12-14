<script setup>
import { computed, ref, nextTick, watch } from 'vue'
import { useTranslate } from '@tolgee/vue'
import {
  AlignCenter, AlignLeft, AlignRight, ArrowDown, ArrowUp, Bold, Braces, ChevronRight,
  Copy, GripVertical, Heading2, Image, Info, LayoutGrid, LockKeyhole, Minus, MoveVertical,
  Pilcrow, Plus, Search, Text, Trash2, X
} from 'lucide-vue-next'
import EmailText from './EmailText.vue'

const draft = defineModel({ type: Object, required: true })
const props = defineProps({ info: Object, globals: Object })
const { t } = useTranslate()
const label = key => t.value('settings.emailTemplates.designer.' + key)
const palette = { heading: Heading2, text: Text, note: Pilcrow, callout: Info, divider: Minus, spacer: MoveVertical, image: Image }
const design = computed(() => draft.value.design)
const blocks = computed(() => design.value.blocks)
const selected = ref(null)
const block = computed(() => blocks.value[selected.value])
const locked = computed(() => ['action', 'code'].includes(block.value?.type))
const subject = ref(null)
const field = ref(null)
const alternate = ref(null)
const editingAlternate = ref(false)
const showVariables = ref(false)
const search = ref('')
const scope = ref('specific')
const examples = computed(() => ({ ...props.info.examples, ...props.globals }))
const action = computed(() => blocks.value.some(item => item.type === 'action'))
const title = computed(() => selected.value === 'header' ? label('header') : label(block.value?.type))
const hasText = computed(() => selected.value === 'header' || block.value?.text != null)
const insertTarget = computed(() => hasText.value ? (editingAlternate.value ? alternate.value : field.value) : subject.value)
const groups = computed(() => {
  const normalise = value => value.toLowerCase().replace(/[_.\s]+/g, '')
  const filter = normalise(search.value)
  return [
    ['specific', props.info.examples],
    ['global', props.globals]
  ].map(([key, values]) => ({
    key, items: Object.entries(values).filter(([name, sample]) =>
      (hasText.value || name !== 'code') && normalise(name + ' ' + sample).includes(filter)
    )
  }))
})
const inspector = ref(null)
const canvas = ref(null)
const select = async (index, focus = false, isNew = false) => {
  selected.value = index
  editingAlternate.value = false
  showVariables.value = false
  search.value = ''
  await nextTick()
  if (focus && field.value) {
    field.value.focus({ preventScroll: true })
    if (isNew) field.value.select()
    else field.value.setSelectionRange(field.value.value.length, field.value.value.length)
  }
  if (index !== null && inspector.value && inspector.value.getBoundingClientRect().top < 0) {
    inspector.value.scrollIntoView({ block: 'center' })
  }
}
watch(design, () => select(null))
const insert = async name => {
  const input = insertTarget.value
  if (!input) return
  const token = '{{ ' + name + ' }}'
  input.setRangeText(token, input.selectionStart, input.selectionEnd, 'end')
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
  input.focus()
}

const add = (type, index) => {
  if (blocks.value.length >= 60) return
  const item = { type }
  if (type === 'image') Object.assign(item, { url: '', width: 240, text: '' })
  else if (type === 'spacer') item.height = 24
  else if (type !== 'divider') item.text = label(type)
  blocks.value.splice(index, 0, item)
  select(index, true, true)
}
const append = type => {
  const index = block.value ? selected.value + 1 : blocks.value.findIndex(item => item.type === 'action')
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
  blocks.value.splice(selected.value + 1, 0, { ...block.value })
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
const over = event => {
  if (drag.value === null) return
  event.preventDefault()
  const rows = [...canvas.value.children]
  const index = rows.findIndex(row => {
    const rect = row.getBoundingClientRect()
    return event.clientY < rect.top + rect.height / 2
  })
  line.value = index === -1 ? rows.length : index
}
const clear = () => { drag.value = line.value = null }
const drop = () => {
  const item = drag.value
  const index = line.value
  clear()
  if (item === null || index === null) return
  if (typeof item === 'number') move(item, index > item ? index - 1 : index)
  else add(item, index)
}

const alignment = item => item.align || (['image', 'action', 'code'].includes(item.type) ? 'center' : 'left')
const color = item => item.color || (item.type === 'note' ? '#64748b' : '#1e293b')
const validImage = url => /^https:\/\/[^\s{}]+$/i.test(url)
</script>

<template>
  <div class="editor" @dragend="clear">
    <div class="subject">
      <label :for="'subject-' + draft.id">{{ $t('settings.emailTemplates.sections.subject') }}</label>
      <input :id="'subject-' + draft.id" ref="subject" v-model="draft.subject" maxlength="255" required @focus="selected = null" />
      <button type="button" :title="label('insert')" :aria-label="label('insert')" @click="selected = null; showVariables = true"><Braces /></button>
    </div>
    <div class="workspace">
      <div class="email-stage" @click.self="select(null)" @dragover="over" @drop.prevent="drop">
        <div class="paper" :style="{ '--accent': design.accent }">
          <button type="button" class="mail-title" :class="{ chosen: selected === 'header' }" @click="select('header', true)">
            <EmailText :text="design.header" :examples="examples" />
          </button>
          <div ref="canvas" class="rows" :class="{ 'drop-end': line === blocks.length }">
            <button
              v-for="(item, i) in blocks" :key="i" type="button" draggable="true"
              class="row-block" :class="{ chosen: selected === i, before: line === i, moving: drag === i }"
              :aria-pressed="selected === i" :aria-label="label(item.type) + ' ' + (item.text || '')"
              @click="select(i, true)" @dragstart="start($event, i)"
              @keydown.alt.up.prevent="move(i, i - 1)" @keydown.alt.down.prevent="move(i, i + 1)"
            >
              <GripVertical class="grip" />
              <span v-if="item.when" class="condition">{{ label(item.when) }}</span>
              <span class="appearance" :class="item.type" :style="{ textAlign: alignment(item), color: color(item), fontWeight: item.bold || item.type === 'heading' ? 700 : 400 }">
                <span v-if="item.type === 'action'" class="action-button"><EmailText :text="item.text" :examples="examples" /></span>
                <span v-else-if="item.type === 'code'" class="digits">{{ info.examples.code }}</span>
                <span v-else-if="item.type === 'image'">
                  <img v-if="validImage(item.url)" :src="item.url" :width="item.width" referrerpolicy="no-referrer" :alt="item.text" draggable="false" />
                  <span v-else class="image-slot"><Image /> {{ label('image') }}</span>
                </span>
                <span v-else-if="item.type === 'spacer'" class="space" :style="{ height: item.height + 'px' }"></span>
                <span v-else-if="item.type === 'divider'" class="rule"></span>
                <EmailText v-else :text="item.text || label(item.type)" :examples="examples" />
              </span>
            </button>
          </div>
          <div v-if="action" class="fallback">
            {{ globals['settings.email_template_fallback_text'] }}
            <span><LockKeyhole /> {{ label('protected') }}</span>
          </div>
        </div>
        <div class="signature">{{ globals['settings.application_name'] }}</div>
      </div>

      <aside ref="inspector" class="panel">
        <div v-if="selected !== null" :key="selected" class="properties">
          <div class="row-tools">
            <strong>{{ title }}</strong>
            <template v-if="block">
              <button type="button" :title="label('up')" :aria-label="label('up')" :disabled="selected === 0" @click="move(selected, selected - 1)"><ArrowUp /></button>
              <button type="button" :title="label('down')" :aria-label="label('down')" :disabled="selected === blocks.length - 1" @click="move(selected, selected + 1)"><ArrowDown /></button>
              <button v-if="!locked" type="button" :title="label('duplicate')" :aria-label="label('duplicate')" :disabled="blocks.length >= 60" @click="duplicate"><Copy /></button>
              <button v-if="!locked" type="button" :title="$t('settings.users.delete')" :aria-label="$t('settings.users.delete')" @click="remove"><Trash2 /></button>
            </template>
            <button type="button" :title="$t('settings.close')" :aria-label="$t('settings.close')" @click="select(null)"><X /></button>
          </div>
          <template v-if="block?.type === 'image'">
            <label>{{ label('source') }}<input v-model="block.url" type="url" placeholder="https://" maxlength="2048" /></label>
            <label>{{ label('width') }} · {{ block.width }} px<input v-model.number="block.width" type="range" min="40" max="540" /></label>
            <label :for="'text-' + draft.id">{{ label('alt') }}</label>
          </template>
          <label v-if="block?.type === 'spacer'">{{ label('height') }} · {{ block.height }} px<input v-model.number="block.height" type="range" min="8" max="100" /></label>
          <textarea v-if="selected === 'header'" ref="field" v-model="design.header" rows="3" :aria-label="title" maxlength="300" />
          <textarea v-else-if="hasText" :id="'text-' + draft.id" ref="field" v-model="block.text" :aria-label="title" :rows="block.type === 'action' ? 2 : 4" maxlength="4000" @focus="editingAlternate = false" />
          <label v-if="block?.existingText != null">{{ label('existing') }}
            <input ref="alternate" v-model="block.existingText" maxlength="300" @focus="editingAlternate = true" />
          </label>
          <div v-if="hasText" class="format">
            <template v-if="block">
              <button v-for="(icon, align) in { left: AlignLeft, center: AlignCenter, right: AlignRight }" :key="align"
                type="button" :aria-pressed="alignment(block) === align" :title="label(align)" :aria-label="label(align)" @click="block.align = align">
                <component :is="icon" />
              </button>
              <button v-if="['text', 'note', 'callout'].includes(block.type)" type="button" :aria-pressed="!!block.bold" :aria-label="label('bold')" @click="block.bold = !block.bold"><Bold /></button>
              <input v-if="!['image', 'action'].includes(block.type)" type="color" :value="color(block)" :aria-label="label('color')" @input="block.color = $event.target.value" />
            </template>
            <button type="button" class="insert" :title="label('insert')" :aria-label="label('insert')" @click="showVariables = true"><Braces /><Plus /></button>
          </div>
          <small v-if="locked"><LockKeyhole /> {{ label(block.type === 'code' ? 'lockedCode' : 'protected') }}</small>
          <label v-if="block && !locked && info.conditions.length">{{ label('show') }}
            <select :value="block.when || ''" @change="$event.target.value ? block.when = $event.target.value : delete block.when">
              <option value="">{{ label('always') }}</option>
              <option v-for="key in info.conditions" :key="key" :value="key">{{ label(key) }}</option>
            </select>
          </label>
        </div>

        <div class="switcher">
          <button type="button" :aria-pressed="!showVariables" @click="showVariables = false"><LayoutGrid /> {{ label('blocks') }}</button>
          <button type="button" :aria-pressed="showVariables" @click="showVariables = true"><Braces /> {{ label('variables') }}</button>
        </div>
        <div v-if="!showVariables">
          <p class="guide">{{ label('guide') }}</p>
          <div class="palette">
            <button v-for="(icon, type) in palette" :key="type" type="button" draggable="true" :disabled="blocks.length >= 60"
              @dragstart="start($event, type)" @click="append(type)">
              <component :is="icon" /> {{ label(type) }}
            </button>
          </div>
          <label class="accent">
            {{ label('accent') }}
            <span>{{ design.accent }}</span>
            <input v-model="design.accent" type="color" />
          </label>
        </div>
        <div v-else class="variables">
          <p class="guide">{{ label('insert') }} · <strong>{{ hasText ? title : $t('settings.emailTemplates.sections.subject') }}</strong></p>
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
      </aside>
    </div>
  </div>
</template>

<style scoped lang="scss" src="./designer.scss"></style>
