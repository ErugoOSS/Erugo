<script setup>
import { computed, ref, watch } from 'vue'
import { Check, Download, Infinity as InfinityIcon } from 'lucide-vue-next'
import { useTranslate } from '@tolgee/vue'
import { useToast } from 'vue-toastification'
import { setDownloadLimit } from '../api'
import { shareTitle } from '../lib/shareList'
import SlideUpSheet from './SlideUpSheet.vue'
import BusyButton from './busyButton.vue'

const props = defineProps({ share: { type: Object, default: null } })
const emit = defineEmits(['close', 'saved'])
const { t } = useTranslate()
const toast = useToast()

// A blank custom value is unfinished. Only the Unlimited button selects null.
const draft = ref(null)
const saving = ref(false)
const failed = ref(false)
const currentLimit = computed(() => (props.share?.download_limit == null ? null : Number(props.share.download_limit)))
const count = computed(() => Number(props.share?.download_count) || 0)
const limit = computed(() => (draft.value === null ? null : Number(draft.value)))
// The web endpoint stores the limit in a signed integer column.
const maxLimit = 2_147_483_647
const invalid = computed(
  () => draft.value !== null && (!/^\d+$/.test(draft.value) || limit.value < 1 || limit.value > maxLimit)
)
const canSave = computed(() => !invalid.value && limit.value !== currentLimit.value)
const stopsDownloads = computed(() => limit.value !== null && limit.value <= count.value)

watch(() => props.share, (share) => {
  if (share) {
    draft.value = currentLimit.value === null ? null : String(currentLimit.value)
    failed.value = false
  }
}, { immediate: true })

const choose = (value) => {
  failed.value = false
  draft.value = value
}

const save = async () => {
  if (saving.value || !canSave.value || !props.share) return
  saving.value = true
  failed.value = false
  try {
    // The web API uses -1 to remove a limit.
    const updated = await setDownloadLimit(props.share.id, limit.value ?? -1)
    emit('saved', updated)
    emit('close')
    toast.success(t.value('settings.downloadLimit.saved'))
  } catch {
    failed.value = true
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SlideUpSheet
    :open="!!share"
    :title="$t('settings.downloadLimit.title')"
    :before-close="() => !saving"
    @close="emit('close')"
  >
    <template #title>
      <Download />
      {{ $t('settings.downloadLimit.title') }}
    </template>

    <div class="limit-heading">
      <strong v-if="share">{{ shareTitle(share) }}</strong>
      <span>{{ $t('upload_layout.side_shares.downloads', { value: count, count }) }}</span>
      <span v-if="share?.user_email || share?.user_name" class="owner">{{ share.user_email || share.user_name }}</span>
    </div>
    <form id="download-limit-form" class="limit-form" @submit.prevent="save">
      <label for="maximum-downloads">{{ $t('settings.downloadLimit.maximum') }}</label>
      <input
        id="maximum-downloads"
        type="text"
        inputmode="numeric"
        autocomplete="off"
        :value="draft ?? ''"
        :placeholder="draft === null ? $t('settings.downloadLimit.unlimited') : ''"
        :disabled="saving"
        :aria-invalid="invalid"
        aria-describedby="limit-hint"
        data-autofocus
        @focus="$event.target.select()"
        @input="choose($event.target.value)"
      />
      <div class="presets">
        <button type="button" :aria-pressed="draft === null" :disabled="saving" @click="choose(null)">
          <InfinityIcon aria-hidden="true" />
          {{ $t('settings.downloadLimit.unlimited') }}
        </button>
        <button
          v-for="amount in [1, 5, 10, 25]"
          :key="amount"
          type="button"
          :aria-pressed="!invalid && limit === amount"
          :disabled="saving"
          @click="choose(String(amount))"
        >
          {{ amount }}
        </button>
      </div>
      <p id="limit-hint" :class="{ warning: invalid || stopsDownloads || failed }" aria-live="polite">
        <template v-if="failed">{{ $t('settings.downloadLimit.failed') }}</template>
        <template v-else-if="limit > maxLimit">{{ $t('settings.downloadLimit.too_large', { max: maxLimit }) }}</template>
        <template v-else-if="invalid">{{ $t('settings.downloadLimit.invalid') }}</template>
        <template v-else-if="stopsDownloads">{{ $t('settings.downloadLimit.reached') }}</template>
        <template v-else>{{ $t('settings.downloadLimit.hint') }}</template>
      </p>
    </form>

    <template #footer-end>
      <BusyButton
        type="submit"
        form="download-limit-form"
        :busy="saving"
        :busy-label="$t('settings.button.saving')"
        :disabled="!canSave"
      >
        <template #icon><Check /></template>
        {{ $t('settings.downloadLimit.save') }}
      </BusyButton>
      <button class="secondary" type="button" :disabled="saving" @click="emit('close')">
        {{ $t('settings.cancel') }}
      </button>
    </template>
  </SlideUpSheet>
</template>

<style scoped lang="scss">
.limit-heading {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  flex-wrap: wrap;
  width: 100%;
  gap: 4px 12px;
  padding: 14px 16px;
  border-radius: 10px;
  color: var(--panel-item-text-color);
  background: var(--panel-item-background-color);
  overflow-wrap: anywhere;
  font-size: 14px;

  span { opacity: 0.8; }
  .owner { width: 100%; font-size: 13px; }
}

.limit-form {
  width: 100%;
  margin: 10px 0;
  font-size: 14px;

  label {
    display: block;
    margin-bottom: 6px;
    font-weight: 600;
  }

  input {
    padding-inline: 14px;
    font-size: 16px;
    border-radius: 9px;

    &[aria-invalid='true'] { border-color: var(--color-danger); }
  }

  p {
    margin: 14px 0 0;
    line-height: 1.5;
    color: color-mix(in srgb, var(--panel-text-color) 80%, transparent);
  }

  .warning { color: var(--color-danger); }
}

.limit-form .presets {
  display: grid;
  grid-template-columns: auto repeat(4, minmax(0, 1fr));
  gap: 6px;

  button {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    margin: 0;
    padding: 0 8px;
    height: 38px;
    border-radius: 8px;
    background: none;
    color: inherit;
    border: 1px solid var(--sheet-line);
    font-size: 14px;

    svg { margin: 0; width: 17px; height: 17px; }

    &:hover, &[aria-pressed='true'] {
      background: color-mix(in srgb, var(--link-color) 12%, transparent);
      border-color: color-mix(in srgb, var(--link-color) 30%, transparent);
      color: var(--link-color);
    }
  }

  @media (max-width: 360px) {
    grid-template-columns: repeat(4, minmax(0, 1fr));
    button:first-child { grid-column: 1 / -1; }
  }
}
</style>
