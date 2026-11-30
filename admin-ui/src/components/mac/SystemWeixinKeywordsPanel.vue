<template>
  <div class="mac-weixin-kw" data-testid="weixin-keywords">
    <div v-for="n in 4" :key="n" class="mac-weixin-kw__row" :data-testid="`weixin-keyword-row-${n}`">
      <div class="mac-weixin-kw__row-title">{{ $t(`components.configFields.weixinGjc${n}`) }}</div>
      <div class="mac-weixin-kw__cells">
        <a-form-item :label="$t('components.configFields.weixinKeywordPh')">
          <a-input
            class="mac-sys-form__control"
            :value="fieldVal(n, 'gjc')"
            :disabled="disabled"
            :placeholder="$t('components.configFields.weixinKeywordPh')"
            :data-testid="`weixin-gjc${n}`"
            @update:value="(v: string) => emit('update', `weixin.gjc${n}`, v)"
          />
        </a-form-item>
        <a-form-item :label="$t('components.configFields.weixinReplyTextPh')">
          <a-input
            class="mac-sys-form__control"
            :value="fieldVal(n, 'gjcm')"
            :disabled="disabled"
            :placeholder="$t('components.configFields.weixinReplyTextPh')"
            :data-testid="`weixin-gjcm${n}`"
            @update:value="(v: string) => emit('update', `weixin.gjcm${n}`, v)"
          />
        </a-form-item>
        <a-form-item :label="$t('components.configFields.weixinReplyImagePh')">
          <a-input
            class="mac-sys-form__control"
            :value="fieldVal(n, 'gjci')"
            :disabled="disabled"
            :placeholder="$t('components.configFields.weixinReplyImagePh')"
            :data-testid="`weixin-gjci${n}`"
            @update:value="(v: string) => emit('update', `weixin.gjci${n}`, v)"
          />
        </a-form-item>
        <a-form-item :label="$t('components.configFields.weixinReplyLinkPh')">
          <a-input
            class="mac-sys-form__control"
            :value="fieldVal(n, 'gjcl')"
            :disabled="disabled"
            :placeholder="$t('components.configFields.weixinReplyLinkPh')"
            :data-testid="`weixin-gjcl${n}`"
            @update:value="(v: string) => emit('update', `weixin.gjcl${n}`, v)"
          />
        </a-form-item>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import { get } from 'lodash-es'

  const props = defineProps<{
    config: Record<string, unknown>
    disabled?: boolean
  }>()

  const emit = defineEmits<{
    update: [key: string, value: unknown]
  }>()

  type Suffix = 'gjc' | 'gjcm' | 'gjci' | 'gjcl'

  function fieldVal(n: number, suffix: Suffix) {
    return String(get(props.config, `weixin.${suffix}${n}`) ?? '')
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';

  .mac-weixin-kw {
    width: 100%;
    min-width: 0;
  }

  .mac-weixin-kw__row {
    display: grid;
    grid-template-columns: 88px minmax(0, 1fr);
    gap: 12px 16px;
    align-items: start;
    margin-bottom: 4px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--mac-admin-line, #eef2f6);

    &:last-child {
      margin-bottom: 0;
      padding-bottom: 0;
      border-bottom: none;
    }
  }

  .mac-weixin-kw__row-title {
    padding-top: 34px;
    color: var(--mac-admin-ink, #1a2233);
    font-size: 13px;
    font-weight: 500;
    line-height: 1.4;
  }

  .mac-weixin-kw__cells {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 0 16px;
    min-width: 0;
  }

  @media (max-width: 1100px) {
    .mac-weixin-kw__cells {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }
  }

  @media (max-width: 640px) {
    .mac-weixin-kw__row {
      grid-template-columns: 1fr;
    }

    .mac-weixin-kw__row-title {
      padding-top: 0;
    }

    .mac-weixin-kw__cells {
      grid-template-columns: 1fr;
    }
  }
</style>
