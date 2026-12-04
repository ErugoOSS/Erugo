<script setup>
import { ref, watch } from 'vue'
import QRCode from 'qrcode'

// The QR code for a new authenticator app, with the key underneath for
// anyone who can't scan it. Used in My Account and on the sign-in setup screen.
const props = defineProps({
  uri: { type: String, required: true },
  secret: { type: String, required: true }
})

const svg = ref('')

watch(
  () => props.uri,
  async (uri) => {
    svg.value = await QRCode.toString(uri, { type: 'svg', margin: 1 })
  },
  { immediate: true }
)
</script>

<template>
  <div class="qr" v-html="svg"></div>
  <details class="manual-key">
    <summary>{{ $t('settings.two_factor.cant_scan') }}</summary>
    <code>{{ secret }}</code>
  </details>
</template>

<style lang="scss" scoped>
.qr {
  align-self: center;
  width: 200px;
  height: 200px;
  padding: 8px;
  background: #fff;
  border-radius: 8px;
  :deep(svg) {
    width: 100%;
    height: 100%;
  }
}

.manual-key {
  font-size: 0.85rem;
  code {
    display: block;
    margin-top: 6px;
    word-break: break-all;
    user-select: all;
  }
}
</style>
