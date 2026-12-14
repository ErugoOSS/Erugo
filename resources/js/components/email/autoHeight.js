import { MOTION, reduceMotion } from '../settings/panelShow.js'

// Measure only when the chosen view changes. Typing, dragging and ordinary
// content changes should keep using the browser's natural layout.
export const vAutoHeight = {
  beforeUpdate(el, { value, oldValue }) {
    if (value === oldValue) return
    // If the user switches again mid-transition, start at the visible height.
    el._fromHeight = !reduceMotion() && el.animate && el.isConnected
      ? el.getBoundingClientRect().height : null
    el._heightAnimation?.cancel()
    el._heightAnimation = null
  },
  updated(el, { value, oldValue }) {
    if (value === oldValue || el._fromHeight == null) return
    const height = el.getBoundingClientRect().height
    if (height === el._fromHeight) return
    el._heightAnimation = el.animate(
      [
        { height: `${el._fromHeight}px`, overflow: 'clip' },
        { height: `${height}px`, overflow: 'clip' }
      ],
      MOTION
    )
  },
  unmounted(el) {
    el._heightAnimation?.cancel()
  }
}
