<script setup>
import { computed, ref, useId } from 'vue'
import {
  ArrowLeftRight,
  CalendarPlus,
  ChevronDown,
  FileText,
  Folder,
  Link2,
  Lock,
  LockOpen,
  Pencil,
  Search,
  SquareArrowOutUpRight,
  UserRound
} from 'lucide-vue-next'
import { niceFileSize } from '../utils'
import { shareTitle } from '../lib/shareList'
import { shareLinkBase } from '../lib/shareLinkBase'
import { fileDisplayName, getFileIcon, niceShortDate } from './liveshare/fileHelpers'
import { reduceMotion } from './settings/panelShow'
import RowMenu from './settings/RowMenu.vue'
import FileName from './FileName.vue'

const props = defineProps({
  share: { type: Object, required: true },
  status: { type: String, required: true },
  size: { type: Number, required: true },
  match: { type: String, default: '' },
  widget: Boolean,
  showOwner: Boolean,
  menuItems: { type: Array, required: true }
})
defineEmits(['copy', 'extend', 'limit'])

const expanded = ref(false)
const detailsId = useId()
const title = computed(() => shareTitle(props.share))
const downloadCount = computed(() => Number(props.share.download_count) || 0)

// On short screens the last row can open entirely below the widget's edge.
const revealDetails = (details) => {
  if (!props.widget) return
  details.parentElement.scrollIntoView({ block: 'nearest', behavior: reduceMotion() ? 'instant' : 'smooth' })
}

const fileIcon = (file) => /\.txt$/i.test(fileDisplayName(file)) ? FileText : getFileIcon(file.type)

const filePath = (file) => (file.full_path ? file.full_path + '/' : '') + fileDisplayName(file)

// Only request a small public thumbnail for an available, unprotected image.
// All other shares keep their file type icon, including failed previews.
const failedCover = ref(null)
const cover = computed(() => {
  const share = props.share
  if (props.status !== 'active' || !Number(share.public) || share.password_protected) return null
  const file = share.files.find((file) => /^image\/(jpeg|png|gif|webp|avif|heic|heif)$/.test(file.type))
  if (!file || failedCover.value === file.id) return null
  return file
})
</script>

