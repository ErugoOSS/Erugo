<script setup>
import { ref } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { MailPlus, Send, CircleX } from 'lucide-vue-next'
import { sendReverseShareInvite } from '../api'
import { useToast } from 'vue-toastification'
import { useBusy } from '../composables/useBusy'
import BusyButton from './busyButton.vue'
import SlideUpSheet from './SlideUpSheet.vue'
import { emitter } from '../store'

const { t } = useTranslate()
const toast = useToast()
const { busy: sending, run } = useBusy()
const open = ref(false)
const emptyInvite = () => ({ email: '', name: '', message: '' })
const invite = ref(emptyInvite())

const sendReverseInvite = () => run(async () => {
  try {
    const { email, name, message } = invite.value
    await sendReverseShareInvite(email, name, message)
    open.value = false
    invite.value = emptyInvite()
    toast.success(t.value('reverse_invite_send.success'))
    emitter.emit('reverseShareInviteSent')
  } catch {
    toast.error(t.value('reverse_invite_send.error'))
  }
})

defineExpose({ showReverseInviteForm: () => { open.value = true } })
</script>

<template>
  <SlideUpSheet
    v-model:open="open"
    :description="$t('settings.reverse_invite.description')"
    :before-close="() => !sending"
  >
    <template #title><MailPlus aria-hidden="true" />{{ $t('settings.title.reverse_invite') }}</template>
    <form id="reverse-invite" class="sheet-form" @submit.prevent="sendReverseInvite">
      <label>
        {{ $t('settings.users.email') }}
        <input type="email" v-model.trim="invite.email" data-autofocus maxlength="255" required :disabled="sending" />
      </label>
      <label>
        {{ $t('settings.users.name') }}
        <input type="text" v-model.trim="invite.name" maxlength="255" required :disabled="sending" />
      </label>
      <label>
        {{ $t('invite.labels.message') }}
        <textarea v-model="invite.message" :placeholder="$t('invite.message')" rows="3" :disabled="sending"></textarea>
      </label>
    </form>
    <template #footer-end>
      <BusyButton type="submit" form="reverse-invite" :busy="sending" :disabled="!invite.email || !invite.name">
        <template #icon><Send aria-hidden="true" /></template>
        {{ $t('button.reverse_share_invite_send') }}
      </BusyButton>
      <button type="button" class="secondary" :disabled="sending" @click="open = false">
        <CircleX aria-hidden="true" />{{ $t('settings.cancel') }}
      </button>
    </template>
  </SlideUpSheet>
</template>
