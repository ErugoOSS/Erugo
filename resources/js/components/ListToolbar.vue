<script setup>
import { Search } from 'lucide-vue-next'

defineProps({
  filters: { type: Array, required: true },
  filterLabel: { type: String, required: true },
  searchLabel: { type: String, required: true },
  compact: Boolean
})
const status = defineModel('status', { type: String, required: true })
const search = defineModel('search', { type: String, required: true })
</script>

<template>
  <div class="list-tools" :class="{ compact }">
    <div class="status-filters" role="group" :aria-label="filterLabel">
      <button
        v-for="filter in filters"
        :key="filter.key"
        type="button"
        :aria-pressed="status === filter.key"
        @click="status = filter.key"
      >
        {{ filter.label }}
        <span>{{ filter.count }}</span>
      </button>
    </div>
    <slot />
    <label class="sp-search">
      <Search aria-hidden="true" />
      <input
        v-model="search"
        type="search"
        :placeholder="searchLabel"
        :aria-label="searchLabel"
      />
    </label>
  </div>
</template>

<style lang="scss" scoped>
.list-tools {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap-reverse;
  gap: 12px 24px;
  padding: 16px var(--list-gutter);
  border-bottom: 1px solid var(--sp-card-line);

  :slotted(.sp-select) {
    flex: 1 1 170px;
    max-width: 240px;
    min-width: 0;
    border-radius: 9px;
    border-color: var(--sp-card-line);
  }

  .sp-search {
    flex: 1 1 210px;
    max-width: 310px;
    min-width: 0;

    input {
      border-radius: 9px;
      border-color: var(--sp-card-line);

      &:focus {
        border-color: var(--sp-focus);
      }
    }
  }
}

.status-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 4px;

  button {
    height: 38px;
    padding: 0 12px;
    margin: 0;
    border-radius: 9px;
    gap: 8px;
    font-size: 14px;
    font-weight: 500;
    background: none;
    color: color-mix(in srgb, var(--sp-card-text) 78%, transparent);

    span {
      min-width: 21px;
      padding: 4px;
      border-radius: 6px;
      font-size: 12px;
      font-variant-numeric: tabular-nums;
      background: var(--sp-card-hover);
    }

    &:hover {
      background: var(--sp-card-hover);
    }

    &[aria-pressed='true'] {
      color: var(--sp-accent);
      background: var(--sp-accent-soft);

      span {
        background: var(--sp-accent-soft);
      }
    }
  }
}

@container (max-width: 660px) {
  .list-tools .sp-search {
    flex-basis: 100%;
    max-width: none;

    input {
      font-size: 16px;
    }
  }

  .status-filters {
    width: 100%;
    button {
      flex: 1 0 auto;
      padding: 0 6px;
      gap: 5px;
    }
  }
}

@container (max-width: 770px) {
  .list-tools:has(select) {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    gap: 12px;

    .status-filters { grid-column: 1 / -1; grid-row: 2; }
    :slotted(.sp-select), .sp-search { width: 100%; max-width: none; }
  }
}

@container (max-width: 500px) {
  .list-tools:has(select) {
    grid-template-columns: minmax(0, 1fr);
    .status-filters { grid-row: 3; }
  }
}

@container (max-width: 340px) {
  .status-filters {
    gap: 2px;

    button {
      font-size: 13px;
      gap: 3px;
      padding: 0 3px;

      span { min-width: 18px; padding: 3px; }
    }
  }
}

.list-tools.compact {
  gap: 10px;
  padding: 12px var(--list-gutter);
  border-top: 1px solid var(--sp-card-line);

  .status-filters {
    width: auto;
    button {
      height: 34px;
      padding: 0 8px;
      font-size: 13px;
      gap: 5px;
    }
  }

  .sp-search {
    display: flex;
    position: relative;
    align-items: center;
    flex: 1 1 190px;
    max-width: none;

    svg {
      position: absolute;
      left: 10px;
      width: 16px;
      height: 16px;
      color: var(--input-placeholder-color);
      pointer-events: none;
    }

    input {
      width: 100%;
      font-size: 13px;
      height: 36px;
      margin: 0;
      padding: 0 8px 0 32px;
    }
  }
}
</style>
