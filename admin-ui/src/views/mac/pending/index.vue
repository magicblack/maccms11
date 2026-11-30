<template>
  <div class="mac-pending">
    <a-card :title="pageTitle">
      <a-result status="info" :title="pageTitle" :sub-title="$t('views.mac.pending.k9fd1a0')">
        <template #extra>
          <a-descriptions bordered :column="1" size="small" class="mac-pending__meta">
            <a-descriptions-item v-if="macController" label="Controller">
              {{ macController }}
            </a-descriptions-item>
            <a-descriptions-item v-if="macAction" label="Action">
              {{ macAction }}
            </a-descriptions-item>
            <a-descriptions-item v-if="macParam" :label="$t('views.mac.pending.param')">
              {{ macParam }}
            </a-descriptions-item>
          </a-descriptions>
        </template>
      </a-result>
    </a-card>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import { useRoute } from 'vue-router';
  import { transformI18n } from '@/hooks/useI18n';

  defineOptions({
    name: 'MacPendingPage',
  });

  const route = useRoute();

  const pageTitle = computed(
    () =>
      transformI18n(route.meta?.title as string) ||
      transformI18n('views.mac.pending.pageTitleFallback'),
);
  const macController = computed(() => route.meta?.macController as string);
  const macAction = computed(() => route.meta?.macAction as string);
  const macParam = computed(() => route.meta?.macParam as string);
</script>

<style lang="less" scoped>
  .mac-pending {
    padding: 16px;
  }

  .mac-pending__meta {
    max-width: 480px;
    margin: 0 auto;
    text-align: left;
  }
</style>
