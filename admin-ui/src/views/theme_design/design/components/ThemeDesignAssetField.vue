<template>
  <section class="td-asset-field" :data-testid="`${testId}-wrap`">
    <header class="td-asset-field__head">
      <h4 class="td-asset-field__title">{{ title }}</h4>
      <p v-if="hint" class="td-asset-field__hint">{{ hint }}</p>
    </header>
    <div class="td-asset-field__body">
      <div class="td-asset-field__preview">
        <MacImageUpload
          layout="card"
          :card-preset="cardPreset"
          :model-value="modelValue"
          :fallback-preview="fallbackPreview"
          upload-type="image"
          read-only-path
          :path-allow-clear="false"
          :disabled="disabled"
          :data-testid="testId"
          @update:model-value="(v: string) => emit('update:modelValue', v)"
        />
        <p v-if="pathHint" class="td-asset-field__path" :title="modelValue">{{ pathHint }}</p>
      </div>
      <div v-if="$slots.ai" class="td-asset-field__ai">
        <slot name="ai" />
      </div>
    </div>
  </section>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import MacImageUpload from '@/components/mac/MacImageUpload.vue'
  import { useI18n } from '@/hooks/useI18n'

  defineOptions({ name: 'ThemeDesignAssetField' })

  const props = withDefaults(
    defineProps<{
      modelValue: string
      title: string
      hint?: string
      fallbackPreview?: string
      cardPreset: 'logo' | 'square' | 'portrait' | 'banner'
      testId: string
      disabled?: boolean
    }>(),
    {
      hint: '',
      fallbackPreview: '',
      disabled: false,
    },
  )

  const emit = defineEmits<{ 'update:modelValue': [value: string] }>()

  const { t } = useI18n()

  const pathHint = computed(() => {
    const v = (props.modelValue || '').trim()
    if (!v) return t('views.theme_design.design.steps.appearanceStep.assetPathEmpty')
    if (v.length <= 72) return v
    return `${v.slice(0, 36)}…${v.slice(-28)}`
  })
</script>

<style lang="less" scoped>
  .td-asset-field {
    padding: 16px 0;
    border-bottom: 1px solid #eef5f1;

    &:last-of-type {
      border-bottom: none;
      padding-bottom: 0;
    }
  }

  .td-asset-field__head {
    margin-bottom: 12px;
  }

  .td-asset-field__title {
    margin: 0 0 4px;
    font-size: 14px;
    font-weight: 600;
    color: #333;
    line-height: 1.4;
  }

  .td-asset-field__hint {
    margin: 0;
    font-size: 12px;
    color: #9098a3;
    line-height: 1.55;
  }

  .td-asset-field__body {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 20px 24px;
  }

  .td-asset-field__preview {
    flex: 0 1 320px;
    width: 100%;
    max-width: 320px;
    min-width: 0;
  }

  .td-asset-field__path {
    margin: 8px 0 0;
    font-size: 11px;
    line-height: 1.45;
    color: #94a3b8;
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    word-break: break-all;
  }

  .td-asset-field__ai {
    flex: 1 1 260px;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding-top: 4px;
  }

  .td-asset-field__ai :deep(.ant-input) {
    min-height: 36px;
  }

  .td-asset-field__ai :deep(.ant-btn) {
    align-self: flex-start;
    min-height: 36px;
  }
</style>
