import { MOTION, reduceMotion } from '../settings/panelShow.js'

// Compare the content at each position. Applying a different font or colour
// to the same greeting shouldn't make it slide back onto the page.
const partValue = (draft, part) => {
  if (part === 'subject') return draft.subject
  if (part === 'title') return draft.design?.header?.text
  if (/^\d+$/.test(part)) {
    const block = draft.design?.blocks[part]
    if (block) return JSON.stringify([block.type, block.text, block.url, block.height])
    return
  }
  return draft.id
}

export const animateTemplateChange = (panel, previous, next, backwards) => {
  if (reduceMotion() || !panel.animate) return () => {}
  const animations = []
  const offset = backwards ? '-20px' : '20px'
  for (const element of panel.querySelectorAll('[data-template-part]')) {
    const part = element.dataset.templatePart
    if (partValue(previous, part) === partValue(next, part)) continue
    // Fade text in the toolbar and subject field without moving the controls.
    const from = part === 'name' || part === 'subject'
      ? { opacity: 0 }
      : { opacity: 0, transform: `translateX(${offset})` }
    animations.push(element.animate([from, { opacity: 1, transform: 'none' }], MOTION))
  }
  return () => animations.forEach(animation => animation.cancel())
}
