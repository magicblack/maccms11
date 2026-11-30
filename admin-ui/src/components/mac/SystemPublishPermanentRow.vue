<template>
  <div class="mac-publish-permanent">
    <div class="mac-publish-permanent__grid">
      <a-form-item :label="$t('components.configFields.linkLabel')">
        <a-input
          class="mac-sys-form__control"
          :value="textValue"
          :placeholder="$t('components.configFields.permanentAddressPlaceholder')"
          data-testid="publish-permanent-text"
          @update:value="(v: string) => emit('update', textKey, v)"
        />
      </a-form-item>
      <a-form-item :label="$t('components.configFields.linkUrlLabel')">
        <a-input
          class="mac-sys-form__control"
          :value="urlValue"
          :placeholder="$t('components.configFields.urlOrPathPlaceholder')"
          data-testid="publish-permanent-url"
          @update:value="(v: string) => emit('update', urlKey, v)"
        />
      </a-form-item>
    </div>
    <p v-if="tip" class="mac-sys-form__tip">{{ t(tip) }}</p>
  </div>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { get } from 'lodash-es'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  const props = defineProps<{
    textKey: string
    urlKey: string
    config: Record<string, unknown>
    tip?: string
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  const textValue = computed(() => String(get(props.config, props.textKey) ?? ''))
  const urlValue = computed(() => String(get(props.config, props.urlKey) ?? ''))
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-publish-permanent__grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 0 20px;
  }

  @media (max-width: 768px) {
    .mac-publish-permanent__grid {
      grid-template-columns: 1fr;
    }
  }
</style>
