<template>
  <div class="mac-legacy-frame">
    <div class="mac-legacy-frame__toolbar">
      <div class="mac-flex-wrap">
        <a-tag color="blue">{{ $t('components.panels.macLegacyFrame.embeddedTag') }}</a-tag>
        <a-button type="link" :href="src" target="_blank" rel="noopener noreferrer" data-testid="legacy-open-tab">
          {{ $t('components.panels.macLegacyFrame.openInNewTab') }}
        </a-button>
      </div>
    </div>
    <div class="mac-legacy-frame__body">
      <Spin :spinning="loading" size="large">
        <iframe
          class="mac-legacy-frame__iframe"
          :src="src"
          :title="frameTitle"
          data-testid="legacy-iframe"
          @load="onLoad"
        />
      </Spin>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import { Spin } from 'ant-design-vue'
  import { transformI18n, useI18n } from '@/hooks/useI18n'
  import { buildLegacyAdminUrl } from '@/utils/legacyAdminUrl'

  defineOptions({ name: 'MacLegacyFrame' })

  const { t } = useI18n()

  const props = defineProps({
    /** 覆盖自动解析的 iframe src */
    overrideSrc: { type: String, default: '' },
    title: { type: String, default: '' },
  })

  const route = useRoute()
  const loading = ref(true)

  const src = computed(() => {
    if (props.overrideSrc) return props.overrideSrc
    const controller = String(route.meta?.macController || '')
    const action = String(route.meta?.macAction || 'index')
    const param = route.meta?.macParam ? String(route.meta.macParam) : undefined
    if (!controller) return '/xyadmin.php/admin/'
    return buildLegacyAdminUrl(controller, action, param)
  })

  const frameTitle = computed(
    () => props.title || transformI18n(route.meta?.title as string) || t('components.panels.macLegacyFrame.fallbackTitle'),
  )

  function onLoad() {
    loading.value = false
  }
</script>

<style lang="less" scoped>
  .mac-legacy-frame {
    display: flex;
    flex-direction: column;
    flex: 1 1 auto;
    min-width: 0;
    min-height: 0;
    height: 100%;
    margin: 0;
  }

  .mac-legacy-frame__toolbar {
    flex: 0 0 auto;
    margin: 0 0 12px;
  }

  .mac-legacy-frame__body {
    flex: 1 1 auto;
    min-width: 0;
    min-height: 0;
    display: flex;
    flex-direction: column;
  }

  .mac-legacy-frame__body :deep(.ant-spin-nested-loading),
  .mac-legacy-frame__body :deep(.ant-spin-container) {
    height: 100%;
  }

  .mac-legacy-frame__iframe {
    width: 100%;
    height: 100%;
    border: 1px solid var(--mac-border, #e8e8e8);
    border-radius: 6px;
    background: #fff;
  }
</style>
