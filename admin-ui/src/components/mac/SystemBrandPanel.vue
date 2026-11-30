<template>
  <div class="mac-brand-panel" data-testid="site-brand-panel">
    <SystemSiteImagePanel :config="config" @site-image-changed="emit('site-image-changed')" />
    <SystemSiteBannerPanel embedded :config="config" @site-image-changed="emit('site-image-changed')" />
  </div>
</template>

<script lang="ts" setup>
  import SystemSiteImagePanel from '@/components/mac/SystemSiteImagePanel.vue'
  import SystemSiteBannerPanel from '@/components/mac/SystemSiteBannerPanel.vue'

  defineProps<{ config: Record<string, unknown> }>()

  const emit = defineEmits<{ 'site-image-changed': [] }>()
</script>

<style lang="less" scoped>
  .mac-brand-panel {
    width: 100%;
    max-width: 760px;
  }
</style>
