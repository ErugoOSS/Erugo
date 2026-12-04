import { ref } from 'vue'

// Keep a busy state up for at least this long, so a quick save still reads as
// a save rather than a flicker.
export const MIN_BUSY_MS = 400

/**
 * Wait out whatever is left of MIN_BUSY_MS since `started`.
 * @param {number} started Date.now() when the work began
 */
export const holdBusy = async (started) => {
  const remaining = MIN_BUSY_MS - (Date.now() - started)
  if (remaining > 0) {
    await new Promise((resolve) => setTimeout(resolve, remaining))
  }
}

/**
 * A busy flag for one button. `run(fn)` sets it while fn runs and ignores
 * further calls until fn has finished.
 */
export function useBusy() {
  const busy = ref(false)

  const run = async (fn) => {
    if (busy.value) return
    busy.value = true
    const started = Date.now()
    try {
      return await fn()
    } finally {
      await holdBusy(started)
      busy.value = false
    }
  }

  return { busy, run }
}
