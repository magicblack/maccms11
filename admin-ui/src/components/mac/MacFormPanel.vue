<template>
  <div class="mac-form-panel">
    <div class="mac-form-panel__shell">
      <div v-if="toolbarLabel || tabs.length" class="mac-form-panel__toolbar">
        <span v-if="toolbarLabel" class="mac-form-panel__label">{{ toolbarLabel }}</span>
        <MacSegmentTabs
          v-if="tabs.length"
          :model-value="modelValue"
          :tabs="tabs"
          variant="chip"
          :aria-label="ariaLabel"
          @update:model-value="emit('update:modelValue', $event)"
        />
      </div>
      <div class="mac-form-panel__body" :class="{ 'mac-form-panel__body--plain': !toolbarLabel && !tabs.length }">
        <slot />
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import MacSegmentTabs from '@/components/mac/MacSegmentTabs.vue'

  export type FormPanelTab = { id: string; label: string }

  defineOptions({ name: 'MacFormPanel' })

  withDefaults(
    defineProps<{
      toolbarLabel?: string
      tabs?: FormPanelTab[]
      modelValue?: string
      ariaLabel?: string
    }>(),
    { toolbarLabel: '', tabs: () => [], modelValue: '', ariaLabel: '' },
  )

  const emit = defineEmits<{
    'update:modelValue': [id: string]
  }>()
</script>

<style lang="less" scoped>
  @import '@/styles/mac-form-panel.less';
</style>
