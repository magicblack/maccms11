<template>
  <MacPageShell :title="pageTitle" :show-footer="false">
    <MacLegacyFrame data-testid="mac-legacy-page" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { useRoute } from 'vue-router'
  import { transformI18n } from '@/hooks/useI18n'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import MacLegacyFrame from '@/components/mac/MacLegacyFrame.vue'

  defineOptions({ name: 'MacLegacyPage' })

  const route = useRoute()
  const pageTitle = computed(
    () => transformI18n(route.meta?.title as string) || transformI18n('views.mac.legacy.pageTitleFallback'),
)
</script>
