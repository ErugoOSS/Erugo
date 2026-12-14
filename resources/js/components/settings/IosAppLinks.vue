<script setup>
import { ArrowUpRight } from 'lucide-vue-next'
import appStoreBadge from '../../assets/ios-app/app-store-en.svg'
</script>

<template>
  <div class="ios-app-links">
    <a href="https://apps.apple.com/app/erugo/id6758276180" target="_blank" rel="noopener noreferrer">
      <img :src="appStoreBadge" :alt="$t('settings.about.ios_app.app_store')" />
    </a>
    <a href="https://erugo.app/app/" target="_blank" rel="noopener noreferrer" class="sp-link-button">
      {{ $t('settings.about.ios_app.more_info') }}
      <ArrowUpRight aria-hidden="true" />
    </a>
  </div>
</template>

<style scoped>
.ios-app-links {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px 18px;
}

img {
  display: block;
  height: 40px;
  width: auto;
}
</style>
