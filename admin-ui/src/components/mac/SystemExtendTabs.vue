<template>
  <MacFormPanel
    v-model="activeKey"
    :toolbar-label="$t('components.configFields.extendConfig')"
    :tabs="tabItems"
    :aria-label="$t('components.configFields.extendGroup')"
  >
    <SystemConfigFields
      v-if="activeTab"
      :fields="activeTab.fields"
      :config="config"
      @update="(k, v) => emit('update', k, v)"
    />
  </MacFormPanel>
</template>

<script lang="ts" setup>
  import { computed, ref, watch } from 'vue'
  import MacFormPanel from '@/components/mac/MacFormPanel.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import type { ExtendTabDef } from '@/composables/useExtendFields'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemExtendTabs' })

  const props = defineProps<{
    tabs: ExtendTabDef[]
    config: Record<string, unknown>
    defaultKey?: string
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const activeKey = ref(props.defaultKey || props.tabs[0]?.key || '')

  /** tab.label 存 i18n key，取词发生在渲染边界 */
  const tabItems = computed(() => props.tabs.map((tab) => ({ id: tab.key, label: t(tab.label) })))

  const activeTab = computed(() => props.tabs.find((tab) => tab.key === activeKey.value))

  watch(
    () => props.tabs,
    (tabs) => {
      if (!tabs.find((t) => t.key === activeKey.value)) {
        activeKey.value = tabs[0]?.key || ''
      }
    },
    { deep: true },
  )
</script>
