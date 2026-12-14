import { computed, ref } from 'vue'

const isActive = ref(false)
const title = ref('')
const message = ref('')
const okText = ref('OK')
const cancelText = ref('Cancel')
const requiredText = ref('')
const enteredText = ref('')
const canConfirm = computed(() => !requiredText.value || enteredText.value === requiredText.value)
let resolvePromise = null

export function useConfirmDialog() {
  // Ordinary confirmations resolve to a boolean. A typed confirmation returns
  // the exact text entered on success, for endpoints that require it.
  const show = (options = {}) => {
    if (isActive.value) return Promise.resolve(false)
    return new Promise((resolve) => {
      title.value = options.title || 'Confirm'
      message.value = options.message || 'Are you sure?'
      okText.value = options.okText || 'OK'
      cancelText.value = options.cancelText || 'Cancel'
      requiredText.value = options.requiredText || ''
      enteredText.value = ''
      isActive.value = true
      resolvePromise = resolve
    })
  }

  const confirm = () => {
    if (!canConfirm.value) return
    if (resolvePromise) {
      resolvePromise(requiredText.value ? enteredText.value : true)
      resolvePromise = null
    }
    isActive.value = false
  }

  const cancel = () => {
    if (resolvePromise) {
      resolvePromise(false)
      resolvePromise = null
    }
    isActive.value = false
  }

  return {
    isActive,
    title,
    message,
    okText,
    cancelText,
    requiredText,
    enteredText,
    canConfirm,
    show,
    confirm,
    cancel
  }
}