<template>
  <li class="share-row" :class="{ expanded, widget, 'with-owner': showOwner }">
    <div class="summary">
      <button
        type="button"
        class="identity"
        :aria-expanded="expanded"
        :aria-controls="expanded ? detailsId : undefined"
        @click="expanded = !expanded"
      >
        <span class="preview" :class="{ stack: share.files.length > 1 }" aria-hidden="true">
          <img
            v-if="cover"
            :src="`/api/shares/${share.long_id}/files/${cover.id}/thumb`"
            alt=""
            loading="lazy"
            decoding="async"
            @error="failedCover = cover?.id"
          />
          <span v-else class="file-icon">
            <component :is="share.files.length === 1 ? fileIcon(share.files[0]) : Folder" />
          </span>
        </span>
        <span class="identity-text">
          <span class="name">
            <strong :title="title">{{ title }}</strong>
            <Lock v-if="share.password_protected" role="img" :aria-label="$t('share.passwordProtected')" />
            <ArrowLeftRight v-if="share.shared_with_me" role="img" :aria-label="$t('settings.myShares.reverse_share')" />
          </span>
          <span class="meta">
            {{ $t('share.files.count', { count: share.files.length, value: share.files.length }) }}
            · {{ niceFileSize(size) }}
            <ChevronDown class="chevron" aria-hidden="true" />
          </span>
          <span v-if="match" class="search-match">
            <Search aria-hidden="true" />
            <span :title="match">{{ match }}</span>
          </span>
        </span>
      </button>

      <div v-if="showOwner" class="owner" :title="share.user_email">
        <UserRound aria-hidden="true" />
        <span class="owner-name">{{ share.user_name }}</span>
        <span class="owner-email" v-if="share.user_email">{{ share.user_email }}</span>
      </div>

      <div class="availability">
        <span class="status" :class="status">
          {{ $t(`settings.myShares.status_${status}`) }}
        </span>
        <span class="meta" v-if="share.deleted">{{ $t('share.created') }} {{ niceShortDate(share.created_at) }}</span>
        <span class="meta" v-else-if="share.expired && !widget && share.deletes_at">
          {{ $t('share.deletes') }} {{ niceShortDate(share.deletes_at) }}
        </span>
        <span class="meta" v-else-if="share.expired">
          {{ $t('upload_layout.side_shares.expired_on', { date: niceShortDate(share.expires_at) }) }}
        </span>
        <span class="meta" v-else-if="share.expires_at">
          {{ $t('upload_layout.side_shares.expires_on', { date: niceShortDate(share.expires_at) }) }}
        </span>
        <span class="meta" v-else>{{ $t('share.never_expires') }}</span>
      </div>

      <div class="downloads">
        <span v-if="share.download_limit == null">
          {{ $t('upload_layout.side_shares.downloads', { value: downloadCount, count: downloadCount }) }}
        </span>
        <span v-else>
          {{ $t('settings.myShares.limited_count', { count: downloadCount, limit: Number(share.download_limit) }) }}
        </span>
        <button v-if="!share.deleted" type="button" class="limit-button" aria-haspopup="dialog" @click="$emit('limit')">
          <Pencil aria-hidden="true" />
          {{ share.download_limit == null ? $t('settings.myShares.set_limit') : $t('settings.myShares.edit_limit') }}
        </button>
      </div>

      <div class="row-actions">
        <button
          v-if="status === 'expired'"
          type="button"
          class="secondary"
          :title="$t('share.button.extend')"
          :aria-label="$t('share.button.extend')"
          @click="$emit('extend')"
        >
          <CalendarPlus aria-hidden="true" />
          <span>{{ $t('share.button.extend') }}</span>
        </button>
        <button
          v-else-if="!share.deleted"
          type="button"
          class="secondary"
          :title="$t('settings.myShares.copy_link')"
          :aria-label="$t('settings.myShares.copy_link')"
          @click="$emit('copy')"
        >
          <Link2 aria-hidden="true" />
          <span>{{ $t('settings.myShares.copy_link') }}</span>
        </button>
        <a
          v-if="widget"
          class="open-link"
          :href="`${shareLinkBase()}/shares/${share.long_id}`"
          target="_blank"
          rel="noopener"
          :title="$t('upload_layout.side_shares.open')"
          :aria-label="$t('upload_layout.side_shares.open')"
        >
          <SquareArrowOutUpRight aria-hidden="true" />
        </a>
        <RowMenu :items="menuItems" :label="$t('settings.table.more_actions')" />
      </div>
    </div>

    <Transition name="reveal" @after-enter="revealDetails">
      <div v-if="expanded" :id="detailsId" class="details">
        <div class="details-inner">
          <div class="file-list">
            <h3>{{ $t('settings.table.files') }}</h3>
            <ul>
              <li v-for="file in share.files" :key="file.id">
                <component :is="fileIcon(file)" aria-hidden="true" />
                <FileName :name="filePath(file)" />
                <span class="file-size">{{ niceFileSize(file.size) }}</span>
              </li>
            </ul>
          </div>
          <div class="share-info">
            <h3>{{ title }}</h3>
            <a v-if="!share.deleted" :href="`${shareLinkBase()}/shares/${share.long_id}`" target="_blank" rel="noopener">
              {{ share.long_id }} <SquareArrowOutUpRight aria-hidden="true" />
            </a>
            <span v-else>{{ share.long_id }}</span>
            <span v-if="showOwner">
              <UserRound aria-hidden="true" />
              {{ share.user_name }}<template v-if="share.user_email"> · {{ share.user_email }}</template>
            </span>
            <span v-if="share.shared_with_me"><ArrowLeftRight /> {{ $t('settings.myShares.reverse_share') }}</span>
            <span v-if="!share.deleted">
              <Lock v-if="share.password_protected" /><LockOpen v-else />
              {{ share.password_protected ? $t('share.passwordProtected') : $t('settings.myShares.no_password') }}
            </span>
            <dl>
              <div><dt>{{ $t('share.created') }}</dt><dd>{{ niceShortDate(share.created_at) }}</dd></div>
              <div>
                <dt>{{ share.expired ? $t('settings.myShares.status_expired') : $t('share.expires') }}</dt>
                <dd>{{ share.expires_at ? niceShortDate(share.expires_at) : $t('share.never') }}</dd>
              </div>
              <div v-if="!share.deleted">
                <dt>{{ $t('share.deletes') }}</dt>
                <dd>{{ share.deletes_at ? niceShortDate(share.deletes_at) : $t('share.never') }}</dd>
              </div>
            </dl>
          </div>
        </div>
      </div>
    </Transition>
  </li>
</template>

<style scoped lang="scss">
.share-row {
  --muted: color-mix(in srgb, var(--sp-card-text) 70%, transparent);
  font-size: 14px;
  line-height: 1.45;
  overflow-wrap: anywhere;

  & + & {
    border-top: 1px solid var(--sp-card-line);
  }

  svg {
    width: 15px;
    height: 15px;
    margin: 0;
  }
}

