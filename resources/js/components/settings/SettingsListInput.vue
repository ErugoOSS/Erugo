<script setup>
import { computed, nextTick, ref } from 'vue'
import { X } from 'lucide-vue-next'
import { listItems, updateList } from '../../lib/settingsList'

defineOptions({ inheritAttrs: false })
const model = defineModel()
const items = computed(() => listItems(model.value))
const input = ref(null)
const draft = ref('')
const editing = ref(null)
const editIndex = computed(() => items.value.indexOf(editing.value))

const cancel = () => {
  editing.value = null
  draft.value = ''
}

const commit = () => {
  if (editing.value || draft.value.trim()) {
    model.value = updateList(model.value, draft.value, editing.value)
  }
  cancel()
}

const edit = async (item) => {
  commit()
  editing.value = item
  draft.value = item
  await nextTick()
  input.value.focus()
  input.value.select()
}

const remove = (item) => {
  model.value = updateList(model.value, '', item)
  input.value.focus()
}

const onKeydown = (event) => {
  if (event.isComposing) return
  if (event.key === 'Enter' || event.key === ',') {
    event.preventDefault()
    commit()
  } else if (event.key === 'Escape' && (editing.value || draft.value)) {
    event.stopPropagation()
    cancel()
  } else if (event.key === 'Backspace' && !draft.value && !editing.value && items.value.length) {
    event.preventDefault()
    edit(items.value.at(-1))
  }
}

// A single-line input would strip the line breaks before the input event.
const onPaste = (event) => {
  const text = event.clipboardData.getData('text/plain')
  if (!/[,\r\n]/.test(text)) return
  event.preventDefault()
  const { selectionStart, selectionEnd } = event.target
  draft.value = draft.value.slice(0, selectionStart) + text + draft.value.slice(selectionEnd)
  commit()
}
</script>

<template>
  <div class="list-input" @click.self="input.focus()">
    <span
      v-for="(item, index) in items"
      v-show="item !== editing"
      :key="item"
      class="pill"
      :class="{ following: editIndex >= 0 && index > editIndex }"
      @mousedown.prevent
    >
      <button type="button" class="value" :aria-label="$t('settings.list.edit', { item })" @click="edit(item)">
        {{ item }}
      </button>
      <button type="button" class="remove" :aria-label="$t('settings.list.remove', { item })" @click="remove(item)">
        <X aria-hidden="true" />
      </button>
    </span>
    <input
      ref="input"
      type="text"
      autocomplete="off"
      autocapitalize="none"
      autocorrect="off"
      enterkeyhint="done"
      v-bind="$attrs"
      v-model="draft"
      @keydown="onKeydown"
      @paste="onPaste"
      @input="!$event.isComposing && draft.includes(',') && commit()"
      @blur="commit"
    />
  </div>
</template>

<style scoped lang="scss">
.list-input {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  cursor: text;

  input {
    flex: 1 1 15ch;
    min-width: 0;
    height: 28px;
    margin: 0;
    padding: 0 6px;
    font: inherit;
    border: 0;
    outline: 0;
    background: transparent;
    &:focus { outline: 0; }
    &::placeholder { font-size: 14px; }
  }
}

.pill {
  display: inline-flex;
  max-width: 100%;
  border-radius: 8px;
  background: var(--sp-accent-soft);
  color: var(--sp-accent);
  font-size: 13px;
  font-weight: 500;
  font-variant-numeric: tabular-nums;

  // Keep the editor in the selected pill's position without moving focus.
  &.following { order: 1; }
  button {
    all: unset;
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 28px;
    cursor: pointer;
    &:hover { background: var(--sp-accent-soft); }
    &:focus-visible { outline: 2px solid var(--sp-focus); outline-offset: 1px; }
  }
  .value {
    min-width: 0;
    padding-inline: 10px 2px;
    overflow-wrap: anywhere;
    border-radius: 8px 0 0 8px;
  }
  .remove {
    flex: none;
    width: 26px;
    border-radius: 0 8px 8px 0;
    svg { width: 14px; height: 14px; margin: 0; }
  }
}

@container settings-group (max-width: 570px) {
  .list-input input { font-size: 16px; }
}
</style>
