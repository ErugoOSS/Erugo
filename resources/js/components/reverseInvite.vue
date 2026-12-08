<script setup>
import { ref, defineExpose } from 'vue'
import { useTranslate } from '@tolgee/vue'
import { MessageCircleMore, UserRoundCheck, CircleX } from 'lucide-vue-next'
import { sendReverseShareInvite } from '../api'
import { useToast } from 'vue-toastification'
const { t } = useTranslate()
const toast = useToast()
const reverseInviteActive = ref(false)
const invite = ref({
  email: '',
  name: '',
  message: '',
  uploadSpeedLimitKbps: 0
})
const speedLimitOptions = [
  { value: 0, label: 'Unlimited' },
  { value: 1000, label: '1 Mbps' },
  { value: 2000, label: '2 Mbps' },
  { value: 5000, label: '5 Mbps' },
  { value: 10000, label: '10 Mbps' },
  { value: 20000, label: '20 Mbps' },
  { value: 25000, label: '25 Mbps' },
  { value: 50000, label: '50 Mbps' },
  { value: 75000, label: '75 Mbps' },
  { value: 100000, label: '100 Mbps' },
  { value: 200000, label: '200 Mbps' },
  { value: 500000, label: '500 Mbps' },
  { value: 1000000, label: '1 Gbps' }
]
const errors = ref({})

const reverseInviteClickOutside = (event) => {
  if (!event.target.closest('.user-form')) {
    reverseInviteActive.value = false
  }
}

const sendReverseInvite = async () => {
  try {
    await sendReverseShareInvite(invite.value.email, invite.value.name, invite.value.message, invite.value.uploadSpeedLimitKbps)
    reverseInviteActive.value = false
    invite.value = { email: '', name: '', message: '', uploadSpeedLimitKbps: 0 }
    toast.success(t.value('reverse_invite_send.success'))
  } catch (error) {
    console.error(error)
    toast.error(t.value('reverse_invite_send.error'))
  }
}
const showReverseInviteForm = () => {
  reverseInviteActive.value = true
}

//expose the functions
defineExpose({
  showReverseInviteForm
})
</script>

<template>
  <div class="user-form-overlay" :class="{ active: reverseInviteActive }" @click="reverseInviteClickOutside">
    <div class="user-form">
      <h2>
        <MessageCircleMore />
        {{ $t('settings.title.reverse_invite') }}
      </h2>
      <p>{{ $t('settings.reverse_invite.description') }}</p>
      <div class="input-container">
        <label for="edit_user_email">{{ $t('settings.users.email') }}</label>
        <input
          type="email"
          v-model="invite.email"
          id="edit_user_email"
          :placeholder="$t('settings.users.email')"
          required
          :class="{ error: errors.email }"
        />
        <div class="error-message" v-if="errors.email">
          {{ errors.email }}
        </div>
      </div>
      <div class="input-container">
        <label for="edit_user_name">{{ $t('settings.users.name') }}</label>
        <input
          type="text"
          v-model="invite.name"
          id="edit_user_name"
          :placeholder="$t('settings.users.name')"
          required
          :class="{ error: errors.name }"
        />
        <div class="error-message" v-if="errors.name">
          {{ errors.name }}
        </div>
      </div>
      <div class="input-container">
        <label for="edit_user_message">{{ $t('invite.labels.message') }}</label>
        <textarea
          v-model="invite.message"
          id="edit_user_message"
          :placeholder="$t('invite.message')"
        ></textarea>
      </div>
      <div class="input-container">
        <label for="reverse_upload_speed_limit">{{ $t('custom_bandwidth.upload_max') }}</label>
        <select id="reverse_upload_speed_limit" v-model.number="invite.uploadSpeedLimitKbps">
          <option v-for="option in speedLimitOptions" :key="option.value" :value="option.value">
            {{ option.value === 0 ? $t('custom_bandwidth.unlimited') : option.label }}
          </option>
        </select>
        <small>{{ $t('custom_bandwidth.upload_hint') }}</small>
      </div>
      <div class="button-bar">
        <button @click="sendReverseInvite">
          <MessageCircleMore />
          {{ $t('button.reverse_share_invite_send') }}
        </button>
        <button class="secondary close-button" @click="reverseInviteActive = false">
          <CircleX />
          {{ $t('settings.close') }}
        </button>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.user-form-overlay {
  border-radius: 10px 10px 0 0;
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background: var(--overlay-background-color);
  backdrop-filter: blur(10px);
  z-index: 230;
  opacity: 0;
  pointer-events: none;
  transition: all 0.3s ease;

  h2 {
    margin-bottom: 10px;
    font-size: 24px;
    color: var(--panel-text-color);
    display: flex;
    align-items: center;
    justify-content: center;

    svg {
      width: 24px;
      height: 24px;
      margin-right: 10px;
    }
  }
  .user-form {
    position: absolute;
    bottom: 0;
    left: 50%;
    transform: translate(-50%, 100%);
    width: min(500px, 100vw);
    background: var(--panel-background-color);
    color: var(--panel-text-color);
    padding: 20px;
    border-radius: 10px 10px 0 0;
    box-shadow: 0 0 100px 0 rgba(0, 0, 0, 0.5);
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: flex-start;
    gap: 10px;
    transition: all 0.3s ease;
    padding-bottom: 20px;
    button {
      display: block;
      width: 100%;
    }
  }

  &.active {
    opacity: 1;
    pointer-events: auto;
    .user-form {
      transform: translate(-50%, 0%);
    }
  }
}
</style>