.summary {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 21% 19% 154px;
  align-items: center;
  gap: 16px;
  padding: 23px var(--list-gutter);
}

.identity, .limit-button {
  padding: 0;
  margin: 0;
  height: auto;
  justify-content: flex-start;
  text-align: left;
  line-height: inherit;
  background: none;
  border-radius: 5px;
  color: inherit;
}

.identity {
  min-width: 0;
  width: 100%;
  gap: 16px;

  &:hover .name, &:hover .meta, .expanded & .name {
    color: var(--sp-accent);
  }
}

.preview {
  width: 48px;
  height: 48px;
  flex: none;
  position: relative;
  isolation: isolate;

  &.stack::before {
    content: '';
    position: absolute;
    inset: -3px -3px 3px 3px;
    z-index: -1;
    border-radius: 10px;
    transform: rotate(9deg);
    background: var(--sp-accent-line);
  }

  img, .file-icon {
    display: grid;
    place-items: center;
    width: 100%;
    height: 100%;
    border-radius: 10px;
    object-fit: cover;
    background: var(--sp-accent-soft);
    color: var(--sp-accent);
  }

  svg {
    width: 23px;
    height: 23px;
    stroke-width: 1.7;
  }
}

.identity-text, .availability, .downloads {
  display: grid;
  gap: 4px;
  min-width: 0;
  font-weight: 500;
}

.name, .meta, .status, .limit-button, .search-match {
  display: flex;
  align-items: center;
  gap: 6px;
}

.name {
  min-width: 0;
  font-size: 16px;

  strong {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-weight: 600;
  }
}

.meta, .limit-button {
  font-size: 13px;
  font-weight: 400;
}

.meta {
  color: var(--muted);
}

.search-match {
  min-width: 0;
  font-size: 13px;
  color: var(--sp-accent);

  span {
    white-space: nowrap;
    text-overflow: ellipsis;
    overflow: hidden;
  }
}

.chevron {
  transition: transform 180ms ease;
  .expanded & { transform: rotate(180deg); }
}

.status {
  gap: 8px;

  &::before {
    content: '';
    width: 8px;
    height: 8px;
    flex: none;
    border-radius: 50%;
    background: currentColor;
  }
  &.active { color: color-mix(in srgb, var(--color-success) 78%, var(--sp-card-text)); }
  &.expired, &.limit_reached { color: color-mix(in srgb, var(--color-danger) 78%, var(--sp-card-text)); }
  &.deleted { color: var(--muted); }
}

.limit-button {
  color: var(--sp-accent);
  font-weight: 500;
  min-height: 28px;
  margin-block: -5px;

  svg {
    width: 13px;
    height: 13px;
  }

  &:hover {
    text-decoration: underline;
    text-underline-offset: 3px;
  }
}

.row-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;

  .secondary {
    height: 38px;
    padding: 0 8px;
    width: 112px;
    line-height: 1.2;
    margin: 0;
    gap: 7px;
    font-size: 14px;
    font-weight: 500;
    border-radius: 9px;
    transition: background 150ms ease, color 150ms ease;
  }
}

.details {
  display: grid;
  grid-template-rows: 1fr;
}

.details-inner {
  min-height: 0;
  overflow: hidden;
  display: grid;
  grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
  background: color-mix(in srgb, var(--sp-card-text) 3%, transparent);
  font-size: 13px;

  h3 {
    font-size: 14px;
    font-weight: 600;
    line-height: 1.4;
    margin: 0 0 10px;
  }
}

.file-list, .share-info {
  padding: 20px var(--list-gutter);
}

.file-list li, .share-info dl > div {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 0;

  &:not(:first-child) { border-top: 1px solid var(--sp-card-line); }
}

.file-list {
  ul {
    list-style: none;
    padding: 0;
    margin: 0;
    max-height: 260px;
    overflow: auto;
  }

  svg {
    flex: none;
    color: var(--sp-accent);
  }

  .file-size {
    flex: none;
    margin-left: auto;
    white-space: nowrap;
    color: var(--muted);
  }
}

.share-info {
  border-left: 1px solid var(--sp-card-line);

  a, span {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-bottom: 6px;
  }

  a { color: var(--sp-accent); }

  dl {
    margin: 6px 0 0;

    div { justify-content: space-between; }
    dt { color: var(--muted); font-weight: 400; }
    dd { margin: 0; }
  }
}

@container (max-width: 720px) {
  .summary {
    grid-template-columns: minmax(0, 1fr) auto;
    row-gap: 18px;
  }

  .row-actions { grid-area: 1 / 2; }
  .availability, .downloads { grid-row: 2; }
  .downloads { justify-items: end; text-align: right; }
}

