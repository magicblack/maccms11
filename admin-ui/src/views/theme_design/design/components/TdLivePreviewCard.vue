<template>
  <div class="td-card td-livecard" :class="{ 'td-mobile': view === 'mobile' }">
    <h3>{{ $t('views.theme_design.design.components.tdLivePreviewCard.k2f586b') }}</h3>
    <div class="td-tip">{{ $t('views.theme_design.design.components.tdLivePreviewCard.kdc1bb9') }}</div>
    <div class="td-live-toolbar">
      <a-button size="small" class="td-live-refresh" :loading="loading" @click="emit('refresh')">
        <template #icon><ReloadOutlined /></template>
        {{ $t('views.theme_design.design.components.tdLivePreviewCard.k367409') }}
      </a-button>
      <a-button size="small" :href="openUrl" target="_blank" rel="noopener">{{ $t('views.theme_design.design.components.tdLivePreviewCard.k56aa76') }}</a-button>
      <span class="td-view-toggle">
        <button type="button" class="td-view-btn" :class="{ active: view === 'desktop' }" @click="view = 'desktop'">
          <DesktopIcon /> {{ $t('views.theme_design.design.components.tdLivePreviewCard.k2828b7') }}
        </button>
        <button type="button" class="td-view-btn" :class="{ active: view === 'mobile' }" @click="view = 'mobile'">
          <MobileIcon /> {{ $t('views.theme_design.design.components.tdLivePreviewCard.mobile') }}
        </button>
      </span>
    </div>
    <iframe class="td-live-frame" :title="$t('views.theme_design.design.components.tdLivePreviewCard.kc44c19')" :src="iframeSrc" />
    <p v-if="statusText" class="td-live-status">{{ statusText }}</p>
  </div>
</template>

<script lang="ts" setup>
  import { computed, h, ref } from 'vue'
  import { ReloadOutlined } from '@ant-design/icons-vue'

  defineOptions({ name: 'TdLivePreviewCard' })

  const props = defineProps<{
    iframeSrc: string
    loading?: boolean
    statusText?: string
    previewUrl?: string
  }>()

  const emit = defineEmits<{ refresh: [] }>()

  const view = ref<'desktop' | 'mobile'>('desktop')

  const openUrl = computed(() => props.previewUrl || props.iframeSrc || '/')

  const DesktopIcon = () =>
    h('svg', { width: 13, height: 13, viewBox: '0 0 16 16', fill: 'none', stroke: 'currentColor', 'stroke-width': 1.4 }, [
      h('rect', { x: 1.5, y: 2.5, width: 13, height: 9, rx: 1 }),
      h('path', { d: 'M6 14h4M8 11.5V14' }),
    ])

  const MobileIcon = () =>
    h('svg', { width: 13, height: 13, viewBox: '0 0 16 16', fill: 'none', stroke: 'currentColor', 'stroke-width': 1.4 }, [
      h('rect', { x: 4.5, y: 1.5, width: 7, height: 13, rx: 1.5 }),
      h('path', { d: 'M7 12.7h2' }),
    ])
</script>
