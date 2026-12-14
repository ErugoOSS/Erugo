/**
 * v-panel-show: v-show for the panels under a settings tab bar, with motion.
 * When you change tabs, the old panel slides out to the left while the new
 * one comes in from the right.
 *
 * The old panel is taken out of the layout for its exit, pinned where it was,
 * so the new one can take its place straight away. Where it was has to be
 * measured before anything changes, since the new panel may come before it
 * on the page.
 */

// Shared with other panels that swap the same way, such as the options in
// ExtendShareSheet.vue
export const MOTION = { duration: 300, easing: 'cubic-bezier(0.22, 0.8, 0.3, 1)' }
export const DISTANCE = '40px'

// Don't animate the first moments after a page opens, when a link may be
// choosing which tab to show
const SETTLE_TIME = 500

const PINNED = ['position', 'top', 'left', 'width', 'margin', 'pointer-events']

export const reduceMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches

const unpin = (el) => {
  PINNED.forEach((property) => el.style.removeProperty(property))
}

// Stop whatever the panel was doing, leaving it shown or hidden as asked
const settle = (el, shown) => {
  el._panelAnimation?.cancel()
  el._panelAnimation = null
  unpin(el)
  el.style.display = shown ? '' : 'none'
  // A lazy panel can now put its contents back in KeepAlive. An interrupted
  // exit never fires this event, so a panel can be brought straight back.
  if (!shown && el._panelLazy) el.dispatchEvent(new Event('panel-hidden'))
}

const shouldAnimate = (el) =>
  !reduceMotion() && performance.now() - el._panelBorn > SETTLE_TIME && typeof el.animate === 'function'

export const vPanelShow = {
  beforeMount(el, { value, modifiers }) {
    el._panelShown = !!value
    el._panelLazy = modifiers.lazy
    el._panelBorn = performance.now()
    el.style.display = value ? '' : 'none'
  },

  beforeUpdate(el, { value }) {
    // About to be hidden: note where it is while the page is still as it was
    if (el._panelShown && !value && el.offsetParent) {
      el._panelPin = { top: el.offsetTop, left: el.offsetLeft, width: el.offsetWidth }
    }
  },

  updated(el, { value }) {
    const shown = !!value
    if (shown === el._panelShown) return
    el._panelShown = shown
    const pin = el._panelPin
    el._panelPin = null

    if (!shouldAnimate(el)) {
      settle(el, shown)
      return
    }

    if (shown) {
      settle(el, true)
      el._panelAnimation = el.animate(
        [
          { opacity: 0, transform: `translateX(${DISTANCE})` },
          { opacity: 1, transform: 'none' }
        ],
        MOTION
      )
      return
    }

    if (!pin) {
      settle(el, false)
      return
    }

    // Pin it where it was, out of the way of the panel coming in. Panels can
    // carry !important margins, hence setProperty.
    settle(el, true)
    el.style.setProperty('position', 'absolute')
    el.style.setProperty('top', `${pin.top}px`)
    el.style.setProperty('left', `${pin.left}px`)
    el.style.setProperty('width', `${pin.width}px`)
    el.style.setProperty('margin', '0', 'important')
    el.style.setProperty('pointer-events', 'none')

    const animation = el.animate(
      [
        { opacity: 1, transform: 'none' },
        { opacity: 0, transform: `translateX(-${DISTANCE})` }
      ],
      MOTION
    )
    el._panelAnimation = animation
    animation.onfinish = () => {
      if (el._panelAnimation === animation) settle(el, false)
    }
  },

  unmounted(el) {
    el._panelAnimation?.cancel()
  }
}

export default vPanelShow
