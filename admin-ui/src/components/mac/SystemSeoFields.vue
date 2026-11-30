<template>
  <div class="mac-seo-fields">
    <header class="mac-seo-fields__head">
      <h3 class="mac-seo-fields__title">{{ $t(moduleLabel) }}</h3>
      <p class="mac-seo-fields__meta">{{ $t('components.configFields.supportTagsRoute') }} <code>{{ route }}</code></p>
    </header>
    <a-form layout="vertical" class="mac-sys-form mac-sys-form--settings" :colon="false" label-align="left">
      <div class="mac-seo-fields__grid">
        <a-form-item :label="$t('components.configFields.title')">
          <a-input
            class="mac-sys-form__control"
            :value="String(get(config, `${prefix}.name`) ?? '')"
            @update:value="(v: string) => emit('update', `${prefix}.name`, v)"
          />
        </a-form-item>
        <a-form-item :label="$t('components.configFields.keyword')">
          <a-input
            class="mac-sys-form__control"
            :value="String(get(config, `${prefix}.key`) ?? '')"
            @update:value="(v: string) => emit('update', `${prefix}.key`, v)"
          />
        </a-form-item>
        <a-form-item class="mac-seo-fields__desc" :label="$t('components.configFields.desc')">
          <a-textarea
            class="mac-sys-form__control"
            :rows="3"
            :value="String(get(config, `${prefix}.des`) ?? '')"
            @update:value="(v: string) => emit('update', `${prefix}.des`, v)"
          />
        </a-form-item>
      </div>
    </a-form>
  </div>
</template>

<script lang="ts" setup>
  import { get } from 'lodash-es'

  defineOptions({ name: 'SystemSeoFields' })

  defineProps<{
    prefix: string
    moduleLabel: string
    route: string
    config: Record<string, unknown>
  }>()

  const emit = defineEmits<{
    update: [key: string, value: string]
  }>()
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-seo-fields__head {
    margin-bottom: 16px;
  }

  .mac-seo-fields__title {
    margin: 0 0 4px;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 15px;
    font-weight: 600;
    line-height: 1.4;
  }

  .mac-seo-fields__meta {
    margin: 0;
    color: var(--mac-admin-muted, #64748b);
    font-size: 12px;
    line-height: 1.55;
  }

  .mac-seo-fields__meta code {
    padding: 1px 6px;
    border-radius: 4px;
    background: #f1f5f9;
    color: #475569;
    font-size: 11px;
  }

  .mac-seo-fields__grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0 20px;
  }

  .mac-seo-fields__desc {
    grid-column: 1 / -1;
  }

  @media (max-width: 768px) {
    .mac-seo-fields__grid {
      grid-template-columns: 1fr;
    }
  }
</style>
