<script setup>
import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import EditorSwap from './EditorSwap.vue'
import { useTranslate } from '@tolgee/vue'
import {
  ALargeSmall, Bold, Braces, ChevronDown, Eraser, Italic, LetterText, Palette, Strikethrough, Underline
} from 'lucide-vue-next'
import { EditorState, TextSelection } from 'prosemirror-state'
import { EditorView } from 'prosemirror-view'
import { baseKeymap, toggleMark } from 'prosemirror-commands'
import { keymap } from 'prosemirror-keymap'
import { schema, documentFor, textFor, fonts, sizes, inlineNodes } from './richText'
import 'prosemirror-view/style/prosemirror.css'

const props = defineProps({
  block: Object, active: Boolean, readonly: Boolean, examples: Object, color: String
})
const emit = defineEmits(['activate', 'change', 'variables', 'history'])
const { t } = useTranslate()
const label = key => t.value('settings.emailTemplates.designer.' + key)
const host = ref(null)
const state = shallowRef(null)
const toggles = { bold: Bold, italic: Italic, underline: Underline, strike: Strikethrough }
const isTitle = computed(() => props.block.type === 'title')
const normalBold = computed(() => isTitle.value || props.block.type === 'heading' || !!props.block.bold)
const defaultSize = computed(() => ({ title: 26, heading: 22, note: 13, signature: 13 })[props.block.type] ?? 16)
const current = computed(() => {
  if (!state.value) return {}
  const { selection, storedMarks } = state.value
  const marks = selection.empty ? storedMarks ?? selection.$from.marks() : selection.$from.nodeAfter?.marks || []
  const attrs = { bold: normalBold.value }
  for (const mark of marks) attrs[mark.type.name] = mark.attrs.value ?? true
  return attrs
})
let view

// A title is usually styled as a whole. Leave the caret in place so typing
// or inserting a variable afterwards cannot overwrite the entire title.
const formattingRange = () => {
  const { selection, doc } = view.state
  return isTitle.value && selection.empty ? { from: 0, to: doc.content.size } : selection
}
const apply = (key, value) => {
  const { tr } = view.state
  const { from, to } = formattingRange()
  const type = schema.marks[key]
  if (from === to) {
    tr.removeStoredMark(type)
    if (value != null) tr.addStoredMark(type.create({ value }))
  } else {
    tr.removeMark(from, to, type)
    if (value != null) tr.addMark(from, to, type.create({ value }))
  }
  view.dispatch(tr)
  view.focus()
}
const toggle = key => {
  if (key === 'bold') {
    apply(key, current.value.bold === normalBold.value ? !normalBold.value : null)
  } else if (isTitle.value && view.state.selection.empty) {
    apply(key, current.value[key] ? null : true)
  } else {
    toggleMark(schema.marks[key], null, { includeWhitespace: true })(view.state, view.dispatch)
    view.focus()
  }
  return true
}
const clearFormatting = () => {
  const { tr } = view.state
  const { from, to } = formattingRange()
  view.dispatch(from === to ? tr.setStoredMarks([]) : tr.removeMark(from, to))
  view.focus()
}
const insert = text => {
  const { tr, storedMarks, selection } = view.state
  const nodes = inlineNodes(text, storedMarks || selection.$from.marks())
  view.dispatch(tr.replaceWith(selection.from, selection.to, nodes))
  view.focus()
}
const history = direction => {
  emit('history', direction, view.state.selection.to)
  return true
}
onMounted(() => {
  state.value = EditorState.create({
    doc: documentFor(props.block),
    plugins: [keymap({
      'Mod-b': () => toggle('bold'), 'Mod-i': () => toggle('italic'), 'Mod-u': () => toggle('underline'),
      'Mod-z': () => history('undo'), 'Shift-Mod-z': () => history('redo'), 'Mod-y': () => history('redo'),
      Enter: () => { insert('\n'); return true },
      'Shift-Enter': () => { insert('\n'); return true }
    }), keymap(baseKeymap)]
  })
  view = new EditorView(host.value, {
    state: state.value,
    editable: () => !props.readonly,
    attributes: { role: props.readonly ? 'presentation' : 'textbox', 'aria-label': label(props.block.type), 'aria-multiline': 'true' },
    nodeViews: {
      variable(node) {
        const dom = document.createElement('span')
        dom.className = Object.hasOwn(props.examples, node.attrs.name) ? 'email-token' : 'email-token unknown'
        dom.textContent = node.attrs.name
        dom.title = String(props.examples[node.attrs.name] ?? node.attrs.name)
        return { dom }
      }
    },
    dispatchTransaction(tr) {
      const next = view.state.apply(tr)
      if (tr.docChanged) {
        const content = textFor(next.doc)
        if (content.text.length > (isTitle.value ? 300 : 4000) || content.runs?.length > 500) return
        emit('change', content)
      }
      state.value = next
      view.updateState(next)
    },
    handleDOMEvents: {
      focus: () => { emit('activate'); return false },
      // Let the canvas handle block drops. Never import pasted or dragged HTML.
      drop: (_, event) => { event.preventDefault(); return true },
      paste: (_, event) => {
        event.preventDefault()
        const text = event.clipboardData?.getData('text/plain')
        if (text) insert(text.replace(/\r\n?/g, '\n'))
        return true
      }
    }
  })
})
onBeforeUnmount(() => view?.destroy())
defineExpose({
  insert, apply,
  focus(selectAll = false, position = Infinity) {
    const end = Math.min(position, view.state.doc.content.size)
    view.dispatch(view.state.tr.setSelection(TextSelection.create(view.state.doc, selectAll ? 0 : end, end)))
    view.focus()
    if (selectAll) host.value.scrollIntoView({ block: 'nearest' })
  }
})
</script>

