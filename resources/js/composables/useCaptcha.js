// Shared by the forms that carry a captcha: put <CaptchaWidget ref="captcha">
// in the form, call take() before sending and reset() after.
import { ref } from 'vue'
import { useToast } from 'vue-toastification'
import { useTranslate } from '@tolgee/vue'
import { domData } from '../domData'

export const useCaptcha = () => {
  const toast = useToast()
  const { t } = useTranslate()
  const captcha = ref(null)
  const captchaEnabled = !!domData().captcha_provider && domData().captcha_provider !== 'none'

  // The answer to send, null when there is no captcha, or false when the user
  // still has to do the check (they are told).
  const take = async () => {
    if (!captchaEnabled) return null
    const token = await captcha.value?.getToken()
    if (!token) {
      toast.error(t.value('auth.captcha_required'))
      return false
    }
    return token
  }

  const reset = () => captcha.value?.reset()

  return { captcha, captchaEnabled, take, reset }
}