@container (max-width: 540px) {
  .summary {
    grid-template-columns: 1fr 1fr;
    gap: 16px 10px;
    padding-block: 18px;
  }

  .identity { grid-area: 1 / 1 / 2 / -1; width: calc(100% - 86px); gap: 12px; }
  .row-actions { grid-area: 1 / 2; justify-self: end; }
  .row-actions .secondary {
    width: 38px;
    span { display: none; }
    svg { width: 18px; height: 18px; }
  }
  .preview { width: 40px; height: 40px; }
  .name { font-size: 15px; }
  .details-inner { grid-template-columns: minmax(0, 1fr); }
  .share-info { border: 0; border-top: 1px solid var(--sp-card-line); }
}

// Give owners a column when there's room, then tuck their name under the
// share title. The full address is always available in the details.
.owner {
  display: grid;
  gap: 4px;
  min-width: 0;
  font-weight: 500;

  svg { display: none; }
  span {
    white-space: nowrap;
    text-overflow: ellipsis;
    overflow: hidden;
  }
  .owner-email {
    color: var(--muted);
    font-size: 13px;
    font-weight: 400;
  }
}

@container (min-width: 1000px) {
  .with-owner .summary {
    grid-template-columns: minmax(0, 1fr) 18% 17% 16% 154px;
  }
}

@container (max-width: 999.98px) {
  .with-owner {
    .summary { row-gap: 6px; }
    .identity { grid-area: 1 / 1; }
    .owner {
      grid-area: 2 / 1;
      display: flex;
      align-items: center;
      gap: 5px;
      padding-left: 64px;
      font-size: 13px;
      color: var(--muted);

      svg { display: block; width: 13px; height: 13px; }
      .owner-email { display: none; }
    }

    .availability, .downloads, .row-actions { grid-row: 1 / 3; }
  }
}

@container (max-width: 720px) {
  .with-owner {
    .identity { grid-column: 1 / -1; width: calc(100% - 164px); }
    .owner { grid-column: 1 / -1; }
    .row-actions { grid-row: 1; justify-self: end; }
    .availability, .downloads { grid-row: 3; margin-top: 8px; }
  }
}

@container (max-width: 540px) {
  .with-owner {
    .identity { width: calc(100% - 86px); }
    .owner { padding-left: 52px; }
  }
}

// The upload widget also has a direct shortcut to the public share page.
.widget {
  .summary {
    grid-template-columns: minmax(0, 1fr) 26% auto;
    grid-template-areas: 'name count actions' 'dates count actions';
    gap: 4px 12px;
    padding-block: 16px;
  }

  .identity { grid-area: name; gap: 12px; width: 100%; }
  .preview { width: 40px; height: 40px; }
  .name { font-size: 15px; }
  .identity-text, .downloads { gap: 2px; }
  .downloads { grid-area: count; justify-items: start; text-align: left; font-size: 13px; }

  .availability {
    grid-area: dates;
    display: flex;
    align-items: center;
    padding-left: 52px;
    gap: 7px;
    font-size: 12px;
  }
  .meta { font-size: 12px; }
  .status:not(.limit_reached) {
    font-size: 0;
    gap: 0;

    &::before { width: 7px; height: 7px; }
  }
  .status.limit_reached + .meta { display: none; }

  .row-actions {
    grid-area: actions;
    gap: 6px;

    :deep(.sp-row-menu-button) {
      background: none;
      color: inherit;
      padding: 0;
      margin: 0;
      width: 30px;
      height: 34px;
      &:hover { background: var(--sp-card-hover); }
      svg { margin: 0; width: 18px; height: 18px; }
    }

    .secondary, .open-link {
      width: 34px;
      height: 34px;
      display: inline-grid;
      place-items: center;
      border-radius: 8px;

      span { display: none; }
      svg { width: 16px; height: 16px; }
    }

    .open-link {
      background: var(--secondary-button-background-color);
      color: var(--secondary-button-text-color);
      &:hover {
        background: var(--secondary-button-background-color-hover);
        color: var(--secondary-button-text-color-hover);
      }
    }
  }

  .details-inner { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
  .share-info { border-top: none; border-left: 1px solid var(--sp-card-line); }
}

@media (prefers-reduced-motion: no-preference) {
  .reveal-enter-active, .reveal-leave-active {
    transition: grid-template-rows 200ms ease, opacity 200ms ease;
  }

  .reveal-enter-from, .reveal-leave-to {
    grid-template-rows: 0fr;
    opacity: 0;
  }
}
</style>