<template>
  <div class="inline-text" :class="{ 'title-text': isTitle }">
    <div ref="host" class="editable" />
    <EditorSwap v-if="!readonly" class="format-slot" :view="active">
      <div v-if="active" class="rich-tools" role="toolbar" :aria-label="label('format')" @click.stop>
        <span class="picker">
          <LetterText aria-hidden="true" />
          <select :value="current.font || ''" :aria-label="label('font')" :title="current.font || label('font')" @change="apply('font', $event.target.value || null)">
            <option value="">{{ label('font') }}</option>
            <option v-for="font in fonts" :key="font" :style="{ fontFamily: font }">{{ font }}</option>
          </select>
          <ChevronDown aria-hidden="true" />
        </span>
        <span class="picker size">
          <ALargeSmall aria-hidden="true" />
          <select :value="current.size || ''" :aria-label="label('size')" :title="label('size')" @change="apply('size', Number($event.target.value) || null)">
            <option value="">{{ defaultSize }}</option>
            <option v-for="size in sizes" :key="size" :value="size">{{ size }}</option>
          </select>
          <ChevronDown aria-hidden="true" />
        </span>
        <div class="rich-actions">
          <button v-for="(icon, key) in toggles" :key="key" type="button" :aria-label="label(key)" :title="label(key)"
            :aria-pressed="!!current[key]" @mousedown.prevent @click="toggle(key)">
            <component :is="icon" aria-hidden="true" />
          </button>
          <span class="colour" :style="{ '--ink': current.color || color }">
            <Palette aria-hidden="true" />
            <input type="color" :aria-label="label('color')" :title="label('color')" :value="current.color || color" @input="apply('color', $event.target.value)" />
          </span>
          <button type="button" :aria-label="label('clear')" :title="label('clear')" @mousedown.prevent @click="clearFormatting"><Eraser aria-hidden="true" /></button>
          <button type="button" :aria-label="label('insert')" :title="label('insert')" @mousedown.prevent @click="emit('variables')"><Braces aria-hidden="true" /></button>
        </div>
      </div>
    </EditorSwap>
  </div>
</template>

