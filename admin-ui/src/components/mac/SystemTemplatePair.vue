<template>
  <div class="mac-template-pair" :class="{ 'mac-template-pair--embedded': embedded }">
    <div class="mac-template-pair__grid">
      <a-form-item :label="$t(templateLabel)">
        <a-select
          class="mac-sys-form__control"
          :disabled="props.disabled === true"
          :value="templateValue"
          allow-clear
          :options="templateOptions"
          @update:value="(v: string) => emit('update', templateKey, v ?? '')"
        />
      </a-form-item>
      <a-form-item v-if="htmlDirKey" :label="$t('components.configFields.htmlDirectory')">
        <a-input
          class="mac-sys-form__control"
          :disabled="props.disabled === true"
          :value="htmlDirValue"
          placeholder="html"
          @update:value="(v: string) => emit('update', htmlDirKey!, v)"
        />
      </a-form-item>
    </div>
    <p v-if="tip" class="mac-sys-form__tip">{{ t(tip) }}</p>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { get } from 'lodash-es'
  import { resolveFieldOptions, type ConfigField } from '@/composables/useConfigFieldHelpers'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()


  const props = defineProps<{
    templateLabel: string
    templateKey: string
    htmlDirKey?: string
    config: Record<string, unknown>
    meta?: Record<string, unknown>
    tip?: string
    /** 嵌入模板设置区块时，不额外占卡片层级 */
    embedded?: boolean
    disabled?: boolean
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const templateValue = computed(() => String(get(props.config, props.templateKey) ?? ''))
  const htmlDirValue = computed(() =>
    props.htmlDirKey ? String(get(props.config, props.htmlDirKey) ?? '') : '',
  )

  const templateOptions = computed(() => {
    const field: ConfigField = {
      key: props.templateKey,
      name: '',
      label: '',
      type: 'select',
      optionsMetaKey: 'templates',
    }
    return resolveFieldOptions(field, props.meta)
  })
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-template-pair__grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0 20px;
  }

  .mac-template-pair--embedded .mac-template-pair__grid {
    gap: 0 20px;
  }

  @media (max-width: 768px) {
    .mac-template-pair__grid {
      grid-template-columns: 1fr;
    }
  }
</style>
