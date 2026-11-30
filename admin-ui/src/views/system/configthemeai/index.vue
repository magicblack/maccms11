<template>
  <MacPageShell :title="pageTitle" :loading="loading" :saving="saving" wide @save="save" @reset="load">
    <SystemConfigFields :fields="THEME_AI_FIELDS" :config="config" @update="setVal" />
  </MacPageShell>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  import { set } from 'lodash-es'
  import MacPageShell from '@/components/mac/MacPageShell.vue'
  import SystemConfigFields from '@/components/mac/SystemConfigFields.vue'
  import { fieldsToPayload, type ConfigField } from '@/composables/useConfigFieldHelpers'
  import { useSystemConfigPage } from '@/composables/useSystemConfigPage'
  import { useI18n } from '@/hooks/useI18n'

  const { t } = useI18n()

  defineOptions({ name: 'SystemConfigthemeaiPage' })

  /** 对齐 v10 view_new/system/configthemeai.html；数据落 `theme_ai` scope */
  const THEME_AI_FIELDS = computed<ConfigField[]>(() => [
    {
      key: 'theme_ai.enabled',
      name: 'theme_ai[enabled]',
      testid: 'cfg-theme-ai-enabled',
      label: t('views.system.configthemeai.enableThemeAi'),
      type: 'radio',
      options: [
        { label: t('views.system.configthemeai.open'), value: '1' },
        { label: t('views.common.close'), value: '0' },
      ],
    },
    {
      key: 'theme_ai.provider',
      name: 'theme_ai[provider]',
      testid: 'cfg-theme-ai-provider',
      label: t('views.system.configthemeai.k187734'),
      type: 'radio',
      tip: t('views.system.configthemeai.k33f441'),
      options: [
        { label: 'openai (/chat/completions)', value: 'openai' },
        { label: 'claude (/v1/messages)', value: 'claude' },
      ],
    },
    {
      key: 'theme_ai.model',
      name: 'theme_ai[model]',
      testid: 'cfg-theme-ai-model',
      label: t('views.system.configthemeai.k2860b8'),
      type: 'text',
    },
    {
      key: 'theme_ai.api_base',
      name: 'theme_ai[api_base]',
      testid: 'cfg-theme-ai-api-base',
      label: t('views.system.configthemeai.k847c26'),
      type: 'text',
    },
    {
      key: 'theme_ai.api_key',
      name: 'theme_ai[api_key]',
      testid: 'cfg-theme-ai-api-key',
      label: t('views.system.configthemeai.textApiKey'),
      type: 'text',
      secret: true,
      tip: t('views.system.configthemeai.k519483'),
    },
    {
      key: 'theme_ai.timeout',
      name: 'theme_ai[timeout]',
      testid: 'cfg-theme-ai-timeout',
      label: t('views.system.configthemeai.k368436'),
      type: 'text',
    },
    {
      key: 'theme_ai.max_tokens',
      name: 'theme_ai[max_tokens]',
      testid: 'cfg-theme-ai-max-tokens',
      label: t('views.system.configthemeai.k981417'),
      type: 'text',
    },
    {
      key: 'theme_ai.image_model',
      name: 'theme_ai[image_model]',
      testid: 'cfg-theme-ai-image-model',
      label: t('views.system.configthemeai.k89208d'),
      type: 'text',
    },
    {
      key: 'theme_ai.image_api_base',
      name: 'theme_ai[image_api_base]',
      testid: 'cfg-theme-ai-image-api-base',
      label: t('views.system.configthemeai.kbbbb41'),
      type: 'text',
      tip: t('views.system.configthemeai.k5e39f2'),
    },
    {
      key: 'theme_ai.image_api_key',
      name: 'theme_ai[image_api_key]',
      testid: 'cfg-theme-ai-image-api-key',
      label: t('views.system.configthemeai.k07c7dd'),
      type: 'text',
      secret: true,
      tip: t('views.system.configthemeai.k519483'),
    },
  ])

  const { loading, saving, config, pageTitle, load, save: saveForm } = useSystemConfigPage(
    'system',
    'configthemeai',
    { payloadRoot: 'theme_ai' },
  )

  function setVal(key: string, value: unknown) {
    set(config.value, key, value)
  }

  async function save() {
    await saveForm('system/configthemeai', fieldsToPayload(config.value, THEME_AI_FIELDS.value))
  }
</script>

<style lang="less" scoped>
  @import '@/styles/system-config-form.less';
</style>