<style scoped lang="scss">
.inline-text {
  position: relative;
  container-type: inline-size;
  display: flex;
  flex-direction: column;
}
.editable { scroll-margin: 80px 0 105px; font-family: var(--mail-font); }
.editable :deep(.ProseMirror) { outline: none; cursor: text; min-height: 1.5em; caret-color: var(--edit-ink); }
.editable :deep(.ProseMirror:not(.ProseMirror-hideselection)) {
  &::selection, *::selection { background: color-mix(in srgb, var(--edit-ink) 22%, transparent); }
}
.editable :deep(.ProseMirror[contenteditable=false]) { cursor: inherit; }
.inline-text .rich-tools {
  &:not(.sp-swap-leave-active) { position: relative; }
  isolation: isolate;
  margin: 10px auto 0;
  display: flex;
  align-items: center;
  justify-content: center;
  flex-wrap: wrap;
  width: max-content;
  max-width: 100%;
  gap: 4px;
  border-radius: min(13px, var(--sp-radius));
  padding: 5px;
  box-shadow: 0 2px 5px color-mix(in srgb, var(--edit-ink) 8%, transparent);
  // Layer the panel and section just as settings does. Either one can be
  // a translucent colour or gradient and the email underneath is white.
  background: var(--panel-background-color);
  &::before {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: var(--panel-section-background-color);
    z-index: -1;
  }
  color: var(--sp-card-text);
  font-weight: 500;
  font-size: 13px;
  line-height: 1.4;
  border: 1px solid var(--sp-card-line);
  text-decoration: none;
  .rich-actions { display: flex; flex-wrap: wrap; gap: 2px; }
  button, .colour {
    display: grid;
    place-items: center;
    background: transparent;
    color: inherit;
    padding: 0;
    margin: 0;
    border: 0;
    box-shadow: none;
    border-radius: min(7px, var(--control-radius));
    min-width: 27px;
    width: 27px;
    height: 28px;
  }
  button:hover, .colour:hover { background: var(--sp-card-hover); color: var(--sp-accent); }
  button[aria-pressed=true] { background: var(--sp-accent-soft); color: var(--sp-accent); }
  button:focus:not(:focus-visible) { outline: none; }
  button:focus-visible, .colour:focus-within, select:focus-visible { outline: 2px solid var(--sp-accent); outline-offset: 1px; }
  svg { width: 17px; height: 17px; margin: 0; stroke-width: 2; }
  .picker {
    position: relative;
    display: flex;
    align-items: center;
    width: 110px;
    &.size { width: 64px; }
    svg { position: absolute; pointer-events: none; left: 6px; color: var(--input-text-color); }
    svg:last-child { left: auto; right: 4px; width: 13px; }
  }
  select {
    width: 100%;
    margin: 0;
    height: 28px;
    font: inherit;
    padding: 0 18px 0 27px;
    text-overflow: ellipsis;
    border: 1px solid var(--sp-card-line);
    &:hover { border-color: var(--sp-accent-line); }
    border-radius: min(7px, var(--control-radius));
    background: var(--input-background-color);
    color: var(--input-text-color);
    appearance: none;
    cursor: pointer;
  }
  .colour {
    position: relative;
    padding-bottom: 4px;
    &::after {
      content: '';
      position: absolute;
      bottom: 2px;
      width: 17px;
      height: 3px;
      border-radius: 2px;
      background: var(--ink);
      box-shadow: 0 0 0 1px #0002;
      pointer-events: none;
    }
    input { position: absolute; inset: 0; margin: 0; padding: 0; width: 100%; height: 100%; opacity: 0; cursor: pointer; }
  }
}
// On wide titles the tools fit in the existing gap above the body. When
// they wrap, let them take their own space below the text instead.
@container (min-width: 395px) {
  .title-text .format-slot {
    position: absolute;
    inset: calc(100% + 6px) 0 auto;
    z-index: 1;
  }
  .title-text .rich-tools {
    box-shadow: 0 2px 5px #0001, 0 6px 18px color-mix(in srgb, var(--edit-ink) 12%, transparent);
  }
}
@container (max-width: 394px) {
  .inline-text .rich-tools { width: 100%; row-gap: 6px; }
  .picker:not(.size) { min-width: 85px; flex: 1; }
  .rich-actions { width: 100%; justify-content: space-between; }
  .inline-text .rich-tools button, .inline-text .rich-tools .colour {
    width: min(13%, 40px);
    height: 33px;
  }
}
</style>
