import { Schema } from 'prosemirror-model'

export const fonts = ['Arial', 'Georgia', 'Tahoma', 'Verdana', 'Times New Roman', 'Courier New', 'Trebuchet MS']
export const sizes = [8, 10, 12, 13, 14, 16, 18, 20, 22, 24, 26, 28, 32, 36, 42, 48, 56, 64, 72]
export const richTypes = ['title', 'heading', 'text', 'note', 'callout', 'signature']

const styleMark = style => ({
  attrs: { value: {} },
  toDOM: mark => ['span', { style: style(mark.attrs.value) }, 0]
})

// Each email paragraph has one flat document. Variables are a single editable
// position so a selection can format a variable but never half its expression.
export const schema = new Schema({
  nodes: {
    doc: { content: 'inline*', whitespace: 'pre' },
    text: { group: 'inline' },
    variable: {
      inline: true, group: 'inline', atom: true,
      attrs: { name: {} },
      leafText: node => '{{ ' + node.attrs.name + ' }}',
      toDOM: node => ['span', { class: 'email-token' }, node.attrs.name]
    }
  },
  marks: {
    font: styleMark(value => 'font-family:' + value),
    size: styleMark(value => 'font-size:' + value + 'px'),
    color: styleMark(value => 'color:' + value),
    bold: styleMark(value => 'font-weight:' + (value ? 700 : 400)),
    italic: { toDOM: () => ['em', 0] },
    underline: { toDOM: () => ['u', 0] },
    strike: { toDOM: () => ['s', 0] }
  }
})

export function inlineNodes(text, marks) {
  return text.split(/(\{\{[ \t]*[\w.]+[ \t]*\}\})/).filter(Boolean).map(part =>
    /^\{\{[ \t]*[\w.]+[ \t]*\}\}$/.test(part)
      ? schema.node('variable', { name: part.slice(2, -2).trim() }, null, marks)
      : schema.text(part, marks)
  )
}

export function documentFor(block) {
  const runs = block.runs || [{ text: block.text }]
  return schema.node('doc', null, runs.flatMap(run => {
    const marks = Object.keys(schema.marks)
      .filter(key => run[key] != null).map(key => schema.mark(key, { value: run[key] }))
    return inlineNodes(run.text, marks)
  }))
}

export function textFor(doc) {
  const runs = []
  doc.forEach(node => {
    const text = node.isText ? node.text : node.type.spec.leafText(node)
    const run = { text }
    for (const mark of node.marks) run[mark.type.name] = mark.attrs.value ?? true
    runs.push(run)
  })
  const text = runs.map(run => run.text).join('')
  return runs.some(run => Object.keys(run).length > 1) ? { text, runs } : { text }
}
