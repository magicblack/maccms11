<template>
  <MacPageShell :title="pageTitle" :show-footer="false">
    <a-tabs v-model:active-key="activeTab" data-testid="access-tabs">
      <a-tab-pane key="risk" :tab="$t('views.user_access_log.tabRisk')">
        <RiskLogPanel v-if="activeTab === 'risk'" />
      </a-tab-pane>
      <a-tab-pane key="sampling" :tab="$t('views.user_access_log.tabSampling')">
        <SamplingLogPanel v-if="activeTab === 'sampling'" />
      </a-tab-pane>
    </a-tabs>
  </MacPageShell>
</template>

<script lang="ts" setup>
  // 菜单「风控日志」（v10 `user_access_log/index`）：默认页签是会员风控日志，
  // 原先的请求采样日志（17E，`/admin/access-logs`）保留为第二个页签。
  import { computed, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import { useI18n, transformI18n } from '@/hooks/useI18n'
  import RiskLogPanel from './RiskLogPanel.vue'
  import SamplingLogPanel from './SamplingLogPanel.vue'

  const { t } = useI18n()
  const route = useRoute()
  const activeTab = ref<'risk' | 'sampling'>('risk')
  const pageTitle = computed(() => transformI18n(route.meta?.title as string) || t('views.user_access_log.k9f1c0d'))
</script>
